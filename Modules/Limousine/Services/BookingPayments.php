<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Views\ValueFormat;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoReceipt;

/**
 * Taking money on a booking — and issuing the receipt for it.
 *
 * Every way money arrives goes through here: the whole fare at the counter,
 * half now and half on return, something handed to the driver afterwards. The
 * office does not raise the receipt separately, because a receipt that depends
 * on somebody remembering is one the customer sometimes never gets.
 *
 * The receipt records what was taken AND what was still owed at that moment, so
 * a half payment prints as exactly that: 25.000 received, 20.000 still to pay.
 */
final class BookingPayments
{
    /**
     * Receive money against a booking and issue its receipt.
     *
     * Returns null when there was nothing to receive — asking to take zero is
     * not an error, it just leaves no paper.
     */
    /**
     * How long the same payment typed again counts as typed twice: a double
     * click, or two people at two desks recording the one transfer.
     */
    public const REPEAT_MINUTES = 2;

    /**
     * $checked: refuse (with {@see PaymentRefused}) more than is still owed or
     * the same payment twice in a row. Every screen where staff type a payment
     * passes it. Money that has ALREADY been taken (an online payment arriving,
     * an import of old receipts) does not: it is recorded as it came.
     *
     * @throws PaymentRefused
     */
    public function receive(
        LimoBooking $booking,
        float $amount,
        string $method = 'cash',
        ?string $note = null,
        ?string $batchId = null,
        ?CarbonInterface $on = null,
        ?LimoInvoice $invoice = null,
        bool $checked = false,
    ): ?LimoReceipt {
        $amount = round($amount, 3);

        if ($amount <= 0.0) {
            return null;
        }

        return DB::transaction(function () use ($booking, $amount, $method, $note, $batchId, $on, $invoice, $checked): LimoReceipt {
            if ($checked) {
                // Locked, then read again: two desks taking the last 40 at once
                // must not both see 40 owed.
                $booking = LimoBooking::query()->lockForUpdate()->find($booking->id) ?? $booking;
                $this->refuseRepeat(LimoReceipt::query()->where('booking_id', $booking->id), $amount, $method);
                $this->refuseOverpayment($booking, $amount, $invoice);
            }

            // Money lands on the advance — the same field a coupon and the
            // booking form use — so "paid" settles through one path.
            $booking->advance = round((float) $booking->advance + $amount, 3);
            $booking->payment_method = $method;
            $booking->save();
            $booking->syncPaymentFromAdvance();

            return $this->issueFor($booking->refresh(), $amount, $method, $note, $batchId, $on, $invoice);
        });
    }

    /**
     * Take money against a charge that has no journey behind it.
     *
     * A late-payment fee is owed by the account, not by a trip, so there is no
     * booking to put the money on — the receipt is written against the invoice
     * alone. Everything else is the same shape as {@see issueFor}, including
     * the balance stored as it stood at the moment.
     */
    /**
     * @throws PaymentRefused
     */
    public function receiveForCharge(
        LimoInvoice $invoice,
        float $amount,
        string $method = 'cash',
        ?string $note = null,
        ?string $batchId = null,
        ?CarbonInterface $on = null,
        bool $checked = false,
    ): ?LimoReceipt {
        $amount = round($amount, 3);

        if ($amount <= 0.0) {
            return null;
        }

        return DB::transaction(function () use ($invoice, $amount, $method, $note, $batchId, $on, $checked): LimoReceipt {
            if ($checked) {
                $invoice = LimoInvoice::query()->lockForUpdate()->find($invoice->id) ?? $invoice;
                $this->refuseRepeat(LimoReceipt::query()->where('invoice_id', $invoice->id), $amount, $method);
                $left = round(max(0.0, $invoice->balance()), 3);
                if ($amount > $left + 0.0005) {
                    throw new PaymentRefused($left <= 0.0005
                        ? (string) __('This invoice is already paid in full. Nothing more can be taken on it.')
                        : (string) __('That is more than what is left to pay on this invoice (:amount).', ['amount' => ValueFormat::money($left)]));
                }
            }

            $receipt = LimoReceipt::query()->create([
                'invoice_id' => $invoice->id,
                'customer_id' => $invoice->customer_id,
                'date' => $on?->copy()->startOfDay() ?? Carbon::today(),
                'amount' => $amount,
                'balance_after' => round(max(0.0, $invoice->balance() - $amount), 3),
                'method' => $method,
                'auto' => true,
                'notes' => $note,
                'batch_id' => $batchId,
            ]);

            $invoice->refresh()->recomputePaid();

            return $receipt;
        });
    }

    /**
     * Write the receipt for money that has ALREADY been applied.
     *
     * The booking form sets the advance itself as part of saving the job, so by
     * the time this is reached the money is on the record: it needs the
     * paperwork, not the arithmetic done a second time.
     */
    public function issueFor(
        LimoBooking $booking,
        float $amount,
        string $method = 'cash',
        ?string $note = null,
        ?string $batchId = null,
        ?CarbonInterface $on = null,
        ?LimoInvoice $invoice = null,
    ): ?LimoReceipt {
        $amount = round($amount, 3);

        if ($amount <= 0.0) {
            return null;
        }

        // Every trip is invoiced, so the receipt is written against BOTH: the
        // booking it belongs to and the invoice it settles. Without the invoice
        // side the document would sit there unpaid while the money was already
        // in the drawer.
        $own = $booking->syncInvoice();
        // Money taken on a NAMED invoice goes on that invoice. A booking can
        // carry more than one, and the first one found is not always the one
        // the office opened. An invoice of another booking is never used.
        $invoice = $invoice !== null && (int) $invoice->booking_id === (int) $booking->id && (int) $invoice->id !== (int) $own->id
            ? ($invoice->fresh() ?? $own)
            : $own;

        $receipt = LimoReceipt::query()->create([
            'booking_id' => $booking->id,
            'invoice_id' => $invoice->id,
            // The customer the INVOICE is billed to: a trip booked by an agent
            // and billed to a company is the company's payment, and must show
            // on the company's account, not the agent's.
            'customer_id' => $invoice->customer_id ?? $booking->customer_id,
            // The day the money actually changed hands, which is not always the
            // day it is typed in: an office writing up Saturday's cash on Monday
            // would otherwise date every receipt Monday, and the customer's own
            // record would disagree with ours. Defaults to today.
            'date' => $on?->copy()->startOfDay() ?? Carbon::today(),
            'amount' => $amount,
            // What was still owed once this was taken. Stored, because a receipt
            // is a record of a moment rather than a live figure — recomputing it
            // later would make an old receipt change its mind.
            'balance_after' => $booking->balanceDue(),
            'method' => $method,
            'auto' => true,
            'notes' => $this->note($booking, $amount, $note),
            // The bulk payment that wrote this, so the accountant confirms the
            // lump once instead of each slice.
            'batch_id' => $batchId,
        ]);

        // Recomputed from its receipts, which also flips the invoice to
        // partial/paid and settles the booking when it is fully covered.
        $invoice->refresh()->recomputePaid();

        // What is really left, now this receipt is counted. The advance alone
        // misses money written on the invoice from the Receipts screen, and the
        // receipt would then print "40 still to pay" on a booking paid in full.
        $fresh = $booking->fresh();
        if ($fresh !== null) {
            $fresh->syncPaymentFromAdvance();
            $left = $fresh->amountOwed();
            if (abs($left - (float) $receipt->balance_after) > 0.0005) {
                $receipt->balance_after = $left;
                $receipt->notes = $this->note($booking, $amount, $note, $left);
                $receipt->saveQuietly();
            }
        }

        return $receipt;
    }

    /**
     * The same amount, the same way, on the same booking or invoice, a moment
     * ago: almost always the one payment recorded twice (a double click, or
     * two people typing up the one transfer). A real second payment of the
     * same figure can be recorded once a couple of minutes have passed.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<LimoReceipt>  $receipts
     *
     * @throws PaymentRefused
     */
    private function refuseRepeat(\Illuminate\Database\Eloquent\Builder $receipts, float $amount, string $method): void
    {
        $same = $receipts
            ->where('method', $method)
            ->whereBetween('amount', [$amount - 0.0005, $amount + 0.0005])
            ->where('created_at', '>=', Carbon::now()->subMinutes(self::REPEAT_MINUTES))
            ->latest('id')
            ->first();

        if ($same === null) {
            return;
        }

        throw new PaymentRefused((string) __('This payment was already recorded :ago as receipt :reference (:amount). Check the receipts before taking it again.', [
            'ago' => $same->created_at?->diffForHumans() ?? '',
            'reference' => (string) ($same->reference ?? '#' . $same->id),
            'amount' => ValueFormat::money((float) $same->amount),
        ]));
    }

    /**
     * Never more than the booking still owes, counting every way it has been
     * paid ({@see LimoBooking::amountOwed()}), and never more than the named
     * invoice has left.
     *
     * @throws PaymentRefused
     */
    private function refuseOverpayment(LimoBooking $booking, float $amount, ?LimoInvoice $invoice): void
    {
        $owed = $booking->amountOwed();
        if ($amount > $owed + 0.0005) {
            throw new PaymentRefused($owed <= 0.0005
                ? (string) __('This booking is already paid in full. Nothing more can be taken on it.')
                : (string) __('That is more than the :amount still owed on this booking.', ['amount' => ValueFormat::money($owed)]));
        }

        if ($invoice !== null && (int) $invoice->booking_id === (int) $booking->id) {
            $left = round(max(0.0, ($invoice->fresh() ?? $invoice)->balance()), 3);
            if ($amount > $left + 0.0005) {
                throw new PaymentRefused((string) __('That is more than what is left to pay on this invoice (:amount).', ['amount' => ValueFormat::money($left)]));
            }
        }
    }

    /**
     * Take back money recorded by mistake: delete the receipts and undo what
     * they did. A receipt on a trip had also raised the booking's advance
     * ({@see receive}), so that comes down by the same amount and the paid
     * flag is worked out again; the invoice recomputes itself when its receipt
     * goes. A charge receipt (no trip) only touches its invoice.
     *
     * One transaction: half a bulk payment taken back is worse than none.
     * The activity log keeps every reference and amount, so the deletion is
     * on the record even though the receipts are gone.
     *
     * @param  \Illuminate\Support\Collection<int, LimoReceipt>  $receipts
     * @return array{count: int, total: float}
     */
    public function remove(\Illuminate\Support\Collection $receipts, string $reason = ''): array
    {
        $total = 0.0;
        $lines = [];

        DB::transaction(function () use ($receipts, &$total, &$lines): void {
            foreach ($receipts as $receipt) {
                $amount = round((float) $receipt->amount, 3);
                $booking = $receipt->booking_id !== null ? LimoBooking::query()->lockForUpdate()->find($receipt->booking_id) : null;

                $lines[] = trim(($receipt->reference ?? '#' . $receipt->id) . ' ' . number_format($amount, 3, '.', '')
                    . ($receipt->invoice?->reference ? ' (' . $receipt->invoice->reference . ')' : ''));
                $receipt->delete();
                $total += $amount;

                if ($booking !== null) {
                    $booking->advance = round(max(0.0, (float) $booking->advance - $amount), 3);
                    $booking->save();
                    $booking->syncPaymentFromAdvance();
                }
            }
        });

        if ($lines !== []) {
            app(\App\Erp\Activity\ActivityLogger::class)->log(
                'deleted',
                (string) __('Receipts'),
                'Deleted ' . count($lines) . ' receipt(s), ' . number_format($total, 3, '.', '') . ' BHD'
                    . (trim($reason) !== '' ? ' — ' . trim($reason) : '') . ': ' . implode('; ', $lines),
            );
        }

        return ['count' => count($lines), 'total' => round($total, 3)];
    }

    /**
     * What the receipt says, in the words the customer reads.
     *
     * The balance is spelled out rather than left as a column, because "paid 25"
     * and "paid 25, 20 still to pay" are different pieces of news — and the
     * second is the one that prevents an argument later.
     */
    private function note(LimoBooking $booking, float $amount, ?string $note, ?float $balance = null): string
    {
        $lines = [];

        if (($booking->reference ?? '') !== '') {
            $lines[] = (string) __('Booking :reference', ['reference' => $booking->reference]);
        }

        $balance ??= $booking->balanceDue();
        $lines[] = $balance > 0
            ? (string) __('Received :amount. Balance :balance still to pay.', [
                'amount' => ValueFormat::money($amount),
                'balance' => ValueFormat::money($balance),
            ])
            : (string) __('Received :amount. Paid in full.', [
                'amount' => ValueFormat::money($amount),
            ]);

        $extra = trim((string) $note);
        if ($extra !== '') {
            $lines[] = $extra;
        }

        return implode("\n", $lines);
    }
}
