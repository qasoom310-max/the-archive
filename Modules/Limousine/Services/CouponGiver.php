<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;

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
     * @param  CarbonInterface  $validUntil  the last DAY it can be used; it stays good to the end of that day
     */
    public function give(LimoCustomer $customer, float $amount, CarbonInterface $validUntil, string $reason, ?int $userId): LimoCoupon
    {
        return DB::transaction(static function () use ($customer, $amount, $validUntil, $reason, $userId): LimoCoupon {
            return LimoCoupon::query()->create([
                'code' => LimoCoupon::nextCode(),
                'kind' => LimoCoupon::KIND_GIFT,
                'customer_id' => $customer->id,
                'amount' => round($amount, 3),
                'expires_at' => Carbon::parse($validUntil->toDateString())->endOfDay(),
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
}
