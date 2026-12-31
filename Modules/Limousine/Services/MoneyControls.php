<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;

/**
 * The figures a correction of old records is checked against: read before and
 * after, they tell whether anything a person sees has moved.
 *
 * One place, so every such correction ({@see LegacyReceiptBookings},
 * {@see ClosingReceipts}) is held to the same reading of "the Unpaid list" and
 * "what a customer can still be asked for".
 */
final class MoneyControls
{
    public function __construct(private readonly AccountPayment $accounts, private readonly LimoQueueRows $queue) {}

    /**
     * @return array<string, float|int>
     */
    public function figures(): array
    {
        $owing = LimoBooking::query()->owing()->withInvoicesPaid()->where('status', '!=', LimoBooking::STATUS_CANCELLED)->get();
        $left = DB::table('limo_invoices')->whereRaw('total - amount_paid > 0.0005');

        return [
            'receipts' => (int) DB::table('limo_receipts')->count(),
            'receipts_total' => round((float) DB::table('limo_receipts')->sum('amount'), 3),
            'unpaid_trips' => $this->queue->unpaidCount(),
            'unpaid_bookings' => $owing->count(),
            'unpaid_total' => round((float) $owing->sum(static fn (LimoBooking $b): float => $b->amountOwed()), 3),
            'invoices_open' => (int) (clone $left)->count(),
            'invoices_left' => round((float) (clone $left)->sum(DB::raw('total - amount_paid')), 3),
            'invoices_paid' => (int) DB::table('limo_invoices')->where('status', LimoInvoice::STATUS_PAID)->count(),
        ];
    }

    /**
     * What each customer's bills can still take, and what sits on them but is
     * not counted because the trip is already paid.
     *
     * @return array<int, array{name: string, owed: float, elsewhere: float}>
     */
    public function owedByCustomer(): array
    {
        $out = [];
        $customers = LimoCustomer::query()->whereIn('id', DB::table('limo_invoices')->whereNotNull('customer_id')->select('customer_id'))->get();
        foreach ($customers as $customer) {
            $position = $this->accounts->position($customer);
            $out[(int) $customer->id] = ['name' => (string) $customer->name, 'owed' => $position['owed'], 'elsewhere' => $position['paidElsewhere']];
        }

        return $out;
    }
}
