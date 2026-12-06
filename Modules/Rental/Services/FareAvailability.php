<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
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

        $vehicleIds = $car->vehicles()->owned()->pluck('rental_vehicles.id')->all();
        if ($vehicleIds === []) {
            return ['status' => self::UNAVAILABLE, 'next_available_pickup' => null];
        }

        if ($this->freeFor($vehicleIds, $pickup, $return)) {
            return ['status' => self::AVAILABLE, 'next_available_pickup' => null];
        }

        for ($shift = 1; $shift <= self::LOOK_AHEAD_DAYS; $shift++) {
            if ($this->freeFor($vehicleIds, $pickup->addDays($shift), $return->addDays($shift))) {
                return ['status' => self::UNAVAILABLE, 'next_available_pickup' => $pickup->addDays($shift)->toIso8601String()];
            }
        }

        return ['status' => self::UNAVAILABLE, 'next_available_pickup' => null];
    }

    /** @param  list<int>  $vehicleIds */
    private function freeFor(array $vehicleIds, CarbonImmutable $pickup, CarbonImmutable $return): bool
    {
        $start = $pickup->startOfDay();
        $end = $return->startOfDay();

        $candidates = Vehicle::query()->whereIn('id', $vehicleIds)->owned()
            ->where('active', true)
            ->where('status', '!=', Vehicle::STATUS_MAINTENANCE)
            ->whereNotNull('registration_expiry')->whereNotNull('insurance_expiry')
            ->whereDate('registration_expiry', '>=', $end->toDateString())
            ->whereDate('insurance_expiry', '>=', $end->toDateString())
            ->pluck('id');

        foreach ($candidates as $id) {
            if (RentalOrder::overlappingOpenOrder((int) $id, Carbon::parse($start->toDateString()), Carbon::parse($end->toDateString())) === null) {
                return true;
            }
        }

        return false;
    }
}
