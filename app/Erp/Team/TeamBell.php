<?php

declare(strict_types=1);

namespace App\Erp\Team;

use App\Erp\Notifications\NotificationItem;
use App\Erp\Settings\Setting;
use App\Models\Team\TeamDutyItem;
use App\Models\Team\TeamMember;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Schema;

/** "You have 3 tasks still open" on the bell, linking to My tasks. */
final class TeamBell
{
    /** @return list<NotificationItem> */
    public static function for(Authenticatable $user): array
    {
        if (! Schema::hasTable('team_duty_items') || (string) Setting::get(TeamRun::ENABLED, '0') !== '1') {
            return [];
        }

        $id = (int) $user->getAuthIdentifier();
        if (! TeamMember::query()->where('user_id', $id)->where('active', true)->exists()) {
            return [];
        }
        $count = TeamDutyItem::query()->where('user_id', $id)->whereNull('resolved_at')->count();
        if ($count === 0) {
            return [];
        }

        return [new NotificationItem(
            title: (string) trans_choice('{1} You have 1 task still open|[2,*] You have :count tasks still open', $count, ['count' => $count]),
            description: (string) __('Each one opens the right page.'),
            url: '/my-tasks',
            level: 'warning',
            group: 'team',
        )];
    }
}
