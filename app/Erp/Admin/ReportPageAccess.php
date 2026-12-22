<?php

declare(strict_types=1);

namespace App\Erp\Admin;

use App\Erp\Activity\ActivityLogger;
use App\Models\User;

/**
 * Opens or closes one page for one person (users.report_pages). The ONE place
 * that writes it: the Users screen and the command line both come through here.
 *
 * Who may decide it is the caller's check. This refuses only what nobody may
 * do: a page that does not exist, and a super admin, who sees every page anyway.
 */
final class ReportPageAccess
{
    public function __construct(private readonly ActivityLogger $activity) {}

    /**
     * @param  string  $how  added to the activity-log line when it was not done on the screen
     * @return bool whether anything changed
     */
    public function set(User $target, string $page, bool $on, User $by, string $how = ''): bool
    {
        if (! array_key_exists($page, User::REPORT_PAGES) || $target->isSuperAdmin() || $target->hasReportPage($page) === $on) {
            return false;
        }

        $pages = is_array($target->report_pages) ? $target->report_pages : [];
        $pages = $on ? array_values(array_unique([...$pages, $page])) : array_values(array_diff($pages, [$page]));
        // A save that was stopped is not a change: nothing is logged for it.
        if (! $target->forceFill(['report_pages' => $pages === [] ? null : $pages])->save()) {
            return false;
        }

        $this->activity->log(
            'user_report_page',
            (string) $target->email,
            ($on ? 'Opened ' : 'Closed ') . User::REPORT_PAGES[$page] . ' for ' . $target->name . $how,
            $by,
        );

        return true;
    }
}
