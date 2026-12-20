<?php

declare(strict_types=1);

namespace Modules\Limousine\Console;

use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Services\PettyCash;
use RuntimeException;

/**
 * Petty cash that was recorded on the wrong driver (one man entered twice
 * under two spellings) is moved to the right one.
 *
 * Without --change it only says what it would do and what each driver's
 * account reads now. With it, every named cash is moved through
 * {@see PettyCash::moveAdvance()}, all of them or none. --from is a safety
 * check: cash that is not on that driver stops the run.
 *
 * IT PRINTS NAMES AND AMOUNTS. On the live server run it only through its
 * sealed workflow (move-petty-cash.yml), never into a log anyone can read.
 */
final class MovePettyCash extends Command
{
    protected $signature = 'limo:move-petty-cash
        {--workspace= : The workspace id. Left out: the database this runs on}
        {--cash=* : The numbers of the cash given to move, like PC/00003}
        {--from= : The driver id they must be on now}
        {--to= : The driver id they go to}
        {--change : Move them. Without it, nothing is changed}
        {--said-by= : With --change: the user id of who decided it}';

    protected $description = 'Moves petty cash recorded on the wrong driver to the right one. Prints names: sealed output only.';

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
        if (! Schema::hasTable('limo_petty_advances') || ! Schema::hasTable('limo_petty_closings')) {
            $this->line('Petty cash is not installed here.');

            return self::SUCCESS;
        }

        try {
            return $this->move();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');

            return self::FAILURE;
        }
    }

    private function move(): int
    {
        $from = $this->driver('from');
        $to = $this->driver('to');

        $references = array_values(array_unique(array_filter(array_map(
            static fn (mixed $r): string => is_string($r) ? trim($r) : '',
            (array) $this->option('cash'),
        ), static fn (string $r): bool => $r !== '')));
        if ($references === []) {
            throw new RuntimeException('Name the cash to move with --cash.');
        }

        $advances = LimoPettyAdvance::query()->whereIn('reference', $references)->orderBy('id')->get();
        $missing = array_diff($references, $advances->pluck('reference')->all());
        if ($missing !== []) {
            throw new RuntimeException('Not found: ' . implode(', ', $missing) . '.');
        }
        foreach ($advances as $advance) {
            if ((int) $advance->driver_id !== (int) $from->id) {
                throw new RuntimeException((string) $advance->reference . ' is not on driver ' . $from->id . '.');
            }
        }

        $petty = app(PettyCash::class);
        $say = function (string $when) use ($petty, $from, $to): void {
            $this->line(sprintf(
                '%s: driver %d %s holds %s | driver %d %s holds %s',
                $when, $from->id, trim((string) $from->name), self::bd($petty->driverAccount((int) $from->id)['holds']),
                $to->id, trim((string) $to->name), self::bd($petty->driverAccount((int) $to->id)['holds']),
            ));
        };

        foreach ($advances as $advance) {
            $this->line(sprintf('  %s | %s | %s | %s', (string) $advance->reference, $advance->date?->toDateString() ?? '', self::bd((float) $advance->amount), (string) $advance->status));
        }
        $say('Now');

        if ($this->option('change') !== true) {
            $this->line('Listed only. Nothing was changed.');

            return self::SUCCESS;
        }

        $saidBy = $this->option('said-by');
        $user = is_string($saidBy) && ctype_digit($saidBy) ? User::query()->find((int) $saidBy) : null;
        if (! $user instanceof User || trim((string) $user->name) === '') {
            throw new RuntimeException('--said-by must be the number of a user here.');
        }

        DB::transaction(function () use ($advances, $petty, $to, $user): void {
            foreach ($advances as $advance) {
                $refused = $petty->moveAdvance($advance, (int) $to->id, (string) $user->name);
                if ($refused !== null) {
                    throw new RuntimeException($refused);
                }
            }
        });

        $say('After');
        $this->line(sprintf('Moved %d, %s.', $advances->count(), self::bd((float) $advances->sum('amount'))));

        return self::SUCCESS;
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

    private static function bd(float $value): string
    {
        return number_format($value, 3, '.', ',');
    }
}
