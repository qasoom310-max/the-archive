<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use Modules\Limousine\Models\LimoLeg;

/**
 * One quotation line for several cars, as the trips it becomes on a booking.
 *
 * A quotation can say "30 Mercedes Vito" on one line. A booking cannot run it
 * that way: every car needs its own driver, its own car and its own pay, and
 * all of those hang off a trip. So when the quotation becomes a booking the
 * line becomes one trip per car (the owner's call, 2026-12-21).
 *
 * The money must not move by a fil. The invoice was raised on the quotation's
 * total, so the trips have to add up to exactly what the line cost:
 *
 *  - the price of the cars (after the discount) is shared out evenly, the odd
 *    fils going to the first trips;
 *  - the VAT and the commission are shared the same way;
 *  - the extras stay together, on the first trip;
 *  - a car picked on the line goes on the first trip only (one car cannot run
 *    thirty trips at once); every trip keeps what was asked for.
 *
 * Each trip also has to agree with ITSELF: the booking form prices a trip
 * again from its rate, discount and VAT on every save. So a trip's share is
 * written as "the price of one car, less a discount", never as a bare total.
 * In whole fils throughout; floats are only read and written at the edges.
 */
final class QuoteLineCars
{
    /**
     * The most cars one quotation can be for, on all its lines together.
     *
     * Each car becomes its own trip, and the booking page draws every trip in
     * full. Measured on 2026-12-22: 30 trips open in about 3 seconds and answer
     * a change in about 1; 50 take about twice that; 100 take 12 seconds to
     * open and 5 or more for every change, which nobody can work with. Raise
     * this only together with a lighter booking page.
     */
    public const MAX_CARS = 50;

    /**
     * What each trip of this line has of its own, one entry per car, in order.
     * A line for one car is one trip with nothing of its own to change.
     *
     * @return list<array<string, mixed>>
     */
    public static function trips(LimoLeg $line): array
    {
        $cars = max(1, (int) $line->units);
        if ($cars === 1) {
            return [[]];
        }

        $basis = (string) $line->rate_basis;
        $rate = (float) $line->rate;
        $hours = $line->hours !== null ? (float) $line->hours : null;
        $days = max(1, (int) $line->days);

        // One car, from the same formula the forms use.
        $each = self::fils(LimoLeg::grossFor($basis, $rate, $hours, $days, 1));
        $vat = self::fils((float) $line->vat);
        $extras = self::fils((float) $line->extras_total);
        // What the cars cost together once the discount (or the final deal)
        // is off, before VAT and extras: the line's stored price says so.
        $price = max(0, self::fils((float) $line->net_amount) - $vat - $extras);

        $shares = self::share($price, $cars);
        $rates = array_fill(0, $cars, $rate);
        $gross = array_fill(0, $cars, $each);
        $bumped = false;

        // Rarely the cars together cost a few fils MORE than one car's price
        // (rounded to the fil) times their number: 30 cars at 12.50125 are
        // 375.038 on the line, but 30 times 12.501 is 375.030. No discount
        // can add fils, so the first trip's rate is raised by the smallest
        // step that covers them and the rest is discounted back off it.
        $short = $price - $each * $cars;
        if ($short > 0 && $short <= $cars) {
            $raised = self::raisedRate($basis, $rate, $hours, $days, $each + $short);
            if ($raised !== null) {
                $shares = array_fill(0, $cars, $each);
                $shares[0] = $each + $short;
                $rates[0] = $raised;
                $gross[0] = self::fils(LimoLeg::grossFor($basis, $raised, $hours, $days, 1));
                $bumped = true;
            }
        }

        $vatShares = self::share($vat, $cars);
        $commission = $line->agent_commission !== null ? self::share(self::fils((float) $line->agent_commission), $cars) : null;
        $hasDeal = $line->final_amount !== null;
        $asked = self::askedFor($line);

        $trips = [];
        for ($i = 0; $i < $cars; $i++) {
            $first = $i === 0;
            $own = $first ? $extras : 0;
            $net = $shares[$i] + $vatShares[$i] + $own;

            $trip = [
                'units' => 1,
                'rate' => $rates[$i],
                'line_total' => self::bd($gross[$i]),
                // Never negative: a share above the car's own price only
                // happens when the line's stored figures disagree with each
                // other, and then its price is carried over as it stands.
                'discount' => self::bd(max(0, $gross[$i] - $shares[$i])),
                'vat' => self::bd($vatShares[$i]),
                'extras' => $first ? $line->extras : null,
                'extras_total' => self::bd($own),
                'net_amount' => self::bd($net),
                // A final deal is the trip's whole price, VAT and extras in.
                'final_amount' => $hasDeal ? self::bd($net) : null,
                'agent_commission' => $commission !== null ? self::bd($commission[$i]) : null,
                'vehicle_details' => $asked,
            ];

            if (! $first) {
                $trip['car_id'] = null;
                $trip['vehicle'] = null;
            }

            // A raised rate is a BHD figure. A trip quoted in another currency
            // is priced again from that currency on every save, which would
            // undo it, so that one trip is kept in BHD.
            if ($first && $bumped && (string) ($line->currency ?? LimoLeg::DEFAULT_CURRENCY) !== LimoLeg::DEFAULT_CURRENCY) {
                $trip['currency'] = LimoLeg::DEFAULT_CURRENCY;
                $trip['quote_rate'] = null;
                $trip['exchange_rate'] = null;
            }

            $trips[] = $trip;
        }

        return $trips;
    }

    /**
     * How many trips a set of quotation lines becomes: one per car.
     *
     * @param  iterable<LimoLeg>  $lines
     */
    public static function tripCount(iterable $lines): int
    {
        $count = 0;
        foreach ($lines as $line) {
            $count += max(1, (int) $line->units);
        }

        return $count;
    }

    /**
     * The car the line asks for, so every trip says it: what was typed, else
     * the name of the car that was picked (its plate and colour belong to the
     * one car, not to the thirty).
     */
    private static function askedFor(LimoLeg $line): ?string
    {
        $typed = trim((string) ($line->vehicle_details ?? ''));
        if ($typed !== '') {
            return $typed;
        }

        $picked = trim((string) (explode('·', (string) ($line->vehicle ?? ''))[0] ?? ''));

        return $picked !== '' ? $picked : null;
    }

    /**
     * The lowest rate, a fil at a time, at which one car costs at least
     * `$need` fils; null when no small step gets there (a per-hour price with
     * no hours cannot grow at all).
     */
    private static function raisedRate(string $basis, float $rate, ?float $hours, int $days, int $need): ?float
    {
        for ($step = 1; $step <= 2000; $step++) {
            $try = round($rate + $step / 1000, 3);
            if (self::fils(LimoLeg::grossFor($basis, $try, $hours, $days, 1)) >= $need) {
                return $try;
            }
        }

        return null;
    }

    /**
     * `$total` fils in `$parts` shares that add back up to it: equal, the odd
     * fils one each to the first shares.
     *
     * @return list<int>
     */
    private static function share(int $total, int $parts): array
    {
        $base = intdiv($total, $parts);
        $odd = $total - $base * $parts;

        $shares = [];
        for ($i = 0; $i < $parts; $i++) {
            $shares[] = $base + ($i < $odd ? 1 : 0);
        }

        return $shares;
    }

    private static function fils(float $amount): int
    {
        return (int) round($amount * 1000);
    }

    private static function bd(int $fils): float
    {
        return round($fils / 1000, 3);
    }
}
