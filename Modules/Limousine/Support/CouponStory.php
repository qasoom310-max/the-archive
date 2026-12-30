<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use App\Erp\Views\ValueFormat;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoLeg;

/**
 * Where a coupon came from, for whoever is about to spend it (2026-12-24).
 *
 * A coupon row said a code, an amount and at best a trip number. The member
 * of staff a customer hands it to months later had to open the booking, or
 * ask around, to learn why the customer holds it. This gathers that in one
 * place: the cancelled trip (when, from where to where, its price, why it was
 * called off and what happened to the money), who made or gave the coupon,
 * and the reason written at the time.
 *
 * A coupon is tied to a trip in one of two ways:
 *   - one MADE by a cancellation carries the trip's id (`limo_leg_id`). That
 *     link is part of the trip's money: putting the trip back withdraws the
 *     coupon ({@see \Modules\Limousine\Services\TripCancellation::restore()});
 *   - one the owner GAVE about a trip carries only the trip's number
 *     (`leg_reference`). That is a label. Nothing about the trip's money
 *     reads it, so the gift stands whatever later happens to the trip.
 *
 * Read fresh each time and never stored, so a trip that was put back
 * afterwards says so.
 *
 * @phpstan-type TripFacts array{
 *     leg_id: int, reference: string, booking_id: int|null, booking_reference: string,
 *     customer_id: int|null, customer: string, when: Carbon|null, from: string, to: string,
 *     price: float, status: string, cancelled: bool, cancelled_at: Carbon|null, reason: string,
 *     outcome: string, amount: float
 * }
 * @phpstan-type Story array{
 *     kind: string, trip_reference: string, trip: TripFacts|null,
 *     reason: string, by: string, on: Carbon|null
 * }
 */
final class CouponStory
{
    /** Made when a trip was cancelled. */
    public const KIND_TRIP = 'trip';

    /** Given by the owner, about a cancelled trip he chose. */
    public const KIND_GIFT_TRIP = 'gift_trip';

    /** Given by the owner, with no trip behind it. */
    public const KIND_GIFT = 'gift';

    /**
     * @return Story
     */
    public static function for(LimoCoupon $coupon, ?Authenticatable $viewer = null): array
    {
        return self::forMany([$coupon], $viewer)[(int) $coupon->id];
    }

    /**
     * The stories of a page of coupons, read in a fixed number of questions
     * to the database however many coupons there are.
     *
     * @param  iterable<LimoCoupon>  $coupons
     * @return array<int, Story> keyed by the coupon's id
     */
    public static function forMany(iterable $coupons, ?Authenticatable $viewer = null): array
    {
        $list = [];
        foreach ($coupons as $coupon) {
            $list[] = $coupon;
        }

        $legIds = [];
        $references = [];
        $userIds = [];
        foreach ($list as $coupon) {
            if ($coupon->limo_leg_id !== null) {
                $legIds[] = (int) $coupon->limo_leg_id;
            } elseif (trim((string) $coupon->leg_reference) !== '') {
                $references[] = trim((string) $coupon->leg_reference);
            }
            if ($coupon->user_id !== null) {
                $userIds[] = (int) $coupon->user_id;
            }
        }

        $legs = new EloquentCollection();
        if ($legIds !== [] || $references !== []) {
            $legs = LimoLeg::query()
                ->with('legable')
                ->where(static function ($query) use ($legIds, $references): void {
                    $query->whereIn('id', $legIds === [] ? [0] : $legIds);
                    if ($references !== []) {
                        // A number alone could also be a quotation's line: a
                        // gift is only ever about a booking's trip.
                        $query->orWhere(static function ($byNumber) use ($references): void {
                            $byNumber->where('legable_type', (new LimoBooking())->getMorphClass())
                                ->whereIn('reference', $references);
                        });
                    }
                })
                ->get();
            self::loadCustomers($legs);
        }

        $byId = $legs->keyBy('id');
        $byReference = $legs->keyBy(static fn (LimoLeg $leg): string => (string) $leg->reference);
        $names = $userIds === []
            ? []
            : User::query()->whereIn('id', array_values(array_unique($userIds)))->pluck('name', 'id')->all();

        $stories = [];
        foreach ($list as $coupon) {
            $reference = trim((string) $coupon->leg_reference);
            $leg = $coupon->limo_leg_id !== null
                ? $byId->get((int) $coupon->limo_leg_id)
                : ($reference !== '' ? $byReference->get($reference) : null);

            $stories[(int) $coupon->id] = [
                'kind' => $coupon->isGift()
                    ? ($reference !== '' ? self::KIND_GIFT_TRIP : self::KIND_GIFT)
                    : self::KIND_TRIP,
                'trip_reference' => $reference,
                'trip' => $leg instanceof LimoLeg ? self::trip($leg, $viewer) : null,
                'reason' => trim((string) $coupon->note),
                'by' => $coupon->user_id !== null ? (string) ($names[(int) $coupon->user_id] ?? '') : '',
                'on' => $coupon->created_at,
            ];
        }

        return $stories;
    }

    /**
     * One trip as the story tells it. The exact places follow the same rule
     * as every other screen ({@see TripDetailsLock}): a trip that was put back
     * and has no car and driver yet shows only its countries to the staff
     * that rule names.
     *
     * @return TripFacts
     */
    public static function trip(LimoLeg $leg, ?Authenticatable $viewer = null): array
    {
        $booking = $leg->legable instanceof LimoBooking ? $leg->legable : null;
        $hidden = TripDetailsLock::hides($leg, $viewer);
        $cancelled = $leg->status === LimoLeg::STATUS_CANCELLED;
        $outcome = $cancelled ? (string) ($leg->refund_outcome ?? LimoLeg::REFUND_NONE) : '';

        return [
            'leg_id' => (int) $leg->id,
            'reference' => (string) $leg->reference,
            'booking_id' => $booking !== null ? (int) $booking->id : null,
            'booking_reference' => (string) ($booking->reference ?? ''),
            'customer_id' => $booking?->customer_id !== null ? (int) $booking->customer_id : null,
            'customer' => (string) ($booking?->customer->name ?? ''),
            'when' => $leg->start_at,
            'from' => $hidden ? TripDetailsLock::place($leg->from_country) : trim((string) $leg->from_location),
            'to' => $hidden ? TripDetailsLock::place($leg->to_country) : trim((string) $leg->to_location),
            'price' => round((float) $leg->net_amount, 3),
            'status' => (string) $leg->status,
            'cancelled' => $cancelled,
            'cancelled_at' => $leg->cancelled_at,
            'reason' => trim((string) $leg->cancellation_reason),
            'outcome' => $outcome,
            // What went back to the customer (a refund, a coupon), or what was
            // kept from them when nothing did.
            'amount' => match ($outcome) {
                LimoLeg::REFUND_REFUNDED, LimoLeg::REFUND_COUPON => round((float) $leg->refund_amount, 3),
                LimoLeg::REFUND_FORFEITED => $leg->billedAmount(),
                default => 0.0,
            },
        ];
    }

    /**
     * "From → To", or the one place there is (a car by the hour has no
     * drop-off).
     *
     * @param  TripFacts  $trip
     */
    public static function route(array $trip): string
    {
        return implode(' → ', array_values(array_filter([$trip['from'], $trip['to']], static fn (string $place): bool => $place !== '')));
    }

    /**
     * What happened to the money when the trip was cancelled, in one line.
     *
     * `$given`: the coupon was GIVEN about this trip, not made by its
     * cancellation. Since 2026-12-30 such a coupon can carry any trip of its
     * customer (the trip number added on the Coupons page), so a trip that is
     * not cancelled may never have been: only its state is said. A trip put
     * back loses its cancellation date, so the two cannot be told apart.
     *
     * @param  TripFacts  $trip
     */
    public static function moneyLine(array $trip, bool $given = false): string
    {
        if (! $trip['cancelled']) {
            return $given
                ? (string) __('This trip is not cancelled. It is now: :status.', ['status' => __(ucfirst($trip['status']))])
                : (string) __('This trip was put back afterwards. It is now: :status.', ['status' => __(ucfirst($trip['status']))]);
        }

        $amount = ValueFormat::money($trip['amount']);

        return (string) match ($trip['outcome']) {
            LimoLeg::REFUND_REFUNDED => __('A refund of :amount is on record for this trip.', ['amount' => $amount]),
            LimoLeg::REFUND_COUPON => __(':amount paid for this trip was kept as a coupon.', ['amount' => $amount]),
            LimoLeg::REFUND_FORFEITED => __(':amount paid for this trip was kept: it was cancelled late.', ['amount' => $amount]),
            default => __('Nothing had been paid for this trip.'),
        };
    }

    /**
     * The first thing to read: what kind of coupon this is.
     *
     * @param  Story  $story
     */
    public static function headline(array $story): string
    {
        $trip = $story['trip_reference'];

        return (string) match ($story['kind']) {
            // A trip number added later may be a trip that was never cancelled.
            self::KIND_GIFT_TRIP => $story['trip'] !== null && ! $story['trip']['cancelled']
                ? __('Given by the owner, about trip :trip.', ['trip' => $trip])
                : __('Given by the owner, about cancelled trip :trip.', ['trip' => $trip]),
            self::KIND_GIFT => __('Given by the owner. No trip behind it.'),
            default => $trip !== ''
                ? __('Made when trip :trip was cancelled.', ['trip' => $trip])
                : __('Made when a trip was cancelled.'),
        };
    }

    /**
     * The story in one line, for a form with no room for more: what it is and
     * the reason written at the time.
     *
     * @param  Story  $story
     */
    public static function summary(array $story): string
    {
        $reason = $story['reason'] !== '' ? $story['reason'] : (string) ($story['trip']['reason'] ?? '');

        return self::headline($story) . ($reason !== '' ? ' ' . __('Reason: :reason', ['reason' => $reason]) : '');
    }

    /**
     * The customers of the bookings behind these trips, in one question.
     *
     * @param  EloquentCollection<int, LimoLeg>  $legs
     */
    public static function loadCustomers(EloquentCollection $legs): void
    {
        $bookings = new EloquentCollection();
        foreach ($legs as $leg) {
            if ($leg->legable instanceof LimoBooking) {
                $bookings->push($leg->legable);
            }
        }

        $bookings->loadMissing('customer:id,name');
    }
}
