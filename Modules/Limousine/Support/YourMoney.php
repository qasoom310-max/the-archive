<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use App\Erp\Reports\MonthlyMoneyMoved;
use App\Models\Expense;
use App\Models\ExpensePayment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPettyTopup;
use Modules\Limousine\Models\LimoSafetyMoney;

/**
 * The owner's "Your money" page: what may be taken out of the business today.
 *
 *     in the bank                  typed today, less what was paid since
 *   - people are waiting           the Money to pay total
 *   - put aside for bills          this month's bills and salaries not paid,
 *                                  next month's bills due within 14 days, VAT,
 *                                  one usual week of petty cash, customers'
 *                                  deposits
 *   - put aside for trips ahead    what the trips of the next 14 days cost us
 *   - safety money                 an amount the owner set
 *   = yours to spend
 *
 * Three rules shape it:
 *
 *  1. A cost the system does not know is never counted as zero. While the
 *     bank amount is not typed today, "Start clean" has names left, or the
 *     monthly bills or the salaries are not in the system, there is no
 *     figure: the page says "Not known yet" and what is missing.
 *  2. Money that is owed but has no amount typed is counted at the usual
 *     amount ({@see UsualTripCosts}), and the figure then reads "about".
 *  3. Every doubt falls on the careful side. A payment saved after the bank
 *     amount was typed is taken off it ({@see BankToday}), so paying somebody
 *     never makes the figure grow. What may be spent is rounded down to
 *     whole dinars.
 *
 * Each line comes from the class its own page uses (Money to pay, Profit &
 * Expenses), so two pages never show two totals. The class returns keys and
 * numbers only; every word the owner reads lives in the page.
 *
 * Money is added up in thousandths of a dinar (whole numbers), not floats.
 *
 * @phpstan-import-type Bank from BankToday
 * @phpstan-import-type Usual from UsualTripCosts
 * @phpstan-type Part array{key: string, fils: int|null, state: string}
 * @phpstan-type Waiting array{fils: int, names: int, pending: int, pending_fils: int, blocked_trips: int, blocked_fils: int, blocked_unknown: int, all: int}
 * @phpstan-type Aside array{fils: int, parts: list<Part>, bills_unknown: bool, salaries_unknown: bool, salaries_twice: bool, failed: list<string>}
 * @phpstan-type Ahead array{fils: int, days: int, trips: int, typed_fils: int, typed_trips: int, guessed_fils: int, guessed_trips: int, unknown_trips: int, no_car: int, no_car_fils: int|null, no_car_each: float|null, no_driver: int, no_driver_fils: int|null, no_driver_each: float|null}
 * @phpstan-type Safety array{fils: int, set: bool, at: Carbon|null}
 * @phpstan-type Picture array{bank: Bank|null, bank_today: bool, waiting: Waiting, aside: Aside, ahead: Ahead, safety: Safety, missing: list<string>, about: bool, state: string, spend: int|null, short: int, so_far: int|null}
 */
final class YourMoney
{
    /** Trips this far ahead are put aside for. */
    public const DAYS_AHEAD = 14;

    /** A bill of next month is put aside once its day is this close. */
    public const BILL_DAYS_AHEAD = 14;

    /** The usual week of petty cash is read from this many weeks. */
    public const PETTY_WEEKS = 8;

    /** A safety amount past this is a slip of the finger. */
    public const MAX_SAFETY = 99999999.999;

    // What can be missing.
    public const MISSING_BANK = 'bank';

    public const MISSING_START_CLEAN = 'start_clean';

    public const MISSING_BILLS = 'bills';

    public const MISSING_SALARIES = 'salaries';

    public const MISSING_FAILED = 'failed';

    // What the page says.
    public const UNKNOWN = 'unknown';

    /** Something is left after everything: it may be spent. */
    public const CAN_SPEND = 'can_spend';

    /** Everything to pay is covered, and nothing is left above the safety money. */
    public const NOTHING_FREE = 'nothing_free';

    /** The people waiting can be paid, but bills or trips ahead are not covered. */
    public const NOT_COVERED = 'not_covered';

    /** The bank does not hold enough for the people already waiting. */
    public const CANNOT_PAY = 'cannot_pay';

    // The state of one line.
    public const COUNTED = 'counted';

    public const NOT_COUNTED = 'not_counted';

    public const FAILED = 'failed';

    public function __construct(
        private readonly MoneyOwed $money,
        private readonly StartClean $startClean,
        private readonly MonthlyMoneyMoved $moved,
    ) {}

    /**
     * False until the module's migrations have run (a deploy copies the code
     * first), so the page answers "not found" meanwhile instead of breaking.
     */
    public static function tablesReady(): bool
    {
        return PayList::tablesReady() && Schema::hasTable('limo_safety_money');
    }

    /**
     * The whole page, worked out from the books as they stand now.
     *
     * @return Picture
     */
    public function picture(?Carbon $now = null): array
    {
        $now ??= Carbon::now();

        $bank = BankToday::read($now);
        $bankToday = $bank !== null && $bank['today'];

        $usual = UsualTripCosts::read($now);
        $waiting = $this->waiting($now, $usual);
        $aside = $this->aside($now);
        $ahead = $this->ahead($now, $usual);
        $safety = $this->safety();

        $missing = [];
        if (! $bankToday) {
            $missing[] = self::MISSING_BANK;
        }
        if ($waiting['pending'] > 0) {
            $missing[] = self::MISSING_START_CLEAN;
        }
        if ($aside['bills_unknown']) {
            $missing[] = self::MISSING_BILLS;
        } elseif ($aside['salaries_unknown']) {
            $missing[] = self::MISSING_SALARIES;
        }
        if ($aside['failed'] !== []) {
            $missing[] = self::MISSING_FAILED;
        }

        $state = self::UNKNOWN;
        $spend = null;
        $short = 0;
        $soFar = null;

        if ($bank !== null && $bank['today']) {
            $inBank = MoneyOwed::fils($bank['now']);
            // What is left once everything to pay is covered, before the safety money.
            $covered = $inBank - $waiting['all'] - $aside['fils'] - $ahead['fils'];
            $free = $covered - $safety['fils'];

            if ($missing === []) {
                if ($inBank < $waiting['all']) {
                    $state = self::CANNOT_PAY;
                    $short = $waiting['all'] - $inBank;
                    $spend = 0;
                } elseif ($covered < 0) {
                    $state = self::NOT_COVERED;
                    $short = -$covered;
                    $spend = 0;
                } elseif ($free < 1000) {
                    $state = self::NOTHING_FREE;
                    $short = max(0, -$free);
                    $spend = 0;
                } else {
                    $state = self::CAN_SPEND;
                    // Whole dinars, rounded down: the careful side.
                    $spend = intdiv($free, 1000) * 1000;
                }
            } elseif ($missing === [self::MISSING_BILLS] || $missing === [self::MISSING_SALARIES]) {
                // Only the monthly bills are missing: what is left before
                // them, named for exactly what it is. Too high to act on.
                $soFar = $free;
            }
        }

        return [
            'bank' => $bank,
            'bank_today' => $bankToday,
            'waiting' => $waiting,
            'aside' => $aside,
            'ahead' => $ahead,
            'safety' => $safety,
            'missing' => $missing,
            'about' => $waiting['blocked_trips'] > 0 || $ahead['guessed_trips'] > 0 || $ahead['unknown_trips'] > 0
                || ($ahead['no_car'] > 0 && $ahead['no_car_fils'] === null) || ($ahead['no_driver'] > 0 && $ahead['no_driver_fils'] === null),
            'state' => $state,
            'spend' => $spend,
            'short' => $short,
            'so_far' => $soFar,
        ];
    }

    /**
     * What an amount the owner asks about would do, against the page as it
     * stands. Nothing is saved.
     *
     * @param Picture $picture
     * @return array{answer: string, left: int, over: int}
     *   `yes`: within what is free to spend (`left` stays);
     *   `safety`: the part above it (`over`) would come out of the safety money;
     *   `no`: it would use money that belongs to somebody else;
     *   `not_now`: nothing is free to spend today;
     *   `unknown`: the page has no figure yet
     */
    public static function maySpend(array $picture, int $fils): array
    {
        $spend = $picture['spend'];
        if ($picture['state'] === self::UNKNOWN || $spend === null) {
            return ['answer' => 'unknown', 'left' => 0, 'over' => 0];
        }
        if ($picture['state'] !== self::CAN_SPEND) {
            return ['answer' => 'not_now', 'left' => 0, 'over' => 0];
        }
        if ($fils <= $spend) {
            return ['answer' => 'yes', 'left' => $spend - $fils, 'over' => 0];
        }

        $over = $fils - $spend;

        return ['answer' => $over <= $picture['safety']['fils'] ? 'safety' : 'no', 'left' => 0, 'over' => $over];
    }

    /**
     * People are waiting: every name on Money to pay, to the same total, and
     * beside it the trips that name someone but carry no amount.
     *
     * @param Usual $usual
     * @return Waiting
     */
    private function waiting(Carbon $now, array $usual): array
    {
        $waiting = $this->money->waiting($now);
        $fils = 0;
        foreach ($waiting as $payee) {
            $fils += MoneyOwed::fils($payee['amount']);
        }

        // Names "Start clean" has not settled: part of what they show may be
        // paid already, so the total cannot be trusted until they are answered.
        $pending = $this->startClean->state($waiting, $now)['pending'];
        $pendingFils = 0;
        foreach ($pending as $payee) {
            $pendingFils += MoneyOwed::fils($payee['amount']);
        }

        // Owed, amount not typed: counted at the usual amount, never at zero.
        $blocked = $this->money->blocked($now);
        $perTrip = [];
        $driverIds = [];
        foreach ($blocked as $row) {
            if ($row['kind'] === LimoPayout::PAYEE_DRIVER) {
                $driverIds[] = (int) $row['key'];
            }
        }
        if ($driverIds !== []) {
            foreach (LimoDriver::query()->whereKey($driverIds)->get(['id', 'commission_amount']) as $driver) {
                $perTrip[(int) $driver->id] = (float) ($driver->commission_amount ?? 0);
            }
        }

        $blockedTrips = 0;
        $blockedFils = 0;
        $blockedUnknown = 0;
        foreach ($blocked as $row) {
            $each = match ($row['kind']) {
                LimoPayout::PAYEE_COMPANY => $usual['company_cost'],
                // The amount on the driver's own record first, then the usual one.
                LimoPayout::PAYEE_DRIVER => ($perTrip[(int) $row['key']] ?? 0.0) > 0 ? $perTrip[(int) $row['key']] : $usual['driver_cost'],
                default => null,
            };
            $blockedTrips += $row['trips'];
            if ($each === null) {
                $blockedUnknown += $row['trips'];

                continue;
            }
            $blockedFils += $row['trips'] * MoneyOwed::fils($each);
        }

        return [
            'fils' => $fils,
            'names' => count($waiting),
            'pending' => count($pending),
            'pending_fils' => $pendingFils,
            'blocked_trips' => $blockedTrips,
            'blocked_fils' => $blockedFils,
            'blocked_unknown' => $blockedUnknown,
            'all' => $fils + $blockedFils,
        ];
    }

    /**
     * Put aside for bills: money that is in the bank and already has a job.
     *
     * @return Aside
     */
    private function aside(Carbon $now): array
    {
        $read = $this->moved->asideToday(true, $now);

        $parts = [];
        $fils = 0;
        $failed = [];
        $billsUnknown = false;
        $salariesUnused = false;

        foreach ($read['rows'] as $row) {
            if ($row['state'] === MonthlyMoneyMoved::FAILED) {
                $failed[] = $row['key'];
                $parts[] = ['key' => $row['key'], 'fils' => null, 'state' => self::FAILED];

                continue;
            }
            if ($row['state'] !== MonthlyMoneyMoved::COUNTED || $row['amount'] === null) {
                // The book behind the line has never been used here.
                $billsUnknown = $billsUnknown || $row['key'] === 'monthly_bills';
                $salariesUnused = $salariesUnused || $row['key'] === 'salaries';

                continue;
            }

            $amount = MoneyOwed::fils($row['amount']);
            $parts[] = ['key' => $row['key'], 'fils' => $amount, 'state' => self::COUNTED];
            $fils += $amount;
        }

        // Salaries are known from Payroll, or from a monthly bill of that
        // kind. Known from neither, they are not zero: they are not counted.
        // Known from both, they come off twice, and the page says so.
        $salaryBill = Schema::hasTable('expenses') && Expense::query()->where('active', true)->where('category', 'salaries')->exists();
        $salariesUnknown = $salariesUnused && ! $salaryBill;
        $salariesTwice = $salaryBill && ! $salariesUnused && ! in_array('salaries', $failed, true);
        if ($billsUnknown) {
            $parts[] = ['key' => 'monthly_bills', 'fils' => null, 'state' => self::NOT_COUNTED];
        }
        if ($salariesUnknown) {
            $parts[] = ['key' => 'salaries', 'fils' => null, 'state' => self::NOT_COUNTED];
        }

        if (! $billsUnknown) {
            $soon = $this->billsDueSoon($now);
            if ($soon > 0) {
                $parts[] = ['key' => 'bills_next', 'fils' => $soon, 'state' => self::COUNTED];
                $fils += $soon;
            }
        }

        $petty = $this->pettyWeek($now);
        if ($petty !== null) {
            $parts[] = ['key' => 'petty', 'fils' => $petty, 'state' => self::COUNTED];
            $fils += $petty;
        }

        return [
            'fils' => $fils,
            'parts' => $parts,
            'bills_unknown' => $billsUnknown,
            'salaries_unknown' => $salariesUnknown,
            'salaries_twice' => $salariesTwice,
            'failed' => $failed,
        ];
    }

    /**
     * Next month's bills whose day falls within {@see BILL_DAYS_AHEAD} days.
     * This month's unpaid bills are counted in full already; without this, a
     * bill due on the 1st would only show on the day it must be paid.
     */
    private function billsDueSoon(Carbon $now): int
    {
        $horizon = $now->copy()->addDays(self::BILL_DAYS_AHEAD)->endOfDay();
        $month = $now->copy()->startOfMonth()->addMonthNoOverflow();
        if ($month->gt($horizon)) {
            return 0;
        }

        $paid = ExpensePayment::query()
            ->where('period', $month->format('Y-m'))
            ->whereNotNull('expense_id')
            ->pluck('expense_id')
            ->all();

        $fils = 0;
        $bills = Expense::query()->where('active', true)->whereNotNull('due_day')->whereNotIn('id', $paid)->get(['id', 'amount', 'due_day']);
        foreach ($bills as $bill) {
            $day = min(max(1, (int) $bill->due_day), $month->daysInMonth);
            if ($month->copy()->day($day)->lte($horizon)) {
                $fils += MoneyOwed::fils($bill->amount);
            }
        }

        return $fils;
    }

    /**
     * One usual week of petty cash: what was put into the box in the last
     * {@see PETTY_WEEKS} weeks, by week. Null where the box has never been
     * used: there is nothing to put aside for.
     */
    private function pettyWeek(Carbon $now): ?int
    {
        if (! Schema::hasTable('limo_petty_topups')) {
            return null;
        }

        $first = LimoPettyTopup::query()->min('date');
        if ($first === null) {
            return null;
        }

        $today = $now->copy()->startOfDay();
        $from = $today->copy()->subWeeks(self::PETTY_WEEKS);
        $fils = MoneyOwed::fils(LimoPettyTopup::query()
            ->whereDate('date', '>', $from->toDateString())
            ->whereDate('date', '<=', $today->toDateString())
            ->sum('amount'));

        // A box younger than eight weeks is read over the weeks it has.
        $age = (int) ceil(max(1.0, Carbon::parse((string) $first)->startOfDay()->diffInDays($today, false)) / 7);

        return (int) ceil($fils / max(1, min(self::PETTY_WEEKS, $age)));
    }

    /**
     * Put aside for trips ahead: what the booking trips of the next
     * {@see DAYS_AHEAD} days will cost us beyond our own cars and salaried
     * drivers.
     *
     * - An amount already typed (the other company, the driver, the person
     *   who brought the job): in full.
     * - Somebody is named and the amount is not typed: the usual amount.
     * - No car yet, or no driver yet: what such a trip came to in the most
     *   expensive of the last eight weeks. Not every open trip at the price
     *   of a sold one: most stay with us. While any trip has no car and
     *   other companies are used at all, never less than one usual trip.
     *
     * @param Usual $usual
     * @return Ahead
     */
    private function ahead(Carbon $now, array $usual): array
    {
        $legs = LimoLeg::query()
            ->where('legable_type', LimoBooking::class)
            ->where('status', '!=', LimoLeg::STATUS_CANCELLED)
            ->where('start_at', '>', $now)
            ->where('start_at', '<=', $now->copy()->addDays(self::DAYS_AHEAD)->endOfDay())
            ->get(['id', 'start_at', 'car_id', 'outside_company', 'outside_cost', 'outside_cost_answer', 'their_driver', 'driver_id', 'driver_payment', 'driver_pay_answer', 'agent_id', 'agent_commission', 'agent_paid_at']);

        $drivers = $legs->isEmpty()
            ? collect()
            : LimoDriver::query()->whereKey($legs->pluck('driver_id')->filter()->unique()->all())->get(['id', 'pay_type', 'commission_amount'])->keyBy('id');

        $typedFils = 0;
        $typedTrips = 0;
        $guessedFils = 0;
        $guessedTrips = 0;
        $unknownTrips = 0;
        $noCar = 0;
        $noDriver = 0;

        foreach ($legs as $leg) {
            $typed = 0;
            $guessed = 0;
            $unknown = false;

            $pay = $leg->driver_id !== null ? MoneyOwed::fils($leg->driver_payment) : 0;

            // The car.
            if ($leg->hasOutsideCar()) {
                $cost = MoneyOwed::fils($leg->outside_cost);
                if ($cost > 0) {
                    $typed += $cost;
                } elseif ($leg->outside_cost_answer !== LimoLeg::PAY_NOTHING && ! ($leg->outside_cost_answer === null && $pay > 0)) {
                    // Their car and no amount for it. (On a trip never asked,
                    // an amount typed for the driver is that cost: Money to
                    // pay reads it the same way.)
                    if ($usual['company_cost'] !== null) {
                        $guessed += MoneyOwed::fils($usual['company_cost']);
                    } else {
                        $unknown = true;
                    }
                }
            } elseif ($leg->car_id === null) {
                $noCar++;
            }

            // The driver.
            if ($leg->driver_id !== null) {
                $driver = $drivers->get($leg->driver_id);
                $perTrip = $driver instanceof LimoDriver && $driver->pay_type === LimoDriver::PAY_TYPE_COMMISSION;
                if ($pay > 0) {
                    $typed += $pay;
                } elseif ($leg->driver_payment === null && $leg->driver_pay_answer !== LimoLeg::PAY_NOTHING
                    && ($perTrip || $leg->driver_pay_answer === LimoLeg::PAY_NOT_AGREED)) {
                    $own = $driver instanceof LimoDriver ? (float) ($driver->commission_amount ?? 0) : 0.0;
                    $each = $own > 0 ? $own : $usual['driver_cost'];
                    if ($each !== null) {
                        $guessed += MoneyOwed::fils($each);
                    } else {
                        $unknown = true;
                    }
                }
            } elseif (! ($leg->hasOutsideCar() && $leg->their_driver === true)) {
                // Nobody drives it yet. (Their car with their own driver needs none of ours.)
                $noDriver++;
            }

            // The person who brought the job.
            if ($leg->agent_id !== null && $leg->agent_paid_at === null) {
                $typed += max(0, MoneyOwed::fils($leg->agent_commission));
            }

            $typedFils += $typed;
            $typedTrips += $typed > 0 ? 1 : 0;
            $guessedFils += $guessed;
            $guessedTrips += $guessed > 0 ? 1 : 0;
            $unknownTrips += $unknown ? 1 : 0;
        }

        $noCarFils = null;
        if ($noCar > 0 && $usual['company_per_trip'] !== null) {
            $noCarFils = (int) ceil($noCar * $usual['company_per_trip'] * 1000);
            if ($usual['company_per_trip'] > 0 && $usual['company_cost'] !== null) {
                $noCarFils = max($noCarFils, MoneyOwed::fils($usual['company_cost']));
            }
        }
        $noDriverFils = $noDriver > 0 && $usual['driver_per_trip'] !== null
            ? (int) ceil($noDriver * $usual['driver_per_trip'] * 1000)
            : null;

        return [
            'fils' => $typedFils + $guessedFils + ($noCarFils ?? 0) + ($noDriverFils ?? 0),
            'days' => self::DAYS_AHEAD,
            'trips' => $legs->count(),
            'typed_fils' => $typedFils,
            'typed_trips' => $typedTrips,
            'guessed_fils' => $guessedFils,
            'guessed_trips' => $guessedTrips,
            'unknown_trips' => $unknownTrips,
            'no_car' => $noCar,
            'no_car_fils' => $noCarFils,
            'no_car_each' => $usual['company_per_trip'],
            'no_driver' => $noDriver,
            'no_driver_fils' => $noDriverFils,
            'no_driver_each' => $usual['driver_per_trip'],
        ];
    }

    /**
     * @return Safety
     */
    private function safety(): array
    {
        $row = LimoSafetyMoney::newest();

        return [
            'fils' => $row instanceof LimoSafetyMoney ? max(0, MoneyOwed::fils($row->amount)) : 0,
            'set' => $row instanceof LimoSafetyMoney,
            'at' => $row?->created_at,
        ];
    }
}
