<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use Illuminate\Support\Carbon;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;

/**
 * What trips usually cost us beyond our own cars and salaried drivers, read
 * from the booking trips driven in the last eight weeks. It stands in where
 * an amount is owed but not typed, and for trips ahead that nobody has put a
 * car or a driver on yet.
 *
 * Two kinds of figure:
 *
 * - `company_cost`, `driver_cost`: the usual amount of ONE such trip (a trip
 *   in another company's car; a trip with an amount for its driver).
 * - `company_per_trip`, `driver_per_trip`: that cost spread over ALL trips of
 *   a week, in the most expensive of the eight weeks. A trip with no car yet
 *   may stay with us or go to another company; this is what such a trip came
 *   to in a bad week, not in a usual one. A week with fewer than
 *   {@see MIN_TRIPS} trips is too thin to speak for the rest; with no week
 *   that full, the eight weeks are read as one.
 *
 * A trip in another company's car with no amount typed counts at the usual
 * amount of one, or the weeks would look cheaper than they were. Every figure
 * is null when there is nothing to learn it from: a guess is never made up.
 *
 * @phpstan-type Usual array{trips: int, company_cost: float|null, driver_cost: float|null, company_per_trip: float|null, driver_per_trip: float|null}
 */
final class UsualTripCosts
{
    public const WEEKS = 8;

    /** A week with fewer trips than this does not set the "bad week" figure. */
    public const MIN_TRIPS = 5;

    /**
     * @return Usual
     */
    public static function read(?Carbon $now = null): array
    {
        $now ??= Carbon::now();

        $legs = LimoLeg::query()
            ->where('legable_type', LimoBooking::class)
            ->where('status', '!=', LimoLeg::STATUS_CANCELLED)
            ->where('start_at', '>', $now->copy()->subWeeks(self::WEEKS))
            ->where('start_at', '<=', $now)
            ->get(['id', 'start_at', 'car_id', 'outside_company', 'outside_cost', 'outside_cost_answer', 'driver_id', 'driver_payment']);

        // The usual amount of one trip of each kind, from the amounts typed.
        $companyFils = 0;
        $companyTrips = 0;
        $driverFils = 0;
        $driverTrips = 0;
        foreach ($legs as $leg) {
            $cost = $leg->hasOutsideCar() ? MoneyOwed::fils($leg->outside_cost) : 0;
            if ($cost > 0) {
                $companyFils += $cost;
                $companyTrips++;
            }
            $pay = $leg->driver_id !== null ? MoneyOwed::fils($leg->driver_payment) : 0;
            if ($pay > 0) {
                $driverFils += $pay;
                $driverTrips++;
            }
        }
        $companyCost = $companyTrips > 0 ? (int) ceil($companyFils / $companyTrips) : null;
        $driverCost = $driverTrips > 0 ? (int) ceil($driverFils / $driverTrips) : null;

        // The same costs week by week, over every trip of the week.
        $weeks = [];
        foreach ($legs as $leg) {
            if ($leg->start_at === null) {
                continue;
            }
            $week = min(self::WEEKS - 1, intdiv(max(0, $now->getTimestamp() - $leg->start_at->getTimestamp()), 7 * 86400));
            $weeks[$week] ??= ['trips' => 0, 'company' => 0, 'driver' => 0];
            $weeks[$week]['trips']++;

            if ($leg->hasOutsideCar()) {
                $cost = MoneyOwed::fils($leg->outside_cost);
                if ($cost > 0) {
                    $weeks[$week]['company'] += $cost;
                } elseif ($leg->outside_cost_answer !== LimoLeg::PAY_NOTHING) {
                    // Owed, not typed: it did cost something.
                    $weeks[$week]['company'] += $companyCost ?? 0;
                }
            }
            if ($leg->driver_id !== null) {
                $weeks[$week]['driver'] += max(0, MoneyOwed::fils($leg->driver_payment));
            }
        }

        return [
            'trips' => $legs->count(),
            'company_cost' => $companyCost !== null ? MoneyOwed::bd($companyCost) : null,
            'driver_cost' => $driverCost !== null ? MoneyOwed::bd($driverCost) : null,
            'company_per_trip' => self::worstWeek($weeks, 'company'),
            'driver_per_trip' => self::worstWeek($weeks, 'driver'),
        ];
    }

    /**
     * @param array<int, array{trips: int, company: int, driver: int}> $weeks
     */
    private static function worstWeek(array $weeks, string $what): ?float
    {
        if ($weeks === []) {
            return null;
        }

        $worst = null;
        $trips = 0;
        $fils = 0;
        foreach ($weeks as $week) {
            $trips += $week['trips'];
            $fils += $week[$what];
            if ($week['trips'] >= self::MIN_TRIPS) {
                $worst = max($worst ?? 0.0, $week[$what] / $week['trips']);
            }
        }

        // No week full enough: the eight weeks read as one.
        $worst ??= $fils / $trips;

        return round((float) ceil($worst) / 1000, 3);
    }
}
