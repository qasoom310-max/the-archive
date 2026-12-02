<?php

declare(strict_types=1);

namespace App\Erp\Team;

use App\Erp\Abdullah\Abdullah;
use App\Erp\Abdullah\TaskLinks;
use App\Erp\Settings\CompanyTimezone;
use App\Erp\Settings\SettingManager;
use App\Models\AbdullahMessage;
use App\Models\Team\TeamDutyDay;
use App\Models\Team\TeamDutyItem;
use App\Models\Team\TeamMember;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * The ten-minute beat of the team page. Each run:
 *
 * 1. Notes every undone item it can see (and every item that got done).
 * 2. Two hours before a person's day closes, Abdullah gives them their list:
 *    numbered, each line a link straight to the record.
 * 3. An hour after closing, what is still open goes to their lead.
 * 4. At the owner's hour, one end-of-day list goes to the owner: only what the
 *    lead was already told about, or what has been open for more than a day.
 *    The day is written down for the weekly score.
 * 5. On Sunday morning the owner gets last week's score for each person.
 *
 * Every step works by "the time has passed and it was not done yet", never by
 * an exact minute, so a missed tick catches up on the next one. Each item is
 * told at most once per step.
 */
final class TeamRun
{
    public const ENABLED = 'team.enabled';

    public const OWNER_TIME = 'team.owner_time';

    public const LEAD_AFTER = 'team.lead_after_minutes';

    private const DAY_SENT = 'team.day_sent';

    private const WEEK_SENT = 'team.week_sent';

    /** How long before closing the person gets their list. */
    public const REMIND_BEFORE_MINUTES = 120;

    /** A person gets at most one list an hour, however the items trickle in. */
    private const PERSON_GAP_MINUTES = 60;

    public function __construct(
        private readonly TeamTasks $tasks,
        private readonly SettingManager $settings,
        private readonly Abdullah $abdullah,
    ) {}

    public function enabled(): bool
    {
        return TeamTasks::ready() && Schema::hasTable('team_duty_items')
            && (string) $this->settings->get(self::ENABLED, '0') === '1';
    }

    /** @return array{seen: int, people: int, leads: int, owner: bool, week: bool} */
    public function run(?Carbon $now = null): array
    {
        $done = ['seen' => 0, 'people' => 0, 'leads' => 0, 'owner' => false, 'week' => false];
        if (! $this->enabled()) {
            return $done;
        }

        $now = ($now ?? Carbon::now())->copy();
        $this->tasks->forget();
        $members = TeamMember::query()->where('active', true)->with(['user', 'lead'])->get()
            ->filter(static fn (TeamMember $m): bool => $m->user instanceof User && ! $m->user->isPaused())
            ->values();

        // People taken off the team (or paused) keep nothing open.
        TeamDutyItem::query()->whereNull('resolved_at')->whereNotIn('user_id', $members->pluck('user_id')->all())
            ->update(['resolved_at' => $now, 'dropped' => true]);
        foreach ($members as $member) {
            $done['seen'] += $this->sync($member, $now);
        }
        foreach ($members as $member) {
            if ($this->remindPerson($member, $now)) {
                $done['people']++;
            }
        }
        $done['leads'] = $this->tellLeads($members, $now);
        $this->writeDays($members, $now);
        $done['owner'] = $this->endOfDay($members, $now);
        $done['week'] = $this->weekly($members, $now);

        return $done;
    }

    /** The company's local clock. */
    private function local(Carbon $now): Carbon
    {
        return $now->copy()->setTimezone(CompanyTimezone::current());
    }

    /** Today's closing time for this person, as an instant in the app's timezone. */
    private function closing(TeamMember $member, Carbon $now): Carbon
    {
        [$h, $m] = $this->hourMinute($member->closing_time, 18, 0);

        return $this->local($now)->setTime($h, $m)->setTimezone(config('app.timezone'));
    }

    /** @return array{0: int, 1: int} */
    private function hourMinute(string $value, int $h, int $m): array
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', trim($value), $match) === 1) {
            return [(int) $match[1], (int) $match[2]];
        }

        return [$h, $m];
    }

    /**
     * Note new undone items and close the ones that got done. An item whose
     * duty was taken away (or can no longer be opened) is dropped, not counted
     * as done. A duty whose check failed, or whose list is full, leaves its
     * items as they are: missing from the answer does not mean done there.
     */
    private function sync(TeamMember $member, Carbon $now): int
    {
        /** @var User $user */
        $user = $member->user;
        $answers = $this->tasks->byDuty($user, $now);
        $owned = array_filter($this->tasks->dutiesOf($user), fn (string $d): bool => $this->tasks->mayOpen($user, $d));
        $live = [];
        foreach ($answers as $items) {
            foreach ($items as $item) {
                $live[$item->duty . '|' . $item->key] = $item;
            }
        }

        $open = TeamDutyItem::query()->where('user_id', $user->id)->whereNull('resolved_at')->get();
        foreach ($open as $row) {
            if (! in_array($row->duty_key, $owned, true)) {
                $row->forceFill(['resolved_at' => $now, 'dropped' => true])->save();
            } elseif (isset($answers[$row->duty_key]) && count($answers[$row->duty_key]) < DutyCatalog::LIMIT
                && ! isset($live[$row->duty_key . '|' . $row->item_key])) {
                $row->forceFill(['resolved_at' => $now])->save();
            }
        }

        $known = $open->filter(static fn (TeamDutyItem $r): bool => $r->resolved_at === null)
            ->mapWithKeys(static fn (TeamDutyItem $r): array => [$r->duty_key . '|' . $r->item_key => true])->all();
        $closing = $this->closing($member, $now);
        // Work found after closing is due at the next day's closing.
        $due = $now->greaterThanOrEqualTo($closing) ? $closing->copy()->addDay() : $closing;
        foreach ($live as $key => $item) {
            if (isset($known[$key])) {
                continue;
            }
            TeamDutyItem::query()->create([
                'user_id' => $user->id, 'duty_key' => $item->duty, 'item_key' => $item->key,
                'ref' => mb_substr($item->ref, 0, 80), 'url' => mb_substr($item->url, 0, 300),
                'first_seen_at' => $now, 'due_at' => $due,
            ]);
        }

        return count($live);
    }

    /**
     * In the two hours before closing: the person's numbered list of everything
     * still open and due today. Once a day, and again (at most hourly) only if
     * new work came in after the last list.
     */
    private function remindPerson(TeamMember $member, Carbon $now): bool
    {
        /** @var User $user */
        $user = $member->user;
        $closing = $this->closing($member, $now);
        $windowStart = $closing->copy()->subMinutes(self::REMIND_BEFORE_MINUTES);
        if ($now->lessThan($windowStart) || $now->greaterThanOrEqualTo($closing) || ! $this->abdullah->isOnFor($user)) {
            return false;
        }

        $due = TeamDutyItem::query()->where('user_id', $user->id)->whereNull('resolved_at')->where('due_at', '<=', $closing);
        $last = AbdullahMessage::query()->where('user_id', $user->id)->where('kind', 'duties')->max('created_at');
        $last = $last === null ? null : Carbon::parse((string) $last);
        $toldToday = $last !== null && $last->greaterThanOrEqualTo($windowStart);
        $fresh = (clone $due)->whereNull('reminded_at')->exists();
        if (! (clone $due)->exists()
            || ($toldToday && (! $fresh || $last->greaterThan($now->copy()->subMinutes(self::PERSON_GAP_MINUTES))))) {
            return false;
        }

        $rows = (clone $due)->orderBy('due_at')->orderBy('id')->get();
        $this->say($user, 'duties', $rows, static fn (TeamDutyItem $r): string => self::label($r), static function (int $count, string $time): string {
            return (string) __('Still open: :count. Please finish before :time. Each line opens the right page:', ['count' => $count, 'time' => $time]);
        }, $closing);

        TeamDutyItem::query()->whereIn('id', $rows->pluck('id'))->whereNull('reminded_at')->update(['reminded_at' => $now]);

        return true;
    }

    /**
     * An hour after closing: what is still open goes to the person's lead.
     *
     * @param  Collection<int, TeamMember>  $members
     */
    private function tellLeads(Collection $members, Carbon $now): int
    {
        $after = max(0, (int) $this->settings->get(self::LEAD_AFTER, 60));
        $perLead = [];
        foreach ($members as $member) {
            /** @var TeamMember $member */
            if (! $member->lead instanceof User || $member->lead_user_id === $member->user_id) {
                continue;
            }
            $rows = TeamDutyItem::query()->where('user_id', $member->user_id)->whereNull('resolved_at')
                ->whereNull('lead_told_at')->where('due_at', '<=', $now->copy()->subMinutes($after))
                ->orderBy('due_at')->get();
            if ($rows->isNotEmpty()) {
                $perLead[$member->lead_user_id][] = [$member, $rows];
            }
        }

        $sent = 0;
        foreach ($perLead as $groups) {
            $lead = $groups[0][0]->lead;
            $all = collect();
            $names = [];
            foreach ($groups as [$member, $rows]) {
                $names[$member->user_id] = (string) $member->user?->name;
                $all = $all->concat($rows);
            }
            if ($lead instanceof User && $this->abdullah->isOnFor($lead)) {
                $this->say($lead, 'duties_lead', $all, static fn (TeamDutyItem $r): string => ($names[$r->user_id] ?? '') . ': ' . self::label($r), static function (int $count): string {
                    return (string) __('Your team left work open after closing (:count). Please make sure it gets done:', ['count' => $count]);
                });
                $sent++;
            }
            TeamDutyItem::query()->whereIn('id', $all->pluck('id'))->update(['lead_told_at' => $now]);
        }

        return $sent;
    }

    /**
     * At the owner's hour: one end-of-day list of everything still open that
     * the lead was told about, that has no lead, or that is over a day old,
     * every day until it is done. A day the run missed (the server was down
     * from the owner's hour to midnight) is sent the next morning.
     *
     * @param  Collection<int, TeamMember>  $members
     */
    private function endOfDay(Collection $members, Carbon $now): bool
    {
        $local = $this->local($now);
        [$h, $m] = $this->hourMinute((string) $this->settings->get(self::OWNER_TIME, '21:00'), 21, 0);
        $today = $local->toDateString();
        $sent = (string) $this->settings->get(self::DAY_SENT, '');
        $due = $local->greaterThanOrEqualTo($local->copy()->setTime($h, $m)) && $sent !== $today;
        $missed = $sent !== '' && $sent < $local->copy()->subDay()->toDateString();
        if (! $due && ! $missed) {
            return false;
        }
        $this->settings->set(self::DAY_SENT, $due ? $today : $local->copy()->subDay()->toDateString());

        $leadless = $members->filter(static fn (TeamMember $m): bool => $m->lead_user_id === null || $m->lead_user_id === $m->user_id)->pluck('user_id')->all();
        $rows = TeamDutyItem::query()->whereIn('user_id', $members->pluck('user_id')->all())->whereNull('resolved_at')
            ->where('due_at', '<=', $now)
            ->where(static fn ($q) => $q->whereNotNull('lead_told_at')->orWhereIn('user_id', $leadless)->orWhere('first_seen_at', '<=', $now->copy()->subDay()))
            ->orderBy('user_id')->orderBy('due_at')->get();
        if ($rows->isEmpty()) {
            return false;
        }

        $names = $members->mapWithKeys(static fn (TeamMember $m): array => [$m->user_id => (string) $m->user?->name])->all();
        foreach ($this->owners() as $owner) {
            $this->say($owner, 'duties_owner', $rows, static fn (TeamDutyItem $r): string => ($names[$r->user_id] ?? '') . ': ' . self::label($r), static function (int $count): string {
                return (string) __('End of the day, still open: :count. The team page has the details:', ['count' => $count]);
            });
        }
        TeamDutyItem::query()->whereIn('id', $rows->pluck('id'))->whereNull('owner_told_at')->update(['owner_told_at' => $now]);

        return true;
    }

    /**
     * Write yesterday's line (final) and today's (so far) for each person, for
     * the weekly score. Rebuilt from the items' own times on every run, so work
     * finished late in the evening still lands on its day.
     *
     * @param  Collection<int, TeamMember>  $members
     */
    private function writeDays(Collection $members, Carbon $now): void
    {
        $local = $this->local($now);
        foreach ([$local->copy()->subDay(), $local->copy()] as $day) {
            $start = $day->copy()->startOfDay()->setTimezone(config('app.timezone'));
            $end = $day->copy()->addDay()->startOfDay()->setTimezone(config('app.timezone'));
            $cut = $end->lessThan($now) ? $end : $now;
            foreach ($members as $member) {
                $mine = TeamDutyItem::query()->where('user_id', $member->user_id)->where('dropped', false);
                $done = (clone $mine)->where('resolved_at', '>=', $start)->where('resolved_at', '<', $end)->get(['resolved_at', 'due_at']);
                $onTime = $done->filter(static fn (TeamDutyItem $r): bool => $r->resolved_at !== null && $r->resolved_at->lessThanOrEqualTo($r->due_at))->count();
                $values = [
                    'done_on_time' => $onTime,
                    'done_late' => $done->count() - $onTime,
                    // Due by the end of that day and not done by then.
                    'open_at_close' => (clone $mine)->where('due_at', '<=', $cut)
                        ->where(static fn ($q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>', $end))->count(),
                    'escalated' => (clone $mine)->where('lead_told_at', '>=', $start)->where('lead_told_at', '<', $end)->count(),
                ];
                $row = TeamDutyDay::query()->firstOrNew(['date' => $day->toDateString(), 'user_id' => $member->user_id]);
                if ($row->exists || array_sum($values) > 0) {
                    $row->fill($values)->save();
                }
            }
        }
    }

    /**
     * Sunday morning: last week's score for each person, with the trend.
     *
     * @param  Collection<int, TeamMember>  $members
     */
    private function weekly(Collection $members, Carbon $now): bool
    {
        $local = $this->local($now);
        $today = $local->toDateString();
        if (! $local->isSunday() || $local->hour < 8 || (string) $this->settings->get(self::WEEK_SENT, '') === $today) {
            return false;
        }
        $this->settings->set(self::WEEK_SENT, $today);

        $lines = [];
        foreach ($members as $member) {
            $score = self::score($member->user_id, $local->copy()->subDays(7), $local->copy()->subDay());
            if ($score === null) {
                continue;
            }
            $before = self::score($member->user_id, $local->copy()->subDays(14), $local->copy()->subDays(8));
            $trend = $before === null ? '' : ($score > $before ? ' ↑' : ($score < $before ? ' ↓' : ' ='));
            $lines[] = (string) $member->user?->name . ': ' . $score . '%' . $trend;
        }
        if ($lines === []) {
            return false;
        }

        foreach ($this->owners() as $owner) {
            AbdullahMessage::query()->create([
                'user_id' => $owner->id, 'role' => 'abdullah', 'kind' => 'duties_week', 'channel' => 'box',
                'language' => $this->abdullah->languageFor($owner),
                'body' => $this->inLanguage($owner, static fn (): string => (string) __('Last week, the share of duties each person finished on time:') . "\n" . implode("\n", $lines)),
                'facts' => ['tasks' => [['label' => $this->inLanguage($owner, static fn (): string => (string) __('Open the team page')), 'url' => '/app/settings/team']]],
            ]);
        }

        return true;
    }

    /**
     * One person's score over a span of days: the share finished on time, out
     * of everything that was due. Null when nothing was due at all.
     */
    public static function score(int $userId, Carbon $from, Carbon $to): ?int
    {
        if (! Schema::hasTable('team_duty_days')) {
            return null;
        }
        $days = TeamDutyDay::query()->where('user_id', $userId)
            ->where('date', '>=', $from->toDateString())->where('date', '<=', $to->toDateString())->get();
        $onTime = (int) $days->sum('done_on_time');
        $all = $onTime + (int) $days->sum('done_late') + (int) $days->sum('open_at_close');

        return $all === 0 ? null : (int) round($onTime * 100 / $all);
    }

    /**
     * Write one numbered list into someone's Abdullah box. The words are fixed
     * (no AI): the list is the message, and nothing about it goes outside.
     *
     * @param  Collection<int, TeamDutyItem>  $rows
     * @param  callable(TeamDutyItem): string  $label
     * @param  callable(int, string): string  $intro
     */
    private function say(User $user, string $kind, Collection $rows, callable $label, callable $intro, ?Carbon $closing = null): void
    {
        $this->inLanguage($user, function () use ($user, $kind, $rows, $label, $intro, $closing): string {
            $time = $closing === null ? '' : $this->local($closing)->format('H:i');
            $tasks = $rows->take(TaskLinks::MAX - 1)
                ->map(static fn (TeamDutyItem $r): array => ['label' => $label($r), 'url' => $r->url])->values()->all();
            $more = $rows->count() - count($tasks);
            if ($more > 0) {
                $tasks[] = ['label' => (string) __('And :count more on My tasks', ['count' => $more]), 'url' => '/my-tasks'];
            }

            AbdullahMessage::query()->create([
                'user_id' => $user->id, 'role' => 'abdullah', 'kind' => $kind, 'channel' => 'box',
                'language' => $this->abdullah->languageFor($user),
                'body' => $intro($rows->count(), $time),
                'facts' => ['tasks' => $tasks],
            ]);

            return '';
        });
    }

    /** Run with the person's language (Arabic, else English: the lines are fixed words). */
    private function inLanguage(User $user, callable $callback): string
    {
        $before = app()->getLocale();
        app()->setLocale($this->abdullah->languageFor($user) === 'ar' ? 'ar' : 'en');
        try {
            return (string) $callback();
        } finally {
            app()->setLocale($before);
        }
    }

    private static function label(TeamDutyItem $row): string
    {
        return (new DutyItem($row->duty_key, $row->item_key, (string) $row->ref, $row->url))->label();
    }

    /** @return Collection<int, User> the owners in this database */
    private function owners(): Collection
    {
        return User::query()->where('is_admin', true)->get()
            ->filter(fn (User $u): bool => TeamAccess::isOwner($u) && $this->abdullah->isOnFor($u))
            ->values();
    }
}
