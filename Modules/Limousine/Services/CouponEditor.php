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
 * Via): its code, amount, last day and note, and the trip number it carries.
 *
 * Who may is the caller's question ({@see \App\Models\User::canEditCoupons()});
 * this class keeps the coupon sound whoever asks:
 *
 *  - a coupon that was taken back is not changed: it no longer stands;
 *  - the amount never goes below what was already spent from it;
 *  - the code stays unique, since a booking finds a coupon by its code;
 *  - the trip number is a LABEL, like the one a given coupon carries
 *    ({@see CouponGiver::give()}). The trip's id and its booking's id are
 *    left alone: those two are how a cancellation finds the coupon it made.
 *    So a coupon a cancellation made keeps its own trip, and gets no other.
 */
final class CouponEditor
{
    /**
     * Apply the changes and say what changed, as "Field: old → new" lines,
     * for the activity log. Nothing changed: an empty list, nothing written.
     *
     * @param  CarbonInterface|null  $validUntil  the last DAY; null = no limit
     * @return array{changes: list<string>, error: ?string, field: ?string}  the changes, or why nothing could be done and about which field (code | amount | coupon)
     */
    public function edit(LimoCoupon $coupon, string $code, float $amount, ?CarbonInterface $validUntil, ?string $note): array
    {
        $until = $validUntil !== null ? Carbon::parse($validUntil->toDateString())->endOfDay() : null;

        return DB::transaction(static function () use ($coupon, $code, $amount, $until, $note): array {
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

            if ($changes === []) {
                return ['changes' => [], 'error' => null, 'field' => null];
            }

            $current->forceFill([
                'code' => $code,
                'amount' => $amount,
                'expires_at' => $until,
                'note' => $note,
            ])->save();

            return ['changes' => array_values(array_map('strval', $changes)), 'error' => null, 'field' => null];
        });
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
     * Put a trip number on a coupon (or change it). The trip must be a
     * booking's trip of the coupon's own customer; a coupon with nobody on it
     * takes the trip's customer, so the two are linked from then on.
     *
     * @return array{before: string, after: string, customer_set: bool}|string  what changed, or why not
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
            if ($current->limo_leg_id !== null) {
                return (string) __('This coupon was made by the cancellation of trip :trip. Its trip number cannot be changed.', ['trip' => (string) $current->leg_reference]);
            }

            $trip = $this->findTrip($reference);
            if ($trip === null || ! $trip->legable instanceof LimoBooking) {
                return (string) __('No trip with the number :trip was found.', ['trip' => trim($reference)]);
            }

            $tripCustomer = $trip->legable->customer_id;
            if ($current->customer_id !== null && $tripCustomer !== null && (int) $tripCustomer !== (int) $current->customer_id) {
                return (string) __('Trip :trip belongs to another customer. A coupon can only carry a trip of its own customer.', ['trip' => (string) $trip->reference]);
            }

            $before = trim((string) $current->leg_reference);
            $after = (string) $trip->reference;
            $setCustomer = $current->customer_id === null && $tripCustomer !== null;
            if ($before === $after && ! $setCustomer) {
                return ['before' => $before, 'after' => $after, 'customer_set' => false];
            }

            $current->forceFill(array_filter([
                'leg_reference' => $after,
                'customer_id' => $setCustomer ? (int) $tripCustomer : null,
            ], static fn ($value): bool => $value !== null))->save();

            return ['before' => $before, 'after' => $after, 'customer_set' => $setCustomer];
        });
    }
}
