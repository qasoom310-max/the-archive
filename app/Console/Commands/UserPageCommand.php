<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Erp\Admin\ReportPageAccess;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opens or closes one page for one person, from the command line: the twin of
 * the page ticks in Settings → Users (Website fares, Rent Car Fares, Daily
 * Summary...), for when the owner says it and nobody is at that screen.
 *
 *   php artisan user:page --workspace=7                       who is here, and the pages each one has
 *   php artisan user:page --workspace=7 --user=12 --page=fares                        what would change
 *   php artisan user:page --workspace=7 --user=12 --page=fares --change --said-by=5   open it
 *   ... --off --change --said-by=5                                                    close it again
 *
 * The same rule as the screen: only the owner (a super admin of that database)
 * decides it, and a super admin is never given a page, because he sees them all.
 * It goes through {@see ReportPageAccess}, so the activity log reads the same.
 * Asking for what is already so changes nothing, so a run can be repeated.
 *
 * IT PRINTS NAMES. On the live server run it only through its sealed workflow
 * (user-page.yml), never into a log anyone can read.
 */
final class UserPageCommand extends Command
{
    protected $signature = 'user:page
        {--workspace= : The workspace id. Left out: the database this runs on}
        {--user= : The user id. Left out: list the people here and the pages each one has}
        {--page= : The page to open for that person, by its key (the list shows the keys)}
        {--off : Close the page for that person instead of opening it}
        {--change : Do it. Without it, nothing is changed}
        {--said-by= : With --change: the user id of the owner who decided it}';

    protected $description = 'Opens or closes one page (Website fares, Rent Car Fares...) for one person. Prints names: sealed output only.';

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
            if (! Schema::hasColumn('users', 'report_pages')) {
                throw new RuntimeException('This database cannot keep pages per person yet.');
            }

            $who = $this->option('user');

            return $who === null || $who === '' ? $this->listPeople() : $this->setPage((string) $who);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');

            return self::FAILURE;
        }
    }

    /** Everyone in this database, with the pages each one was given by name. */
    private function listPeople(): int
    {
        $people = User::query()->orderByDesc('is_super_admin')->orderByDesc('is_admin')->orderBy('name')->get();
        $this->line('People in this database: ' . $people->count());
        foreach ($people as $person) {
            $this->line('  ' . $this->describe($person) . ': ' . $this->pagesOf($person));
        }
        $this->line('');
        $this->line('Pages, by key:');
        foreach (User::REPORT_PAGES as $key => $label) {
            $this->line('  ' . $key . ' = ' . $label);
        }
        $this->line('Listed only. Nothing was changed.');

        return self::SUCCESS;
    }

    private function setPage(string $who): int
    {
        $target = ctype_digit($who) ? User::query()->find((int) $who) : null;
        if (! $target instanceof User) {
            throw new RuntimeException('--user must be the number of a user here.');
        }
        $page = $this->option('page');
        if (! is_string($page) || ! array_key_exists($page, User::REPORT_PAGES)) {
            throw new RuntimeException('--page must be one of: ' . implode(', ', array_keys(User::REPORT_PAGES)) . '.');
        }
        if ($target->isSuperAdmin()) {
            throw new RuntimeException($this->describe($target) . ' is an owner and sees every page already.');
        }

        $on = $this->option('off') !== true;
        $label = User::REPORT_PAGES[$page];
        $this->line($this->describe($target) . ': ' . $this->pagesOf($target));

        if ($target->hasReportPage($page) === $on) {
            $this->line($label . ' is already ' . ($on ? 'open' : 'closed') . ' for this person. Nothing was changed.');

            return self::SUCCESS;
        }

        if ($this->option('change') !== true) {
            $this->line('Would ' . ($on ? 'open ' : 'close ') . $label . ' for this person. Listed only. Nothing was changed.');

            return self::SUCCESS;
        }

        $saidBy = $this->option('said-by');
        $owner = is_string($saidBy) && ctype_digit($saidBy) ? User::query()->find((int) $saidBy) : null;
        if (! $owner instanceof User || ! $owner->isSuperAdmin()) {
            throw new RuntimeException('--said-by must be the number of an owner here: only the owner gives a page.');
        }

        if (! app(ReportPageAccess::class)->set($target, $page, $on, $owner, ' (from the command line, on the word of ' . $owner->name . ')')) {
            throw new RuntimeException('The page could not be changed.');
        }

        $this->line(($on ? 'Opened ' : 'Closed ') . $label . ' for this person. Now: ' . $this->pagesOf($target));

        return self::SUCCESS;
    }

    private function describe(User $person): string
    {
        $role = match (true) {
            $person->isSuperAdmin() => 'owner',
            $person->isAdmin() => 'admin',
            $person->isAccountant() => 'accountant',
            default => 'staff',
        };

        return sprintf('#%d "%s" (%s%s)', $person->id, trim((string) $person->name), $role, ($person->getAttribute('is_paused') ?? false) === true ? ', paused' : '');
    }

    /** The pages given to this person by name, as the screen labels them. */
    private function pagesOf(User $person): string
    {
        $pages = is_array($person->report_pages) ? $person->report_pages : [];
        $labels = array_map(static fn (string $key): string => User::REPORT_PAGES[$key] ?? $key, $pages);

        return $labels === [] ? 'no page given by name' : implode(', ', $labels);
    }
}
