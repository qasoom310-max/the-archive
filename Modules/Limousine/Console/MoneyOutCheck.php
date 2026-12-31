<?php

declare(strict_types=1);

namespace Modules\Limousine\Console;

use App\Erp\Tenancy\WorkspaceManager;
use App\Erp\Vat\VatReturn;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyMove;
use Modules\Limousine\Services\PettyCash;
use Modules\Limousine\Support\DriverBalances;
use Modules\Limousine\Support\TripCommissions;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalOrderPayment;
use stdClass;
use Throwable;

/**
 * Read-only. Says, in totals only, how the money we OWE for trips is being
 * written down, so the owner can decide from real numbers what a "money to
 * pay" page has to fix. Writes nothing, ever, and prints no name: no driver,
 * company, customer or member of staff.
 *
 * - A. Another company's car. The assign box offers two amounts there: "What
 *   we pay them" on the car and "Commission" on the driver. How many trips
 *   carry which, and how much sits in each. Only the commission reaches the
 *   Driver payments page; the car's cost is on the trip and nowhere else.
 * - B. Our car, with a driver paid by the trip.
 * - C. The Driver payments page: earned, paid, owed, and whether payments
 *   are being recorded at all.
 * - D. Commission for the people who bring jobs: owed, and whether "Mark
 *   paid" is being used.
 * - E and F. Petty cash and the Expenses page for the last eight weeks, by
 *   type.
 * - G. Petty cash as its own page adds it up today: the office cash, what
 *   the drivers hold, and the bills nobody has decided yet. These are the
 *   figures to hold against a real count of the cash box.
 * - H. Money received by week, counted the way the Daily Summary counts it.
 * - I. Whether the bills that come back (rent, salaries) are anywhere in the
 *   system: the Profit & Expenses page and Payroll.
 * - J. Rent A Car: cars rented in from another company, and deposits held.
 * - K. VAT for the running period and the one before, as the VAT return
 *   page adds it up.
 * - L. Limousine invoices not fully paid, by age.
 *
 * G to L each stand alone: one that cannot be worked out says so and the
 * rest still print.
 *
 * Trips are counted the way the Driver payments page counts them: a booking's
 * trips, not cancelled, from the day the owner set on that page.
 */
final class MoneyOutCheck extends Command
{
    /** Petty cash and expenses look this many weeks back, the running week included. */
    private const WEEKS = 8;

    private const LEG_COLUMNS = ['car_id', 'outside_company', 'outside_cost', 'driver_id', 'driver', 'driver_payment', 'start_at'];

    protected $signature = 'limo:money-out-check {--workspace= : Only this workspace id}';

    protected $description = 'Totals of what is recorded as owed, paid out and received: trips, petty cash, expenses, bills that come back, Rent A Car, VAT and invoices. Read-only — changes nothing.';

    public function handle(WorkspaceManager $workspaces): int
    {
        $only = $this->option('workspace');

        foreach ($workspaces->all() as $workspace) {
            if ($only !== null && (string) $workspace->id !== (string) $only) {
                continue;
            }

            $this->line('');
            $this->info($workspace->name . ' (' . $workspace->id . '):');

            try {
                if ($workspace->is_main) {
                    $this->reportHere();

                    continue;
                }

                $path = $workspace->databasePath();

                if ($path === null || ! is_file($path)) {
                    $this->warn('  skipped: its database file is missing.');

                    continue;
                }

                $workspaces->withTenant($path, function (): void {
                    $this->reportHere();
                });
            } catch (Throwable $e) {
                // One workspace failing must never stop the rest.
                $this->warn('  skipped: ' . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    private function reportHere(): void
    {
        if (! Schema::hasTable('limo_legs')) {
            $this->line('  Limousine is not installed here.');

            return;
        }

        $now = Carbon::now();

        if ($this->hasColumns('limo_legs', self::LEG_COLUMNS)) {
            $start = DriverBalances::start();
            $legs = DB::table('limo_legs')
                ->where('legable_type', (new LimoBooking)->getMorphClass())
                ->where('status', '!=', LimoLeg::STATUS_CANCELLED)
                ->where('start_at', '>=', $start->toDateTimeString())
                ->get(self::LEG_COLUMNS);

            $driven = $legs->filter(static fn (stdClass $leg): bool => self::driven($leg, $now))->count();

            $this->line(sprintf(
                "  Trips counted: a booking's trips, not cancelled, pick-up from %s: %d (%d driven, %d still ahead).",
                $start->format('j-M-Y'),
                $legs->count(),
                $driven,
                $legs->count() - $driven,
            ));

            $this->otherCompanyCars($legs, $now);
            $this->ownCars($legs);
            $this->driverPayments($legs, $now);
        } else {
            $this->line('  Trips: this database is missing a column the check needs, so A, B and C are skipped.');
        }

        $this->agentCommissions($now);
        $this->pettyCash($now);
        $this->expenses($now);

        $this->section('G. Petty cash as its page adds it up today (all dates)', function (): void {
            $this->pettyCashToday();
        });
        $this->section(sprintf('H. Money received, the last %d weeks, as the Daily Summary counts it', self::WEEKS), function () use ($now): void {
            $this->moneyReceived($now);
        });
        $this->section('I. Bills that come back and salaries, on the Profit & Expenses and Payroll pages', function () use ($now): void {
            $this->fixedBills($now);
        });
        $this->section('J. Rent A Car', function () use ($now): void {
            $this->rentACar($now);
        });
        $this->section('K. VAT, as the VAT return page adds it up', function (): void {
            $this->vat();
        });
        $this->section('L. Limousine invoices not fully paid (the "Outstanding" on the Reports page, all dates)', function () use ($now): void {
            $this->unpaidInvoices($now);
        });
    }

    /**
     * One part of the report. A part that cannot be worked out in this
     * database says so, and the parts after it still print.
     *
     * @param  Closure(): void  $body
     */
    private function section(string $title, Closure $body): void
    {
        $this->line('');
        $this->line('  ' . $title);

        try {
            $body();
        } catch (Throwable $e) {
            $this->line('     could not be worked out here: ' . $e->getMessage());
        }
    }

    /**
     * @param  Collection<int, stdClass>  $legs
     */
    private function otherCompanyCars(Collection $legs, Carbon $now): void
    {
        $outside = $legs->filter(static fn (stdClass $leg): bool => self::isOutside($leg))->values();
        $driven = $outside->filter(static fn (stdClass $leg): bool => self::driven($leg, $now))->values();
        $ahead = $outside->count() - $driven->count();

        $this->line('');
        $this->line("  A. Another company's car");
        $this->line(sprintf('     trips: %d (%d driven, %d still ahead)', $outside->count(), $driven->count(), $ahead));

        if ($outside->isEmpty()) {
            return;
        }

        $withCost = $outside->filter(static fn (stdClass $leg): bool => self::amount($leg->outside_cost) > 0);
        $withPay = $outside->filter(static fn (stdClass $leg): bool => self::amount($leg->driver_payment) > 0);
        $both = $withCost->filter(static fn (stdClass $leg): bool => self::amount($leg->driver_payment) > 0)->count();
        $neither = $outside->count() - $withCost->count() - $withPay->count() + $both;

        $this->line(sprintf(
            '     "What we pay them" filled: %d trips, %s | left empty: %d',
            $withCost->count(),
            self::bd(self::total($withCost, 'outside_cost')),
            $outside->count() - $withCost->count(),
        ));
        $this->line(sprintf(
            '     "Commission" filled: %d trips, %s | left empty: %d',
            $withPay->count(),
            self::bd(self::total($withPay, 'driver_payment')),
            $outside->count() - $withPay->count(),
        ));
        $this->line(sprintf('     both filled: %d | neither filled: %d', $both, $neither));

        $linked = $outside->filter(static fn (stdClass $leg): bool => $leg->driver_id !== null)->count();
        $typed = $outside->filter(static fn (stdClass $leg): bool => $leg->driver_id === null && trim((string) $leg->driver) !== '')->count();
        $this->line(sprintf('     driver: linked %d | a typed name only %d | none %d', $linked, $typed, $outside->count() - $linked - $typed));

        $names = $outside->map(static fn (stdClass $leg): string => trim((string) $leg->outside_company));
        $alike = $names->map(static fn (string $name): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name)));
        $this->line(sprintf(
            '     company names as typed: %d (%d when capitals, spaces and dots are ignored)',
            $names->unique()->count(),
            $alike->unique()->count(),
        ));

        // Where each amount can be seen today. The car's cost is on the trip
        // only; the commission is on Driver payments when a driver is linked.
        $drivenCost = $driven->filter(static fn (stdClass $leg): bool => self::amount($leg->outside_cost) > 0);
        $aheadCost = $withCost->count() - $drivenCost->count();
        $this->line(sprintf(
            "     the car's cost, shown on no page: %s on %d trips already driven; %s on %d trips still ahead",
            self::bd(self::total($drivenCost, 'outside_cost')),
            $drivenCost->count(),
            self::bd(self::total($withCost, 'outside_cost') - self::total($drivenCost, 'outside_cost')),
            $aheadCost,
        ));

        $drivenPay = $driven->filter(static fn (stdClass $leg): bool => $leg->driver_id !== null && self::amount($leg->driver_payment) > 0);
        $this->line(sprintf(
            '     the commission on these trips, inside Driver payments: %s on %d trips already driven',
            self::bd(self::total($drivenPay, 'driver_payment')),
            $drivenPay->count(),
        ));
    }

    /**
     * @param  Collection<int, stdClass>  $legs
     */
    private function ownCars(Collection $legs): void
    {
        $own = $legs->reject(static fn (stdClass $leg): bool => self::isOutside($leg))->values();
        $withPay = $own->filter(static fn (stdClass $leg): bool => self::amount($leg->driver_payment) > 0);

        $this->line('');
        $this->line('  B. Our car, or no car named yet');
        $this->line(sprintf('     trips: %d', $own->count()));
        $this->line(sprintf(
            '     with a commission for the driver: %d trips, %s',
            $withPay->count(),
            self::bd(self::total($withPay, 'driver_payment')),
        ));
    }

    /**
     * @param  Collection<int, stdClass>  $legs
     */
    private function driverPayments(Collection $legs, Carbon $now): void
    {
        $this->line('');
        $this->line('  C. Driver payments page');

        $balances = app(DriverBalances::class)->all($now);
        $owed = array_filter(array_column($balances, 'owed'), static fn (float $amount): bool => $amount > 0.0005);
        $paidAhead = array_filter(array_column($balances, 'owed'), static fn (float $amount): bool => $amount < -0.0005);

        $this->line(sprintf('     drivers on it: %d', count($balances)));
        $this->line(sprintf(
            '     earned so far: %s | paid: %s | owed now: %s to %d drivers | paid ahead: %s',
            self::bd((float) array_sum(array_column($balances, 'earned'))),
            self::bd((float) array_sum(array_column($balances, 'paid'))),
            self::bd((float) array_sum($owed)),
            count($owed),
            self::bd(abs((float) array_sum($paidAhead))),
        ));
        $this->line(sprintf('     booked ahead (trips not driven yet): %s', self::bd((float) array_sum(array_column($balances, 'ahead')))));

        if (Schema::hasTable('limo_driver_payments')) {
            $payments = DB::table('limo_driver_payments')->whereNull('cancelled_at');
            $last = (clone $payments)->max('paid_on');

            $this->line(sprintf(
                '     payments recorded: %d (%s)%s | cancelled: %d',
                (clone $payments)->count(),
                self::bd((float) (clone $payments)->sum('amount')),
                $last !== null ? ', the last on ' . Carbon::parse((string) $last)->format('j-M-Y') : '',
                DB::table('limo_driver_payments')->whereNotNull('cancelled_at')->count(),
            ));
        } else {
            $this->line('     payments recorded: this database has no payments table yet.');
        }

        // An amount nobody typed is money owed that no page can add up.
        // The drivers are shared with Rent A Car, so the table is asked of the model.
        $drivers = (new LimoDriver)->getTable();

        if (Schema::hasTable($drivers) && Schema::hasColumn($drivers, 'pay_type')) {
            $commissionDrivers = DB::table($drivers)
                ->where('pay_type', LimoDriver::PAY_TYPE_COMMISSION)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $missing = $legs->filter(static fn (stdClass $leg): bool => $leg->driver_id !== null
                && in_array((int) $leg->driver_id, $commissionDrivers, true)
                && self::amount($leg->driver_payment) <= 0)->count();

            $this->line(sprintf('     trips given to a commission driver with NO amount: %d', $missing));

            // A driver turns into a commission driver the first time an amount
            // is typed for him, so a driver on salary can carry the mark. The
            // share of his trips that have an amount tells the two apart.
            $mostly = ['drivers' => 0, 'trips' => 0];
            $rarely = ['drivers' => 0, 'trips' => 0];
            $never = 0;

            $theirs = $legs
                ->filter(static fn (stdClass $leg): bool => $leg->driver_id !== null && in_array((int) $leg->driver_id, $commissionDrivers, true))
                ->groupBy(static fn (stdClass $leg): int => (int) $leg->driver_id);

            foreach ($theirs as $trips) {
                $with = $trips->filter(static fn (stdClass $leg): bool => self::amount($leg->driver_payment) > 0)->count();
                $without = $trips->count() - $with;

                if ($with === 0) {
                    $never++;
                }

                if ($without === 0) {
                    continue;
                }

                if ($with * 2 >= $trips->count()) {
                    $mostly['drivers']++;
                    $mostly['trips'] += $without;
                } else {
                    $rarely['drivers']++;
                    $rarely['trips'] += $without;
                }
            }

            $this->line(sprintf(
                '     of those: %d trips on %d drivers with an amount on at least half their trips | %d trips on %d drivers with an amount on fewer than half',
                $mostly['trips'],
                $mostly['drivers'],
                $rarely['trips'],
                $rarely['drivers'],
            ));
            $this->line(sprintf(
                '     drivers marked as paid by the trip: %d | with trips since the start: %d | of them with no amount on any trip: %d',
                count($commissionDrivers),
                $theirs->count(),
                $never,
            ));
        }

        $noDriver = $legs->filter(static fn (stdClass $leg): bool => $leg->driver_id === null && self::amount($leg->driver_payment) > 0);
        $this->line(sprintf(
            '     a commission typed with no driver linked (never reaches this page): %d trips, %s',
            $noDriver->count(),
            self::bd(self::total($noDriver, 'driver_payment')),
        ));
    }

    private function agentCommissions(Carbon $now): void
    {
        $this->line('');
        $this->line('  D. Commission for the people who bring jobs (all dates)');

        if (! $this->hasColumns('limo_legs', ['agent_id', 'agent_commission', 'agent_paid_at'])) {
            $this->line('     not in this database yet.');

            return;
        }

        $named = DB::table('limo_legs')
            ->where('legable_type', (new LimoBooking)->getMorphClass())
            ->whereNotNull('agent_id');
        $live = (clone $named)->where('status', '!=', LimoLeg::STATUS_CANCELLED);
        $paid = (clone $named)->whereNotNull('agent_paid_at');
        $lastPaid = (clone $paid)->max('agent_paid_at');
        $owed = TripCommissions::owedQuery($now);

        $this->line(sprintf(
            '     trips with a person named: %d | of them with NO amount: %d',
            (clone $live)->count(),
            (clone $live)->where(static function ($query): void {
                $query->whereNull('agent_commission')->orWhere('agent_commission', '<=', 0);
            })->count(),
        ));
        $this->line(sprintf(
            '     owed now: %s on %d trips',
            self::bd((float) (clone $owed)->sum('agent_commission')),
            (clone $owed)->count(),
        ));
        $this->line(sprintf(
            '     marked paid: %d trips, %s%s',
            (clone $paid)->count(),
            self::bd((float) (clone $paid)->sum('agent_commission')),
            $lastPaid !== null ? ', the last on ' . Carbon::parse((string) $lastPaid)->format('j-M-Y') : '',
        ));
    }

    private function pettyCash(Carbon $now): void
    {
        $this->line('');
        $this->line(sprintf('  E. Petty cash, the last %d weeks (a week starts on Sunday)', self::WEEKS));

        if (! Schema::hasTable('limo_petty_advances') || ! Schema::hasTable('limo_petty_lines')) {
            $this->line('     not in this database.');

            return;
        }

        $from = self::from($now);
        $topups = Schema::hasTable('limo_petty_topups')
            ? DB::table('limo_petty_topups')->where('date', '>=', $from->toDateString())->get(['date', 'amount'])
            : new Collection;
        $advances = DB::table('limo_petty_advances')->where('date', '>=', $from->toDateString())->get(['date', 'amount']);
        $bills = DB::table('limo_petty_lines')->where('date', '>=', $from->toDateString())->get(['date', 'category', 'amount']);

        for ($week = 0; $week < self::WEEKS; $week++) {
            $first = $from->copy()->addWeeks($week);
            $last = $first->copy()->addDays(6);

            $this->line(sprintf(
                '     week of %s: put into the float %s | given to drivers %s | bills handed back %s',
                $first->format('j-M'),
                self::bd(self::total(self::between($topups, $first, $last), 'amount')),
                self::bd(self::total(self::between($advances, $first, $last), 'amount')),
                self::bd(self::total(self::between($bills, $first, $last), 'amount')),
            ));
        }

        $this->line(sprintf(
            '     all %d weeks: put into the float %s | given to drivers %s | bills handed back %s',
            self::WEEKS,
            self::bd(self::total($topups, 'amount')),
            self::bd(self::total($advances, 'amount')),
            self::bd(self::total($bills, 'amount')),
        ));

        $this->line('     the bills by type:');
        $this->byType($bills, 'bills');

        if (Schema::hasTable('limo_petty_moves')) {
            $moves = DB::table('limo_petty_moves')->whereNull('voided_at')->where('date', '>=', $from->toDateString())->get(['kind', 'amount']);

            $this->line(sprintf(
                '     cash handed back to the office: %s | written off: %s',
                self::bd(self::total($moves->where('kind', 'returned'), 'amount')),
                self::bd(self::total($moves->where('kind', 'written_off'), 'amount')),
            ));
        }
    }

    private function expenses(Carbon $now): void
    {
        $this->line('');
        $this->line(sprintf('  F. Expenses page, the last %d weeks, by type', self::WEEKS));

        if (! Schema::hasTable('limo_expenses')) {
            $this->line('     not in this database.');

            return;
        }

        $expenses = DB::table('limo_expenses')->where('date', '>=', self::from($now)->toDateString())->get(['category', 'amount']);

        $this->line(sprintf('     all of them: %s on %d bills', self::bd(self::total($expenses, 'amount')), $expenses->count()));
        $this->byType($expenses, 'bills');
        $this->line('     (a petty cash bill that was scanned is in E and in F: the two are not to be added.)');
    }

    private function pettyCashToday(): void
    {
        foreach (['limo_petty_topups', 'limo_petty_advances', 'limo_petty_lines', 'limo_petty_moves'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->line('     not in this database, or not on the running account yet.');

                return;
            }
        }

        $petty = app(PettyCash::class);
        $balances = $petty->driverBalances();
        $holding = array_filter($balances, static fn (float $held): bool => $held > 0.0005);
        $owedTo = array_filter($balances, static fn (float $held): bool => $held < -0.0005);
        $over = array_filter($holding, static fn (float $held): bool => $held > PettyCash::DEFAULT_LIMIT);

        $this->line(sprintf('     office cash: %s', self::bd($petty->floatBalance())));
        $this->line(sprintf(
            '     drivers hold now: %s in %d drivers | of them over %s: %d drivers holding %s | the most one driver holds: %s',
            self::bd((float) array_sum($holding)),
            count($holding),
            self::bd(PettyCash::DEFAULT_LIMIT),
            count($over),
            self::bd((float) array_sum($over)),
            self::bd($holding === [] ? 0.0 : (float) max($holding)),
        ));
        $this->line(sprintf('     we owe drivers: %s to %d drivers', self::bd(abs((float) array_sum($owedTo))), count($owedTo)));

        $topups = DB::table('limo_petty_topups');
        $advances = DB::table('limo_petty_advances');
        $moves = DB::table('limo_petty_moves')->whereNull('voided_at');

        $this->line(sprintf(
            '     put into the float: %s in %d top-ups%s',
            self::bd((float) (clone $topups)->sum('amount')),
            (clone $topups)->count(),
            self::since((clone $topups)->min('date'), 'the first on'),
        ));
        $this->line(sprintf(
            '     given to drivers: %s in %d lots%s',
            self::bd((float) (clone $advances)->sum('amount')),
            (clone $advances)->count(),
            self::since((clone $advances)->min('date'), 'the first on'),
        ));
        $this->line(sprintf(
            '     bills: %s on %d bills | cash handed back: %s | not collected: %s',
            self::bd((float) DB::table('limo_petty_lines')->sum('amount')),
            DB::table('limo_petty_lines')->count(),
            self::bd((float) (clone $moves)->where('kind', LimoPettyMove::KIND_RETURNED)->sum('amount')),
            self::bd((float) (clone $moves)->where('kind', LimoPettyMove::KIND_WRITTEN_OFF)->sum('amount')),
        ));
        // Opening balances change what drivers hold and are not office cash.
        $this->line(sprintf(
            '     opening balances entered: drivers held %s | we owed drivers %s',
            self::bd((float) (clone $moves)->where('kind', LimoPettyMove::KIND_OPENING_HELD)->sum('amount')),
            self::bd((float) (clone $moves)->where('kind', LimoPettyMove::KIND_OPENING_OWED)->sum('amount')),
        ));

        $open = (clone $advances)->where('status', '!=', LimoPettyAdvance::STATUS_CLEARED);
        $this->line(sprintf(
            '     cash given and not settled yet: %d lots, %s%s',
            (clone $open)->count(),
            self::bd((float) (clone $open)->sum('amount')),
            self::since((clone $open)->min('date'), 'the oldest from'),
        ));

        // Bills in Expenses under a driver's name that nobody has said were, or
        // were not, paid from his cash. They lower no figure above until decided.
        if (Schema::hasTable('limo_petty_closings')
            && Schema::hasTable('limo_expenses')
            && $this->hasColumns('limo_expenses', ['driver_id', 'petty_excluded_at'])
            && Schema::hasColumn('limo_petty_lines', 'expense_id')) {
            $waiting = 0;
            $waitingTotal = 0.0;

            foreach (array_keys($balances) as $driverId) {
                $bills = $petty->unlinkedExpensesForDriver((int) $driverId);
                $waiting += $bills->count();
                $waitingTotal += (float) $bills->sum('amount');
            }

            $this->line(sprintf("     drivers' bills waiting for a decision (on nobody's cash yet): %d bills, %s", $waiting, self::bd($waitingTotal)));
        }

        if ($this->hasColumns('limo_petty_advances', ['closing_id', 'shortfall', 'excess'])) {
            $old = (clone $advances)->whereNull('closing_id');

            $this->line(sprintf(
                '     settled one by one before the running account (history only): short %s | over %s',
                self::bd((float) (clone $old)->sum('shortfall')),
                self::bd((float) (clone $old)->sum('excess')),
            ));
        }

        if (Schema::hasTable('limo_petty_closings')) {
            $closings = DB::table('limo_petty_closings')->whereNull('reversed_at');

            $this->line(sprintf(
                '     driver accounts closed: %d%s',
                (clone $closings)->count(),
                self::since((clone $closings)->max('closed_at'), 'the last on'),
            ));
        }
    }

    private function moneyReceived(Carbon $now): void
    {
        $from = self::from($now);
        $confirmable = Schema::hasTable('limo_receipts') && Schema::hasColumn('limo_receipts', 'confirmed_at');

        /** @var Collection<int, stdClass> $limo */
        $limo = Schema::hasTable('limo_receipts')
            ? DB::table('limo_receipts')
                ->where('date', '>=', $from->toDateString())
                ->get($confirmable ? ['date', 'amount', 'method', 'confirmed_at'] : ['date', 'amount', 'method'])
            : new Collection;
        $rental = $this->rentalMoney($from);

        $confirmed = static fn (Collection $rows): Collection => $rows->filter(static fn (stdClass $row): bool => ($row->confirmed_at ?? null) !== null);
        $cash = static fn (Collection $rows): Collection => $rows->filter(static fn (stdClass $row): bool => (string) $row->method === 'cash');

        $figures = static fn (Collection $limoRows, Collection $rentalRows): array => [
            self::bd(self::total($limoRows, 'amount')),
            $confirmable ? self::bd(self::total($confirmed($limoRows), 'amount')) : 'not kept here',
            self::bd(self::total($cash($limoRows), 'amount')),
            self::bd(self::total($rentalRows, 'amount')),
        ];

        for ($week = 0; $week < self::WEEKS; $week++) {
            $first = $from->copy()->addWeeks($week);
            $last = $first->copy()->addDays(6);

            $this->line(sprintf(
                '     week of %s: limousine %s (confirmed %s, in cash %s) | Rent A Car %s',
                $first->format('j-M'),
                ...$figures(self::between($limo, $first, $last), self::between($rental, $first, $last)),
            ));
        }

        $this->line(sprintf('     all %d weeks: limousine %s (confirmed %s, in cash %s) | Rent A Car %s', self::WEEKS, ...$figures($limo, $rental)));
        $this->line('     (Rent A Car: money taken on an order carries a date only since 23-Nov-2026, so its earlier weeks read too low.)');

        $this->line('     limousine, by how it was paid:');
        $this->byType($limo, 'receipts', 'method');

        if ($confirmable) {
            $waiting = DB::table('limo_receipts')->whereNull('confirmed_at')->where('amount', '>', 0);

            $this->line(sprintf(
                '     limousine receipts not confirmed yet (all dates): %d, %s%s',
                (clone $waiting)->count(),
                self::bd((float) (clone $waiting)->sum('amount')),
                self::since((clone $waiting)->min('date'), 'the oldest from'),
            ));
        }
    }

    /**
     * Rent A Car money in, dated: what each receipt newly brought, plus the
     * money taken on the orders themselves. The same rule as the Daily Summary,
     * so one payment is never counted twice.
     *
     * @return Collection<int, stdClass>
     */
    private function rentalMoney(Carbon $from): Collection
    {
        /** @var Collection<int, stdClass> $rows */
        $rows = new Collection;

        if (Schema::hasTable('rental_receipts')) {
            $counted = Schema::hasColumn('rental_receipts', 'new_money') ? 'COALESCE(new_money, amount)' : 'amount';

            $rows = $rows->concat(
                DB::table('rental_receipts')->where('date', '>=', $from->toDateString())->selectRaw('date, ' . $counted . ' as amount')->get(),
            );
        }

        if (Schema::hasTable('rental_order_payments') && Schema::hasTable('rental_orders')) {
            $rows = $rows->concat(
                DB::table('rental_order_payments')
                    ->whereIn('kind', RentalOrderPayment::MONEY_KINDS)
                    ->where('date', '>=', $from->toDateString())
                    ->whereIn('order_id', DB::table('rental_orders')->select('id'))
                    ->get(['date', 'amount']),
            );
        }

        return $rows->values();
    }

    private function fixedBills(Carbon $now): void
    {
        $months = [
            $now->format('Y-m'),
            $now->copy()->startOfMonth()->subMonth()->format('Y-m'),
            $now->copy()->startOfMonth()->subMonths(2)->format('Y-m'),
        ];

        if (Schema::hasTable('expenses')) {
            $inUse = DB::table('expenses')->where('active', true);

            $this->line(sprintf(
                '     bills set up: %d (%d in use), %s a month when all are paid',
                DB::table('expenses')->count(),
                (clone $inUse)->count(),
                self::bd((float) (clone $inUse)->sum('amount')),
            ));
        } else {
            $this->line('     bills that come back: not in this database.');
        }

        if (Schema::hasTable('expense_payments')) {
            $paid = DB::table('expense_payments')->whereIn('period', $months);

            $this->line(sprintf(
                '     marked paid for %s to %s: %d times, %s',
                $months[2],
                $months[0],
                (clone $paid)->count(),
                self::bd((float) (clone $paid)->sum('amount')),
            ));
        }

        if (Schema::hasTable('employees')) {
            $inUse = DB::table('employees')->where('active', true);

            $this->line(sprintf(
                '     staff on Payroll: %d (%d in use), basic salaries %s a month',
                DB::table('employees')->count(),
                (clone $inUse)->count(),
                self::bd((float) (clone $inUse)->sum('basic_salary')),
            ));
        } else {
            $this->line('     Payroll: not in this database.');
        }

        if (Schema::hasTable('payslips')) {
            $slips = DB::table('payslips')->whereIn('period', $months);

            $this->line(sprintf(
                '     salary slips for %s to %s: %d, %s',
                $months[2],
                $months[0],
                (clone $slips)->count(),
                self::bd((float) (clone $slips)->sum('net')),
            ));
        }
    }

    private function rentACar(Carbon $now): void
    {
        if (! Schema::hasTable('rental_orders')) {
            $this->line('     not in this database.');

            return;
        }

        if ($this->hasColumns('rental_orders', ['state', 'start_date', 'outside_cost'])) {
            $start = DriverBalances::start();
            $rentedIn = DB::table('rental_orders')
                ->where('state', '!=', RentalOrder::STATE_CANCELLED)
                ->where('start_date', '>=', $start->toDateString())
                ->where('outside_cost', '>', 0)
                ->get(['start_date', 'outside_cost']);
            $started = $rentedIn->filter(static fn (stdClass $order): bool => substr((string) $order->start_date, 0, 10) <= $now->toDateString());

            $this->line(sprintf(
                '     cars rented in from another company, pick-up from %s: %d orders, their cost %s | already out or back: %d orders, %s | still ahead: %d orders, %s',
                $start->format('j-M-Y'),
                $rentedIn->count(),
                self::bd(self::total($rentedIn, 'outside_cost')),
                $started->count(),
                self::bd(self::total($started, 'outside_cost')),
                $rentedIn->count() - $started->count(),
                self::bd(self::total($rentedIn, 'outside_cost') - self::total($started, 'outside_cost')),
            ));
            $this->line('     (that cost is kept on the order; there is no record of paying it.)');
        }

        if ($this->hasColumns('rental_orders', ['deposit', 'deposit_status', 'returned_at', 'state'])) {
            // The same orders the "Deposits to refund" page lists.
            $held = DB::table('rental_orders')
                ->where('deposit', '>', 0)
                ->where('deposit_status', RentalOrder::DEPOSIT_HELD)
                ->where(static function ($query): void {
                    $query->whereNotNull('returned_at')->orWhere('state', RentalOrder::STATE_ACTIVE);
                })
                ->get(['deposit', 'returned_at']);
            $dueLine = $now->copy()->subDays(RentalOrder::DEPOSIT_HOLD_DAYS)->toDateString();
            $due = $held->filter(static fn (stdClass $order): bool => $order->returned_at !== null && substr((string) $order->returned_at, 0, 10) <= $dueLine);

            $this->line(sprintf(
                '     deposits we hold to give back: %d orders, %s | of them already due back: %d orders, %s',
                $held->count(),
                self::bd(self::total($held, 'deposit')),
                $due->count(),
                self::bd(self::total($due, 'deposit')),
            ));
        }
    }

    private function vat(): void
    {
        $current = VatReturn::current();
        $before = $current->quarter > 1
            ? new VatReturn($current->year, $current->quarter - 1)
            : new VatReturn($current->year - 1, 4);

        foreach ([['this period, so far', $current, 'due'], ['the period before', $before, 'was due']] as [$label, $return, $due]) {
            $report = $return->report();

            $this->line(sprintf(
                '     %s (%s to %s): on sales %s | on bills %s | VAT due %s, %s %s',
                $label,
                $return->from->format('j-M-Y'),
                $return->to->format('j-M-Y'),
                self::bd($report['totals']['sales_vat']),
                self::bd($report['totals']['purchases_vat']),
                self::bd($report['totals']['vat_due']),
                $due,
                $return->dueDate()->format('j-M-Y'),
            ));

            if ($return === $current) {
                $this->line(sprintf('     points that page lists for the accountant to check, this period: %d', count($report['attention'])));
            }
        }

        $this->line('     (before any correction or credit carried forward; VAT on purchases comes only from limousine expenses.)');
    }

    private function unpaidInvoices(Carbon $now): void
    {
        if (! Schema::hasTable('limo_invoices')) {
            $this->line('     not in this database.');

            return;
        }

        $invoices = DB::table('limo_invoices')->where('status', '!=', LimoInvoice::STATUS_PAID)->get(['issue_date', 'total', 'amount_paid']);
        $left = static fn (Collection $rows): float => round(self::total($rows, 'total') - self::total($rows, 'amount_paid'), 3);
        $day = static fn (stdClass $invoice): string => substr((string) $invoice->issue_date, 0, 10);
        $month = $now->copy()->subDays(30)->toDateString();
        $quarter = $now->copy()->subDays(90)->toDateString();

        $undated = $invoices->filter(static fn (stdClass $invoice): bool => $day($invoice) === '');
        $dated = $invoices->reject(static fn (stdClass $invoice): bool => $day($invoice) === '');
        $recent = $dated->filter(static fn (stdClass $invoice): bool => $day($invoice) >= $month);
        $middle = $dated->filter(static fn (stdClass $invoice): bool => $day($invoice) < $month && $day($invoice) >= $quarter);
        $old = $dated->filter(static fn (stdClass $invoice): bool => $day($invoice) < $quarter);

        $this->line(sprintf('     all of them: %s on %d invoices', self::bd($left($invoices)), $invoices->count()));
        $this->line(sprintf(
            '     issued in the last 30 days: %s (%d) | 31 to 90 days ago: %s (%d) | more than 90 days ago: %s (%d) | no date: %s (%d)',
            self::bd($left($recent)),
            $recent->count(),
            self::bd($left($middle)),
            $middle->count(),
            self::bd($left($old)),
            $old->count(),
            self::bd($left($undated)),
            $undated->count(),
        ));
    }

    /**
     * One line a type, the biggest first.
     *
     * @param  Collection<int, stdClass>  $rows
     */
    private function byType(Collection $rows, string $unit, string $column = 'category'): void
    {
        $types = $rows
            ->groupBy(static fn (stdClass $row): string => trim((string) $row->{$column}) !== '' ? trim((string) $row->{$column}) : '(no type)')
            ->map(static fn (Collection $group): array => ['total' => self::total($group, 'amount'), 'count' => $group->count()])
            ->sortByDesc('total');

        if ($types->isEmpty()) {
            $this->line('       none');

            return;
        }

        foreach ($types as $type => $figures) {
            $this->line(sprintf('       %s: %s (%d %s)', (string) $type, self::bd($figures['total']), $figures['count'], $unit));
        }
    }

    /** The Sunday that opens the oldest week looked at. */
    private static function from(Carbon $now): Carbon
    {
        return $now->copy()->startOfWeek(Carbon::SUNDAY)->subWeeks(self::WEEKS - 1);
    }

    /**
     * The rows dated inside a week. A date column may hold a time as well
     * (SQLite keeps what it was given), so only the day is compared.
     *
     * @param  Collection<int, stdClass>  $rows
     * @return Collection<int, stdClass>
     */
    private static function between(Collection $rows, Carbon $first, Carbon $last): Collection
    {
        return $rows->filter(static function (stdClass $row) use ($first, $last): bool {
            $day = substr((string) $row->date, 0, 10);

            return $day >= $first->toDateString() && $day <= $last->toDateString();
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasColumns(string $table, array $columns): bool
    {
        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return false;
            }
        }

        return true;
    }

    /** Another company's car, as LimoLeg::hasOutsideCar() reads it. */
    private static function isOutside(stdClass $leg): bool
    {
        return $leg->car_id === null && trim((string) $leg->outside_company) !== '';
    }

    private static function driven(stdClass $leg, Carbon $now): bool
    {
        return (string) $leg->start_at <= $now->toDateTimeString();
    }

    private static function amount(mixed $value): float
    {
        return is_numeric($value) ? round((float) $value, 3) : 0.0;
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     */
    private static function total(Collection $rows, string $column): float
    {
        return round((float) $rows->sum(static fn (stdClass $row): float => self::amount($row->{$column})), 3);
    }

    private static function bd(float $amount): string
    {
        return number_format($amount, 3) . ' BD';
    }

    /** ", the first on 3-Nov-2026" for a stored date, or nothing when there is none. */
    private static function since(mixed $date, string $words): string
    {
        return $date !== null && trim((string) $date) !== ''
            ? ', ' . $words . ' ' . Carbon::parse((string) $date)->format('j-M-Y')
            : '';
    }
}
