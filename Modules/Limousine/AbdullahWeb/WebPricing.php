<?php

declare(strict_types=1);

namespace Modules\Limousine\AbdullahWeb;

use App\Erp\Pricing\FareCalculator;
use App\Erp\Pricing\FareResult;
use App\Models\Pricing\PricingService;
use Carbon\CarbonImmutable;

/**
 * Prices what a website customer asks for, with the owner's discount ladder.
 * The AI never does sums: it asks this class and repeats the answer.
 *
 * The ladder (owner, 2026-12-02), always from the full website fare down:
 *  1. Round trip: 10% off the return. Where the fare table has a return
 *     factor (Saudi routes: 1.8 = two ways less 10%) that IS the 10%; where it
 *     has none, it is two one-way fares less 10%.
 *  2. First trip with Wanaan: 10% off the booking (checked against the ERP).
 *  3. One extra step, once, only when the customer pushes: 10% off the trips,
 *     and extra hours drop from the ERP rate to the owner's floor rate.
 * Steps 2 and 3 stack with step 1 and with each other.
 */
final class WebPricing
{
    public const ROUND_TRIP_PERCENT = 10.0;

    public const FIRST_TRIP_PERCENT = 10.0;

    public const EXTRA_PERCENT = 10.0;

    /** BHD per extra hour the extra step may go down to (owner, 2026-12-02). Keyed by fare-table car id. */
    public const EXTRA_HOUR_FLOOR = ['sedan' => 10.0, 'suv' => 15.0, 'lsuv' => 20.0, 'luxury' => 30.0];

    /** A booking may hold many trips; this only stops a runaway request. */
    public const MAX_TRIPS = 20;

    public function __construct(private readonly FareCalculator $fares) {}

    /**
     * @param  list<WebTrip>  $trips
     * @return array{ok: bool, problem: string, trips: list<array<string, mixed>>, full_price: float, round_trip_saving: float, first_trip_saving: float, extra_saving: float, total: float}
     */
    public function price(array $trips, bool $firstTrip, bool $extra): array
    {
        $out = ['ok' => false, 'problem' => '', 'trips' => [], 'full_price' => 0.0, 'round_trip_saving' => 0.0, 'first_trip_saving' => 0.0, 'extra_saving' => 0.0, 'total' => 0.0];

        if ($trips === []) {
            $out['problem'] = 'no_trips';

            return $out;
        }
        if (count($trips) > self::MAX_TRIPS) {
            $out['problem'] = 'too_many_trips';

            return $out;
        }

        $afterRoundTrip = 0.0;
        $extraHourSaving = 0.0;
        foreach ($trips as $i => $trip) {
            $priced = $this->priceTrip($trip);
            if ($priced === null) {
                $out['problem'] = 'no_fare_for_trip_' . ($i + 1);

                return $out;
            }
            $out['trips'][] = $priced;
            $out['full_price'] += $priced['full_price'];
            $afterRoundTrip += $priced['price'];
            $extraHourSaving += $priced['extra_hour_floor_saving'];
        }

        $out['round_trip_saving'] = round($out['full_price'] - $afterRoundTrip, 3);
        $running = $afterRoundTrip;

        if ($firstTrip) {
            $out['first_trip_saving'] = round($running * self::FIRST_TRIP_PERCENT / 100, 3);
            $running -= $out['first_trip_saving'];
        }

        if ($extra) {
            $hours = min($extraHourSaving, $running);
            $tenPercent = round(($running - $hours) * self::EXTRA_PERCENT / 100, 3);
            $out['extra_saving'] = round($hours + $tenPercent, 3);
            $running -= $out['extra_saving'];
        }

        $out['full_price'] = round($out['full_price'], 3);
        $out['total'] = round(max(0.0, $running), 3);
        $out['ok'] = true;

        return $out;
    }

    /**
     * One trip at website fares, with the round-trip 10% applied.
     *
     * @return array<string, mixed>|null null when the fare tables have no price for it
     */
    private function priceTrip(WebTrip $trip): ?array
    {
        $date = $trip->pickupAt;
        $oneWay = $this->fares->quote($trip->service, $trip->car, $trip->option, false, $trip->extraHours, $date);
        if (! $oneWay->found) {
            return null;
        }

        $full = $oneWay->total;
        $price = $oneWay->total;

        if ($trip->roundTrip) {
            $factor = PricingService::query()->whereKey($trip->service)->value('return_factor');
            $full = $oneWay->total * 2;
            if ($factor !== null && (float) $factor > 0) {
                $round = $this->fares->quote($trip->service, $trip->car, $trip->option, true, $trip->extraHours, $date);
                if (! $round->found) {
                    return null;
                }
                $price = $round->total;
            } else {
                $price = round($full * (100 - self::ROUND_TRIP_PERCENT) / 100, 3);
            }
        }

        // What the extra step may take off the extra hours: ERP rate → owner's floor.
        $floorSaving = 0.0;
        if ($trip->extraHours > 0 && isset(self::EXTRA_HOUR_FLOOR[$trip->car]) && $oneWay->extraHours > 0) {
            $erpPerHour = $oneWay->extraHoursAmount / $oneWay->extraHours;
            $floorSaving = max(0.0, ($erpPerHour - self::EXTRA_HOUR_FLOOR[$trip->car]) * $trip->extraHours) * ($trip->roundTrip ? 2 : 1);
        }

        return [
            'fare' => $oneWay,
            'service' => $oneWay->serviceEn,
            'car' => $oneWay->carEn,
            'car_ar' => $oneWay->carAr,
            'option' => $oneWay->optionEn,
            'round_trip' => $trip->roundTrip,
            'full_price' => round($full, 3),
            'price' => round($price, 3),
            'extra_hour_floor_saving' => round($floorSaving, 3),
        ];
    }

    public static function money(float $amount): string
    {
        return 'BD ' . rtrim(rtrim(number_format($amount, 3, '.', ''), '0'), '.');
    }

    /**
     * The priced booking as the AI may repeat it.
     *
     * @param  array<string, mixed>  $priced
     * @return array<string, mixed>
     */
    public static function forModel(array $priced): array
    {
        if (! ($priced['ok'] ?? false)) {
            return ['found' => false, 'problem' => $priced['problem'] ?? 'no_fare', 'say' => 'There is no set price for this. Hand over to the team.'];
        }

        $trips = [];
        foreach ($priced['trips'] as $i => $t) {
            $trips[] = ['trip' => $i + 1, 'service' => $t['service'], 'car' => $t['car'], 'option' => $t['option'], 'round_trip' => $t['round_trip'], 'price' => self::money((float) $t['price'])];
        }

        return [
            'found' => true,
            'trips' => $trips,
            'full_price' => self::money((float) $priced['full_price']),
            'round_trip_discount' => $priced['round_trip_saving'] > 0 ? '-' . self::money((float) $priced['round_trip_saving']) : null,
            'first_trip_discount' => $priced['first_trip_saving'] > 0 ? '-' . self::money((float) $priced['first_trip_saving']) : null,
            'extra_discount' => $priced['extra_saving'] > 0 ? '-' . self::money((float) $priced['extra_saving']) : null,
            'total_to_pay' => self::money((float) $priced['total']),
        ];
    }

    public static function fareOf(mixed $trip): ?FareResult
    {
        return is_array($trip) && ($trip['fare'] ?? null) instanceof FareResult ? $trip['fare'] : null;
    }

    public static function parseDate(string $raw): ?CarbonImmutable
    {
        if (trim($raw) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($raw, 'Asia/Bahrain');
        } catch (\Throwable) {
            return null;
        }
    }
}
