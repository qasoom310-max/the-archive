<?php

declare(strict_types=1);

namespace Modules\Limousine\Console;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Services\PettyCash;
use RuntimeException;
use Throwable;

/**
 * One man entered twice in the drivers' register (two spellings of a name)
 * becomes one: everything recorded on the duplicate goes to the right driver,
 * and the duplicate is switched off so nobody picks it again.
 *
 * "Everything" is every table with a column that points at a driver: trips,
 * expenses, petty cash, bills, payments, papers. The duplicate is kept in the
 * register, not deleted, with a note of where his records went.
 *
 * Without --change it only counts what would move. With it, all of it moves
 * or none: one table that cannot take the change (the two already hold a row
 * that may exist once per driver) stops the run and undoes the rest.
 *
 * IT PRINTS NAMES AND AMOUNTS. On the live server run it only through its
 * sealed workflow (merge-driver.yml), never into a log anyone can read.
 */
final class MergeDriver extends Command
{
    protected $signature = 'limo:merge-driver
        {--workspace= : The workspace id. Left out: the database this runs on}
        {--from= : The duplicate driver id: his records leave him}
        {--to= : The right driver id: the records go to him}
        {--change : Do it. Without it, nothing is changed}
        {--said-by= : With --change: the user id of who decided it}';

    protected $description = 'Merges a driver entered twice into the right one. Prints names: sealed output only.';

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
        try {
            return $this->merge();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');

            return self::FAILURE;
        }
    }

    private function merge(): int
    {
        $from = $this->driver('from');
        $to = $this->driver('to');
        if ((int) $from->id === (int) $to->id) {
            throw new RuntimeException('--from and --to are the same driver.');
        }

        $uses = $this->uses();
        $petty = Schema::hasTable('limo_petty_advances') && Schema::hasTable('limo_petty_moves') ? app(PettyCash::class) : null;
        $holds = static fn (LimoDriver $d): string => $petty !== null ? number_format($petty->driverAccount((int) $d->id)['holds'], 3, '.', ',') : 'n/a';

        $this->line(sprintf('From: driver %d "%s" (active %s), petty cash %s', $from->id, trim((string) $from->name), $from->active ? 'yes' : 'no', $holds($from)));
        $this->line(sprintf('To:   driver %d "%s" (active %s), petty cash %s', $to->id, trim((string) $to->name), $to->active ? 'yes' : 'no', $holds($to)));
        $this->line('');

        $total = 0;
        foreach ($uses as [$table, $column]) {
            $mine = DB::table($table)->where($column, $from->id)->count();
            $his = DB::table($table)->where($column, $to->id)->count();
            $total += $mine;
            if ($mine + $his > 0) {
                $this->line(sprintf('  %s.%s: %d to move, %d already on the right driver', $table, $column, $mine, $his));
            }
        }
        $this->line(sprintf('Records to move: %d', $total));

        if ($this->option('change') !== true) {
            $this->line('Listed only. Nothing was changed.');

            return self::SUCCESS;
        }

        $saidBy = $this->option('said-by');
        $user = is_string($saidBy) && ctype_digit($saidBy) ? User::query()->find((int) $saidBy) : null;
        if (! $user instanceof User || trim((string) $user->name) === '') {
            throw new RuntimeException('--said-by must be the number of a user here.');
        }

        $at = '';
        try {
            DB::transaction(function () use ($uses, $from, $to, &$at): void {
                foreach ($uses as [$table, $column]) {
                    $at = $table . '.' . $column;
                    // One limit per driver: the right driver's own limit stays.
                    if ($table === 'limo_petty_limits' && DB::table($table)->where($column, $to->id)->exists()) {
                        DB::table($table)->where($column, $from->id)->delete();

                        continue;
                    }
                    DB::table($table)->where($column, $from->id)->update([$column => $to->id]);
                }

                $at = 'the drivers register';
                $from->active = false;
                $from->save();
            });
        } catch (Throwable $e) {
            throw new RuntimeException('Could not move ' . $at . ' (' . $e->getMessage() . ').');
        }

        app(ActivityLogger::class)->log(
            'driver_merged',
            trim((string) $to->name),
            sprintf('Driver %d "%s" was a second entry of driver %d "%s": %d records moved, decided by %s.',
                $from->id, trim((string) $from->name), $to->id, trim((string) $to->name), $total, (string) $user->name),
            $user,
        );

        $this->line('');
        $this->line(sprintf('Merged. Driver %d is switched off. Driver %d "%s" petty cash now: %s', $from->id, $to->id, trim((string) $to->name), $holds($to)));

        return self::SUCCESS;
    }

    /**
     * Every table with a `driver_id` column.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function uses(): array
    {
        $driversTable = (new LimoDriver())->getTable();
        $uses = [];
        foreach (Schema::getTableListing() as $table) {
            // "main.table" on some drivers: the bare name is what queries take.
            $table = str_contains($table, '.') ? substr($table, (int) strrpos($table, '.') + 1) : $table;
            if ($table === $driversTable) {
                continue;
            }
            foreach (Schema::getColumnListing($table) as $column) {
                // Only the plain column: a longer name may point at another register.
                if ($column === 'driver_id') {
                    $uses[] = [$table, $column];
                }
            }
        }
        sort($uses);

        return $uses;
    }

    private function driver(string $option): LimoDriver
    {
        $id = $this->option($option);
        $driver = is_string($id) && ctype_digit($id) ? LimoDriver::query()->find((int) $id) : null;
        if (! $driver instanceof LimoDriver) {
            throw new RuntimeException('--' . $option . ' must be the number of a driver here.');
        }

        return $driver;
    }
}
