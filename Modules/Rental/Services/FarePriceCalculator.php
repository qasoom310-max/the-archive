<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Modules\Rental\Models\DeliveryPlace;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\RentalOrder;

/**
 * The price of a Rent Car Fares car for given dates, as the owner set the rules
 * on 2026-12-06. Pure: reads the card, writes nothing. The website API and the
 * booking flow (later steps) and the staff "Price check" all use this one class,
 * so the customer, the desk and the invoice see the same figure.
 *
 * Days: 1 day = 24 hours from pick-up. Up to 2 hours past the last full day is
 * free (grace); more than that is one more day. At least 1 day.
 *
 * Tier by length, priced PER DAY: 1–2 days → 1-day price, 3–6 → 3-day,
 * 7–13 → 7-day, 14–29 → 14-day. A tier that is switched off (or empty) falls
 * back to the next lower one that is on (14 → 7 → 3 → 1); with none on below,
 * the next higher one is used; with no per-day price on at all, no price.
 *
 * 30 days and more: full months × the monthly amount (when it is on), and the
 * days left over priced at their own tier. With the month off, every day is
 * priced by the tier rule (the 14-day price, or its fallback).
 *
 * VAT (NBR rules): the rental, delivery / collection and extras are one
 * standard-rated supply — 10% on all of them. The deposit is refundable and
 * outside VAT. Rounding: each line is rounded to 3 decimals (fils), VAT is
 * worked out once on the sum of the rounded lines and rounded once.
 *
 * Times are read in Asia/Bahrain (no daylight saving).
 */
final class FarePriceCalculator
{
    public const TIMEZONE = 'Asia/Bahrain';

    /** Minutes past the last full day that cost nothing. */
    public const GRACE_MINUTES = 120;

    public const MONTH_DAYS = 30;

    /** The per-day tiers from lowest to highest, with the first day each one covers. */
    private const BANDS = ['rate_1d' => 1, 'rate_3d' => 3, 'rate_7d' => 7, 'rate_14d' => 14];

    /** The most of one extra a booking may take (e.g. child seats). */
    public const MAX_EXTRA_QTY = 10;

    /**
     * The same quote from ids, as the website sends them. An unknown or
     * inactive delivery place, or an extra this car does not offer, is refused
     * — never silently dropped from the price.
     *
     * @param  array<int|string, int|string>  $extras  shared extra id => quantity
     *
     * @throws FarePriceException
     */
    public function quoteByIds(
        FareCar $car,
        CarbonInterface $pickup,
        CarbonInterface $return,
        ?int $dropOffId = null,
        ?int $collectionId = null,
        array $extras = [],
        bool $requireActive = true,
    ): FareQuote {
        $place = function (?int $id): ?DeliveryPlace {
            if ($id === null) {
                return null;
            }
            $found = DeliveryPlace::query()->find($id);
            if ($found === null) {
                throw new FarePriceException(__('That delivery place is not offered.'));
            }

            return $found;
        };
        $clean = [];
        foreach ($extras as $id => $qty) {
            if (! is_numeric($id) || ! is_numeric($qty)) {
                throw new FarePriceException(__('That extra is not offered with this car.'));
            }
            $clean[(int) $id] = (int) $qty;
        }

        return $this->quote($car, $pickup, $return, $place($dropOffId), $place($collectionId), $clean, $requireActive);
    }

    /**
     * @param  array<int, int>  $extras  shared extra id => quantity (1 when only ticked; at most MAX_EXTRA_QTY)
     * @param  bool  $requireActive  refuse a car that is switched off (the website: yes; the staff Price check: no)
     *
     * @throws FarePriceException
     */
    public function quote(
        FareCar $car,
        CarbonInterface $pickup,
        CarbonInterface $return,
        ?DeliveryPlace $dropOff = null,
        ?DeliveryPlace $collection = null,
        array $extras = [],
        bool $requireActive = false,
    ): FareQuote {
        if ($requireActive && ! $car->active) {
            throw new FarePriceException(__('This car is not offered right now.'));
        }
        $days = self::days($pickup, $return);

        // The rental, never dearer than a longer one (owner, 2026-12-06).
        $rental = $this->rental($car, $days);
        $tier = $rental['tier'];
        $lines = $rental['lines'];
        $cappedTo = $rental['capped_to'];

        // Bringing the car and collecting it: each place's fee is one way.
        foreach (['delivery' => $dropOff, 'collection' => $collection] as $kind => $place) {
            if ($place === null) {
                continue;
            }
            if (! $place->active) {
                throw new FarePriceException(__('That delivery place is not offered.'));
            }
            $en = $kind === 'delivery' ? 'Delivery: :place' : 'Collection: :place';
            $lines[] = $this->line($kind,
                __($en, ['place' => $place->name_en], 'en'),
                __($en, ['place' => $place->name_ar ?: $place->name_en], 'ar'),
                1, max(0.0, (float) $place->fee));
        }

        // Extras, only as this car offers them, at its own price where allowed.
        if ($extras !== []) {
            $offered = [];
            foreach ($car->offeredExtras() as $o) {
                $offered[$o['extra']->id] = $o;
            }
            foreach ($extras as $id => $qty) {
                $qty = min(self::MAX_EXTRA_QTY, max(1, (int) $qty));
                $o = $offered[(int) $id] ?? null;
                if ($o === null) {
                    throw new FarePriceException(__('That extra is not offered with this car.'));
                }
                $perDay = $o['extra']->per === 'day';
                $lines[] = $this->line('extra', $o['extra']->name_en, $o['extra']->name_ar ?: $o['extra']->name_en,
                    $perDay ? $qty * $days : $qty, max(0.0, (float) $o['price']));
            }
        }

        $subtotal = round(array_sum(array_column($lines, 'amount')), 3);
        $vatRate = RentalOrder::DEFAULT_VAT_RATE;
        $vat = round($subtotal * $vatRate / 100, 3);

        return new FareQuote(
            lines: $lines,
            days: $days,
            tier: $tier,
            subtotal: $subtotal,
            vatRate: $vatRate,
            vatAmount: $vat,
            total: round($subtotal + $vat, 3),
            deposit: round((float) ($car->deposit ?? 0), 3),
            cappedFrom: $cappedTo !== null ? $days : null,
            cappedTo: $cappedTo,
        );
    }

    /**
     * The rental part for this many days, capped: never more than any longer
     * rental up to the next full-month boundary (owner, 2026-12-06 — 6 days at
     * the 3-day price, 108, would cost more than 7 days at the 7-day price, 105,
     * so 6 days is charged 105). Longer rentals past that boundary only cost
     * more (a whole month plus days), so the search stops there.
     *
     * Only a cheaper longer rental counts (a tie keeps the real length). A
     * length the card cannot price at all stays refused: a longer rental is
     * never quoted for a stay the card does not offer.
     *
     * @return array{lines: list<array{kind: string, label: array{en: string, ar: string}, qty: float, unit: float, amount: float}>, amount: float, tier: string, capped_to: int|null}
     *
     * @throws FarePriceException
     */
    public function rental(FareCar $car, int $days): array
    {
        $own = $this->rawRental($car, $days);
        $best = null;
        $bestDays = null;
        $limit = (intdiv($days, self::MONTH_DAYS) + 1) * self::MONTH_DAYS;
        for ($m = $days + 1; $m <= $limit; $m++) {
            try {
                $longer = $this->rawRental($car, $m);
            } catch (FarePriceException) {
                continue;
            }
            if ($longer['amount'] < ($best['amount'] ?? $own['amount'])) {
                $best = $longer;
                $bestDays = $m;
            }
        }
        if ($best === null) {
            return $own + ['capped_to' => null];
        }

        $line = $this->line('rental',
            __(':days days — charged at the :to-day price (cheaper)', ['days' => $days, 'to' => $bestDays], 'en'),
            __(':days days — charged at the :to-day price (cheaper)', ['days' => $days, 'to' => $bestDays], 'ar'),
            1, $best['amount']);

        return ['lines' => [$line], 'amount' => $line['amount'], 'tier' => $best['tier'], 'capped_to' => $bestDays];
    }

    /**
     * The rental part by the plain rule, before the cap: per-day tiers, or full
     * months plus left-over days at their tier. A month priced 0 counts as off.
     *
     * @return array{lines: list<array{kind: string, label: array{en: string, ar: string}, qty: float, unit: float, amount: float}>, amount: float, tier: string}
     *
     * @throws FarePriceException
     */
    private function rawRental(FareCar $car, int $days): array
    {
        $lines = [];
        $tier = 'monthly';
        $monthly = $car->monthly_amount_enabled && $car->monthly_amount !== null && (float) $car->monthly_amount > 0 ? (float) $car->monthly_amount : null;
        if ($days >= self::MONTH_DAYS && $monthly !== null) {
            $months = intdiv($days, self::MONTH_DAYS);
            $left = $days % self::MONTH_DAYS;
            $lines[] = $this->line('rental', __('Monthly price', [], 'en'), __('Monthly price', [], 'ar'), $months, $monthly);
            if ($left > 0) {
                [$band, $rate] = $this->perDay($car, $left);
                $lines[] = $this->line('rental', $this->bandLabel($band, 'en'), $this->bandLabel($band, 'ar'), $left, $rate);
            }
        } else {
            [$tier, $rate] = $this->perDay($car, $days);
            $lines[] = $this->line('rental', $this->bandLabel($tier, 'en'), $this->bandLabel($tier, 'ar'), $days, $rate);
        }

        return ['lines' => $lines, 'amount' => round(array_sum(array_column($lines, 'amount')), 3), 'tier' => $tier];
    }

    /**
     * Days charged for a rental: 24 hours from pick-up is a day, up to 2 hours
     * over is free, more is one more day; at least 1.
     *
     * @throws FarePriceException
     */
    public static function days(CarbonInterface $pickup, CarbonInterface $return): int
    {
        $from = Carbon::instance($pickup)->setTimezone(self::TIMEZONE);
        $to = Carbon::instance($return)->setTimezone(self::TIMEZONE);
        if ($to->lt($from)) {
            throw new FarePriceException(__('The return time is before the pick-up time.'));
        }
        $minutes = (int) $from->diffInMinutes($to);
        $days = intdiv($minutes, 1440);
        if ($minutes - $days * 1440 > self::GRACE_MINUTES) {
            $days++;
        }

        return max(1, $days);
    }

    /**
     * The per-day price for a stay of this many days, with its tier.
     *
     * @return array{0: string, 1: float}
     *
     * @throws FarePriceException
     */
    public function perDay(FareCar $car, int $days): array
    {
        $bands = array_keys(self::BANDS);
        $own = 0;
        foreach (self::BANDS as $band => $from) {
            if ($days >= $from) {
                $own = array_search($band, $bands, true);
            }
        }
        // Its own tier, then the lower ones, then the higher ones.
        $order = [...array_reverse(array_slice($bands, 0, (int) $own + 1)), ...array_slice($bands, (int) $own + 1)];
        // A tier switched on but priced 0 (or less) counts as switched off.
        foreach ($order as $band) {
            if ($car->{$band . '_enabled'} && $car->{$band} !== null && (float) $car->{$band} > 0) {
                return [$band, (float) $car->{$band}];
            }
        }

        throw new FarePriceException(__('This car has no daily price switched on, so it cannot be priced for these dates.'));
    }

    /** @return array{kind: string, label: array{en: string, ar: string}, qty: float, unit: float, amount: float} */
    private function line(string $kind, string $en, string $ar, int|float $qty, float $unit): array
    {
        return [
            'kind' => $kind,
            'label' => ['en' => $en, 'ar' => $ar],
            'qty' => (float) $qty,
            'unit' => round($unit, 3),
            'amount' => round($qty * $unit, 3),
        ];
    }

    private function bandLabel(string $band, string $locale): string
    {
        return match ($band) {
            'rate_1d' => __('1-day price', [], $locale),
            'rate_3d' => __('3-day price', [], $locale),
            'rate_7d' => __('7-day price', [], $locale),
            default => __('14-day price', [], $locale),
        };
    }
}
