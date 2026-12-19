<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Rental\Models\RentalInvoice;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalReceipt;

/**
 * One payment from a customer, spread over every order of theirs that still
 * owes money: reservations (draft), active orders and closed orders left
 * unpaid, oldest first.
 *
 * Each order touched gets its own receipt on its own invoice (raised here when
 * the order has none), and the receipt puts its money on the order through
 * {@see RentalReceipt::syncOnOrder()}: the one-record rule, so nothing is
 * counted twice and every report reads the payment the way it reads any other.
 */
final class CustomerPayments
{
    /** Orders that can still take money. A cancelled order owes nothing. */
    private const OWING_STATES = [RentalOrder::STATE_DRAFT, RentalOrder::STATE_ACTIVE, RentalOrder::STATE_CLOSED];

    /**
     * @return Builder<RentalOrder>
     */
    private function owingQuery(): Builder
    {
        return RentalOrder::query()
            ->whereIn('state', self::OWING_STATES)
            ->whereRaw('total - advance_amount > 0.0005');
    }

    /**
     * The customer's orders that still owe, oldest hire first.
     *
     * @return Collection<int, RentalOrder>
     */
    public function owing(int $customerId): Collection
    {
        return $this->owingQuery()
            ->where('customer_id', $customerId)
            ->with('vehicle:id,name')
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();
    }

    public static function owes(RentalOrder $order): float
    {
        return round(max(0.0, (float) $order->total - (float) $order->advance_amount), 3);
    }

    public function outstanding(int $customerId): float
    {
        return round((float) $this->owing($customerId)->sum(fn (RentalOrder $o): float => self::owes($o)), 3);
    }

    /**
     * Customers who owe on at least one order, with what they owe.
     *
     * @return list<array{id: int, name: string, owed: float, orders: int}>
     */
    public function customersOwing(): array
    {
        $rows = $this->owingQuery()
            ->whereNotNull('customer_id')
            ->selectRaw('customer_id, SUM(total - advance_amount) as owed, COUNT(*) as orders')
            ->groupBy('customer_id')
            ->toBase()
            ->get();

        $names = DB::table('rental_customers')
            ->whereIn('id', $rows->pluck('customer_id'))
            ->pluck('name', 'id');

        return $rows
            ->map(fn (object $r): array => [
                'id' => (int) $r->customer_id,
                'name' => (string) ($names[$r->customer_id] ?? ''),
                'owed' => round((float) $r->owed, 3),
                'orders' => (int) $r->orders,
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * How $amount would be shared, oldest order first. Read-only.
     *
     * @return list<array{order: RentalOrder, owes: float, pays: float}>
     */
    public function plan(int $customerId, float $amount): array
    {
        $left = round(max(0.0, $amount), 3);
        $plan = [];
        foreach ($this->owing($customerId) as $order) {
            $owes = self::owes($order);
            $pays = round(min($left, $owes), 3);
            $left = round($left - $pays, 3);
            $plan[] = ['order' => $order, 'owes' => $owes, 'pays' => $pays];
        }

        return $plan;
    }

    /**
     * Take the payment. More than the customer owes is refused: there would be
     * no order to put the rest on.
     *
     * @return list<RentalReceipt> one per order that took money
     */
    public function receive(int $customerId, float $amount, Carbon $date, string $method, ?string $notes): array
    {
        $amount = round($amount, 3);

        return DB::transaction(function () use ($customerId, $amount, $date, $method, $notes): array {
            // Locked, and re-priced, so the share is worked on what each order
            // owes now and two people paying at once cannot both use it.
            $orders = $this->owingQuery()
                ->where('customer_id', $customerId)
                ->orderBy('start_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $left = $amount;
            $shares = [];
            foreach ($orders as $order) {
                $order->recalcTotals();
                $owes = self::owes($order);
                if ($owes <= 0.0005 || $left <= 0.0005) {
                    continue;
                }
                $pays = round(min($left, $owes), 3);
                $left = round($left - $pays, 3);
                $shares[] = [$order, $pays];
            }

            if ($left > 0.0005) {
                throw ValidationException::withMessages([
                    'amount' => __('This is more than the customer owes (:owed). Enter that amount or less.', [
                        'owed' => \App\Erp\Money\Currencies::format($amount - $left),
                    ]),
                ]);
            }

            $receipts = [];
            foreach ($shares as [$order, $pays]) {
                $invoice = $this->invoiceFor($order);

                $receipt = new RentalReceipt;
                $receipt->invoice_id = $invoice->id;
                $receipt->customer_id = $customerId;
                $receipt->date = $date;
                $receipt->amount = $pays;
                $receipt->method = $method;
                $receipt->notes = $notes;
                $receipt->save();

                $receipt->refresh()->syncOnOrder();
                $receipts[] = $receipt;
            }

            return $receipts;
        });
    }

    /**
     * The order's invoice, raised now when it has none. An invoice raised
     * earlier is brought to what the order costs today (a hire extended since),
     * so the receipt is not written against an out-of-date bill.
     */
    private function invoiceFor(RentalOrder $order): RentalInvoice
    {
        $invoice = $order->createInvoice();

        if (abs((float) $invoice->total - (float) $order->total) > 0.0005) {
            $invoice->subtotal = $order->subtotal;
            $invoice->discount = $order->discount;
            $invoice->total = $order->total;
            $invoice->save();
        }

        return $invoice;
    }
}
