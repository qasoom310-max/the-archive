<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Views\ValueFormat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoReceipt;

/**
 * Matching a payment that answers no invoice to the invoice it pays.
 *
 * Two kinds of loose payment reach here:
 *
 *  - MONEY ON ACCOUNT: a receipt with no booking and no invoice (an advance, or
 *    the part of a payment that was more than the account owed). It is the
 *    customer's credit. Applying it works like taking the money now: it may go
 *    on any bill that can still take money, and on a trip's bill it also lands
 *    on the trip, the same as {@see BookingPayments::receive()}.
 *  - A TRIP'S RECEIPT WITH NO INVOICE: the money is already on that trip. It
 *    may only go on that trip's own bill, and nothing on the trip changes.
 *
 * NEVER TWICE. The receipt is locked and read again inside the transaction, and
 * only a receipt with no invoice can be matched, so two desks pressing Apply on
 * the same payment match it once.
 *
 * Money on account bigger than the bill is SPLIT: the receipt keeps its number
 * for the part that pays the bill, and the rest becomes a new receipt, still on
 * account, saying where it came from. The total received never changes.
 */
final class ReceiptAllocation
{
    private const CENT = 0.0005;

    public function __construct(private readonly AccountPayment $account) {}

    /** A receipt that answers no invoice and no trip: the customer's credit. */
    public static function isOnAccount(LimoReceipt $receipt): bool
    {
        return $receipt->invoice_id === null && $receipt->booking_id === null;
    }

    /**
     * The most this receipt can put on this invoice right now. Zero when it
     * cannot go there at all.
     */
    public function room(LimoReceipt $receipt, LimoInvoice $invoice): float
    {
        if ($receipt->invoice_id !== null || (int) $invoice->customer_id !== (int) $receipt->customer_id) {
            return 0.0;
        }

        if ($receipt->booking_id !== null) {
            // Its money is on that trip already: only that trip's own bill, up
            // to what the bill still shows.
            return (int) $invoice->booking_id === (int) $receipt->booking_id
                ? round(max(0.0, min((float) $receipt->amount, $invoice->balance())), 3)
                : 0.0;
        }

        $rows = $this->account->takeable([$invoice->loadMissing('booking')]);
        $can = $rows === [] ? 0.0 : $rows[0]['amount'];

        return round(max(0.0, min((float) $receipt->amount, $can)), 3);
    }

    /**
     * Bills of the customer this receipt can go on, oldest first, with how much.
     *
     * @return list<array{invoice: LimoInvoice, amount: float}>
     */
    public function targets(LimoReceipt $receipt): array
    {
        $invoices = LimoInvoice::query()
            ->with('booking')
            ->where('customer_id', $receipt->customer_id)
            ->when($receipt->booking_id !== null, fn ($q) => $q->where('booking_id', $receipt->booking_id))
            ->orderBy('issue_date')
            ->orderBy('id')
            ->get();

        $out = [];
        foreach ($invoices as $invoice) {
            $room = $this->room($receipt, $invoice);
            if ($room > self::CENT) {
                $out[] = ['invoice' => $invoice, 'amount' => $room];
            }
        }

        return $out;
    }

    /**
     * Put (part of) a receipt on an invoice. Returns the receipt that now pays
     * the invoice.
     *
     * @throws PaymentRefused
     */
    public function apply(LimoReceipt $receipt, LimoInvoice $invoice, ?float $amount = null): LimoReceipt
    {
        return DB::transaction(function () use ($receipt, $invoice, $amount): LimoReceipt {
            $receipt = LimoReceipt::query()->lockForUpdate()->find($receipt->id);
            $invoice = LimoInvoice::query()->lockForUpdate()->with('booking')->find($invoice->id);
            if ($receipt === null || $invoice === null) {
                throw new PaymentRefused((string) __('That payment or invoice is no longer there.'));
            }
            if ($receipt->invoice_id !== null) {
                throw new PaymentRefused((string) __('This payment is already matched to an invoice.'));
            }

            $room = $this->room($receipt, $invoice);
            $take = round(min($amount ?? $room, $room), 3);
            if ($take <= self::CENT) {
                throw new PaymentRefused((string) __('This payment cannot go on that invoice: nothing is left to pay on it, or it belongs to another trip.'));
            }

            $whole = round((float) $receipt->amount, 3);
            $rest = round($whole - $take, 3);
            if ($rest > self::CENT && ! self::isOnAccount($receipt)) {
                throw new PaymentRefused((string) __('That is more than what is left to pay on this invoice (:amount).', ['amount' => ValueFormat::money($room)]));
            }

            $onAccount = self::isOnAccount($receipt);
            $booking = $invoice->booking;

            if ($rest > self::CENT) {
                $this->splitOff($receipt, $rest);
            }

            $receipt->invoice_id = $invoice->id;
            if ($onAccount && $booking !== null) {
                $receipt->booking_id = $booking->id;
            }
            $receipt->save();

            // Money on account landing on a trip lands on its advance too, the
            // way every other payment does, so the trip reads paid.
            if ($onAccount && $booking !== null) {
                $this->landOnTrip($booking, $take);
            }

            $invoice->refresh()->recomputePaid();

            app(ActivityLogger::class)->logFor($invoice, 'updated', (string) __(':receipt (:amount) matched to invoice :invoice.', [
                'receipt' => (string) $receipt->reference,
                'amount' => ValueFormat::money($take),
                'invoice' => (string) $invoice->reference,
            ]));

            return $receipt;
        });
    }

    /**
     * Match every loose payment of the customer it can, oldest first: a trip's
     * receipt to its trip's bill, money on account to the oldest bills.
     *
     * @return array{matched: int, amount: float}
     */
    public function applyAll(LimoCustomer $customer): array
    {
        $matched = 0;
        $amount = 0.0;

        // One match at a time, reading the loose payments again after each: a
        // split leaves a new remainder receipt, and the bills change as money
        // lands on them. Bounded, so a surprise can never spin for ever.
        for ($guard = 0; $guard < 1000; $guard++) {
            $done = false;
            foreach ($this->loose($customer) as $receipt) {
                $targets = $this->targets($receipt);
                if ($targets === []) {
                    continue;
                }
                $this->apply($receipt, $targets[0]['invoice'], $targets[0]['amount']);
                $matched++;
                $amount = round($amount + $targets[0]['amount'], 3);
                $done = true;
                break;
            }
            if (! $done) {
                break;
            }
        }

        return ['matched' => $matched, 'amount' => $amount];
    }

    /**
     * Payments of the customer that answer no invoice, oldest first.
     *
     * @return Collection<int, LimoReceipt>
     */
    public function loose(LimoCustomer $customer): Collection
    {
        return LimoReceipt::query()
            ->where('customer_id', $customer->id)
            ->whereNull('invoice_id')
            ->orderBy('date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Keep money that has no bill to go on as credit on the account. Written as
     * a receipt with no booking and no invoice, so it shows on the statement as
     * a payment and in the account's credit until it is applied.
     */
    public function keepOnAccount(LimoCustomer $customer, float $amount, string $method, ?string $note = null, ?string $batchId = null, ?\Carbon\CarbonInterface $on = null): ?LimoReceipt
    {
        $amount = round($amount, 3);
        if ($amount <= self::CENT) {
            return null;
        }

        return LimoReceipt::query()->create([
            'customer_id' => $customer->id,
            'date' => $on?->copy()->startOfDay() ?? Carbon::today(),
            'amount' => $amount,
            'method' => $method,
            'auto' => true,
            'notes' => $note !== null && $note !== ''
                ? __('Customer credit (paid in advance)') . ' — ' . $note
                : __('Customer credit (paid in advance)'),
            'batch_id' => $batchId,
        ]);
    }

    private function splitOff(LimoReceipt $receipt, float $rest): void
    {
        $receipt->amount = round((float) $receipt->amount - $rest, 3);

        LimoReceipt::query()->create([
            'customer_id' => $receipt->customer_id,
            'date' => $receipt->date,
            'amount' => $rest,
            'method' => $receipt->method,
            'auto' => true,
            'prepared_by' => $receipt->prepared_by,
            'batch_id' => $receipt->batch_id,
            'notes' => __('Rest of :receipt, kept as customer credit', ['receipt' => (string) $receipt->reference]),
        ]);
    }

    private function landOnTrip(LimoBooking $booking, float $amount): void
    {
        $booking = LimoBooking::query()->lockForUpdate()->find($booking->id) ?? $booking;
        $booking->advance = round((float) $booking->advance + $amount, 3);
        $booking->save();
        $booking->syncPaymentFromAdvance();
    }
}
