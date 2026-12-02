<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Erp\Settings\SettingManager;
use App\Erp\Team\SchedulerHeartbeat;
use App\Erp\Team\TeamRun;
use App\Erp\Team\TeamTasks;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\Team\TeamDuty;
use App\Models\Team\TeamDutyItem;
use App\Models\Team\TeamMember;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the team duty checks can work on this server: is the timer on,
 * are the checks switched on, and has the ten-minute run seen anything.
 * Counts and yes/no only: no names, no records (its output can be public).
 *
 *   php artisan team:status --workspace=7
 */
final class TeamStatusCommand extends Command
{
    protected $signature = 'team:status {--workspace= : Workspace id to check (defaults to the current database)}';

    protected $description = 'Report whether the team duty checks are running, with counts only.';

    public function handle(WorkspaceManager $workspaces): int
    {
        $last = SchedulerHeartbeat::last();
        $this->info('Server timer (schedule:run) last ran: ' . ($last === null ? 'never seen' : $last->diffForHumans()));
        $this->info('Server timer on: ' . (SchedulerHeartbeat::running() ? 'yes' : 'NO'));

        $option = $this->option('workspace');
        $workspaceId = is_string($option) && $option !== '' ? (int) $option : null;
        if ($workspaceId !== null && $workspaces->findAny($workspaceId) === null) {
            $this->error("Workspace {$workspaceId} does not exist.");

            return self::FAILURE;
        }

        /** @var int $result */
        $result = $workspaces->runFor($workspaceId, fn (): int => $this->report());

        return $result;
    }

    private function report(): int
    {
        if (! TeamTasks::ready() || ! Schema::hasTable('team_duty_items')) {
            $this->warn('The team tables are not in this database yet.');

            return self::SUCCESS;
        }

        $settings = app(SettingManager::class);
        $this->info('Duty checks switched on: ' . ((string) $settings->get(TeamRun::ENABLED, '0') === '1' ? 'yes' : 'no'));
        $this->info('People on the team (active): ' . TeamMember::query()->where('active', true)->count());
        $this->info('Duties given: ' . TeamDuty::query()->count());
        $this->info('Open items noted by the run: ' . TeamDutyItem::query()->whereNull('resolved_at')->count());
        $latest = TeamDutyItem::query()->max('updated_at');
        $this->info('Last item noted or changed: ' . ($latest === null ? 'never' : Carbon::parse((string) $latest)->diffForHumans()));
        $this->info('Last end-of-day list: ' . ((string) $settings->get('team.day_sent', '') ?: 'not yet'));

        return self::SUCCESS;
    }
}
