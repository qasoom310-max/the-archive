<?php

declare(strict_types=1);

namespace App\Livewire\Team;

use App\Erp\Settings\SettingManager;
use App\Erp\Team\DutyCatalog;
use App\Erp\Team\TeamAccess;
use App\Erp\Team\TeamRun;
use App\Erp\Team\TeamTasks;
use App\Models\Team\TeamDuty;
use App\Models\Team\TeamDutyItem;
use App\Models\Team\TeamMember;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The owner's team page: who is on the team, their lead, when their day
 * closes, which duties they own, what is open now and their weekly score.
 * Owner only: every action checks again, an admin gets a 403.
 */
#[Layout('components.layouts.app')]
#[Title('Team')]
final class TeamPage extends Component
{
    public string $newMember = '';

    public string $ownerTime = '21:00';

    public int $leadAfter = 60;

    public function mount(SettingManager $settings): void
    {
        $this->guard();
        $this->ownerTime = (string) $settings->get(TeamRun::OWNER_TIME, '21:00');
        $this->leadAfter = (int) $settings->get(TeamRun::LEAD_AFTER, 60);
    }

    private function guard(): void
    {
        $user = Auth::user();
        abort_unless(TeamAccess::isOwner($user instanceof User ? $user : null), 403, __('Only the owner can open the team page.'));
    }

    public function switchOn(bool $on, SettingManager $settings): void
    {
        $this->guard();
        $settings->set(TeamRun::ENABLED, $on ? '1' : '0');
        // Switched off: nothing stays open on anyone's bell or list.
        if (! $on && \Illuminate\Support\Facades\Schema::hasTable('team_duty_items')) {
            TeamDutyItem::query()->whereNull('resolved_at')->update(['resolved_at' => Carbon::now(), 'dropped' => true]);
        }
        // Only work from today on is chased; old history is not a day-one flood.
        if ($on && (string) $settings->get(TeamTasks::SINCE, '') === '') {
            $settings->set(TeamTasks::SINCE, Carbon::now()->startOfDay()->toDateTimeString());
        }
    }

    public function saveTimes(SettingManager $settings): void
    {
        $this->guard();
        $this->validate([
            'ownerTime' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'leadAfter' => ['required', 'integer', 'min:0', 'max:720'],
        ]);
        $settings->set(TeamRun::OWNER_TIME, $this->ownerTime);
        $settings->set(TeamRun::LEAD_AFTER, (string) $this->leadAfter);
        session()->flash('team-saved', __('Saved.'));
    }

    public function addMember(): void
    {
        $this->guard();
        $id = (int) $this->newMember;
        if ($id > 0 && User::query()->whereKey($id)->exists()) {
            TeamMember::query()->firstOrCreate(['user_id' => $id], ['closing_time' => '18:00', 'active' => true]);
        }
        $this->newMember = '';
    }

    public function setLead(int $memberId, string $leadId): void
    {
        $this->guard();
        $member = TeamMember::query()->findOrFail($memberId);
        $lead = (int) $leadId;
        $member->forceFill(['lead_user_id' => $lead > 0 && $lead !== $member->user_id && User::query()->whereKey($lead)->exists() ? $lead : null])->save();
    }

    public function setClosing(int $memberId, string $time): void
    {
        $this->guard();
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            return;
        }
        TeamMember::query()->findOrFail($memberId)->forceFill(['closing_time' => $time])->save();
    }

    public function toggleActive(int $memberId): void
    {
        $this->guard();
        $member = TeamMember::query()->findOrFail($memberId);
        $member->forceFill(['active' => ! $member->active])->save();
    }

    public function toggleDuty(int $memberId, string $duty): void
    {
        $this->guard();
        $member = TeamMember::query()->findOrFail($memberId);
        if (! isset(DutyCatalog::DUTIES[$duty])) {
            return;
        }
        $row = TeamDuty::query()->where('user_id', $member->user_id)->where('duty_key', $duty)->first();
        if ($row !== null) {
            $row->delete();
        } else {
            TeamDuty::query()->create(['user_id' => $member->user_id, 'duty_key' => $duty]);
        }
    }

    public function render(SettingManager $settings, DutyCatalog $catalog, \App\Erp\Team\TeamInsights $insights, TeamTasks $tasks): View
    {
        $this->guard();
        $ready = TeamTasks::ready() && \Illuminate\Support\Facades\Schema::hasTable('team_duty_items');
        $members = $ready ? TeamMember::query()->with(['user', 'lead'])->get()
            ->filter(static fn (TeamMember $m): bool => $m->user instanceof User)
            ->sortBy(static fn (TeamMember $m): string => mb_strtolower((string) $m->user?->name))->values() : collect();
        $userIds = $members->pluck('user_id')->all();

        $owned = $ready ? TeamDuty::query()->whereIn('user_id', $userIds)->get()->groupBy('user_id')
            ->map(static fn ($rows): array => $rows->pluck('duty_key')->all())->all() : [];
        $open = $ready ? TeamDutyItem::query()->whereIn('user_id', $userIds)->whereNull('resolved_at')
            ->orderBy('due_at')->get()->groupBy('user_id')->all() : [];

        $local = Carbon::now()->setTimezone(\App\Erp\Settings\CompanyTimezone::current());
        $weekStart = $local->copy()->subDays($local->dayOfWeek)->startOfDay(); // Sunday
        $scores = [];
        foreach ($userIds as $id) {
            $scores[$id] = [
                'week' => TeamRun::score($id, $weekStart, $local),
                'last' => TeamRun::score($id, $weekStart->copy()->subDays(7), $weekStart->copy()->subDay()),
            ];
        }

        $now = Carbon::now();

        return view('livewire.team.team-page', [
            'insights' => $ready ? $insights->duties($now, $tasks->since()) : [],
            'activity' => $ready ? collect($userIds)->mapWithKeys(static fn (int $id): array => [$id => $insights->activity($id, $now)])->all() : [],
            'names' => \App\Erp\Team\TeamInsights::names(),
            'ready' => $ready,
            'on' => (string) $settings->get(TeamRun::ENABLED, '0') === '1',
            'timerOn' => \App\Erp\Team\SchedulerHeartbeat::running(),
            'members' => $members,
            'owned' => $owned,
            'open' => $open,
            'scores' => $scores,
            'duties' => array_filter(DutyCatalog::DUTIES, static fn (string $k): bool => $catalog->available($k), ARRAY_FILTER_USE_KEY),
            'users' => User::query()->orderBy('name')->get(['id', 'name']),
            'now' => $now,
        ]);
    }
}
