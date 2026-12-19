<?php

declare(strict_types=1);

namespace Modules\Limousine\Console;

use App\Erp\Tenancy\WorkspaceManager;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Support\DriverBalances;
use Modules\Limousine\Support\TripCommissions;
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

    protected $description = 'Totals of what is recorded as owed and paid out for trips, petty cash and expenses. Read-only — changes nothing.';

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

    /**
     * One line a type, the biggest first.
     *
     * @param  Collection<int, stdClass>  $rows
     */
    private function byType(Collection $rows, string $unit): void
    {
        $types = $rows
            ->groupBy(static fn (stdClass $row): string => trim((string) $row->category) !== '' ? trim((string) $row->category) : '(no type)')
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
}
