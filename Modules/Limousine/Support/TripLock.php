<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoTripRun;

/**
 * Which trips staff can no longer change (the owner's rule, 2026-11-24).
 *
 *   Active     open, like a trip in the queue (the owner's call, 2026-12-17).
 *              A trip turns Active as soon as it is given a driver, often a
 *              day before it runs, and a chauffeur job stays Active for days:
 *              locking it stopped the office changing trips whose time had
 *              not finished. Only cancelling a trip the DRIVER has started is
 *              still kept for the owner and the Accountant.
 *   Completed  read-only: no edits, no cancel, no re-assigning, from two days
 *              after it was completed (GRACE_HOURS: one day from 2026-12-01,
 *              two days from 2026-12-10: completed at 8 am Monday, closed at
 *              8 am Wednesday).
 *              Until then it can be changed like a trip in the queue.
 *   Cancelled  read-only; restoring it is a correction.
 *
 * Payments stay open on every trip (money often arrives after it). Only the
 * owner and the Accountant may correct a locked trip, with a reason that is
 * logged. Each trip locks on its own: a booking's later trips stay editable.
 */
final class TripLock
{
    public const FULL = [LimoLeg::STATUS_COMPLETED, LimoLeg::STATUS_CANCELLED];

    /** How long a completed trip stays open to changes. */
    public const GRACE_HOURS = 48;

    /** The owner and the Accountant: the people who may correct a locked trip. */
    public static function mayCorrect(?Authenticatable $user): bool
    {
        return $user instanceof User && $user->canConfirmPayments();
    }

    /**
     * May this person edit this locked trip's details on the booking page:
     * the owner and the Accountant any locked trip, a person the owner named
     * (users.can_edit_closed_trips, Via on 2026-12-28) a CLOSED completed trip
     * only. A cancelled trip stays the owner's and the Accountant's: putting
     * one back is a correction of money, not an edit.
     */
    public static function mayEdit(LimoLeg $leg, ?Authenticatable $user): bool
    {
        return self::mayCorrect($user)
            || ($user instanceof User && $user->canEditClosedTrips() && $leg->status === LimoLeg::STATUS_COMPLETED);
    }

    /**
     * May this person change the booking's customer and passenger once a trip
     * has closed (they lock only because a trip was driven, see
     * BookingForm::lockedChanges).
     */
    public static function mayEditBooking(?Authenticatable $user): bool
    {
        return self::mayCorrect($user) || ($user instanceof User && $user->canEditClosedTrips());
    }

    /**
     * 'full' or null for one trip. ('partial' was an Active trip until
     * 2026-12-17; nothing returns it now, callers that test for it are inert.)
     */
    public static function of(LimoLeg $leg): ?string
    {
        return match (true) {
            self::inGrace($leg) => null,
            in_array($leg->status, self::FULL, true) => 'full',
            default => null,
        };
    }

    /**
     * When a completed trip closes, or null: not completed, or completed
     * before the time was recorded (closed already).
     */
    public static function closesAt(LimoLeg $leg): ?Carbon
    {
        return $leg->status === LimoLeg::STATUS_COMPLETED && $leg->completed_at !== null
            ? $leg->completed_at->copy()->addHours(self::GRACE_HOURS)
            : null;
    }

    /** A completed trip still inside its grace period. */
    public static function inGrace(LimoLeg $leg): bool
    {
        $closes = self::closesAt($leg);

        return $closes !== null && Carbon::now()->lt($closes);
    }

    /** Whether this person is stopped by this trip's lock right now. */
    public static function blocks(LimoLeg $leg, ?Authenticatable $user, bool $fullOnly = false): bool
    {
        $state = self::of($leg);

        return $state !== null && ($state === 'full' || ! $fullOnly) && ! self::mayCorrect($user);
    }

    /**
     * A trip of the booking that is closed (completed more than two days
     * ago): from then on the booking's customer and passenger are fixed. A
     * cancelled trip alone does not freeze the rest of the booking.
     */
    public static function bookingHasLock(LimoBooking $booking): bool
    {
        return $booking->legs()
            ->where('status', LimoLeg::STATUS_COMPLETED)
            ->where(static function ($q): void {
                $q->whereNull('completed_at')
                    ->orWhere('completed_at', '<=', Carbon::now()->subHours(self::GRACE_HOURS));
            })
            ->exists();
    }

    /** The driver has started this trip and not ended it: he is on the road with the customer. */
    public static function running(LimoLeg $leg): bool
    {
        return $leg->status === LimoLeg::STATUS_ACTIVE
            && LimoTripRun::query()->where('leg_id', $leg->id)->whereNotNull('started_at')->exists();
    }

    /** A trip a driver is on right now: the whole booking cannot be cancelled by staff. */
    public static function bookingHasActive(LimoBooking $booking): bool
    {
        return $booking->legs()->where('status', LimoLeg::STATUS_ACTIVE)->get()
            ->contains(static fn (LimoLeg $leg): bool => self::running($leg));
    }

    public static function message(LimoLeg $leg): string
    {
        return self::of($leg) === 'partial'
            ? (string) __('Trip :ref is active: its details are locked. Only the owner or the accountant can change them.', ['ref' => (string) $leg->reference])
            : (string) __('Trip :ref is :status: it is locked. Only the owner or the accountant can change it.', ['ref' => (string) $leg->reference, 'status' => __((string) $leg->status)]);
    }
}
