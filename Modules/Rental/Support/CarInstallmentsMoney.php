<?php

declare(strict_types=1);

namespace Modules\Rental\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Modules\Rental\Models\CarFinance;
use Modules\Rental\Models\CarFinancePayment;
use Modules\Rental\Models\Vehicle;

/**
 * The money side of the Car installments page, for the pages that add money
 * up: Profit & Expenses (what was paid in a month) and "Your money" (what is
 * coming and must stay in the bank).
 *
 * One reader for both, so the figure on those pages is always the one the Car
 * installments page shows. A payment is counted on the day it was paid, and a
 * payment taken back is not counted.
 */
final class CarInstallmentsMoney
{
    /** @var Collection<int, CarFinance>|null */
    private ?Collection $followed = null;

    /** The tables are in this database. */
    public static function ready(): bool
    {
        return Schema::hasTable('rental_car_finances')
            && Schema::hasTable('rental_car_finance_payments')
            && Schema::hasTable('rental_vehicles');
    }

    /**
     * Every car on installments, with its payments.
     *
     * @return Collection<int, CarFinance>
     */
    private function followed(): Collection
    {
        return $this->followed ??= CarFinance::query()
            ->where('kind', CarFinance::KIND_INSTALLMENTS)
            ->with('payments')
            ->get();
    }

    /** At least one car is on installments: the figures below mean something. */
    public function inUse(): bool
    {
        return $this->followed()->isNotEmpty();
    }

    /** Cars we own, switched on, that nobody has answered yet. */
    public function unanswered(): int
    {
        return Vehicle::query()->owned()->where('active', true)
            ->whereNotIn('id', CarFinance::query()->select('vehicle_id'))
            ->count();
    }

    /** What was paid between two days (both included), by the day each was paid. */
    public function paidBetween(string $first, string $last): float
    {
        return round((float) CarFinancePayment::query()
            ->whereNull('cancelled_at')
            ->whereDate('paid_on', '>=', $first)
            ->whereDate('paid_on', '<=', $last)
            ->sum('amount'), 3);
    }

    /**
     * The first month the page holds anything for: the month the first car was
     * put on installments, or the month of the first payment when that one is
     * earlier (a payment may be typed with the day it really left the bank).
     * A month before it was not written down here.
     */
    public function firstMonth(): ?string
    {
        $months = [];
        $answered = CarFinance::query()->where('kind', CarFinance::KIND_INSTALLMENTS)->min('created_at');
        if ($answered !== null) {
            $months[] = Carbon::parse((string) $answered)->format('Y-m');
        }
        $paid = CarFinancePayment::query()->whereNull('cancelled_at')->min('paid_on');
        if ($paid !== null) {
            $months[] = Carbon::parse((string) $paid)->format('Y-m');
        }

        return $months === [] ? null : min($months);
    }

    /**
     * What is not paid yet and falls due up to a day (that day included), in
     * thousandths. Late installments are in it. With $after, only what falls
     * due after that day.
     */
    public function dueFils(Carbon $through, ?Carbon $after = null): int
    {
        $to = $through->toDateString();
        $from = $after?->toDateString();

        $fils = 0;
        foreach ($this->followed() as $finance) {
            foreach ($finance->unpaid() as $installment) {
                $day = $installment['due_on']->toDateString();
                if ($day <= $to && ($from === null || $day > $from)) {
                    $fils += (int) round($installment['amount'] * 1000);
                }
            }
        }

        return $fils;
    }
}
