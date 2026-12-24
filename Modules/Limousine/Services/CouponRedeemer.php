<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Contracts\TakesCouponCredit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Support\CouponBalance;

/**
 * Spending a coupon against whatever it is being put towards.
 *
 * A limousine booking or a rental order — anything that {@see TakesCouponCredit},
 * because credit earned on a cancelled trip is the customer's money and they may
 * well want a car with it. The redeemer does not care which: it asks what is
 * owed, puts credit against it, and records where it went.
 *
 * Credit is applied as money already RECEIVED: the amount lands on the advance,
 * so the balance falls and the payment flag settles through the same path a cash
 * payment takes. Nothing about "paid" learns a second way to become true.
 *
 * Only ever as much as is needed and as much as is left, whichever is smaller —
 * so a 100 BD coupon against a 15 BD trip spends 15 and keeps 85 for next time,
 * and a 25 BD coupon against a 40 BD trip leaves 15 to collect.
 */
final class CouponRedeemer
{
    public const ERROR_NOT_FOUND = 'not_found';

    public const ERROR_EXPIRED = 'expired';

    public const ERROR_EMPTY = 'empty';

    public const ERROR_NOTHING_DUE = 'nothing_due';

    /** A coupon the owner gave and then took back. */
    public const ERROR_VOID = 'void';

    /** The customer holds nothing that can be spent today. */
    public const ERROR_NO_BALANCE = 'no_balance';

    /**
     * Apply a coupon to a booking, a rental order, or anything else that can
     * hold credit.
     *
     * @return array{ok: bool, error?: string, applied?: float, remaining?: float, coupon?: LimoCoupon}
     */
    public function apply(string $code, Model&TakesCouponCredit $target): array
    {
        // A rental order can be asked to take a coupon in a database that runs
        // Rent a Car without the Limousine app: there are no coupons there, so
        // no code can match. Said as that, never as a crash after the order
        // was already saved.
        if (! CouponBalance::installed()) {
            return ['ok' => false, 'error' => self::ERROR_NOT_FOUND];
        }

        return DB::transaction(function () use ($code, $target): array {
            // Held for the length of the spend, so two counters redeeming the
            // same code at the same moment cannot both take the last of it.
            $coupon = LimoCoupon::query()->where('code', trim($code))->lockForUpdate()->first();

            if ($coupon === null) {
                return ['ok' => false, 'error' => self::ERROR_NOT_FOUND];
            }

            if ($coupon->isVoided()) {
                return ['ok' => false, 'error' => self::ERROR_VOID];
            }

            if ($coupon->isExpired()) {
                return ['ok' => false, 'error' => self::ERROR_EXPIRED];
            }

            $remaining = $coupon->remaining();
            if ($remaining <= 0.001) {
                return ['ok' => false, 'error' => self::ERROR_EMPTY];
            }

            $due = $target->couponBalanceDue();
            if ($due <= 0.001) {
                return ['ok' => false, 'error' => self::ERROR_NOTHING_DUE];
            }

            // Never spend more than is owed, never more than is left.
            $applied = round(min($remaining, $due), 3);

            $this->record($coupon, $target, $applied);

            // Credit counts as money taken, so whatever it went on settles its
            // own payment state exactly as it would for cash.
            $target->applyCouponCredit($applied);

            return [
                'ok' => true,
                'applied' => $applied,
                'remaining' => $coupon->fresh()?->remaining() ?? 0.0,
                'coupon' => $coupon,
            ];
        });
    }

    /**
     * Spend from everything a customer holds, as one balance (2026-12-24).
     *
     * A customer with several coupons (a booking that lost four days makes
     * four) used to need each code typed in turn. Here the office says "use
     * their balance" and this takes what is owed from their coupons, the one
     * that runs out first before the others ({@see CouponBalance::inSpendingOrder()}),
     * so credit is never left to run out while later credit is spent.
     *
     * Each coupon still gets its own line of what was taken from it: that is
     * what its balance, and the story of where the credit went, are read from.
     * The booking gets the whole amount in ONE step, so a rental order writes
     * one "coupon credit" line and not one per coupon.
     *
     * `parts` says what came off which coupon; `remaining` is what the
     * customer still holds afterwards.
     *
     * @return array{ok: bool, error?: string, applied?: float, remaining?: float, parts?: list<array{code: string, amount: float}>}
     */
    public function applyBalance(int $customerId, Model&TakesCouponCredit $target): array
    {
        if (! CouponBalance::installed()) {
            return ['ok' => false, 'error' => self::ERROR_NO_BALANCE];
        }

        return DB::transaction(function () use ($customerId, $target): array {
            // Held for the length of the spend: two counters using the same
            // customer's balance at the same moment cannot both take the last of it.
            $coupons = LimoCoupon::query()
                ->where('customer_id', $customerId)
                ->whereNull('voided_at')
                ->lockForUpdate()
                ->get();
            $coupons->load('redemptions');

            $spendable = CouponBalance::inSpendingOrder($coupons);
            if ($spendable->isEmpty()) {
                return ['ok' => false, 'error' => self::ERROR_NO_BALANCE];
            }

            $due = $target->couponBalanceDue();
            if ($due <= 0.001) {
                return ['ok' => false, 'error' => self::ERROR_NOTHING_DUE];
            }

            $owed = round($due, 3);
            $parts = [];
            foreach ($spendable as $coupon) {
                if ($owed <= 0.001) {
                    break;
                }

                // Never more than is owed, never more than is left on this one.
                $take = round(min(CouponBalance::spendableOf($coupon), $owed), 3);
                if ($take <= 0.001) {
                    continue;
                }

                $this->record($coupon, $target, $take);
                $parts[] = ['code' => (string) $coupon->code, 'amount' => $take];
                $owed = round($owed - $take, 3);
            }

            $applied = round((float) array_sum(array_column($parts, 'amount')), 3);
            $target->applyCouponCredit($applied);

            return [
                'ok' => true,
                'applied' => $applied,
                'remaining' => CouponBalance::ofCustomer($customerId)?->balance() ?? 0.0,
                'parts' => $parts,
            ];
        });
    }

    /** One line of credit taken from a coupon, and what it went on. */
    private function record(LimoCoupon $coupon, Model&TakesCouponCredit $target, float $amount): void
    {
        $coupon->redemptions()->create([
            // getMorphClass, not ::class — a morph map would otherwise be
            // written round in the long form and read back short.
            'redeemable_type' => $target->getMorphClass(),
            'redeemable_id' => $target->getKey(),
            // Still written for a limousine booking: existing history and
            // reports read this column, and it costs nothing to keep true.
            'limo_booking_id' => $target instanceof LimoBooking ? $target->getKey() : null,
            'booking_reference' => $target->couponReference(),
            'amount' => $amount,
            'user_id' => Auth::id(),
        ]);
    }

    /** Human reason a code was refused, for the form to show. */
    public function errorMessage(string $error): string
    {
        return match ($error) {
            self::ERROR_NOT_FOUND => (string) __('No coupon with that code.'),
            self::ERROR_EXPIRED => (string) __('That coupon has expired.'),
            self::ERROR_EMPTY => (string) __('That coupon has no credit left.'),
            self::ERROR_NOTHING_DUE => (string) __('There is nothing left to pay on this.'),
            self::ERROR_VOID => (string) __('That coupon was taken back and can no longer be used.'),
            self::ERROR_NO_BALANCE => (string) __('This customer has no coupon balance left to use.'),
            default => (string) __('That coupon could not be applied.'),
        };
    }
}
