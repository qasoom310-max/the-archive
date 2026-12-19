<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use App\Erp\Reports\MonthlyMoneyMoved;
use Illuminate\Support\Carbon;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;

/**
 * "The business kept last week", the second answer on the owner's "Your
 * money" page: what the trips of the last full week (Sunday to Saturday)
 * brought, less what that work cost.
 *
 *     trips done                   the price of the trips driven, paid or not,
 *                                  before VAT
 *   - other companies' cars        what we pay them for those trips
 *   - outside drivers              pay per trip, and the commission of the
 *                                  people who brought those jobs
 *   - fuel, tolls and small bills  the bills and garage jobs dated in the week
 *   - salaries, one week           a month of salaries x 12 / 52
 *   - monthly bills, one week      rent, car payments, insurance and the
 *                                  like, x 12 / 52
 *   = the business kept
 *
 * It is not "Yours to spend": a trip counts in the week it was driven, paid
 * or not, and nothing here looks at the bank. The same rules keep it honest:
 *
 *  1. Every kind of cost is always a row. A row whose book has never been
 *     used is "not counted yet", never zero, and while one row is not counted
 *     there is no figure: only what is left before the missing rows, named
 *     as exactly that.
 *  2. A trip that names somebody and carries no amount counts at the usual
 *     amount ({@see TripCost}), and the figure then reads "about".
 *  3. Each cost is counted once. A bill filed under a type that has a row of
 *     its own (driver pay, commission, salaries, rent, insurance) is left out
 *     of the small bills, and the page says how much was left out.
 *
 * The class returns keys and numbers only; every word lives in the page.
 * Money is added up in thousandths of a dinar.
 *
 * @phpstan-type KeptRow array{key: string, fils: int|null, state: string, about: bool}
 * @phpstan-type Kept array{
 *   from: Carbon,
 *   to: Carbon,
 *   trips: int,
 *   income: int,
 *   rows: list<KeptRow>,
 *   counted: int,
 *   of: int,
 *   known: bool,
 *   about: bool,
 *   kept: int|null,
 *   before: int,
 *   companies: array{trips: int, guessed: int, unknown: int},
 *   drivers: array{driver_fils: int, agent_fils: int, guessed: int, unknown: int, agent_unknown: int},
 *   bills: array{book: int, garage: int, left_out: int},
 *   month: array{salaries: int|null, bills: int|null},
 *   rental: bool
 * }
 */
final class KeptLastWeek
{
    public const COUNTED = 'counted';

    public const NOT_COUNTED = 'not_counted';

    public const FAILED = 'failed';

    /** Bill types with a row of their own here: left out of the small bills. */
    public const OWN_ROW = ['driver_pay', LimoExpense::CATEGORY_COMMISSION, 'salaries', 'rent', 'insurance'];

    public function __construct(private readonly MonthlyMoneyMoved $moved) {}

    /**
     * @return Kept
     */
    public function read(?Carbon $now = null): array
    {
        $now ??= Carbon::now();

        // The last full week, Sunday to Saturday.
        $from = $now->copy()->startOfWeek(Carbon::SUNDAY)->subWeek();
        $to = $from->copy()->addDays(6)->endOfDay();

        $legs = LimoLeg::query()
            ->where('legable_type', LimoBooking::class)
            ->where('status', '!=', LimoLeg::STATUS_CANCELLED)
            ->where('start_at', '>=', $from)
            ->where('start_at', '<=', $to)
            ->get(['id', 'start_at', 'car_id', 'outside_company', 'outside_cost', 'outside_cost_answer', 'their_driver', 'driver_id', 'driver_payment', 'driver_pay_answer', 'agent_id', 'agent_commission', 'agent_paid_at', 'net_amount', 'vat']);

        $drivers = $legs->isEmpty()
            ? collect()
            : LimoDriver::query()->whereKey($legs->pluck('driver_id')->filter()->unique()->all())->get(['id', 'pay_type', 'commission_amount'])->keyBy('id');
        $usual = UsualTripCosts::read($now);

        $income = 0;
        $companyFils = 0;
        $companies = ['trips' => 0, 'guessed' => 0, 'unknown' => 0];
        $outside = ['driver_fils' => 0, 'agent_fils' => 0, 'guessed' => 0, 'unknown' => 0, 'agent_unknown' => 0];

        foreach ($legs as $leg) {
            // VAT is collected for the government: it was never the business's.
            $income += max(0, MoneyOwed::fils($leg->net_amount) - max(0, MoneyOwed::fils($leg->vat)));

            $driver = $leg->driver_id !== null ? $drivers->get($leg->driver_id) : null;
            $cost = TripCost::of($leg, $driver instanceof LimoDriver ? $driver : null, $usual);

            $companies['trips'] += $leg->hasOutsideCar() ? 1 : 0;
            $companyFils += $cost['company'];
            $companies['guessed'] += $cost['company_state'] === TripCost::GUESSED ? 1 : 0;
            $companies['unknown'] += $cost['company_state'] === TripCost::UNKNOWN ? 1 : 0;

            // A commission counts whether or not it was handed over yet: it is a cost of the trip.
            $outside['driver_fils'] += $cost['driver'];
            $outside['agent_fils'] += $cost['agent'];
            $outside['guessed'] += $cost['driver_state'] === TripCost::GUESSED ? 1 : 0;
            $outside['unknown'] += $cost['driver_state'] === TripCost::UNKNOWN ? 1 : 0;
            $outside['agent_unknown'] += $cost['agent_state'] === TripCost::UNKNOWN ? 1 : 0;
        }

        $rows = [
            [
                'key' => 'companies',
                'fils' => $companyFils,
                'state' => self::COUNTED,
                'about' => $companies['guessed'] > 0 || $companies['unknown'] > 0,
            ],
            [
                'key' => 'drivers',
                'fils' => $outside['driver_fils'] + $outside['agent_fils'],
                'state' => self::COUNTED,
                'about' => $outside['guessed'] > 0 || $outside['unknown'] > 0 || $outside['agent_unknown'] > 0,
            ],
        ];

        // Fuel, tolls and small bills.
        $read = $this->moved->costsBetween($from->toDateString(), $to->toDateString());
        $leftOut = 0;
        foreach ($read['bills']['types'] as $type) {
            if (in_array($type['key'], self::OWN_ROW, true)) {
                $leftOut += MoneyOwed::fils($type['amount']);
            }
        }
        $book = $read['bills']['amount'] !== null ? max(0, MoneyOwed::fils($read['bills']['amount']) - $leftOut) : null;
        $garage = $read['maintenance'] !== null ? max(0, MoneyOwed::fils($read['maintenance'])) : null;
        $rows[] = [
            'key' => 'bills',
            // Neither book ever used: nobody writes these costs down here.
            'fils' => $book === null && $garage === null ? null : ($book ?? 0) + ($garage ?? 0),
            'state' => $book === null && $garage === null ? self::NOT_COUNTED : self::COUNTED,
            'about' => false,
        ];

        // One week's share of a month: x 12 / 52, rounded up (a cost).
        $month = $this->moved->usualMonth($from->format('Y-m'));
        $week = static fn (int $fils): int => (int) ceil($fils * 12 / 52);

        // Salaries are known from Payroll, or from a monthly bill of that
        // kind; from both, both are counted and "Yours to spend" says so.
        $payroll = $month['salaries'];
        $salaryBills = MoneyOwed::fils($month['bills']['salaries']);
        $salaries = null;
        $salariesState = self::NOT_COUNTED;
        if ($payroll['state'] === MonthlyMoneyMoved::FAILED) {
            $salariesState = self::FAILED;
        } elseif ($payroll['state'] === MonthlyMoneyMoved::COUNTED && $payroll['amount'] !== null) {
            $salaries = MoneyOwed::fils($payroll['amount']) + $salaryBills;
            $salariesState = self::COUNTED;
        } elseif ($salaryBills > 0) {
            $salaries = $salaryBills;
            $salariesState = self::COUNTED;
        }
        $rows[] = ['key' => 'salaries', 'fils' => $salaries !== null ? $week($salaries) : null, 'state' => $salariesState, 'about' => false];

        // Every other monthly bill.
        $bills = $month['bills']['state'] === MonthlyMoneyMoved::COUNTED && $month['bills']['amount'] !== null
            ? max(0, MoneyOwed::fils($month['bills']['amount']) - $salaryBills)
            : null;
        $rows[] = ['key' => 'monthly', 'fils' => $bills !== null ? $week($bills) : null, 'state' => $bills !== null ? self::COUNTED : self::NOT_COUNTED, 'about' => false];

        $counted = 0;
        $costs = 0;
        $about = false;
        foreach ($rows as $row) {
            if ($row['state'] === self::COUNTED && $row['fils'] !== null) {
                $counted++;
                $costs += $row['fils'];
                $about = $about || $row['about'];
            }
        }
        $known = $counted === count($rows);

        return [
            'from' => $from,
            'to' => $to,
            'trips' => $legs->count(),
            'income' => $income,
            'rows' => $rows,
            'counted' => $counted,
            'of' => count($rows),
            'known' => $known,
            'about' => $about,
            // Below zero when the week lost money: the page says so in words.
            'kept' => $known ? $income - $costs : null,
            // What is left before the rows not counted yet. Too high to go by.
            'before' => $income - $costs,
            'companies' => $companies,
            'drivers' => $outside,
            'bills' => ['book' => $book ?? 0, 'garage' => $garage ?? 0, 'left_out' => $leftOut],
            'month' => ['salaries' => $salaries, 'bills' => $bills],
            'rental' => $this->moved->sections()['rental'],
        ];
    }
}
