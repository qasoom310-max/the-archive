<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\Vehicle;

/**
 * Is a Rent Car Fares car free for given dates? (Rent Car Fares step 3.)
 *
 * OWNED cards: free when at least one linked company car (never an outside
 * car) can go out for the whole stay:
 *  - active, not in Maintenance, and its registration AND insurance valid up
 *    to the return day (stricter than Vehicle::scopeBookable(), which checks
 *    today only — a car whose papers lapse mid-hire is not offered);
 *  - no open rental order holding it on any of those days. "Open" is the
 *    module's own rule ({@see RentalOrder::overlappingOpenOrder()}): DRAFT and
 *    ACTIVE orders hold their car; closed and cancelled ones do not. Orders
 *    are dated by DAY, so the check is by day and inclusive — a car returned
 *    on the morning a new hire starts counts as busy that day. That is the
 *    cautious side: in REQUEST mode the team confirms anyway.
 *
 * ON-REQUEST cards: the company rents the car in when a request comes, so the
 * answer is always "on_request" — the team confirms with a supplier.
 *
 * Never says WHICH car is free: no plate, no fleet id leaves this class.
 */
final class FareAvailability
{
    public const AVAILABLE = 'available';

    public const UNAVAILABLE = 'unavailable';

    public const ON_REQUEST = 'on_request';

    /** How far ahead to look for the nearest free start when the dates asked are taken. */
    public const LOOK_AHEAD_DAYS = 30;

    /**
     * @return array{status: string, next_available_pickup: string|null}
     */
    public function check(FareCar $car, CarbonInterface $pickup, CarbonInterface $return): array
    {
        if ($car->sourcing === FareCar::SOURCING_ON_REQUEST) {
            return ['status' => self::ON_REQUEST, 'next_available_pickup' => null];
        }

        $pickup = CarbonImmutable::instance($pickup)->setTimezone(FarePriceCalculator::TIMEZONE);
        $return = CarbonImmutable::instance($return)->setTimezone(FarePriceCalculator::TIMEZONE);

        // Two queries in all: the candidate cars, then every open order that
        // holds any of them over the asked dates plus the look-ahead. The
        // 30-day scan runs in memory.
        $vehicles = $car->vehicles()->owned()
            ->where('rental_vehicles.active', true)
            ->where('rental_vehicles.status', '!=', Vehicle::STATUS_MAINTENANCE)
            ->whereNotNull('rental_vehicles.registration_expiry')
            ->whereNotNull('rental_vehicles.insurance_expiry')
            ->get(['rental_vehicles.id', 'rental_vehicles.registration_expiry', 'rental_vehicles.insurance_expiry']);
        if ($vehicles->isEmpty()) {
            return ['status' => self::UNAVAILABLE, 'next_available_pickup' => null];
        }

        $firstDay = $pickup->startOfDay();
        $lastDay = $return->startOfDay()->addDays(self::LOOK_AHEAD_DAYS);
        // The same rule as RentalOrder::overlappingOpenOrder(): DRAFT and
        // ACTIVE orders hold their car; ranges overlap when each starts on or
        // before the other ends (by day, inclusive).
        $holds = RentalOrder::query()
            ->whereIn('vehicle_id', $vehicles->pluck('id'))
            ->whereIn('state', [RentalOrder::STATE_DRAFT, RentalOrder::STATE_ACTIVE])
            ->whereNotNull('start_date')->whereNotNull('end_date')
            ->whereDate('start_date', '<=', $lastDay->toDateString())
            ->whereDate('end_date', '>=', $firstDay->toDateString())
            ->get(['vehicle_id', 'start_date', 'end_date'])
            ->groupBy('vehicle_id');

        $free = function (int $shift) use ($vehicles, $holds, $pickup, $return): bool {
            $start = $pickup->addDays($shift)->toDateString();
            $end = $return->addDays($shift)->toDateString();
            foreach ($vehicles as $vehicle) {
                if ($vehicle->registration_expiry->toDateString() < $end || $vehicle->insurance_expiry->toDateString() < $end) {
                    continue;
                }
                $busy = false;
                foreach ($holds->get($vehicle->id, collect()) as $order) {
                    if ($order->start_date->toDateString() <= $end && $order->end_date->toDateString() >= $start) {
                        $busy = true;
                        break;
                    }
                }
                if (! $busy) {
                    return true;
                }
            }

            return false;
        };

        if ($free(0)) {
            return ['status' => self::AVAILABLE, 'next_available_pickup' => null];
        }
        for ($shift = 1; $shift <= self::LOOK_AHEAD_DAYS; $shift++) {
            if ($free($shift)) {
                return ['status' => self::UNAVAILABLE, 'next_available_pickup' => $pickup->addDays($shift)->toIso8601String()];
            }
        }

        return ['status' => self::UNAVAILABLE, 'next_available_pickup' => null];
    }
}
