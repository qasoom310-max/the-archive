<?php

declare(strict_types=1);

namespace Modules\Limousine\Console;

use App\Erp\Tenancy\WorkspaceManager;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;
use Throwable;

/**
 * Read-only. Counts the trips whose driver is a NAME with no driver from the
 * register linked to it — typed in, or brought over by an import.
 *
 * Such a trip reads as having a driver, but there is nobody to send a trip
 * link or a bills link to, so its trip number copies the full message without
 * links (LimoLeg::driverIsNameOnly()). This says how many there are, so the
 * owner can decide what to do about them from real numbers. Writes nothing,
 * ever: it only counts and lists.
 *
 * Two groups: the trips still to be done (not completed or cancelled, pick-up
 * from now on), listed one by one with the trip number, the pick-up time and
 * the name as typed; and everything else (past or closed), as a number only.
 * Nothing of the customer's is printed.
 */
final class UnlinkedDrivers extends Command
{
    /** At most this many trips are listed; the count is always the full one. */
    private const LISTED = 200;

    protected $signature = 'limo:unlinked-drivers {--workspace= : Only this workspace id}';

    protected $description = 'Count trips whose driver is a typed name with no driver linked. Read-only — changes nothing.';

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
        if (! Schema::hasTable('limo_legs') || ! Schema::hasColumn('limo_legs', 'driver_id')) {
            $this->line('  Limousine is not installed here.');

            return;
        }

        $total = $this->nameOnly()->count();
        $upcoming = $this->upcoming()->count();

        $this->line('  Trips with a typed driver name and no driver linked: ' . $total);
        $this->line('    still to be done (not completed or cancelled, pick-up from now on): ' . $upcoming);
        $this->line('    past or closed: ' . ($total - $upcoming));

        if ($upcoming === 0) {
            return;
        }

        $this->line('  The ones still to be done (trip number, pick-up, name as typed):');
        foreach ($this->upcoming()->orderBy('start_at')->orderBy('id')->limit(self::LISTED)->get(['reference', 'start_at', 'driver']) as $trip) {
            $this->line(sprintf(
                '    %s | %s | %s',
                (string) ($trip->reference ?? '-'),
                (string) ($trip->start_at ?? '-'),
                trim((string) $trip->driver),
            ));
        }

        if ($upcoming > self::LISTED) {
            $this->line('    ... and ' . ($upcoming - self::LISTED) . ' more.');
        }
    }

    /** A booking's trips that carry a driver's name but no driver. */
    private function nameOnly(): Builder
    {
        return DB::table('limo_legs')
            ->where('legable_type', (new LimoBooking)->getMorphClass())
            ->whereNull('driver_id')
            ->whereNotNull('driver')
            ->whereRaw("TRIM(driver) <> ''");
    }

    /** Those of them still to be done. */
    private function upcoming(): Builder
    {
        return $this->nameOnly()
            ->whereIn('status', LimoLeg::OPEN_STATUSES)
            ->where('start_at', '>=', now());
    }
}
