<?php

declare(strict_types=1);

namespace App\Erp\ItTasks;

use App\Erp\Notifications\NotificationItem;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * IT tasks on the bell (and so as a pop-up on the phone when a number rises):
 * tasks nobody has started, for the people who work as IT; something new on a
 * task, for them too; and "IT answered you" for the person who asked. Each one
 * goes away by itself once the task is opened or started.
 *
 * The numbers sit in the description, never the title: the pop-up service
 * tells an alert apart by its title, and must see "3 became 4", not a new alert.
 *
 * The list is one for every company database, so these alerts are the same
 * whichever database works them out: each is marked "every database", which
 * keeps the pop-up from naming one database and from ringing once per database.
 */
final class ItTaskBell
{
    /** @return list<NotificationItem> */
    public static function for(Authenticatable $user): array
    {
        if (! $user instanceof User || ! ItDesk::ready()) {
            return [];
        }

        $counts = app(ItDesk::class)->countsFor($user);
        $group = (string) __('IT tasks');
        $items = [];

        if ($counts['waiting'] > 0) {
            $items[] = new NotificationItem(
                title: (string) __('IT tasks are waiting'),
                description: (string) trans_choice('{1} :count task from the team is waiting to be started|[2,*] :count tasks from the team are waiting to be started', $counts['waiting'], ['count' => $counts['waiting']]),
                url: url('/it-tasks'),
                level: 'warning',
                group: $group,
                everyDatabase: true,
            );
        }

        if ($counts['news'] > 0) {
            $items[] = new NotificationItem(
                title: (string) __('Something new on IT tasks'),
                description: (string) trans_choice('{1} :count task has a reply you have not opened|[2,*] :count tasks have a reply you have not opened', $counts['news'], ['count' => $counts['news']]),
                url: url('/it-tasks'),
                level: 'info',
                group: $group,
                everyDatabase: true,
            );
        }

        if ($counts['answered'] > 0) {
            $items[] = new NotificationItem(
                title: (string) __('IT answered you'),
                description: (string) trans_choice('{1} :count of your IT tasks has an answer you have not opened|[2,*] :count of your IT tasks have an answer you have not opened', $counts['answered'], ['count' => $counts['answered']]),
                url: url('/it-tasks'),
                level: 'info',
                group: $group,
                everyDatabase: true,
            );
        }

        return $items;
    }
}
