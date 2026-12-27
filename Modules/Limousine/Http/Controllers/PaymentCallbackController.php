<?php

declare(strict_types=1);

namespace Modules\Limousine\Http\Controllers;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Tenancy\WorkspaceManager;
use Illuminate\Support\Facades\Schema;
use Modules\Rental\Models\RentalOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Limousine\Events\LimoPaymentLinkPaid;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoBulkInvoice;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Services\BulkInvoices;
use Modules\Limousine\Support\PortalSignature;
use Modules\Limousine\Services\CustomerDocumentEmails;

/**
 * The WordPress portal calls this after Tap confirms a payment. Public and
 * server-to-server — no session — so its ONLY credential is the HMAC signature.
 *
 * Tenancy: the body's `ws` says which ERP database raised the link, so we enter
 * that workspace FIRST, read ITS shared secret, and only then verify. Picking a
 * `ws` merely chooses which secret the signature is checked against — without
 * that secret no signature validates for any database — so an attacker can't
 * use it to reach another tenant's data.
 *
 * Idempotent: a link already paid returns 200 without crediting again, so a
 * retried or duplicated callback can never take the money twice.
 */
final class PaymentCallbackController
{
    public function __invoke(Request $request): Response
    {
        $raw = $request->getContent();
        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return response('bad request', 400);
        }

        $wsRaw = $data['ws'] ?? null;
        $ws = is_numeric($wsRaw) && (int) $wsRaw > 0 ? (int) $wsRaw : null;

        return app(WorkspaceManager::class)->runFor($ws, function () use ($request, $raw, $data): Response {
            $secret = (string) LimoPortalConfiguration::current()->shared_secret;

            $verified = PortalSignature::verify(
                $raw,
                (string) $request->header(PortalSignature::TIMESTAMP_HEADER, ''),
                (string) $request->header(PortalSignature::SIGNATURE_HEADER, ''),
                $secret,
            );

            if (! $verified) {
                return response('invalid signature', 401);
            }

            $paymentId = (int) ($data['erp_payment_id'] ?? 0);
            $link = LimoPaymentLink::query()->find($paymentId);
            if ($link === null) {
                return response('unknown payment', 404);
            }

            $this->settle($link, $data);

            return response('ok', 200);
        });
    }

    /**
     * Credit the booking once, atomically. The amount is OUR billed figure, not
     * the number in the callback body, so a mismatch can never change what the
     * customer owes — it's only logged.
     *
     * @param  array<string, mixed>  $data
     */
    private function settle(LimoPaymentLink $link, array $data): void
    {
        $settled = false;

        DB::transaction(function () use ($link, $data, &$settled): void {
            $fresh = LimoPaymentLink::query()->whereKey($link->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->isPaid()) {
                return; // already settled — idempotent
            }
            $settled = true;

            if ($fresh->rental_order_id !== null) {
                // A rental link follows its order, so its amount can change while
                // the customer is already at the checkout. `charged` is what the
                // website really took (plugin 1.2.1+): that is what is recorded.
                $billed = round((float) $fresh->amount, 3);
                $charged = isset($data['charged']) && is_numeric($data['charged']) && (float) $data['charged'] > 0
                    ? round((float) $data['charged'], 3) : $billed;
                if (abs($charged - $billed) >= 0.0005) {
                    app(ActivityLogger::class)->log(
                        'updated',
                        'Payment link #' . $fresh->id,
                        'Paid online ' . number_format($charged, 3, '.', '') . ' BHD while the link had changed to '
                            . number_format($billed, 3, '.', '') . ' BHD. The amount really paid was recorded.',
                    );
                }
                // The payment lowers the balance: the link being paid must not follow that.
                \Modules\Rental\Services\OrderPaymentLinks::quietly(fn () => $this->settleRentalOrder(
                    (int) $fresh->rental_order_id,
                    $charged,
                    (string) ($data['transaction_ref'] ?? ''),
                    (float) ($fresh->getAttribute('deposit_amount') ?? 0.0),
                ));
            }

            $unallocated = null;
            if ($fresh->bulk_invoice_id !== null) {
                $unallocated = $this->settleBulkInvoice($fresh, trim((string) ($data['transaction_ref'] ?? '')));
            }

            $booking = $fresh->booking_id !== null ? LimoBooking::query()->find($fresh->booking_id) : null;
            if ($booking !== null) {
                $ref = trim((string) ($data['transaction_ref'] ?? ''));
                $receipt = app(BookingPayments::class)->receive(
                    $booking,
                    (float) $fresh->amount,
                    'online',
                    $ref !== '' ? (string) __('Paid online — :ref', ['ref' => $ref]) : (string) __('Paid online'),
                );
                if ($receipt !== null) {
                    app(CustomerDocumentEmails::class)->paymentReceived((int) $receipt->id);
                }
            }

            $fresh->forceFill([
                'status' => LimoPaymentLink::STATUS_PAID,
                'woo_order_id' => isset($data['woo_order_id']) && is_numeric($data['woo_order_id'])
                    ? (int) $data['woo_order_id'] : null,
                'transaction_ref' => ($data['transaction_ref'] ?? null) !== null
                    ? (string) $data['transaction_ref'] : null,
                'paid_at' => Carbon::now(),
                'unallocated' => $unallocated,
            ])->save();

            $paidAmount = isset($data['amount']) && is_numeric($data['amount']) ? (float) $data['amount'] : null;
            if ($paidAmount !== null && round($paidAmount, 3) !== round((float) $fresh->amount, 3)) {
                Log::warning('Service-order payment amount mismatch', [
                    'payment_link' => $fresh->id,
                    'billed' => (float) $fresh->amount,
                    'callback' => $paidAmount,
                ]);
            }
        });

        // After the commit, and only for the delivery that actually settled it.
        // A listener failing must never turn a recorded payment into a 500.
        if ($settled) {
            try {
                event(new LimoPaymentLinkPaid($link->id));
            } catch (\Throwable $e) {
                Log::warning('Payment-link paid listener failed', ['payment_link' => $link->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * A bulk invoice paid online: the money is shared over its invoices, the
     * oldest first, each with its own receipt. Returns what no bill could take
     * (null when everything landed), which is kept on the link and written in
     * the activity log, so paid money is never left without a record.
     */
    private function settleBulkInvoice(LimoPaymentLink $link, string $ref): ?float
    {
        $amount = (float) $link->amount;
        $bulk = LimoBulkInvoice::query()->find($link->bulk_invoice_id);
        $note = $ref !== '' ? 'Paid online — ' . $ref : 'Paid online';

        $left = $amount;
        $label = 'BINV #' . (int) $link->bulk_invoice_id;
        if ($bulk !== null) {
            $label = (string) $bulk->reference;
            $left = app(BulkInvoices::class)->receiveOnline($bulk, $amount, $note)['unallocated'];
        }

        app(ActivityLogger::class)->log(
            'bulk_invoice_paid',
            $label,
            'Paid online ' . number_format($amount, 3, '.', '') . ' BHD' . ($ref !== '' ? ' (' . $ref . ')' : ''),
        );

        if ($left <= 0.0005) {
            return null;
        }

        Log::warning('Bulk invoice paid online for more than was owed', ['payment_link' => $link->id, 'left' => $left]);
        app(ActivityLogger::class)->log(
            'bulk_invoice_overpaid',
            $label,
            'Paid online, but ' . number_format($left, 3, '.', '') . ' BHD could not go on any invoice (already paid). Refund it or keep it for the customer.',
        );

        return $left;
    }

    /**
     * A Rent A Car order paid online. The money lands on the order's advance,
     * where the counter puts it, so the balance and the paid / partial status
     * follow exactly as they would for cash. No receipt is written here: the
     * advance is what the rental reports count, and a receipt on top would
     * count the same money twice.
     *
     * A link that also carries the refundable deposit ($deposit) splits: that
     * part is recorded as the deposit received, never on the advance, so the
     * reports do not count a deposit as rental income.
     */
    private function settleRentalOrder(int $orderId, float $amount, string $ref, float $deposit = 0.0): void
    {
        if (! Schema::hasTable('rental_orders')) {
            return;
        }

        $order = RentalOrder::query()->lockForUpdate()->find($orderId);
        if ($order === null) {
            Log::warning('Rental payment link paid for a missing order', ['order' => $orderId, 'amount' => $amount]);

            return;
        }

        $deposit = round(min(max(0.0, $deposit), $amount), 3);
        $rental = round($amount - $deposit, 3);

        $depositTaken = 0.0;
        if ($deposit > 0.0 && Schema::hasColumn('rental_orders', 'deposit_received')) {
            $depositTaken = $order->receiveDeposit($deposit, 'online');
            // Deposit already in (e.g. taken at the counter meanwhile): the
            // money is still the customer's, so it is not turned into rental
            // income. It is logged for the office to refund.
            if ($depositTaken + 0.0005 < $deposit) {
                Log::warning('Rental payment link carried more deposit than was still owed', [
                    'order' => $orderId, 'deposit' => $deposit, 'recorded' => $depositTaken,
                ]);
            }
        } else {
            $rental = $amount;
        }

        if ($rental > 0.0) {
            $order->paymentMethod = 'online';
            $order->paymentNote = trim($ref) !== '' ? mb_substr('Paid online (' . trim($ref) . ')', 0, 255) : 'Paid online';
            $order->advance_amount = round((float) $order->advance_amount + $rental, 3);
            $order->recalcTotals();
        }
        $order->save();

        $suffix = trim($ref) !== '' ? ' (' . trim($ref) . ')' : '';
        if ($rental > 0.0) {
            app(ActivityLogger::class)->log(
                'updated',
                __('Order :ref', ['ref' => (string) $order->reference]),
                'Paid online ' . number_format($rental, 3, '.', '') . ' BHD' . $suffix,
            );
        }
        if ($deposit > 0.0) {
            app(ActivityLogger::class)->log(
                'updated',
                __('Order :ref', ['ref' => (string) $order->reference]),
                'Deposit paid online ' . number_format($deposit, 3, '.', '') . ' BHD' . $suffix
                    . ($depositTaken + 0.0005 < $deposit ? ' — ' . number_format($deposit - $depositTaken, 3, '.', '') . ' BHD more than the deposit still owed, to refund' : ''),
            );
        }
    }
}
