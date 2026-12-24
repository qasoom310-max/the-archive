<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Settings\SettingManager;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoLeg;

/**
 * Cancelling a trip, and what the customer gets back.
 *
 * The rule the office works to:
 *   · nothing paid            → just cancel, there is nothing to give back;
 *   · paid, >48h before start → a full refund is due (money back, or the same
 *     value as a coupon — the person cancelling decides);
 *   · paid, inside 48h        → no refund, but the money is not simply kept:
 *     a coupon for what they paid, good for a year from the booking;
 *   · paid in PART            → the same two rules, for the part that was paid
 *     towards this trip ({@see paidTowards()}). The unpaid rest of the trip
 *     comes off the bill: nobody owes for a car that never came.
 *
 * The window is measured from the TRIP's own start, not the booking's, because
 * legs run on different days — cancelling tomorrow's leg of a booking that
 * starts next week must be judged on tomorrow.
 */
final class TripCancellation
{
    /** Refund cut-off, in hours before the trip starts. */
    public const REFUND_WINDOW_HOURS = 48;

    /**
     * The three outcomes, named after where they are stored — on the leg. One
     * definition, because the bill reads these too when deciding whether a
     * cancelled trip is still charged for.
     */
    public const OUTCOME_NONE = LimoLeg::REFUND_NONE;

    public const OUTCOME_REFUNDED = LimoLeg::REFUND_REFUNDED;

    public const OUTCOME_COUPON = LimoLeg::REFUND_COUPON;

    public const OUTCOME_FORFEITED = LimoLeg::REFUND_FORFEITED;

    /**
     * Per-database switch for the coupon rule, flipped from the Limousine
     * dashboard by the owner or a Supervisor accountant. Off = no coupon is
     * ever issued: a refund due is paid back as money, and a late cancellation
     * keeps the payment. Absent = on (the rule as it has always been).
     */
    public const COUPON_RULE_SETTING = 'limousine.coupon_rule';

    public function __construct(private readonly SettingManager $settings)
    {
    }

    public function couponRuleOn(): bool
    {
        return (bool) $this->settings->get(self::COUPON_RULE_SETTING, true);
    }

    public function setCouponRule(bool $on): void
    {
        $this->settings->set(self::COUPON_RULE_SETTING, $on);
    }

    /**
     * What cancelling this trip right now would mean — used to tell the user
     * before they commit, and again to decide what actually happens.
     *
     * `part` says the booking was not settled and `amount` is what had been
     * paid towards this trip (its `price` or less); `received` is then what
     * the booking holds, so the dialog can say where the money went when none
     * of it belongs to this trip.
     *
     * @return array{paid: bool, amount: float, within_window: bool, hours_to_start: ?float, refund_due: bool, coupons: bool, part: bool, price: float, received: float}
     */
    public function preview(LimoLeg $leg): array
    {
        $booking = $leg->legable instanceof LimoBooking ? $leg->legable : null;

        // What the customer actually put down against this trip. A booking is
        // paid as a whole, so a leg counts as paid once the booking is settled
        // — but never for more than the booking still holds. The paid flag can
        // outlive the money (a coupon already handed out for an earlier trip,
        // "Mark paid", a trip added to a settled booking), and believing it
        // gave the same payment out twice as two coupons.
        $price = round((float) $leg->net_amount, 3);
        $amount = $price;
        $part = false;
        $received = 0.0;
        $flagPaid = $booking !== null && $booking->payment_status === LimoBooking::PAYMENT_PAID;
        if ($flagPaid) {
            $amount = round(min($amount, $this->stillHeld($booking)), 3);
        } elseif ($booking !== null) {
            // Not settled, but a deposit may be in. It used to count for
            // nothing here: the trip was cancelled, the bill dropped, and the
            // money sat on the booking with neither a refund nor a coupon.
            $received = $booking->amountReceived();
            $towards = $received > 0.0005 ? $this->paidTowards($leg, $booking, $received) : 0.0;
            if ($towards > 0.001) {
                $amount = $towards;
                $part = true;
            }
        }
        $paid = ($flagPaid || $part) && $amount > 0.001;

        ['hours' => $hours, 'within' => $withinWindow] = $this->window($leg);

        return [
            'paid' => $paid,
            'amount' => $amount,
            'within_window' => $withinWindow,
            'hours_to_start' => $hours,
            'refund_due' => $paid && ! $withinWindow,
            'coupons' => $this->couponRuleOn(),
            'part' => $part,
            'price' => $price,
            'received' => round($received, 3),
        ];
    }

    /**
     * How far off the trip is, and whether that is inside the 48 hours in
     * which a cancellation earns no refund.
     *
     * @return array{hours: ?float, within: bool}
     */
    private function window(LimoLeg $leg): array
    {
        $hours = null;
        if ($leg->start_at !== null) {
            // Signed, so it goes negative once the trip time has passed — which
            // still counts as inside the window, as it should.
            $hours = round(Carbon::now()->diffInHours($leg->start_at, false), 2);
        }

        // No start time at all → treat as inside the window rather than handing
        // out a refund the rule may not support.
        return ['hours' => $hours, 'within' => $hours === null || $hours < self::REFUND_WINDOW_HOURS];
    }

    /**
     * The trips "Cancel booking" cancels: every one still to run, in the
     * booking's order. A trip already driven or already cancelled is not one.
     *
     * @return EloquentCollection<int, LimoLeg>
     */
    public function openTrips(LimoBooking $booking): EloquentCollection
    {
        return $booking->legs()
            ->whereIn('status', LimoLeg::OPEN_STATUSES)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get()
            ->each(static fn (LimoLeg $leg): LimoLeg => $leg->setRelation('legable', $booking));
    }

    /**
     * What "Cancel booking" would mean for each trip still to run, said
     * before anyone presses (2026-12-24). Nothing is written.
     *
     * Each trip follows the rule a single one does ({@see preview()}): paid
     * and more than 48 hours away, the money is due back (or a coupon, when
     * the office chooses that); paid and inside 48 hours, a coupon, or the
     * payment kept while the coupon rule is off; nothing paid, nothing back.
     *
     * `amount` is a figure only where it can be known beforehand:
     *   - `paid`: the money on the booking covers its bill (on the advance,
     *     or on a paid invoice), so each trip gets its own price back, in
     *     order, while money is left;
     *   - `none`: nothing was paid.
     * On a booking paid in part (`part`), or one marked paid by hand with
     * less money on it than its bill (`part` too, with `received` at what is
     * recorded, which can be nothing), the trips are worked out one after the
     * other as they are cancelled, each changing what is left for the next.
     * `amount` is null there, `outcome` is what the rule gives IF money was
     * paid towards the trip, and the real answer is given after the press.
     * Working it out here would mean writing a second copy of the money rules.
     *
     * @return array{
     *     state: 'paid'|'part'|'none',
     *     received: float,
     *     coupons: bool,
     *     trips: list<array{leg: LimoLeg, within_window: bool, outcome: string, amount: ?float}>,
     *     refund: float,
     *     refund_trips: int,
     *     coupon: float,
     *     coupon_trips: int
     * }
     */
    public function bookingForecast(LimoBooking $booking): array
    {
        $coupons = $this->couponRuleOn();
        $received = round($booking->amountReceived(), 3);
        $settled = $booking->payment_status === LimoBooking::PAYMENT_PAID;
        // "Paid" with the money to show for it, on the advance or on a paid
        // invoice: such a booking stays paid as its trips go, so each trip is
        // read the same way. The flag set by hand with neither is dropped at
        // the first refund, and the trips after it are worked out as part paid.
        $covered = $settled && ($booking->balanceDue() <= 0.0005 || $booking->settledByReceipt());
        $state = $covered ? 'paid' : ($settled || $received > 0.0005 ? 'part' : 'none');
        // Each trip's money comes out of what is left after the one before.
        $held = $covered ? $this->stillHeld($booking) : 0.0;

        $trips = [];
        $refund = 0.0;
        $coupon = 0.0;
        $refundTrips = 0;
        $couponTrips = 0;

        foreach ($this->openTrips($booking) as $leg) {
            $within = $this->window($leg)['within'];
            $outcome = self::OUTCOME_NONE;
            $amount = 0.0;

            if ($state !== 'none') {
                $outcome = match (true) {
                    ! $within => self::OUTCOME_REFUNDED,
                    $coupons => self::OUTCOME_COUPON,
                    default => self::OUTCOME_FORFEITED,
                };
                $amount = $state === 'paid' ? round(min((float) $leg->net_amount, $held), 3) : null;
                if ($amount !== null && $amount <= 0.001) {
                    // The money ran out before this trip: nothing was paid for it.
                    $outcome = self::OUTCOME_NONE;
                    $amount = 0.0;
                }
            }

            if ($outcome === self::OUTCOME_REFUNDED) {
                $refundTrips++;
                $refund += (float) $amount;
                $held -= (float) $amount;
            } elseif ($outcome === self::OUTCOME_COUPON) {
                $couponTrips++;
                $coupon += (float) $amount;
                $held -= (float) $amount;
            }

            $trips[] = ['leg' => $leg, 'within_window' => $within, 'outcome' => $outcome, 'amount' => $amount];
        }

        return [
            'state' => $state,
            'received' => $received,
            'coupons' => $coupons,
            'trips' => $trips,
            'refund' => round($refund, 3),
            'refund_trips' => $refundTrips,
            'coupon' => round($coupon, 3),
            'coupon_trips' => $couponTrips,
        ];
    }

    /**
     * On a booking not yet settled: how much of what the customer has paid
     * belongs to THIS trip.
     *
     * Their money pays the rest of the booking first: the trips still to run
     * or already driven, earlier cancellations kept on the bill, and meet &
     * greet while one of those is charged in full. What is left over was paid
     * towards this trip, up to its price and never more than the booking
     * still holds. So two 50 BD trips with 60 BD paid give 10 BD back when one
     * is cancelled, and the other is then paid for.
     */
    private function paidTowards(LimoLeg $leg, LimoBooking $booking, float $received): float
    {
        $others = $booking->legs()->whereKeyNot($leg->getKey())->get()
            ->filter(static fn (LimoLeg $other): bool => $other->isBillable());

        $rest = (float) $others->sum(static fn (LimoLeg $other): float => $other->billedAmount());
        if ($others->contains(static fn (LimoLeg $other): bool => ! $other->isPartCharged())) {
            $rest += $booking->meetGreetCharge();
        }

        $towards = min((float) $leg->net_amount, round($received - $rest, 3), $this->stillHeld($booking));

        return max(0.0, round($towards, 3));
    }

    /**
     * Cancel the trip and settle what the customer gets.
     *
     * `$refundAsCoupon` only applies when a refund is due: it lets the office
     * hand back credit instead of money. Inside the 48-hour window the coupon
     * is automatic and the flag is irrelevant.
     *
     * `part` in the answer says the amount is what had been paid towards the
     * trip on a booking not yet settled, not the trip's price.
     *
     * `$noLimit` gives the coupon, if one is made, no last day (2026-12-24).
     * Who may ask for that is the caller's question (the owner alone).
     *
     * @return array{outcome: string, amount: float, coupon: ?LimoCoupon, part: bool}
     */
    public function cancel(LimoLeg $leg, ?string $reason = null, bool $refundAsCoupon = false, bool $noLimit = false): array
    {
        // Read from the database, not the copy in hand: cancelling twice (two
        // people, a stale screen) would settle the money twice, and a trip
        // that was driven is not cancelled at all.
        $current = LimoLeg::query()->whereKey($leg->getKey())->value('status');
        if (! in_array($current, LimoLeg::OPEN_STATUSES, true)) {
            return ['outcome' => self::OUTCOME_NONE, 'amount' => 0.0, 'coupon' => null, 'part' => false];
        }

        $preview = $this->preview($leg);
        $booking = $leg->legable instanceof LimoBooking ? $leg->legable : null;

        return DB::transaction(function () use ($leg, $booking, $preview, $reason, $refundAsCoupon, $noLimit): array {
            $outcome = self::OUTCOME_NONE;
            $amount = 0.0;
            $coupon = null;
            // What stays on the bill for a trip cancelled part-paid: the part
            // kept (as a coupon, or outright), never its whole price.
            $charged = null;

            if ($preview['paid']) {
                $amount = $preview['amount'];

                if ($preview['refund_due'] && (! $refundAsCoupon || ! $preview['coupons'])) {
                    // Money goes back the way it came; the transfer itself
                    // happens in the bank, this records that it is owed.
                    $outcome = self::OUTCOME_REFUNDED;
                } elseif (! $preview['coupons']) {
                    // Too late for a refund and the coupon rule is off: the
                    // payment is kept, nothing is handed back.
                    $outcome = self::OUTCOME_FORFEITED;
                    $charged = $preview['part'] ? $amount : null;
                    $amount = 0.0;
                } else {
                    // Either inside the window (no refund, so credit instead) or
                    // a full refund the office chose to give as credit.
                    $outcome = self::OUTCOME_COUPON;
                    $charged = $preview['part'] ? $amount : null;
                    $coupon = $this->issueCoupon($leg, $booking, $amount, $reason, $noLimit);
                }
            }

            $leg->status = LimoLeg::STATUS_CANCELLED;
            $leg->cancelled_at = Carbon::now();
            $leg->cancellation_reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
            $leg->refund_outcome = $outcome;
            $leg->refund_amount = $amount;
            $leg->charged_amount = $charged;
            $leg->save();

            // The booking summarises its legs, so it follows them.
            $booking?->syncStatusFromLegs();

            // …the money included, which nothing used to do. A called-off trip
            // comes off the bill, so the fare went on quoting a trip that never
            // ran and the office was left chasing a balance the customer never
            // owed. Re-price, then let the payment flag follow the new total —
            // a booking can become settled purely by losing the leg that was
            // still owed for.
            if ($booking !== null) {
                if ($outcome === self::OUTCOME_REFUNDED) {
                    // Money handed back is no longer money held. Left alone,
                    // the booking went on showing the refunded fare as received
                    // and the reports counted it as collected.
                    $booking->advance = round(max(0.0, (float) $booking->advance - $amount), 3);
                }

                $booking->recalcTotal();
                $booking->save();
                $booking->syncPaymentFromAdvance();
                // Losing a leg changes what is owed, so the invoice follows —
                // unless money has already landed against it.
                $booking->syncInvoice();
            }

            return ['outcome' => $outcome, 'amount' => $amount, 'coupon' => $coupon, 'part' => $preview['part'] && $outcome !== self::OUTCOME_NONE];
        });
    }

    /**
     * Undo a cancellation: the trip goes back to the queue and back on the bill.
     *
     * A coupon handed out for it is withdrawn, but only while nothing has been
     * spent from it. Once the customer has used it the credit is gone and the
     * cancellation can't be taken back. Money already refunded stays refunded,
     * so the booking simply owes it again.
     *
     * @return string|null why it can't be restored, or null when it was
     */
    public function restore(LimoLeg $leg): ?string
    {
        if ($leg->status !== LimoLeg::STATUS_CANCELLED) {
            return null;
        }

        $coupon = LimoCoupon::query()->where('limo_leg_id', $leg->id)->first();
        if ($coupon !== null && $coupon->used() > 0.001) {
            return __('Coupon :code for trip :trip has already been used, so the trip can\'t be restored.', [
                'code' => $coupon->code,
                'trip' => (string) $leg->reference,
            ]);
        }

        $booking = $leg->legable instanceof LimoBooking ? $leg->legable : null;

        DB::transaction(function () use ($leg, $booking, $coupon): void {
            $coupon?->delete();

            $leg->status = LimoLeg::STATUS_QUEUE;
            $leg->cancelled_at = null;
            $leg->cancellation_reason = null;
            $leg->refund_outcome = null;
            $leg->refund_amount = 0.0;
            // Back on the bill at its price, not at the part once kept.
            $leg->charged_amount = null;
            $leg->save();

            if ($booking !== null) {
                $booking->syncStatusFromLegs();
                $booking->recalcTotal();
                $booking->save();
                $booking->syncPaymentFromAdvance();
                $booking->syncInvoice();
            }
        });

        app(ActivityLogger::class)->log(
            'updated',
            __('Trip :trip', ['trip' => (string) $leg->reference]),
            'Cancellation undone; trip back in the queue' . ($coupon !== null ? ', coupon ' . $coupon->code . ' withdrawn' : ''),
        );

        return null;
    }

    /**
     * Undo the cancellation of a whole booking: every cancelled trip goes back
     * to the queue, or none does.
     *
     * @return string|null why it can't be restored, or null when it was
     */
    public function restoreBooking(LimoBooking $booking): ?string
    {
        $legs = $booking->legs()->where('status', LimoLeg::STATUS_CANCELLED)->get();

        // Check everything first, so a refusal never leaves half the trips back.
        foreach ($legs as $leg) {
            $coupon = LimoCoupon::query()->where('limo_leg_id', $leg->id)->first();
            if ($coupon !== null && $coupon->used() > 0.001) {
                return __('Coupon :code for trip :trip has already been used, so the trip can\'t be restored.', [
                    'code' => $coupon->code,
                    'trip' => (string) $leg->reference,
                ]);
            }
        }

        if ($legs->isEmpty()) {
            // Cancelled with no trips under it: just reopen the booking itself.
            $booking->setStatus(LimoBooking::STATUS_QUEUE);

            return null;
        }

        DB::transaction(function () use ($legs, $booking): void {
            foreach ($legs as $leg) {
                $leg->setRelation('legable', $booking);
                $this->restore($leg);
            }
        });

        return null;
    }

    /**
     * Money the booking still holds for the customer: what they paid, less
     * what has already gone back to them as refunds or coupons from this
     * booking's earlier cancellations.
     *
     * A refund lowers the advance, so it is added back first to find what was
     * paid; money written against the invoice alone is counted too. With
     * nothing recorded at all the paid flag decides (a booking marked paid by
     * hand, or brought over that way), and its fare stands for the payment.
     */
    private function stillHeld(LimoBooking $booking): float
    {
        $refunded = (float) $booking->legs()
            ->where('status', LimoLeg::STATUS_CANCELLED)
            ->where('refund_outcome', LimoLeg::REFUND_REFUNDED)
            ->sum('refund_amount');
        $credited = (float) LimoCoupon::query()->where('limo_booking_id', $booking->id)->sum('amount');

        // Coupon credit spent on the booking sits on the advance only, so the
        // invoice side needs it added to be compared fairly.
        $spent = (float) $booking->couponRedemptions()->sum('amount');
        $paid = max((float) $booking->advance + $refunded, (float) $booking->invoices()->sum('amount_paid') + $spent);
        if ($paid <= 0.001) {
            // Nothing ever recorded: the fare still carries every trip but the
            // refunded ones, and none were refunded here.
            $paid = (float) $booking->fare;
        }

        return max(0.0, round($paid - $refunded - $credited, 3));
    }

    /**
     * Credit for a cancelled trip, valid a year from the booking that paid for
     * it (not from today — the customer's year runs from when they booked).
     */
    private function issueCoupon(LimoLeg $leg, ?LimoBooking $booking, float $amount, ?string $reason, bool $noLimit = false): LimoCoupon
    {
        return LimoCoupon::query()->create([
            'code' => $this->nextCode(),
            'limo_booking_id' => $booking?->id,
            'limo_leg_id' => $leg->id,
            'leg_reference' => $leg->reference,
            'customer_id' => $booking?->customer_id,
            'amount' => $amount,
            // No last day at all when the person giving it says so (2026-12-24).
            'expires_at' => $noLimit ? null : $this->couponValidUntil($booking),
            'note' => $reason,
            'user_id' => Auth::id(),
        ]);
    }

    /**
     * When a coupon for a trip of this booking runs out: a year from the
     * booking, not from today (the customer's year runs from when they booked).
     */
    public function couponValidUntil(?LimoBooking $booking): Carbon
    {
        $from = Carbon::now();
        if ($booking !== null && $booking->created_at !== null) {
            $from = $booking->created_at;
        }

        return $from->copy()->addMonths(LimoCoupon::VALID_MONTHS);
    }

    /**
     * Why the refund recorded for this trip cannot be given as a coupon
     * instead, or null when it can ({@see refundToCoupon()}).
     */
    public function refundCouponRefusal(LimoLeg $leg, bool $noLimit = false): ?string
    {
        $trip = (string) $leg->reference;
        $booking = $leg->legable instanceof LimoBooking ? $leg->legable : null;

        if ($booking === null
            || $leg->status !== LimoLeg::STATUS_CANCELLED
            || $leg->refund_outcome !== LimoLeg::REFUND_REFUNDED
            || (float) $leg->refund_amount <= 0.001) {
            return __('Trip :trip has no refund on record.', ['trip' => $trip]);
        }

        // The same switch that hides the coupon tick when a trip is cancelled.
        if (! $this->couponRuleOn()) {
            return __('The coupon rule is switched off, so no coupon can be given for trip :trip.', ['trip' => $trip]);
        }

        $coupon = LimoCoupon::query()->where('limo_leg_id', $leg->id)->first();
        if ($coupon !== null) {
            return __('Trip :trip already has coupon :code.', ['trip' => $trip, 'code' => (string) $coupon->code]);
        }

        // Its year runs from the booking, so an old booking's coupon could be
        // dead on the day it is made. Said here, not found out at the counter.
        // A coupon with no last day cannot be out of date.
        if (! $noLimit && $this->couponValidUntil($booking)->isPast()) {
            return __('A coupon for trip :trip would already be out of date, because the booking is more than a year old.', ['trip' => $trip]);
        }

        return null;
    }

    /**
     * A refund already recorded, given as a coupon instead (2026-12-24).
     *
     * The trip was cancelled early and the refund written down; then the
     * customer, or the office, would rather keep the value as credit. Until
     * now nothing could do that: putting the trip back and cancelling again
     * found "nothing paid", because the first cancellation had taken the money
     * off the booking, and a coupon given by hand left the refund on record
     * beside it.
     *
     * The result is what {@see cancel()} leaves when the coupon is chosen at
     * the time: the coupon, the trip back on the bill (for its price, or for
     * the part that was paid), and the money back on the booking's advance,
     * which the refund had lowered. The amount is the refund's own, never
     * worked out again: the booking has moved on since.
     *
     * Nothing here knows whether the money was really sent back. The caller
     * asks the person; who may do it is the caller's question too.
     *
     * The coupon carries the booking's customer. A booking with nobody on it
     * (the customer's record was removed since) leaves the coupon without a
     * name, unless the caller names one in `$holderId`. A booking that has
     * its customer keeps them, whatever is passed.
     *
     * `$noLimit` gives the coupon no last day (2026-12-24). Without it the
     * coupon ends a year from the booking, like one made at cancellation.
     *
     * @return LimoCoupon|string the coupon, or why it cannot be done
     */
    public function refundToCoupon(LimoLeg $leg, ?int $holderId = null, bool $noLimit = false): LimoCoupon|string
    {
        return DB::transaction(function () use ($leg, $holderId, $noLimit): LimoCoupon|string {
            // Read under a lock, not from the copy in hand: two presses, or
            // two people, must not both hand out a coupon for one refund.
            $current = LimoLeg::query()->with('legable')->whereKey($leg->getKey())->lockForUpdate()->first();
            if ($current === null) {
                return __('Trip :trip has no refund on record.', ['trip' => (string) $leg->reference]);
            }

            $refusal = $this->refundCouponRefusal($current, $noLimit);
            $booking = $current->legable;
            if ($refusal !== null || ! $booking instanceof LimoBooking) {
                return $refusal ?? __('Trip :trip has no refund on record.', ['trip' => (string) $current->reference]);
            }

            $amount = round((float) $current->refund_amount, 3);
            // Less than the trip's price means only part was paid towards it:
            // the trip then stays on the bill for that part and no more.
            $part = $amount + 0.0005 < round((float) $current->net_amount, 3);

            $coupon = $this->issueCoupon($current, $booking, $amount, $current->cancellation_reason, $noLimit);
            if ($coupon->customer_id === null && $holderId !== null) {
                $coupon->customer_id = $holderId;
                $coupon->save();
            }

            $current->refund_outcome = self::OUTCOME_COUPON;
            $current->charged_amount = $part ? $amount : null;
            $current->save();

            // The refund came off the advance when it was recorded. The money
            // stays with the company after all, so it goes back on.
            $booking->advance = round((float) $booking->advance + $amount, 3);
            $booking->recalcTotal();
            $booking->save();
            $booking->syncPaymentFromAdvance();
            $booking->syncInvoice();

            app(ActivityLogger::class)->log(
                'updated',
                __('Trip :trip', ['trip' => (string) $current->reference]),
                'Refund of ' . number_format($amount, 3) . ' given as coupon ' . $coupon->code . ' instead',
            );

            return $coupon;
        });
    }

    /**
     * The cancelled trips of a booking whose recorded refund can still be
     * given as a coupon, in the booking's own order (2026-12-24).
     *
     * A booking that lost four days has four refunds on record, and the office
     * had to turn them into coupons one press at a time. This is the list the
     * "all of them" choice is made from. Each trip is asked the same question
     * a single one is ({@see refundCouponRefusal()}), so a trip that already
     * has its coupon, or a booking too old for a dated one, is not in it.
     *
     * @return EloquentCollection<int, LimoLeg>
     */
    public function refundsOnRecord(LimoBooking $booking, bool $noLimit = false): EloquentCollection
    {
        return $booking->legs()
            ->where('status', LimoLeg::STATUS_CANCELLED)
            ->where('refund_outcome', LimoLeg::REFUND_REFUNDED)
            ->where('refund_amount', '>', 0.001)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get()
            ->each(static fn (LimoLeg $leg): LimoLeg => $leg->setRelation('legable', $booking))
            ->filter(fn (LimoLeg $leg): bool => $this->refundCouponRefusal($leg, $noLimit) === null)
            ->values();
    }

    /**
     * Several recorded refunds of ONE booking, each given as a coupon
     * instead, in one go (2026-12-24, the owner's request).
     *
     * Only this booking's trips are read from `$legIds`: the id of another
     * booking's trip is not looked at. Each trip goes through
     * {@see refundToCoupon()}, so each is checked again under its own lock;
     * one that cannot be done says why in `refused` while the others go
     * through. The coupons stay one per trip (that is how a trip put back
     * later finds its own); the customer reads them as one balance.
     *
     * @param  list<int>  $legIds
     * @return array{coupons: list<LimoCoupon>, refused: list<string>}
     */
    public function refundsToCoupons(LimoBooking $booking, array $legIds, ?int $holderId = null, bool $noLimit = false): array
    {
        return DB::transaction(function () use ($booking, $legIds, $holderId, $noLimit): array {
            $coupons = [];
            $refused = [];

            $legs = $booking->legs()->whereKey($legIds)->orderBy('sequence')->orderBy('id')->get();
            foreach ($legs as $leg) {
                $result = $this->refundToCoupon($leg, $holderId, $noLimit);
                if (is_string($result)) {
                    $refused[] = $result;
                } else {
                    $coupons[] = $result;
                }
            }

            return ['coupons' => $coupons, 'refused' => $refused];
        });
    }

    private function nextCode(): string
    {
        return LimoCoupon::nextCode();
    }
}
