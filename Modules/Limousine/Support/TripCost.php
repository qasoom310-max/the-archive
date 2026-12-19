<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;

/**
 * What one booking trip costs us beyond our own cars and salaried drivers:
 * the other company's car, the driver's pay for the trip, and the commission
 * of the person who brought the job.
 *
 * One place decides it, so the trips ahead ("Yours to spend") and the trips
 * of last week ("The business kept") are never read two ways. Each part is in
 * one of four states:
 *
 *  - `typed`: an amount is on the trip;
 *  - `guessed`: somebody is named and no amount is typed, so the usual amount
 *    stands in ({@see UsualTripCosts});
 *  - `unknown`: the same, with nothing to learn a usual amount from. It is
 *    not zero: the caller says so;
 *  - `none`: nothing is owed for it.
 *
 * Amounts are thousandths of a dinar.
 *
 * @phpstan-import-type Usual from UsualTripCosts
 * @phpstan-type Cost array{company: int, company_state: string, driver: int, driver_state: string, agent: int, agent_state: string, no_car: bool, no_driver: bool}
 */
final class TripCost
{
    public const NONE = 'none';

    public const TYPED = 'typed';

    public const GUESSED = 'guessed';

    public const UNKNOWN = 'unknown';

    /**
     * @param  LimoDriver|null  $driver  the trip's driver, when one is named and still on file
     * @param  Usual  $usual
     * @return Cost
     */
    public static function of(LimoLeg $leg, ?LimoDriver $driver, array $usual): array
    {
        $pay = $leg->driver_id !== null ? MoneyOwed::fils($leg->driver_payment) : 0;

        // The car.
        $company = 0;
        $companyState = self::NONE;
        $noCar = false;
        if ($leg->hasOutsideCar()) {
            $cost = MoneyOwed::fils($leg->outside_cost);
            if ($cost > 0) {
                $company = $cost;
                $companyState = self::TYPED;
            } elseif ($leg->outside_cost_answer !== LimoLeg::PAY_NOTHING && ! ($leg->outside_cost_answer === null && $pay > 0)) {
                // Their car and no amount for it. (On a trip never asked, an
                // amount typed for the driver is that cost: Money to pay
                // reads it the same way.)
                if ($usual['company_cost'] !== null) {
                    $company = MoneyOwed::fils($usual['company_cost']);
                    $companyState = self::GUESSED;
                } else {
                    $companyState = self::UNKNOWN;
                }
            }
        } elseif ($leg->car_id === null) {
            $noCar = true;
        }

        // The driver.
        $driverFils = 0;
        $driverState = self::NONE;
        $noDriver = false;
        if ($leg->driver_id !== null) {
            $perTrip = $driver instanceof LimoDriver && $driver->pay_type === LimoDriver::PAY_TYPE_COMMISSION;
            if ($pay > 0) {
                $driverFils = $pay;
                $driverState = self::TYPED;
            } elseif ($leg->driver_payment === null && $leg->driver_pay_answer !== LimoLeg::PAY_NOTHING
                && ($perTrip || $leg->driver_pay_answer === LimoLeg::PAY_NOT_AGREED)) {
                // The amount on the driver's own record first, then the usual one.
                $own = $driver instanceof LimoDriver ? (float) ($driver->commission_amount ?? 0) : 0.0;
                $each = $own > 0 ? $own : $usual['driver_cost'];
                if ($each !== null) {
                    $driverFils = MoneyOwed::fils($each);
                    $driverState = self::GUESSED;
                } else {
                    $driverState = self::UNKNOWN;
                }
            }
        } elseif (! ($leg->hasOutsideCar() && $leg->their_driver === true)) {
            // Nobody drives it yet. (Their car with their own driver needs none of ours.)
            $noDriver = true;
        }

        // The person who brought the job. No usual amount stands in here:
        // most jobs carry no commission at all.
        $agent = 0;
        $agentState = self::NONE;
        if ($leg->agent_id !== null) {
            $commission = MoneyOwed::fils($leg->agent_commission);
            if ($commission > 0) {
                $agent = $commission;
                $agentState = self::TYPED;
            } elseif ($leg->agent_commission === null && $leg->agent_paid_at === null) {
                $agentState = self::UNKNOWN;
            }
        }

        return [
            'company' => $company,
            'company_state' => $companyState,
            'driver' => $driverFils,
            'driver_state' => $driverState,
            'agent' => $agent,
            'agent_state' => $agentState,
            'no_car' => $noCar,
            'no_driver' => $noDriver,
        ];
    }
}
