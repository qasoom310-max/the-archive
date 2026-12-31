<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoLeg;

/**
 * Changes to a coupon after it was made (2026-12-30, the owner's request for
 * Via): its code, amount, last day and note, and the trip numbers it carries.
 *
 * Who may is the caller's question ({@see \App\Models\User::canEditCoupons()});
 * this class keeps the coupon sound whoever asks:
 *
 *  - a coupon that was taken back is not changed: it no longer stands;
 *  - the amount never goes below what was already spent from it;
 *  - the code stays unique, since a booking finds a coupon by its code;
 *  - trip numbers are LABELS, like the one a given coupon carries
 *    ({@see CouponGiver::give()}). The trip's id and its booking's id are
 *    left alone: those two are how a cancellation finds the coupon it made.
 *    So a coupon a cancellation made keeps that trip as its first; others
 *    can be added after it (2026-12-31).
 *  - a coupon carries several trip numbers (2026-12-31): the first in
 *    `leg_reference`, where everything else reads it, the rest in
 *    `more_trip_references`. Each new one must be a booking's trip of the
 *    coupon's own customer.
 */
final class CouponEditor
{
    /** Most trip numbers one coupon carries: a ceiling against a runaway list. */
    public const MAX_TRIPS = 20;

    /**
     * Apply the changes and say what changed, as "Field: old → new" lines,
     * for the activity log. Nothing changed: an empty list, nothing written.
     *
     * @param  CarbonInterface|null  $validUntil  the last DAY; null = no limit
     * @param  list<string>|null  $trips  the trip numbers that can be changed, in order (see {@see tripEntries()}); null = leave them as they are
     * @return array{changes: list<string>, error: ?string, field: ?string}  the changes, or why nothing could be done and about which field (code | amount | coupon | trips.N)
     */
    public function edit(LimoCoupon $coupon, string $code, float $amount, ?CarbonInterface $validUntil, ?string $note, ?array $trips = null): array
    {
        $until = $validUntil !== null ? Carbon::parse($validUntil->toDateString())->endOfDay() : null;

        return DB::transaction(function () use ($coupon, $code, $amount, $until, $note, $trips): array {
            $refuse = static fn (string $field, string $message): array => ['changes' => [], 'error' => $message, 'field' => $field];
            // Under a lock: the coupon may be being spent at a counter right now.
            $current = LimoCoupon::query()->whereKey($coupon->getKey())->lockForUpdate()->first();
            if ($current === null) {
                return $refuse('coupon', (string) __('This coupon is no longer on file.'));
            }
            if ($current->isVoided()) {
                return $refuse('coupon', (string) __('This coupon was taken back. It can no longer be changed.'));
            }

            $code = trim($code);
            if ($code !== $current->code && LimoCoupon::query()->where('code', $code)->whereKeyNot($current->getKey())->exists()) {
                return $refuse('code', (string) __('Another coupon already has the code :code.', ['code' => $code]));
            }

            $used = $current->used();
            $amount = round($amount, 3);
            if ($amount + 0.0005 < $used) {
                return $refuse('amount', (string) __(':used has already been used from this coupon. The amount cannot be less than that.', [
                    'used' => \App\Erp\Views\ValueFormat::money($used),
                ]));
            }

            $tripPlan = $trips !== null ? $this->planTrips($current, $trips) : null;
            if (is_array($tripPlan) && isset($tripPlan['error'])) {
                return $refuse('trips.' . $tripPlan['index'], $tripPlan['error']);
            }

            $note = $note !== null && trim($note) !== '' ? trim($note) : null;
            $changes = [];
            $day = static fn (?Carbon $date): string => $date?->isoFormat('DD-MMM-YYYY') ?? (string) __('No limit');

            if ($code !== $current->code) {
                $changes[] = __('Code') . ': ' . $current->code . ' → ' . $code;
            }
            if (abs($amount - (float) $current->amount) > 0.0005) {
                $changes[] = __('Amount') . ': ' . \App\Erp\Views\ValueFormat::money((float) $current->amount) . ' → ' . \App\Erp\Views\ValueFormat::money($amount);
            }
            // By DAY: a coupon from a cancelled trip ends at whatever hour its
            // booking was made, and the box opens on that same date.
            if ($current->expires_at?->toDateString() !== $until?->toDateString()) {
                $changes[] = __('Valid until') . ': ' . $day($current->expires_at) . ' → ' . $day($until);
            }
            if ($note !== (trim((string) $current->note) !== '' ? trim((string) $current->note) : null)) {
                $changes[] = __('Note') . ': ' . ($current->note ?? '—') . ' → ' . ($note ?? '—');
            }
            if ($tripPlan !== null) {
                array_push($changes, ...$tripPlan['changes']);
            }

            if ($changes === []) {
                return ['changes' => [], 'error' => null, 'field' => null];
            }

            $current->forceFill([
                'code' => $code,
                'amount' => $amount,
                'expires_at' => $until,
                'note' => $note,
                ...($tripPlan['fill'] ?? []),
            ])->save();

            return ['changes' => array_values(array_map('strval', $changes)), 'error' => null, 'field' => null];
        });
    }

    /**
     * The trip numbers the Edit box offers to change, in order. A coupon a
     * cancellation made keeps its own trip first, outside the list: only the
     * ones added after it can be changed.
     *
     * @return list<string>
     */
    public function tripEntries(LimoCoupon $coupon): array
    {
        return $coupon->limo_leg_id !== null ? $coupon->moreTripNumbers() : $coupon->tripNumbers();
    }

    /**
     * The booking trip with this number, or null when there is none.
     */
    public function findTrip(string $reference): ?LimoLeg
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }

        $trip = LimoLeg::query()
            ->with('legable')
            ->where('legable_type', (new LimoBooking())->getMorphClass())
            ->where('reference', $reference)
            ->orderByDesc('id')
            ->first();

        return $trip instanceof LimoLeg && $trip->legable instanceof LimoBooking ? $trip : null;
    }

    /**
     * Add one trip number to a coupon ("Add trip number"). The first one a
     * coupon gets is its trip; any after that are added to the list. The trip
     * must be a booking's trip of the coupon's own customer; a coupon with
     * nobody on it takes the trip's customer, so the two are linked from then on.
     *
     * @return array{added: string, already: bool, customer_set: bool}|string  what was added, or why not
     */
    public function assignTrip(LimoCoupon $coupon, string $reference): array|string
    {
        return DB::transaction(function () use ($coupon, $reference): array|string {
            $current = LimoCoupon::query()->whereKey($coupon->getKey())->lockForUpdate()->first();
            if ($current === null) {
                return (string) __('This coupon is no longer on file.');
            }
            if ($current->isVoided()) {
                return (string) __('This coupon was taken back. It can no longer be changed.');
            }

            $trip = $this->findTrip($reference);
            if ($trip === null) {
                return (string) __('No trip with the number :trip was found.', ['trip' => trim($reference)]);
            }
            $number = (string) $trip->reference;
            if (in_array($number, $current->tripNumbers(), true)) {
                return ['added' => $number, 'already' => true, 'customer_set' => false];
            }

            $entries = $this->tripEntries($current);
            $plan = $this->planTrips($current, [...$entries, $number]);
            if (isset($plan['error'])) {
                return $plan['error'];
            }

            $current->forceFill($plan['fill'])->save();

            return ['added' => $number, 'already' => false, 'customer_set' => $plan['customer_set']];
        });
    }

    /**
     * Work out the coupon's trip numbers from the list the office gave: what
     * to write and what changed, or the first number that cannot be taken.
     *
     * A number the coupon already carries is kept as it is. A new one must be
     * a booking's trip, of the coupon's customer; a coupon with no customer
     * takes the customer of its new trips, who must then all be the same.
     *
     * @param  list<string>  $entries  as {@see tripEntries()} gives them, changed
     * @return array{fill: array<string, mixed>, changes: list<string>, customer_set: bool}|array{error: string, index: int}
     */
    private function planTrips(LimoCoupon $current, array $entries): array
    {
        $onIt = $current->tripNumbers();
        $fixed = $current->limo_leg_id !== null ? trim((string) $current->leg_reference) : null;
        $customerId = $current->customer_id !== null ? (int) $current->customer_id : null;
        $newCustomer = null;

        $numbers = [];
        foreach (array_values($entries) as $index => $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (mb_strlen($entry) > 40) {
                return ['error' => (string) __('A trip number has at most 40 characters.'), 'index' => $index];
            }

            if (! in_array($entry, $onIt, true)) {
                $trip = $this->findTrip($entry);
                if ($trip === null || ! $trip->legable instanceof LimoBooking) {
                    return ['error' => (string) __('No trip with the number :trip was found.', ['trip' => $entry]), 'index' => $index];
                }
                $entry = (string) $trip->reference;
                $tripCustomer = $trip->legable->customer_id !== null ? (int) $trip->legable->customer_id : null;
                $owner = $customerId ?? $newCustomer;
                if ($owner !== null && $tripCustomer !== null && $tripCustomer !== $owner) {
                    return ['error' => (string) __('Trip :trip belongs to another customer. A coupon can only carry a trip of its own customer.', ['trip' => $entry]), 'index' => $index];
                }
                if ($customerId === null && $tripCustomer !== null) {
                    $newCustomer = $tripCustomer;
                }
            }

            // The same trip twice, or the cancelled trip itself again: once is enough.
            if ($entry !== $fixed && ! in_array($entry, $numbers, true)) {
                $numbers[] = $entry;
            }
        }

        $all = $fixed !== null && $fixed !== '' ? [$fixed, ...$numbers] : $numbers;
        if (count($all) > self::MAX_TRIPS) {
            return ['error' => (string) __('A coupon can carry at most :count trip numbers.', ['count' => self::MAX_TRIPS]), 'index' => max(0, count($entries) - 1)];
        }

        $first = $fixed ?? ($numbers[0] ?? null);
        $more = $fixed !== null ? $numbers : array_slice($numbers, 1);

        $changes = [];
        if ($all !== $onIt) {
            $list = static fn (array $trips): string => $trips === [] ? '—' : implode(', ', $trips);
            $changes[] = __('Trip numbers') . ': ' . $list($onIt) . ' → ' . $list($all);
        }

        $fill = [];
        if ($changes !== []) {
            $fill['leg_reference'] = $first;
            $fill['more_trip_references'] = $more === [] ? null : $more;
        }
        if ($newCustomer !== null) {
            $fill['customer_id'] = $newCustomer;
            $changes[] = __('Customer') . ': ' . __('No customer') . ' → '
                . (string) (\Modules\Limousine\Models\LimoCustomer::query()->whereKey($newCustomer)->value('name') ?? '#' . $newCustomer);
        }

        return ['fill' => $fill, 'changes' => array_map('strval', $changes), 'customer_set' => $newCustomer !== null];
    }
}
