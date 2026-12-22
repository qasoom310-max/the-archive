<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Tenancy\WorkspaceManager;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * `user:page` opens or closes one page for one person from the command line,
 * by the same rule as the page ticks in Settings → Users: the owner decides,
 * and what he decided is in the activity log.
 */
final class UserPageCommandTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['name' => 'Owner O', 'is_admin' => true, 'is_super_admin' => true]);
        $this->clerk = User::factory()->create(['name' => 'Desk Clerk', 'report_pages' => ['rent_fares']]);
    }

    /** @param  array<string, mixed>  $options */
    private function page(array $options): PendingCommand
    {
        $command = $this->artisan('user:page', $options);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    /** @return list<string> */
    private function pages(User $person): array
    {
        return User::query()->findOrFail($person->id)->report_pages ?? [];
    }

    public function test_with_no_user_it_lists_the_people_and_their_pages(): void
    {
        $this->page([])
            ->expectsOutputToContain('"Owner O" (owner)')
            ->expectsOutputToContain('"Desk Clerk" (staff): Rent Car Fares')
            ->expectsOutputToContain('fares = Website fares')
            ->expectsOutputToContain('Nothing was changed.')
            ->assertSuccessful();
    }

    public function test_without_change_it_only_says_what_it_would_do(): void
    {
        $this->page(['--user' => (string) $this->clerk->id, '--page' => 'fares'])
            ->expectsOutputToContain('Would open Website fares for this person.')
            ->assertSuccessful();

        $this->assertSame(['rent_fares'], $this->pages($this->clerk));
        $this->assertSame(0, ActivityLog::query()->count());
    }

    public function test_on_the_owners_word_it_opens_the_page_and_the_person_can_then_open_it(): void
    {
        $this->assertFalse($this->clerk->seesReportPage('fares'));

        $this->page(['--user' => (string) $this->clerk->id, '--page' => 'fares', '--change' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('Opened Website fares for this person. Now: Rent Car Fares, Website fares')
            ->assertSuccessful();

        $this->assertSame(['rent_fares', 'fares'], $this->pages($this->clerk));
        $this->assertTrue(User::query()->findOrFail($this->clerk->id)->seesReportPage('fares'));

        // The activity log says who decided it and that nobody pressed it on the screen.
        $entry = ActivityLog::query()->sole();
        $this->assertSame('user_report_page', $entry->action);
        $this->assertSame($this->owner->id, (int) $entry->user_id);
        $this->assertSame('Opened Website fares for Desk Clerk (from the command line, on the word of Owner O)', $entry->description);

        // A second run (a lost connection, say) changes nothing and logs nothing more.
        $this->page(['--user' => (string) $this->clerk->id, '--page' => 'fares', '--change' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('Website fares is already open for this person.')
            ->assertSuccessful();
        $this->assertSame(['rent_fares', 'fares'], $this->pages($this->clerk));
        $this->assertSame(1, ActivityLog::query()->count());
    }

    public function test_off_closes_the_page_again(): void
    {
        $this->page(['--user' => (string) $this->clerk->id, '--page' => 'rent_fares', '--off' => true, '--change' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('Closed Rent Car Fares for this person. Now: no page given by name')
            ->assertSuccessful();

        // Nothing left is stored as nothing, the way the Users screen leaves it.
        $this->assertNull(User::query()->findOrFail($this->clerk->id)->report_pages);
        $this->assertSame('Closed Rent Car Fares for Desk Clerk (from the command line, on the word of Owner O)', ActivityLog::query()->sole()->description);
    }

    public function test_it_does_not_say_done_when_the_change_was_not_stored(): void
    {
        // Something stops the save (here: a listener that refuses it).
        User::saving(static fn (): bool => false);

        $this->page(['--user' => (string) $this->clerk->id, '--page' => 'fares', '--change' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('The page could not be changed. Nothing was changed.')
            ->assertFailed();

        $this->assertSame(['rent_fares'], $this->pages($this->clerk));
        $this->assertSame(0, ActivityLog::query()->count());
    }

    public function test_only_an_owner_of_that_database_can_be_named_as_having_decided_it(): void
    {
        $admin = User::factory()->create(['name' => 'Plain Admin', 'is_admin' => true]);

        foreach ([(string) $admin->id, (string) $this->clerk->id, '987654', '', 'owner'] as $saidBy) {
            $this->page(['--user' => (string) $this->clerk->id, '--page' => 'fares', '--change' => true, '--said-by' => $saidBy])
                ->expectsOutputToContain('only the owner gives a page')
                ->assertFailed();
        }
        // Left out altogether is refused the same way.
        $this->page(['--user' => (string) $this->clerk->id, '--page' => 'fares', '--change' => true])->assertFailed();

        $this->assertSame(['rent_fares'], $this->pages($this->clerk));
        $this->assertSame(0, ActivityLog::query()->count());
    }

    public function test_a_wrong_person_or_page_is_refused_and_an_owner_is_never_given_a_page(): void
    {
        $said = ['--change' => true, '--said-by' => (string) $this->owner->id];

        $this->page(['--user' => '987654', '--page' => 'fares'] + $said)->expectsOutputToContain('--user must be the number of a user here.')->assertFailed();
        $this->page(['--user' => 'Desk Clerk', '--page' => 'fares'] + $said)->assertFailed();
        $this->page(['--user' => (string) $this->clerk->id, '--page' => 'payroll'] + $said)->expectsOutputToContain('--page must be one of: fares,')->assertFailed();
        $this->page(['--user' => (string) $this->clerk->id] + $said)->assertFailed();
        $this->page(['--user' => (string) $this->owner->id, '--page' => 'fares'] + $said)->expectsOutputToContain('sees every page already')->assertFailed();

        $this->assertSame(['rent_fares'], $this->pages($this->clerk));
        $this->assertNull(User::query()->findOrFail($this->owner->id)->report_pages);
        $this->assertSame(0, ActivityLog::query()->count());
    }

    public function test_the_person_is_looked_up_in_the_company_named_and_nowhere_else(): void
    {
        $workspaces = app(WorkspaceManager::class);
        $shop = $workspaces->provision('Second shop', $this->owner, []);
        $path = $shop->databasePath();
        $this->assertNotNull($path);
        // The same numbers mean other people there: its own owner and its own clerk.
        [$shopOwner, $shopClerk] = $workspaces->withTenant($path, function (): array {
            $owner = User::query()->where('is_super_admin', true)->first()
                ?? User::factory()->create(['name' => 'Shop Owner', 'is_admin' => true, 'is_super_admin' => true]);

            return [(int) $owner->id, (int) User::factory()->create(['name' => 'Shop Clerk'])->id];
        });

        $this->page(['--workspace' => (string) $shop->id, '--user' => (string) $shopClerk, '--page' => 'fares', '--change' => true, '--said-by' => (string) $shopOwner])
            ->expectsOutputToContain('"Shop Clerk" (staff)')
            ->expectsOutputToContain('Opened Website fares for this person.')
            ->assertSuccessful();

        $inShop = $workspaces->withTenant($path, fn (): array => User::query()->findOrFail($shopClerk)->report_pages ?? []);
        $this->assertSame(['fares'], $inShop);
        // Nobody on Main was touched, whatever their number.
        $this->assertSame(['rent_fares'], $this->pages($this->clerk));
        $this->assertSame([], User::query()->where('id', '!=', $this->clerk->id)->whereNotNull('report_pages')->pluck('id')->all());

        $this->page(['--workspace' => '987654', '--user' => (string) $this->clerk->id, '--page' => 'fares'])
            ->expectsOutputToContain('There is no workspace 987654.')->assertFailed();
        $this->page(['--workspace' => 'second-shop'])->expectsOutputToContain('The workspace must be a number.')->assertFailed();
    }
}
