<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;

/**
 * A coupon the owner gives to a customer of his choice (2026-12-20).
 *
 * Until now a coupon could only come out of a cancelled, fully paid trip
 * ({@see TripCancellation}). This one has no trip and no booking behind it:
 * the owner decides who gets it, how much, until when, and why. It is spent
 * exactly like the others ({@see CouponRedeemer}), on a limousine booking or
 * a rental order.
 *
 * Nobody paid for this credit. Spent on a booking it still counts there as
 * money received (that is how every coupon is spent), so `kind` marks it as
 * given, for whoever later needs to tell a gift from a refund.
 *
 * Who may do this is the caller's question (the Coupons page asks for the
 * owner); this class only records it.
 */
final class CouponGiver
{
    /**
     * `$about` is the cancelled trip the owner gives it for, when he names one
     * (2026-12-24). Only the trip's NUMBER is kept, as a label for the staff
     * who later spend the coupon ({@see \Modules\Limousine\Support\CouponStory}).
     * The trip's id and its booking's id stay empty on purpose: those two are
     * how a cancellation finds ITS coupon, to withdraw it when the trip is put
     * back and to work out what the booking still holds for the customer. A
     * gift is neither: it stands whatever happens to the trip, and nobody's
     * payment is behind it.
     *
     * @param  CarbonInterface|null  $validUntil  the last DAY it can be used (it stays good to the end of that day); null = no limit, it never runs out (2026-12-24)
     */
    public function give(LimoCustomer $customer, float $amount, ?CarbonInterface $validUntil, string $reason, ?int $userId, ?LimoLeg $about = null): LimoCoupon
    {
        return DB::transaction(static function () use ($customer, $amount, $validUntil, $reason, $userId, $about): LimoCoupon {
            return LimoCoupon::query()->create([
                'code' => LimoCoupon::nextCode(),
                'kind' => LimoCoupon::KIND_GIFT,
                'leg_reference' => $about?->reference,
                'customer_id' => $customer->id,
                'amount' => round($amount, 3),
                'expires_at' => $validUntil !== null ? Carbon::parse($validUntil->toDateString())->endOfDay() : null,
                'note' => trim($reason),
                'user_id' => $userId,
            ]);
        });
    }

    /**
     * Take a given coupon back: what is left on it can no longer be spent.
     *
     * The row is kept, not deleted. A deleted coupon's code is handed to the
     * next coupon, and the first customer may still hold an email with it.
     * What was already spent from it stays spent on those bookings.
     *
     * Only a coupon that was GIVEN: one made by a cancelled trip is taken back
     * by restoring the trip ({@see TripCancellation::restore()}), which also
     * puts the trip back on the bill.
     *
     * @return bool false when there was nothing to take back
     */
    public function takeBack(LimoCoupon $coupon, ?int $userId): bool
    {
        return DB::transaction(static function () use ($coupon, $userId): bool {
            // Read under a lock: two presses, or a press while the credit is
            // being spent at a counter, must not both win.
            $current = LimoCoupon::query()->whereKey($coupon->getKey())->lockForUpdate()->first();
            if ($current === null || ! $current->isGift() || $current->isVoided()) {
                return false;
            }

            $current->forceFill(['voided_at' => Carbon::now(), 'voided_by' => $userId])->save();

            return true;
        });
    }

    /**
     * Change the last day of everything a customer can still spend: a new
     * date, or none at all (2026-12-24, the owner's "no limit").
     *
     * Only what can be spent today is touched. Credit that already ran out
     * stays run out, and a coupon that was used up or taken back has nothing
     * a date could change. Who may do this is the caller's question.
     *
     * @param  CarbonInterface|null  $validUntil  the last DAY; null = no limit
     * @return int how many coupons were changed
     */
    public function changeLastDay(int $customerId, ?CarbonInterface $validUntil): int
    {
        $until = $validUntil !== null ? Carbon::parse($validUntil->toDateString())->endOfDay() : null;

        return DB::transaction(static function () use ($customerId, $until): int {
            $coupons = LimoCoupon::query()
                ->where('customer_id', $customerId)
                ->whereNull('voided_at')
                ->lockForUpdate()
                ->get();
            $coupons->load('redemptions');

            $changed = 0;
            foreach (\Modules\Limousine\Support\CouponBalance::inSpendingOrder($coupons) as $coupon) {
                // Compared by DAY, never by the second: a coupon from a cancelled
                // trip ends at whatever hour its booking was made, and the box
                // opens on that same date. Pressing Save without changing it must
                // write nothing (no log line, no "changed since it was sent").
                $same = $until === null
                    ? $coupon->expires_at === null
                    : $coupon->expires_at !== null && $coupon->expires_at->toDateString() === $until->toDateString();
                if ($same) {
                    continue;
                }

                $coupon->forceFill(['expires_at' => $until])->save();
                $changed++;
            }

            return $changed;
        });
    }
}
