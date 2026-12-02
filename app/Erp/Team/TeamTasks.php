<?php

declare(strict_types=1);

namespace App\Erp\Team;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Erp\Settings\SettingManager;
use App\Models\Team\TeamDuty;
use App\Models\Team\TeamMember;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * A person's task list right now: every undone item of every duty they own,
 * read live from the records, so it shrinks by itself as work gets done.
 *
 * Only items whose record this person may open are listed; the team page
 * never shows anyone else's list. A duty whose check fails is skipped (and
 * logged), never the whole list.
 */
final class TeamTasks
{
    /** Setting: the day the team page was switched on; older work is not chased. */
    public const SINCE = 'team.since';

    /**
     * Each duty's answer, kept for one pass: it is the same for every person.
     *
     * @var array<string, list<DutyItem>|null>
     */
    private array $answers = [];

    public function __construct(
        private readonly DutyCatalog $catalog,
        private readonly AccessControl $access,
        private readonly SettingManager $settings,
    ) {}

    /** Start a new pass: the records may have changed since the last one. */
    public function forget(): void
    {
        $this->answers = [];
    }

    public static function ready(): bool
    {
        return Schema::hasTable('team_members') && Schema::hasTable('team_duties');
    }

    public function since(): ?Carbon
    {
        $value = (string) $this->settings->get(self::SINCE, '');

        return $value === '' ? null : Carbon::parse($value);
    }

    /** @return list<string> the duties this person owns, in catalog order */
    public function dutiesOf(User $user): array
    {
        if (! self::ready() || ! TeamMember::query()->where('user_id', $user->id)->where('active', true)->exists()) {
            return [];
        }

        $owned = TeamDuty::query()->where('user_id', $user->id)->pluck('duty_key')->all();

        return array_values(array_filter(array_keys(DutyCatalog::DUTIES), static fn (string $k): bool => in_array($k, $owned, true)));
    }

    /**
     * The undone items per duty this person owns and may open. A duty whose
     * check failed is missing from the result (so nothing of it counts as done).
     *
     * @return array<string, list<DutyItem>>
     */
    public function byDuty(User $user, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $out = [];
        foreach ($this->dutiesOf($user) as $duty) {
            if (! $this->mayOpen($user, $duty)) {
                continue;
            }
            $items = $this->answer($duty, $now);
            if ($items !== null) {
                $out[$duty] = $items;
            }
        }

        return $out;
    }

    /** Whether this person may open the records of this duty. */
    public function mayOpen(User $user, string $duty): bool
    {
        return isset(DutyCatalog::DUTIES[$duty])
            && $this->access->allows($user, DutyCatalog::DUTIES[$duty]['model'], Permission::Read);
    }

    /** @return list<DutyItem> */
    public function for(User $user, ?Carbon $now = null): array
    {
        $items = [];
        foreach ($this->byDuty($user, $now) as $list) {
            array_push($items, ...$list);
        }

        return $items;
    }

    /** @return list<DutyItem>|null null when the check failed */
    private function answer(string $duty, Carbon $now): ?array
    {
        if (array_key_exists($duty, $this->answers)) {
            return $this->answers[$duty];
        }

        try {
            return $this->answers[$duty] = $this->catalog->items($duty, $now, $this->since());
        } catch (Throwable $e) {
            Log::warning('Team duty check failed', ['duty' => $duty, 'error' => $e->getMessage()]);

            return $this->answers[$duty] = null;
        }
    }
}
