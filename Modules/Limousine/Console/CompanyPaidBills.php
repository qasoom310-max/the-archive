<?php

declare(strict_types=1);

namespace Modules\Limousine\Console;

use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Services\PettyCash;
use RuntimeException;
use Throwable;

/**
 * The driver bills marked "Not from the cash we gave him (the office paid
 * it)", and the way back for MANY of them at once when the mark was a mistake.
 * Until 2026-12-20 that button read "The company paid it, not his cash".
 *
 * Pressed for a whole month of a driver's bills, the mark leaves him holding
 * cash he already spent. Since 2026-12-20 his petty cash page lists the marked
 * bills, each with "Put back" (one bill at a time, back to undecided). This
 * command is for the many-at-once case, and it goes one step further than Put
 * back: it decides the bills.
 *
 * Without --from-his-cash this only lists the marked bills: which driver, who
 * marked them, when, and what his account would read. With it, every chosen
 * bill is recorded exactly as the page's "I hold the paper: paid from the cash
 * we gave him" records it, through the same service call, so the same rules
 * hold. All the chosen bills are changed, or none.
 *
 * IT PRINTS NAMES AND AMOUNTS. On the live server run it only through its
 * sealed workflow (company-paid-bills.yml), never into a log anyone can read.
 */
final class CompanyPaidBills extends Command
{
    protected $signature = 'limo:company-paid-bills
        {--workspace= : The workspace id. Left out: the database this runs on}
        {--driver=* : Only these driver ids}
        {--marked-by= : Only bills marked by this user id}
        {--from= : Only bills marked at or after this time, YYYY-MM-DD HH:MM on the server clock}
        {--to= : Only bills marked up to this time}
        {--from-his-cash : Change them: each one counts from his cash, with its paper held}
        {--said-by= : With --from-his-cash: the user id of who says the office holds the papers}
        {--expect= : With --from-his-cash: how many bills this must be. Another number changes nothing}';

    protected $description = 'Lists the driver bills marked "not from the cash we gave him (the office paid it)". With --from-his-cash, records the chosen ones as paid from the cash we gave him instead. Prints names: sealed output only.';

    public function handle(WorkspaceManager $workspaces): int
    {
        $only = $this->option('workspace');
        if ($only === null || $only === '') {
            return $this->work();
        }

        if (! is_string($only) || ! ctype_digit($only)) {
            $this->error('The workspace must be a number.');

            return self::FAILURE;
        }

        // Never fall back to another database for a number that is not there.
        $workspace = $workspaces->all()->first(static fn (Workspace $w): bool => (int) $w->id === (int) $only);
        if (! $workspace instanceof Workspace) {
            $this->error('There is no workspace ' . $only . '. Nothing was changed.');

            return self::FAILURE;
        }

        if ($workspace->is_main) {
            return $this->work();
        }

        $path = $workspace->databasePath();
        if ($path === null || ! is_file($path)) {
            $this->error('The database file of workspace ' . $only . ' is missing. Nothing was changed.');

            return self::FAILURE;
        }

        return (int) $workspaces->withTenant($path, fn (): int => $this->work());
    }

    private function work(): int
    {
        if (! Schema::hasTable('limo_expenses') || ! Schema::hasColumn('limo_expenses', 'petty_excluded_at') || ! Schema::hasTable('limo_petty_lines')) {
            $this->line('Petty cash is not installed here.');

            return self::SUCCESS;
        }

        try {
            $bills = $this->chosen();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');

            return self::FAILURE;
        }

        $petty = app(PettyCash::class);
        /** @var array<int, string> $drivers */
        $drivers = [];
        foreach (LimoDriver::query()->whereIn('id', $bills->pluck('driver_id')->unique()->all())->get(['id', 'name']) as $driver) {
            $drivers[(int) $driver->id] = (string) $driver->name;
        }

        $this->line(sprintf('Server clock: %s (%s)', Carbon::now()->toDateTimeString(), (string) config('app.timezone')));
        $this->line(sprintf('Bills marked "not from the cash we gave him" and chosen here: %d, %s', $bills->count(), self::bd((float) $bills->sum('amount'))));
        $this->line('');
        $this->groups($bills, $drivers);

        $before = [];
        foreach ($bills->pluck('driver_id')->unique()->sort()->values() as $driverId) {
            $before[(int) $driverId] = $petty->driverAccount((int) $driverId)['holds'];
        }

        if ($this->option('from-his-cash') !== true) {
            $this->line('');
            $this->line('EACH DRIVER: HIS ACCOUNT NOW, AND WITH THESE BILLS FROM HIS CASH');
            foreach ($before as $driverId => $holds) {
                $mine = $bills->where('driver_id', $driverId);
                $this->line(sprintf(
                    '  driver %d %s | now: %s | with these %d bills (%s): %s',
                    $driverId, (string) ($drivers[$driverId] ?? '?'), self::holds($holds),
                    $mine->count(), self::bd((float) $mine->sum('amount')), self::holds(round($holds - (float) $mine->sum('amount'), 3)),
                ));
            }
            $this->line('');
            $this->each($bills, $drivers);
            $this->line('');
            $this->line('Listed only. Nothing was changed.');

            return self::SUCCESS;
        }

        return $this->change($bills, $drivers, $before, $petty);
    }

    /**
     * The marked bills this run is about: still marked, a driver's, and not
     * on anybody's cash.
     *
     * @return Collection<int, LimoExpense>
     */
    private function chosen(): Collection
    {
        $query = LimoExpense::query()
            ->whereNotNull('petty_excluded_at')
            ->whereNotNull('driver_id')
            ->whereNotIn('id', LimoPettyLine::query()->whereNotNull('expense_id')->select('expense_id'));

        $driverIds = [];
        foreach ((array) $this->option('driver') as $id) {
            if (! is_string($id) || ! ctype_digit($id)) {
                throw new RuntimeException('A driver must be given by his number.');
            }
            $driverIds[] = (int) $id;
        }
        if ($driverIds !== []) {
            $query->whereIn('driver_id', $driverIds);
        }

        $markedBy = $this->option('marked-by');
        if ($markedBy !== null && $markedBy !== '') {
            // The mark keeps the name, as every other "by" on these pages does.
            $query->where('petty_excluded_by', $this->userName($markedBy, 'marked-by'));
        }

        $from = $this->time('from');
        if ($from !== null) {
            $query->where('petty_excluded_at', '>=', $from->startOfMinute());
        }
        $to = $this->time('to');
        if ($to !== null) {
            $query->where('petty_excluded_at', '<=', $to->endOfMinute());
        }

        return $query->orderBy('driver_id')->orderBy('date')->orderBy('id')->get();
    }

    /** The name a user id stands for, or a refusal when nobody has that id. */
    private function userName(mixed $id, string $option): string
    {
        $user = is_string($id) && ctype_digit($id) ? User::query()->find((int) $id) : null;
        if (! $user instanceof User || trim((string) $user->name) === '') {
            throw new RuntimeException('--' . $option . ' must be the number of a user here.');
        }

        return (string) $user->name;
    }

    private function time(string $option): ?Carbon
    {
        $value = $this->option($option);
        if ($value === null || $value === '') {
            return null;
        }

        // "T" between the day and the hour is accepted, so the value needs no quoting.
        $text = is_string($value) ? str_replace('T', ' ', trim($value)) : '';
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $text) !== 1) {
            throw new RuntimeException('--' . $option . ' must look like 2026-12-20 11:30.');
        }

        try {
            $time = Carbon::createFromFormat('Y-m-d H:i', $text);
        } catch (Throwable) {
            $time = null;
        }
        // "2026-02-31 10:00" is read as a day in March: refuse what was not typed.
        if (! $time instanceof Carbon || $time->format('Y-m-d H:i') !== $text) {
            throw new RuntimeException('--' . $option . ' is not a real day and time.');
        }

        return $time;
    }

    /**
     * Record every chosen bill as paid from his cash, or none of them.
     *
     * @param  Collection<int, LimoExpense>  $bills
     * @param  array<int, string>  $drivers
     * @param  array<int, float>  $before
     */
    private function change(Collection $bills, array $drivers, array $before, PettyCash $petty): int
    {
        try {
            $saidBy = $this->userName($this->option('said-by'), 'said-by');
        } catch (RuntimeException $e) {
            $this->error($e->getMessage() . ' Somebody must say the office holds the papers. Nothing was changed.');

            return self::FAILURE;
        }

        $expect = $this->option('expect');
        if ($expect !== null && $expect !== '' && (! is_string($expect) || ! ctype_digit($expect) || (int) $expect !== $bills->count())) {
            $this->error(sprintf('Expected %s bills, found %d. Nothing was changed.', is_string($expect) ? $expect : '?', $bills->count()));

            return self::FAILURE;
        }

        if ($bills->isEmpty()) {
            $this->line('No bill is marked. Nothing to change.');

            return self::SUCCESS;
        }

        /** @var list<string> $done */
        $done = [];
        /** @var list<string> $refused */
        $refused = [];

        try {
            DB::transaction(function () use ($bills, $drivers, $petty, $saidBy, &$done, &$refused): void {
                foreach ($bills as $bill) {
                    $driverId = (int) $bill->driver_id;
                    $about = sprintf(
                        'bill %d %s | driver %d %s | dated %s | %s | was marked %s by %s',
                        $bill->id, (string) $bill->reference, $driverId, (string) ($drivers[$driverId] ?? '?'),
                        $bill->date?->toDateString() ?? '?', self::bd((float) $bill->amount),
                        (string) $bill->getAttribute('petty_excluded_at'), (string) $bill->getAttribute('petty_excluded_by'),
                    );
                    $hadPaper = $bill->getAttribute('original_received_at') !== null;

                    // The same call as the page's "I hold the paper: paid from the cash we gave him".
                    if ($petty->countWaitingBill($bill, $saidBy, true) === null) {
                        $refused[] = $about . ' | ' . ($petty->filingAdvance($driverId) === null ? 'he was never given cash' : 'it could not be put on his cash');

                        continue;
                    }

                    $done[] = $about . ' | paper: ' . ($hadPaper ? 'already on file' : 'recorded now, said by ' . $saidBy);
                }

                if ($refused !== []) {
                    // Half a correction is a second mistake: undo all of it.
                    throw new RuntimeException('refused');
                }
            });
        } catch (RuntimeException $e) {
            if ($refused === []) {
                throw $e;
            }

            $this->line('');
            $this->error(sprintf('%d of %d bills could not be changed, so NOTHING was changed:', count($refused), $bills->count()));
            foreach ($refused as $line) {
                $this->line('  ' . $line);
            }

            return self::FAILURE;
        }

        $this->line('');
        $this->line(sprintf('CHANGED: %d bills, %s, now count as paid from the cash we gave him. The office holds the papers, said by %s.', count($done), self::bd((float) $bills->sum('amount')), $saidBy));
        $this->line('');
        $this->line('EACH DRIVER: BEFORE AND AFTER');
        foreach ($before as $driverId => $holds) {
            $mine = $bills->where('driver_id', $driverId);
            $this->line(sprintf(
                '  driver %d %s | before: %s | %d bills (%s) | after: %s',
                $driverId, (string) ($drivers[$driverId] ?? '?'), self::holds($holds),
                $mine->count(), self::bd((float) $mine->sum('amount')), self::holds($petty->driverAccount($driverId)['holds']),
            ));
        }
        $this->line('');
        $this->line('EVERY BILL CHANGED');
        foreach ($done as $line) {
            $this->line('  ' . $line);
        }

        return self::SUCCESS;
    }

    /**
     * One line per sitting: the day marked, who marked, the driver.
     *
     * @param  Collection<int, LimoExpense>  $bills
     * @param  array<int, string>  $drivers
     */
    private function groups(Collection $bills, array $drivers): void
    {
        /** @var array<string, array{n: int, total: float, first: string, last: string, from: string, to: string, no_paper: int}> $groups */
        $groups = [];
        foreach ($bills as $bill) {
            $at = (string) $bill->getAttribute('petty_excluded_at');
            $day = $bill->date?->toDateString() ?? '';
            $key = substr($at, 0, 10) . '|' . (string) $bill->getAttribute('petty_excluded_by') . '|' . (int) $bill->driver_id;
            $g = $groups[$key] ?? ['n' => 0, 'total' => 0.0, 'first' => $at, 'last' => $at, 'from' => $day, 'to' => $day, 'no_paper' => 0];
            $g['n']++;
            $g['total'] += (float) $bill->amount;
            $g['first'] = min($g['first'], $at);
            $g['last'] = max($g['last'], $at);
            $g['from'] = min($g['from'], $day);
            $g['to'] = max($g['to'], $day);
            $g['no_paper'] += $bill->getAttribute('original_received_at') === null ? 1 : 0;
            $groups[$key] = $g;
        }
        krsort($groups);

        $this->line('BY DAY MARKED, WHO MARKED, DRIVER');
        foreach ($groups as $key => $g) {
            [$day, $by, $driverId] = explode('|', $key);
            $this->line(sprintf(
                '  %s | by %s | driver %d %s | %d bills, %s | marked %s to %s | bills dated %s to %s | paper not on file: %d',
                $day, $by !== '' ? $by : '(nobody)', (int) $driverId, (string) ($drivers[(int) $driverId] ?? '?'),
                $g['n'], self::bd($g['total']), substr($g['first'], 11), substr($g['last'], 11), $g['from'], $g['to'], $g['no_paper'],
            ));
        }
    }

    /**
     * @param  Collection<int, LimoExpense>  $bills
     * @param  array<int, string>  $drivers
     */
    private function each(Collection $bills, array $drivers): void
    {
        $this->line('EVERY BILL CHOSEN');
        foreach ($bills as $bill) {
            $this->line(sprintf(
                '  bill %d %s | driver %d %s | dated %s | %s | %s | marked %s by %s | paper on file: %s',
                $bill->id, (string) $bill->reference, (int) $bill->driver_id, (string) ($drivers[(int) $bill->driver_id] ?? '?'),
                $bill->date?->toDateString() ?? '?', self::bd((float) $bill->amount), (string) $bill->category,
                (string) $bill->getAttribute('petty_excluded_at'), (string) $bill->getAttribute('petty_excluded_by'),
                $bill->getAttribute('original_received_at') === null ? 'no' : 'yes',
            ));
        }
    }

    private static function bd(float $amount): string
    {
        return number_format($amount, 3, '.', ',');
    }

    /** What a driver's one figure reads on his page. */
    private static function holds(float $holds): string
    {
        return $holds < -0.0005 ? 'we owe him ' . self::bd(-$holds) : 'he holds ' . self::bd(max(0.0, $holds));
    }
}
