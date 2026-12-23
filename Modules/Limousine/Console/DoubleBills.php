<?php

declare(strict_types=1);

namespace Modules\Limousine\Console;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Services\PettyCash;
use Modules\Limousine\Services\PettyDoubleBills;
use RuntimeException;

/**
 * Bills counted twice on a driver's cash (a pile of papers entered a second
 * time): lists them, and with --change deletes the extra copies.
 *
 * Without --change it only lists, for the named drivers or for everyone: per
 * driver the days his bills were entered, the pairs that are SURE (see
 * {@see PettyDoubleBills}) and the ones a person must look at, and what his
 * account reads with the sure ones gone.
 *
 * With --change the drivers must be named. The NEWER copy of every sure pair
 * is deleted from his cash and from Expenses, through the same call as the
 * page's "Delete the bill" ({@see PettyCash::removeBill()}). A pair that needs
 * a look is deleted only when its line is named with --also. The run must
 * delete exactly --expect bills, all of them or none.
 *
 * IT PRINTS NAMES AND AMOUNTS. On the live server run it only through its
 * sealed workflow (double-bills.yml), never into a log anyone can read.
 *
 * @phpstan-import-type Pair from PettyDoubleBills
 */
final class DoubleBills extends Command
{
    protected $signature = 'limo:double-bills
        {--workspace= : The workspace id. Left out: the database this runs on}
        {--driver=* : Only these driver ids. Needed with --change}
        {--change : Delete the extra copies. Without it, nothing is changed}
        {--also=* : With --change: the line ids of extra copies that need a look, to delete as well}
        {--said-by= : With --change: the user id of who decided it}
        {--expect= : With --change: how many bills this must delete}';

    protected $description = 'Lists driver bills counted twice on petty cash and deletes the extra copies. Prints names: sealed output only.';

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
        if (! PettyDoubleBills::ready()) {
            $this->line('Petty cash is not installed here.');

            return self::SUCCESS;
        }

        try {
            return $this->run_();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');

            return self::FAILURE;
        }
    }

    private function run_(): int
    {
        $doubles = app(PettyDoubleBills::class);
        $petty = app(PettyCash::class);
        $change = $this->option('change') === true;

        $driverIds = self::numbers((array) $this->option('driver'), 'driver');
        $also = self::numbers((array) $this->option('also'), 'also');
        if ($change && $driverIds === []) {
            throw new RuntimeException('Name the drivers with --driver: nothing is deleted for everybody at once.');
        }
        if (! $change && $also !== []) {
            throw new RuntimeException('--also only goes with --change.');
        }
        if ($driverIds === []) {
            $driverIds = $doubles->drivers();
        }

        /** @var array<int, string> $names */
        $names = [];
        foreach (LimoDriver::query()->whereIn('id', $driverIds)->get(['id', 'name']) as $driver) {
            $names[(int) $driver->id] = trim((string) $driver->name);
        }
        foreach ($driverIds as $id) {
            if (! isset($names[$id])) {
                throw new RuntimeException('There is no driver ' . $id . '.');
            }
        }

        $this->line(sprintf('Server clock: %s (%s)', Carbon::now()->toDateTimeString(), (string) config('app.timezone')));
        $this->line('Keep = the older copy. EXTRA = the newer copy, the one that would be deleted.');

        /** @var array<int, float> $before */
        $before = [];
        /** @var list<Pair> $chosen */
        $chosen = [];
        /** @var array<int, true> $alsoLeft */
        $alsoLeft = array_fill_keys($also, true);
        /** @var list<string> $summary */
        $summary = [];
        /** @var list<int> $withSure */
        $withSure = [];
        $totalSure = 0;
        $totalSureSum = 0.0;
        $totalLook = 0;

        foreach ($driverIds as $driverId) {
            $pairs = $doubles->forDriver($driverId);
            if ($pairs === [] && ! $change && ! $this->named($driverId)) {
                continue;
            }
            $before[$driverId] = $petty->driverAccount($driverId)['holds'];

            $sure = array_values(array_filter($pairs, static fn (array $p): bool => $p['kind'] === PettyDoubleBills::SURE));
            $look = array_values(array_filter($pairs, static fn (array $p): bool => $p['kind'] === PettyDoubleBills::LOOK));
            $free = array_values(array_filter($sure, static fn (array $p): bool => $p['blocked'] === null));
            $freeSum = round(array_sum(array_map(static fn (array $p): float => $p['extra']['amount'], $free)), 3);

            $this->line('');
            $this->line(sprintf('################ driver %d %s | %s', $driverId, $names[$driverId], self::holds($before[$driverId])));
            $this->line('  bills entered on: ' . $this->sittings($driverId, $sure));
            $this->pairs('SURE: the extra copy can be deleted', $sure);
            $this->pairs('NEEDS A LOOK: deleted only when its EXTRA line is named with --also', $look);
            $this->line(sprintf('  with the %d sure ones gone (%s): %s', count($free), self::bd($freeSum), self::holds(round($before[$driverId] + $freeSum, 3))));

            foreach ($free as $pair) {
                $chosen[] = $pair;
            }
            foreach ($look as $pair) {
                $lineId = $pair['extra']['line_id'];
                if ($lineId === null || ! isset($alsoLeft[$lineId])) {
                    continue;
                }
                unset($alsoLeft[$lineId]);
                if ($pair['why'] === PettyDoubleBills::WHY_OFF_CASH || $pair['blocked'] !== null) {
                    throw new RuntimeException('Line ' . $lineId . ' cannot be deleted from here: '
                        . ($pair['blocked'] !== null ? PettyDoubleBills::blockedReason($pair['blocked']) : 'its older copy is not on his cash.'));
                }
                $chosen[] = $pair;
            }

            if ($free !== []) {
                $withSure[] = $driverId;
            }
            $totalSure += count($free);
            $totalSureSum += $freeSum;
            $totalLook += count($look);
            $summary[] = sprintf('  driver %d %s | sure %d = %s | needs a look %d | %s -> %s', $driverId, $names[$driverId], count($free), self::bd($freeSum),
                count($look), self::holds($before[$driverId]), self::holds(round($before[$driverId] + $freeSum, 3)));
        }

        if ($alsoLeft !== []) {
            throw new RuntimeException('Not an extra copy that needs a look, for these drivers: line ' . implode(', line ', array_keys($alsoLeft)) . '.');
        }

        $this->line('');
        $this->line('=== SUMMARY');
        foreach ($summary as $line) {
            $this->line($line);
        }
        $this->line(sprintf('  ALL: sure %d = %s | needs a look %d', $totalSure, self::bd(round($totalSureSum, 3)), $totalLook));

        if (! $change) {
            if ($totalSure > 0) {
                $this->line(sprintf('  To delete the sure ones of all of these: drivers %s, expect %d.', implode(',', $withSure), $totalSure));
            }
            $this->line('');
            $this->line('Listed only. Nothing was changed.');

            return self::SUCCESS;
        }

        return $this->delete($chosen, $names, $before, $petty);
    }

    /**
     * Delete the extra copy of every chosen pair, or none of them.
     *
     * @param  list<Pair>  $chosen
     * @param  array<int, string>  $names
     * @param  array<int, float>  $before
     */
    private function delete(array $chosen, array $names, array $before, PettyCash $petty): int
    {
        $saidBy = $this->option('said-by');
        $user = is_string($saidBy) && ctype_digit($saidBy) ? User::query()->find((int) $saidBy) : null;
        if (! $user instanceof User || trim((string) $user->name) === '') {
            throw new RuntimeException('--said-by must be the number of a user here.');
        }

        $expect = $this->option('expect');
        if (! is_string($expect) || ! ctype_digit($expect) || (int) $expect !== count($chosen)) {
            throw new RuntimeException(sprintf('Expected %s bills, found %d.', is_string($expect) && $expect !== '' ? $expect : '(no number given)', count($chosen)));
        }
        if ($chosen === []) {
            $this->line('');
            $this->line('Nothing is entered twice here. Nothing to delete.');

            return self::SUCCESS;
        }

        // The page's own call keeps one line per bill in the activity log: under the name of who decided.
        $was = Auth::user();
        Auth::setUser($user);
        /** @var list<string> $done */
        $done = [];
        $sum = 0.0;

        try {
            DB::transaction(function () use ($chosen, $petty, $user, &$done, &$sum): void {
                foreach ($chosen as $pair) {
                    $line = LimoPettyLine::query()->find((int) $pair['extra']['line_id']);
                    if (! $line instanceof LimoPettyLine || (int) $line->expense_id !== $pair['extra']['expense_id']
                        || ! $petty->removeBill($line, (string) $user->name, true)) {
                        // Half a correction is a second mistake: undo all of it.
                        throw new RuntimeException('Line ' . (string) $pair['extra']['line_id'] . ' (' . $pair['extra']['reference'] . ') could not be deleted.');
                    }
                    $done[] = self::pairLine($pair);
                    $sum += $pair['extra']['amount'];
                }
            });
        } finally {
            if ($was !== null) {
                Auth::setUser($was);
            } else {
                Auth::forgetUser();
            }
        }

        app(ActivityLogger::class)->log(
            'petty_bill_removed',
            sprintf('%d bills entered twice', count($done)),
            sprintf('Extra copies deleted from drivers\' cash and from Expenses in one go, from the back end. Decided by %s.', (string) $user->name),
            $user,
        );

        $this->line('');
        $this->line(sprintf('DELETED: %d extra copies, %s, from the drivers\' cash and from Expenses. Decided by %s.', count($done), self::bd(round($sum, 3)), (string) $user->name));
        $this->line('');
        $this->line('EACH DRIVER: BEFORE AND AFTER');
        foreach ($before as $driverId => $holds) {
            $this->line(sprintf('  driver %d %s | before: %s | after: %s', $driverId, $names[$driverId] ?? '?', self::holds($holds), self::holds($petty->driverAccount($driverId)['holds'])));
        }
        $this->line('');
        $this->line('EVERY BILL DELETED (the EXTRA of each line)');
        foreach ($done as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }

    /** A driver named on the command line is always shown, also with nothing to list. */
    private function named(int $driverId): bool
    {
        return in_array((string) $driverId, array_map(static fn (mixed $id): string => is_scalar($id) ? (string) $id : '', (array) $this->option('driver')), true);
    }

    /**
     * The days his bills were entered, with how many of each day repeat an older bill.
     *
     * @param  list<Pair>  $sure
     */
    private function sittings(int $driverId, array $sure): string
    {
        /** @var array<string, int> $repeats */
        $repeats = [];
        foreach ($sure as $pair) {
            $repeats[$pair['extra']['day']] = ($repeats[$pair['extra']['day']] ?? 0) + 1;
        }

        $days = DB::table('limo_petty_lines as l')
            ->join('limo_petty_advances as a', 'a.id', '=', 'l.advance_id')
            ->join('limo_expenses as e', 'e.id', '=', 'l.expense_id')
            ->where('a.driver_id', $driverId)
            ->selectRaw('substr(e.created_at, 1, 10) as day, count(*) as bills, sum(l.amount) as total')
            ->groupByRaw('substr(e.created_at, 1, 10)')
            ->orderBy('day')
            ->get();

        $parts = [];
        foreach ($days as $day) {
            $key = is_scalar($day->day ?? null) ? (string) $day->day : '';
            $parts[] = sprintf('%s = %d bills %s%s', $key, (int) $day->bills, self::bd((float) $day->total),
                isset($repeats[$key]) ? ' (ENTERED AGAIN: ' . $repeats[$key] . ' repeats)' : '');
        }

        return $parts === [] ? 'none' : implode(' | ', $parts);
    }

    /**
     * @param  list<Pair>  $pairs
     */
    private function pairs(string $title, array $pairs): void
    {
        $sum = round(array_sum(array_map(static fn (array $p): float => $p['extra']['amount'], $pairs)), 3);
        $this->line(sprintf('  --- %s (%d = %s)', $title, count($pairs), self::bd($sum)));
        foreach ($pairs as $pair) {
            $this->line(self::pairLine($pair));
        }
    }

    /**
     * @param  Pair  $pair
     */
    private static function pairLine(array $pair): string
    {
        $bill = static fn (array $b): string => sprintf('%s %s dated %s %s entered %s%s',
            $b['line_id'] !== null ? 'line ' . $b['line_id'] : 'not on his cash', $b['reference'], $b['date'], self::bd($b['amount']), $b['entered'],
            $b['cash'] !== '' ? ' on ' . $b['cash'] : '');

        return sprintf('    keep %s  <->  EXTRA %s | %s | %s | %s / %s%s',
            $bill($pair['keep']), $bill($pair['extra']), self::why($pair['why']), $pair['extra']['category'],
            mb_substr($pair['keep']['payee'], 0, 30), mb_substr($pair['extra']['payee'], 0, 30),
            $pair['blocked'] !== null ? ' | CANNOT BE DELETED: ' . $pair['blocked'] : '');
    }

    /** The reason in plain English, whatever language the server speaks. */
    private static function why(string $why): string
    {
        return match ($why) {
            PettyDoubleBills::WHY_PHOTO => 'the very same photo',
            PettyDoubleBills::WHY_FIGURES => 'same amount and bill date',
            PettyDoubleBills::WHY_NUMBER => 'same bill number',
            PettyDoubleBills::WHY_AMOUNT => 'same date, amount a little different',
            PettyDoubleBills::WHY_DATE => 'same amount, other date',
            default => 'older copy is in Expenses, not on his cash',
        };
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return list<int>
     */
    private static function numbers(array $values, string $option): array
    {
        $out = [];
        foreach ($values as $value) {
            if (! is_string($value) || ! ctype_digit($value)) {
                throw new RuntimeException('--' . $option . ' takes numbers only.');
            }
            $out[(int) $value] = true;
        }

        return array_keys($out);
    }

    private static function holds(float $holds): string
    {
        return $holds < -0.0005 ? 'we owe him ' . self::bd(abs($holds)) : 'he holds ' . self::bd($holds);
    }

    private static function bd(float $value): string
    {
        return number_format($value, 3, '.', ',');
    }
}
