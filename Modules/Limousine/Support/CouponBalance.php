<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCouponRedemption;
use Modules\Limousine\Models\LimoCustomer;

/**
 * A customer's coupons read as ONE balance (the owner's decision, 2026-12-24).
 *
 * A customer whose booking lost four days held four coupons: four codes, four
 * papers, four last days, and four things to type when they next booked. He
 * wants what the customer holds, by name: "this customer has 138 to use".
 *
 * The coupons stay one row per cancelled trip (or per gift). That row is how a
 * cancellation finds ITS coupon again: to withdraw it when the trip is put
 * back, to work out what the booking still holds, to tell where the credit
 * came from. What this class changes is how they are READ: together, per
 * customer. Nothing here is stored, so it can never disagree with the rows.
 *
 * A coupon with nobody on it (no customer, or one whose record is gone) is a
 * balance of its own: there is no name to gather it under, and it is spent by
 * its code as before.
 *
 * Amounts are worked out from the loaded `redemptions`, not asked for coupon
 * by coupon, so a page of customers costs the same few questions to the
 * database however many coupons they hold.
 */
final class CouponBalance
{
    /** Something left to spend. */
    public const STATE_ACTIVE = 'active';

    /** Nothing left, and none of it ran out: it was used. */
    public const STATE_USED = 'used';

    /** Nothing left to spend, and some of it ran out unspent. */
    public const STATE_EXPIRED = 'expired';

    /** Every coupon was taken back. */
    public const STATE_VOID = 'void';

    /** How long after "sent" a coupon's own row may still be written by the sending itself. */
    private const SENT_STAMP_SECONDS = 2;

    /**
     * @param  EloquentCollection<int, LimoCoupon>  $coupons  every coupon of this holder, newest first, with `redemptions` loaded
     */
    private function __construct(
        public readonly string $key,
        public readonly ?LimoCustomer $customer,
        private readonly EloquentCollection $coupons,
    ) {
    }

    /**
     * Coupons exist in this database: the Limousine app is installed here.
     *
     * Asked by the pages of OTHER apps before they read a balance (the rental
     * order form offers it too). A database that runs Rent a Car without
     * Limousine has no coupons table, and reading it there is an error on
     * every order. Asked each time and never remembered: one process can
     * serve more than one database.
     */
    public static function installed(): bool
    {
        return Schema::hasTable((new LimoCoupon())->getTable());
    }

    /**
     * Everyone who holds a coupon, the most recent coupon first.
     *
     * @return Collection<int, self>
     */
    public static function holders(): Collection
    {
        return self::gather(
            LimoCoupon::query()->with(['customer', 'redemptions'])->orderByDesc('id')->get(),
        );
    }

    /** What this customer holds, or null when they have never had a coupon. */
    public static function ofCustomer(int $customerId): ?self
    {
        $coupons = LimoCoupon::query()
            ->with(['customer', 'redemptions'])
            ->where('customer_id', $customerId)
            ->orderByDesc('id')
            ->get();

        return self::gather($coupons)->first(static fn (self $holder): bool => $holder->key === self::customerKey($customerId));
    }

    /**
     * One holder by the key a list row carries: "c12" for a customer, "n7"
     * for coupon 7 that has nobody on it. Anything else is nobody.
     */
    public static function find(string $key): ?self
    {
        if (preg_match('/^([cn])(\d{1,18})$/', $key, $parts) !== 1) {
            return null;
        }

        $id = (int) $parts[2];
        if ($parts[1] === 'c') {
            return self::ofCustomer($id);
        }

        $coupon = LimoCoupon::query()->with(['customer', 'redemptions'])->find($id);

        return $coupon === null ? null : self::gather(new EloquentCollection([$coupon]))->first(
            static fn (self $holder): bool => $holder->key === $key,
        );
    }

    public static function customerKey(int $customerId): string
    {
        return 'c' . $customerId;
    }

    /**
     * @param  EloquentCollection<int, LimoCoupon>  $coupons  newest first
     * @return Collection<int, self>
     */
    private static function gather(EloquentCollection $coupons): Collection
    {
        /** @var array<string, array{customer: ?LimoCustomer, coupons: list<LimoCoupon>}> $groups */
        $groups = [];
        foreach ($coupons as $coupon) {
            $customer = $coupon->customer;
            $key = $customer instanceof LimoCustomer ? self::customerKey((int) $customer->id) : 'n' . (int) $coupon->id;
            $groups[$key] ??= ['customer' => $customer, 'coupons' => []];
            $groups[$key]['coupons'][] = $coupon;
        }

        $holders = [];
        foreach ($groups as $key => $group) {
            $holders[] = new self($key, $group['customer'], new EloquentCollection($group['coupons']));
        }

        return collect($holders);
    }

    /* ── One coupon, from what is already loaded ─────────────────────────── */

    public static function usedOf(LimoCoupon $coupon): float
    {
        return round((float) $coupon->redemptions->sum('amount'), 3);
    }

    /** What is left on it. Nothing, once it was taken back. */
    public static function leftOf(LimoCoupon $coupon): float
    {
        if ($coupon->isVoided()) {
            return 0.0;
        }

        return round(max(0.0, (float) $coupon->amount - self::usedOf($coupon)), 3);
    }

    /** What can be spent from it today: what is left, while it is in date. */
    public static function spendableOf(LimoCoupon $coupon): float
    {
        return $coupon->isExpired() ? 0.0 : self::leftOf($coupon);
    }

    /** active | used | expired | void: the same words {@see LimoCoupon::state()} uses. */
    public static function stateOf(LimoCoupon $coupon): string
    {
        if ($coupon->isVoided()) {
            return self::STATE_VOID;
        }
        if (self::leftOf($coupon) <= 0.001) {
            return self::STATE_USED;
        }

        return $coupon->isExpired() ? self::STATE_EXPIRED : self::STATE_ACTIVE;
    }

    /* ── The holder ───────────────────────────────────────────────────────── */

    public function customerId(): ?int
    {
        return $this->customer !== null ? (int) $this->customer->id : null;
    }

    public function name(): string
    {
        return trim((string) ($this->customer->name ?? ''));
    }

    /**
     * Every coupon, newest first: the lines the balance is made of.
     *
     * @return EloquentCollection<int, LimoCoupon>
     */
    public function coupons(): EloquentCollection
    {
        return $this->coupons;
    }

    /**
     * The coupons that can be spent today, in the order they are spent: the
     * one that runs out first goes first, one with no last day goes last, and
     * the older of two alike before the newer. So credit is never left to run
     * out while later credit is spent.
     *
     * @return EloquentCollection<int, LimoCoupon>
     */
    public function spendable(): EloquentCollection
    {
        return self::inSpendingOrder($this->coupons);
    }

    /**
     * @param  EloquentCollection<int, LimoCoupon>  $coupons  with `redemptions` loaded
     * @return EloquentCollection<int, LimoCoupon>
     */
    public static function inSpendingOrder(EloquentCollection $coupons): EloquentCollection
    {
        return $coupons
            ->filter(static fn (LimoCoupon $coupon): bool => self::spendableOf($coupon) > 0.001)
            ->sort(static function (LimoCoupon $a, LimoCoupon $b): int {
                $ends = [$a->expires_at?->getTimestamp() ?? PHP_INT_MAX, $b->expires_at?->getTimestamp() ?? PHP_INT_MAX];

                return $ends[0] <=> $ends[1] ?: (int) $a->id <=> (int) $b->id;
            })
            ->values();
    }

    /** What the customer can put towards a booking today. */
    public function balance(): float
    {
        return round((float) $this->coupons->sum(static fn (LimoCoupon $coupon): float => self::spendableOf($coupon)), 3);
    }

    /**
     * What was given in all. Of a coupon that was taken back, only what had
     * been spent off it before: the rest was withdrawn. So what was given,
     * less what was used, is always what is left (to spend, or run out).
     */
    public function issued(): float
    {
        return round((float) $this->coupons->sum(
            static fn (LimoCoupon $coupon): float => $coupon->isVoided() ? self::usedOf($coupon) : (float) $coupon->amount,
        ), 3);
    }

    public function used(): float
    {
        return round((float) $this->coupons->sum(static fn (LimoCoupon $coupon): float => self::usedOf($coupon)), 3);
    }

    /** Credit that ran out before it was spent. */
    public function ranOut(): float
    {
        return round((float) $this->coupons
            ->filter(static fn (LimoCoupon $coupon): bool => $coupon->isExpired())
            ->sum(static fn (LimoCoupon $coupon): float => self::leftOf($coupon)), 3);
    }

    public function state(): string
    {
        if ($this->balance() > 0.001) {
            return self::STATE_ACTIVE;
        }
        if ($this->ranOut() > 0.001) {
            return self::STATE_EXPIRED;
        }

        return $this->coupons->every(static fn (LimoCoupon $coupon): bool => $coupon->isVoided())
            ? self::STATE_VOID
            : self::STATE_USED;
    }

    /** None of what can be spent has a last day. */
    public function hasNoLimit(): bool
    {
        $spendable = $this->spendable();

        return $spendable->isNotEmpty() && $spendable->every(static fn (LimoCoupon $coupon): bool => $coupon->expires_at === null);
    }

    /** The first day any of it runs out, or null when none of it does. */
    public function firstLastDay(): ?Carbon
    {
        return $this->spendable()->first(static fn (LimoCoupon $coupon): bool => $coupon->expires_at !== null)?->expires_at;
    }

    /** Parts of the balance end on different days (or one part never does). */
    public function lastDaysDiffer(): bool
    {
        return $this->spendable()
            ->map(static fn (LimoCoupon $coupon): string => $coupon->expires_at?->toDateString() ?? '')
            ->unique()
            ->count() > 1;
    }

    /**
     * How much of the balance runs out on the first last day: the part to use
     * first. All of it when every part ends on one day.
     */
    public function endingFirst(): float
    {
        $first = $this->firstLastDay();
        if ($first === null) {
            return 0.0;
        }

        return round((float) $this->spendable()
            ->filter(static fn (LimoCoupon $coupon): bool => $coupon->expires_at?->toDateString() === $first->toDateString())
            ->sum(static fn (LimoCoupon $coupon): float => self::spendableOf($coupon)), 3);
    }

    /**
     * The last day in words: "No limit", a date, or the first date when the
     * parts end on different days. Empty when nothing is left to spend.
     */
    public function lastDayText(string $format = 'DD-MMM-YYYY'): string
    {
        if ($this->spendable()->isEmpty()) {
            return '';
        }

        $first = $this->firstLastDay();

        return $first === null ? (string) __('No limit') : $first->isoFormat($format);
    }

    /**
     * Where the credit was used, oldest first, each with the code it came off.
     *
     * @return list<array{amount: float, reference: string, on: Carbon|null, code: string}>
     */
    public function uses(): array
    {
        // Keyed by the line's own number while gathering: the order they were
        // written in is the order the credit was used in.
        $uses = [];
        foreach ($this->coupons as $coupon) {
            foreach ($coupon->redemptions as $redemption) {
                $uses[(int) $redemption->id] = [
                    'amount' => round((float) $redemption->amount, 3),
                    'reference' => (string) ($redemption->booking_reference ?? ''),
                    'on' => $redemption->created_at,
                    'code' => (string) $coupon->code,
                ];
            }
        }

        ksort($uses);

        return array_values($uses);
    }

    /** When the customer was last sent their paper, and where. */
    public function sentAt(): ?Carbon
    {
        return $this->lastSent()?->sent_at;
    }

    public function sentTo(): string
    {
        return trim((string) ($this->lastSent()->sent_to ?? ''));
    }

    private function lastSent(): ?LimoCoupon
    {
        return $this->coupons
            ->filter(static fn (LimoCoupon $coupon): bool => $coupon->sent_at !== null)
            ->sortByDesc(static fn (LimoCoupon $coupon): int => (int) $coupon->sent_at?->getTimestamp())
            ->first();
    }

    /**
     * What the paper says moved after it went out: a coupon was added or
     * taken back, credit was used, or the last day was changed. The copy the
     * customer holds then shows an old figure.
     */
    public function changedSinceSent(): bool
    {
        $sent = $this->sentAt();
        if ($sent === null) {
            return false;
        }

        // Sending stamps each coupon within the same second or two. A coupon
        // changed later than that was changed by something else: the one
        // thing that changes a standing coupon is its last day.
        $stamped = $sent->copy()->addSeconds(self::SENT_STAMP_SECONDS);

        foreach ($this->coupons as $coupon) {
            if ($coupon->isVoided()) {
                if ($coupon->voided_at !== null && $coupon->voided_at->gt($sent)) {
                    return true;
                }

                continue;
            }
            if ($coupon->created_at !== null && $coupon->created_at->gt($sent)) {
                return true;
            }
            if ($coupon->updated_at !== null && $coupon->updated_at->gt($stamped)) {
                return true;
            }
            foreach ($coupon->redemptions as $redemption) {
                if ($redemption->created_at !== null && $redemption->created_at->gt($sent)) {
                    return true;
                }
            }
        }

        return false;
    }
}
