<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Money\Currencies;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoTripAddition;
use Modules\Rental\Models\Vehicle;

/**
 * What the customer took after their trip ended: a new leg, extra time, an
 * extra from the price list, or anything else (the owner's rule, 2026-12-10).
 *
 * A finished trip locks a day after it ends ({@see \Modules\Limousine\Support\TripLock}),
 * so operations could no longer put on the bill what the customer had already
 * used. Here they can, within ADD_DAYS of the trip ending (the owner: any
 * time). The charge goes on the bill at once:
 *
 *   - extra time / an extra / other: a line among the trip's extras, so the
 *     invoice, the bill PDF and the booking form all show it;
 *   - a new leg: a real trip of its own on the same booking, already
 *     completed, so the car, the driver and the driver's pay count it.
 *
 * Customer service then marks it seen. That is for their knowledge only: it
 * never holds the charge back. Nothing is emailed to the customer by itself;
 * customer service sends the updated invoice when they have spoken to them.
 */
final class TripAdditions
{
    /** How long after a trip ends the team may still add to it. The owner: no limit. */
    public const ADD_DAYS = 30;

    /** The most one addition may charge, a guard against a slipped key. */
    public const MAX_AMOUNT = 100000.0;

    public function __construct(private readonly ActivityLogger $log) {}

    /**
     * When the trip ended, for the 30 days: its completion, else its pick-up.
     * A trip that was itself added after another counts from that one, or
     * adding a leg would start a fresh 30 days every time.
     */
    public static function endedAt(LimoLeg $leg): ?Carbon
    {
        for ($hop = 0; $hop < 20; $hop++) {
            $from = LimoTripAddition::query()->where('new_leg_id', $leg->id)->value('leg_id');
            $source = $from !== null ? LimoLeg::query()->find((int) $from) : null;
            if ($source === null) {
                break;
            }
            $leg = $source;
        }

        return $leg->completed_at ?? $leg->start_at;
    }

    /** Whether things can be added to this trip at all (it is a finished trip of a booking). */
    public static function isAddable(LimoLeg $leg): bool
    {
        return $leg->status === LimoLeg::STATUS_COMPLETED
            && in_array($leg->legable_type, [LimoBooking::class, (new LimoBooking())->getMorphClass()], true);
    }

    /** Null when this person may add to the trip now, else the reason why not. */
    public static function refusal(LimoLeg $leg, ?User $user): ?string
    {
        if (! self::isAddable($leg)) {
            return (string) __('Only a completed trip can have things added after it.');
        }
        if ($user === null) {
            return (string) __('Sign in first.');
        }
        if ($user->isSuperAdmin()) {
            return null;
        }

        $ended = self::endedAt($leg);
        if ($ended !== null && $ended->lt(Carbon::now()->subDays(self::ADD_DAYS))) {
            return (string) __('Trip :ref ended more than :days days ago. Only the owner can add to it now.', [
                'ref' => (string) $leg->reference,
                'days' => self::ADD_DAYS,
            ]);
        }

        return null;
    }

    /**
     * Extra time, an extra or anything else, put on the trip's bill.
     *
     * @param  array{kind: string, description: string, quantity: float, amount: float, driver_extra: float|null, extra_id: int|null, note: string|null}  $data
     */
    public function addCharge(LimoLeg $leg, array $data, User $user): LimoTripAddition
    {
        return DB::transaction(function () use ($leg, $data, $user): LimoTripAddition {
            $leg = LimoLeg::query()->lockForUpdate()->findOrFail($leg->id);
            $this->guard($leg, $user);
            $booking = $this->bookingOf($leg);
            $amount = round($data['amount'], 3);

            $addition = LimoTripAddition::query()->create([
                'booking_id' => $booking->id,
                'leg_id' => $leg->id,
                'kind' => $data['kind'],
                'description' => mb_substr($data['description'], 0, 200),
                'quantity' => $data['quantity'],
                'amount' => $amount,
                'driver_extra' => $data['driver_extra'] !== null && $data['driver_extra'] > 0 ? round($data['driver_extra'], 3) : null,
                'note' => $data['note'],
                'added_by_id' => $user->id,
                'added_by' => (string) $user->name,
            ]);

            // On the bill as one line among the trip's extras, at the total
            // charged (a count of one), so the bill reads what was agreed.
            $extras = array_values(array_filter((array) ($leg->extras ?? []), 'is_array'));
            $extras[] = [
                'extra_id' => $data['extra_id'],
                'name' => mb_substr($data['description'], 0, 100),
                'price' => $amount,
                'qty' => 1,
                'addition_id' => $addition->id,
            ];
            $leg->extras = $extras;
            $leg->extras_total = LimoLeg::extrasTotalFor($extras);
            $leg->net_amount = round((float) $leg->net_amount + $amount, 3);
            // A trip sold at a final deal costs exactly the deal: the deal
            // grows with it, or the next save would read the extra as discount.
            if ($leg->final_amount !== null) {
                $leg->final_amount = round((float) $leg->final_amount + $amount, 3);
            }
            if ($addition->driver_extra !== null) {
                $leg->driver_payment = round((float) ($leg->driver_payment ?? 0) + $addition->driver_extra, 3);
                // "Nothing to pay" was the answer when the trip was given out;
                // with this extra there is something to pay, so it no longer is.
                if ($leg->driver_payment > 0 && $leg->driver_pay_answer === LimoLeg::PAY_NOTHING) {
                    $leg->driver_pay_answer = LimoLeg::PAY_AMOUNT;
                }
            }
            $leg->save();

            $this->reprice($booking);
            $this->log->logFor($booking, 'trip_addition', 'Added after trip ' . (string) $leg->reference . ' by ' . (string) $user->name
                . ': ' . $addition->description . ', ' . Currencies::format($amount)
                . ($addition->driver_extra !== null ? ' (driver +' . Currencies::format($addition->driver_extra) . ')' : '')
                . ($addition->note !== null ? '. Note: ' . $addition->note : ''), $user);

            return $addition;
        });
    }

    /**
     * A new leg the customer took after the trip: its own trip on the same
     * booking, already completed.
     *
     * The price is the total for the leg. A booking for two cars prices
     * every trip times two whenever it is saved, so the leg is stored the
     * same way: the rate per car (rounded up) with the agreed total as its
     * final deal, which the booking form keeps.
     *
     * @param  array{service_type: string, from: string, to: string|null, start_at: Carbon, hours: float|null, car_id: int|null, driver_id: int|null, car_details: string, amount: float, driver_payment: float|null, note: string|null}  $data
     */
    public function addLeg(LimoLeg $after, array $data, User $user): LimoTripAddition
    {
        return DB::transaction(function () use ($after, $data, $user): LimoTripAddition {
            $after = LimoLeg::query()->lockForUpdate()->findOrFail($after->id);
            $this->guard($after, $user);
            $booking = $this->bookingOf($after);
            $amount = round($data['amount'], 3);
            $units = max(1, (int) $booking->num_cars);
            $rate = ceil($amount / $units * 1000 - 1e-6) / 1000;
            $gross = LimoLeg::grossFor(LimoLeg::BASIS_TRIP, $rate, null, 1, $units);
            $chauffeur = $data['service_type'] === LimoLeg::TYPE_CHAUFFEUR;
            $car = $data['car_id'] !== null ? Vehicle::query()->find($data['car_id']) : null;
            $driver = $data['driver_id'] !== null ? LimoDriver::query()->find($data['driver_id']) : null;

            $leg = new LimoLeg();
            $leg->fill([
                'legable_type' => $after->legable_type,
                'legable_id' => $after->legable_id,
                'sequence' => (int) $booking->legs()->max('sequence') + 1,
                'status' => LimoLeg::STATUS_COMPLETED,
                'service_type' => $chauffeur ? LimoLeg::TYPE_CHAUFFEUR : LimoLeg::TYPE_TRANSFER,
                'from_location' => mb_substr($data['from'], 0, 255),
                // It usually starts where the trip ended.
                'from_country' => $after->to_country ?? $after->from_country,
                'to_location' => $chauffeur || $data['to'] === null ? null : mb_substr($data['to'], 0, 255),
                'to_country' => $chauffeur ? null : ($after->to_country ?? $after->from_country),
                'start_at' => $data['start_at'],
                'hours' => $chauffeur ? $data['hours'] : null,
                'days' => 1,
                'units' => $units,
                'vehicle_details' => mb_substr($data['car_details'], 0, 255),
                'rate' => $rate,
                'rate_basis' => LimoLeg::BASIS_TRIP,
                'line_total' => $gross,
                'discount' => LimoLeg::discountForFinal($gross, 0.0, 0.0, $amount),
                'net_amount' => $amount,
                'final_amount' => $amount,
                'notes' => $data['note'],
            ]);
            $leg->car_id = $car?->id;
            $leg->vehicle = $car?->displayName();
            $leg->driver_id = $driver?->id;
            $leg->driver = $driver?->displayName();
            $leg->driver_payment = $driver !== null && $data['driver_payment'] !== null && $data['driver_payment'] > 0
                ? round($data['driver_payment'], 3) : null;
            // An amount given here is the answer; none leaves it unasked.
            $leg->driver_pay_answer = $leg->driver_payment !== null ? LimoLeg::PAY_AMOUNT : null;
            // Open to a fix for a day, like any trip just completed.
            $leg->completed_at = Carbon::now();
            $leg->save();
            $leg->refresh();

            $route = $chauffeur
                ? 'Chauffeur ' . rtrim(rtrim(number_format((float) $data['hours'], 2), '0'), '.') . ' h from ' . $data['from']
                : $data['from'] . ' → ' . (string) $data['to'];
            $addition = LimoTripAddition::query()->create([
                'booking_id' => $booking->id,
                'leg_id' => $after->id,
                'kind' => LimoTripAddition::KIND_LEG,
                'description' => mb_substr('New trip ' . (string) $leg->reference . ': ' . $route, 0, 200),
                'quantity' => 1,
                'amount' => $amount,
                'driver_extra' => $leg->driver_payment,
                'new_leg_id' => $leg->id,
                'note' => $data['note'],
                'added_by_id' => $user->id,
                'added_by' => (string) $user->name,
            ]);

            $this->reprice($booking);
            $booking->syncStatusFromLegs();
            $this->log->logFor($booking, 'trip_addition', 'New trip ' . (string) $leg->reference . ' added after trip ' . (string) $after->reference
                . ' by ' . (string) $user->name . ': ' . $route . ', ' . Currencies::format($amount)
                . ($data['note'] !== null ? '. Note: ' . $data['note'] : ''), $user);

            return $addition;
        });
    }

    /** Customer service has seen it. For knowledge only: the charge already stands. */
    public function markSeen(LimoTripAddition $addition, User $user): void
    {
        if ($addition->seen_at !== null) {
            return;
        }

        $addition->forceFill([
            'seen_at' => Carbon::now(),
            'seen_by_id' => $user->id,
            'seen_by' => (string) $user->name,
        ])->save();

        $booking = LimoBooking::query()->find($addition->booking_id);
        if ($booking !== null) {
            $this->log->logFor($booking, 'trip_addition_seen', 'Seen by ' . (string) $user->name . ': ' . $addition->description, $user);
        }
    }

    /** The fare follows the trips; the invoice and the paid flag follow the fare. */
    private function reprice(LimoBooking $booking): void
    {
        $booking->recalcTotal();
        $booking->save();
        $booking->syncPaymentFromAdvance();
        $booking->syncInvoice();
    }

    /** The rules hold here too, not only on the page that calls this. */
    private function guard(LimoLeg $leg, User $user): void
    {
        $refusal = self::refusal($leg, $user);
        if ($refusal !== null) {
            throw ValidationException::withMessages(['amount' => $refusal]);
        }
    }

    private function bookingOf(LimoLeg $leg): LimoBooking
    {
        return LimoBooking::query()->findOrFail($leg->legable_id);
    }
}
