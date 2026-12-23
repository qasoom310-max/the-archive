<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Console\DoubleBills;
use Modules\Limousine\Livewire\PettyDriverAccount;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Services\PettyCash;
use Modules\Limousine\Services\PettyDoubleBills;
use Tests\TestCase;

/**
 * A pile of a driver's papers entered a second time, weeks later: every bill
 * of it counts twice on his cash, and the office reads "we owe him" for money
 * nobody owes. `PettyDoubleBills` finds the repeats and `limo:double-bills`
 * deletes the newer copies, only the ones that are sure.
 */
final class LimoDoubleBillsTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
        // A module's commands register at boot, before this test installed it.
        $this->app->make(Kernel::class)->registerCommand(new DoubleBills());

        $this->owner = User::factory()->create(['name' => 'Owner O', 'is_admin' => true, 'is_super_admin' => true]);
        app(PettyCash::class)->topUp(5000, '2026-10-01', null, 'Owner O');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function driverWithCash(string $name): LimoDriver
    {
        $driver = LimoDriver::query()->create(['name' => $name]);
        $this->assertNotNull(app(PettyCash::class)->issue($driver, 100, '2026-10-01', null, 'Office'));

        return $driver;
    }

    /** A bill saved in Expenses on `$enteredOn` and counted on the driver's cash. */
    private function enter(LimoDriver $driver, float $amount, string $billDate, string $enteredOn, string $payee = 'Station'): LimoPettyLine
    {
        Carbon::setTestNow($enteredOn . ' 12:00:00');
        $expense = $this->expense($driver, $amount, $billDate, $payee);
        $advance = LimoPettyAdvance::query()->where('driver_id', $driver->id)->firstOrFail();
        $line = app(PettyCash::class)->addExpenseAsReceipt($advance, $expense);
        $this->assertNotNull($line);

        return $line;
    }

    private function expense(LimoDriver $driver, float $amount, string $billDate, string $payee = 'Station'): LimoExpense
    {
        $expense = new LimoExpense();
        // Created the way Scan a bill does: the screen decides the petty cash itself.
        $expense->countOnPettyCash = false;
        $expense->fill(['date' => $billDate, 'category' => 'fuel', 'amount' => $amount, 'payee' => $payee, 'driver_id' => $driver->id]);
        $expense->save();
        $expense->forceFill(['original_received_at' => Carbon::now(), 'original_received_by' => 'Office'])->saveQuietly();

        return LimoExpense::query()->findOrFail($expense->id);
    }

    /**
     * His October papers entered in November, then the same pile again in
     * December: three read the same, one a few fils off, and one new bill.
     *
     * @return array{driver: LimoDriver, first: list<LimoPettyLine>, again: list<LimoPettyLine>, off: LimoPettyLine, fresh: LimoPettyLine}
     */
    private function pileEnteredAgain(string $name = 'Salim'): array
    {
        $driver = $this->driverWithCash($name);
        $papers = [[5.0, '2026-10-01'], [7.25, '2026-10-02'], [12.0, '2026-10-04'], [3.1, '2026-10-03']];
        $first = [];
        foreach ($papers as [$amount, $date]) {
            $first[] = $this->enter($driver, $amount, $date, '2026-11-18');
        }
        $again = [];
        foreach (array_slice($papers, 0, 3) as [$amount, $date]) {
            $again[] = $this->enter($driver, $amount, $date, '2026-12-21');
        }
        $off = $this->enter($driver, 3.15, '2026-10-03', '2026-12-21');
        $fresh = $this->enter($driver, 9.999, '2026-10-09', '2026-12-21');

        return ['driver' => $driver, 'first' => $first, 'again' => $again, 'off' => $off, 'fresh' => $fresh];
    }

    /** @param  array<string, mixed>  $options */
    private function run_(array $options = []): \Illuminate\Testing\PendingCommand
    {
        $command = $this->artisan('limo:double-bills', $options);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);

        return $command;
    }

    public function test_a_pile_entered_again_is_sure_and_what_reads_differently_needs_a_look(): void
    {
        $pile = $this->pileEnteredAgain();

        $pairs = app(PettyDoubleBills::class)->forDriver($pile['driver']->id);

        $sure = array_values(array_filter($pairs, static fn (array $p): bool => $p['kind'] === PettyDoubleBills::SURE));
        $look = array_values(array_filter($pairs, static fn (array $p): bool => $p['kind'] === PettyDoubleBills::LOOK));
        $this->assertCount(3, $sure);
        // The older copy is kept, the newer one is the extra.
        $this->assertSame(array_map(static fn (LimoPettyLine $l): int => $l->id, array_slice($pile['first'], 0, 3)), array_map(static fn (array $p): ?int => $p['keep']['line_id'], $sure));
        $this->assertSame(array_map(static fn (LimoPettyLine $l): int => $l->id, $pile['again']), array_map(static fn (array $p): ?int => $p['extra']['line_id'], $sure));
        $this->assertSame([PettyDoubleBills::WHY_FIGURES], array_values(array_unique(array_column($sure, 'why'))));

        // The one read a few fils off is for a person to decide; the new bill is not listed at all.
        $this->assertCount(1, $look);
        $this->assertSame($pile['off']->id, $look[0]['extra']['line_id']);
        $this->assertSame($pile['first'][3]->id, $look[0]['keep']['line_id']);
        $this->assertSame(PettyDoubleBills::WHY_AMOUNT, $look[0]['why']);
        $this->assertNotContains($pile['fresh']->id, array_map(static fn (array $p): ?int => $p['extra']['line_id'], $pairs));
    }

    public function test_one_look_alike_among_many_new_bills_is_not_sure(): void
    {
        $driver = $this->driverWithCash('Karim');
        $old = $this->enter($driver, 5.0, '2026-10-01', '2026-11-23');
        // A day of new papers; one of them shares an amount and a date with an older bill.
        $twin = $this->enter($driver, 5.0, '2026-10-01', '2026-12-20');
        foreach ([6.1, 7.2, 8.3, 9.4, 10.5] as $i => $amount) {
            $this->enter($driver, $amount, '2026-11-0' . ($i + 1), '2026-12-20');
        }

        $pairs = app(PettyDoubleBills::class)->forDriver($driver->id);

        $this->assertCount(1, $pairs);
        $this->assertSame(PettyDoubleBills::LOOK, $pairs[0]['kind']);
        $this->assertSame($old->id, $pairs[0]['keep']['line_id']);
        $this->assertSame($twin->id, $pairs[0]['extra']['line_id']);
    }

    public function test_the_same_amount_under_another_date_counts_only_inside_a_pile_entered_again(): void
    {
        // Inside the pile: the reader took another date the second time.
        $pile = $this->pileEnteredAgain();
        $old = $this->enter($pile['driver'], 11.231, '2026-11-18', '2026-11-18');
        $reread = $this->enter($pile['driver'], 11.231, '2026-10-15', '2026-12-21');

        $pairs = app(PettyDoubleBills::class)->forDriver($pile['driver']->id);
        $mine = array_values(array_filter($pairs, static fn (array $p): bool => $p['extra']['line_id'] === $reread->id));
        $this->assertCount(1, $mine);
        $this->assertSame(PettyDoubleBills::LOOK, $mine[0]['kind']);
        $this->assertSame(PettyDoubleBills::WHY_DATE, $mine[0]['why']);
        $this->assertSame($old->id, $mine[0]['keep']['line_id']);

        // On an ordinary day the same amount on two dates is two fuel bills: nothing is listed.
        $driver = $this->driverWithCash('Karim');
        $this->enter($driver, 10.0, '2026-10-05', '2026-11-23');
        $this->enter($driver, 10.0, '2026-11-09', '2026-12-15');
        $this->assertSame([], app(PettyDoubleBills::class)->forDriver($driver->id));
    }

    public function test_the_rest_of_a_pile_stays_recognised_while_it_is_being_cleared(): void
    {
        $pile = $this->pileEnteredAgain();
        $this->enter($pile['driver'], 11.231, '2026-11-18', '2026-11-18');
        $reread = $this->enter($pile['driver'], 11.231, '2026-10-15', '2026-12-21');
        $doubles = app(PettyDoubleBills::class);
        $this->actingAs($this->owner);
        $kinds = static function (array $pairs): array {
            $out = [];
            foreach ($pairs as $pair) {
                $out[(int) $pair['extra']['line_id']] = $pair['kind'] . ':' . $pair['why'];
            }

            return $out;
        };

        // One by one: what is left of the pile is still sure after every delete.
        foreach ($pile['again'] as $n => $line) {
            $this->assertNull($doubles->removeExtra($pile['driver']->id, $line->id, 'Owner O'));
            $left = $kinds($doubles->forDriver($pile['driver']->id));
            foreach (array_slice($pile['again'], $n + 1) as $later) {
                $this->assertSame('sure:figures', $left[$later->id] ?? null);
            }
        }

        // The bill that stayed remembers which day its second entry had been entered.
        $this->assertSame('2026-12-21', LimoPettyLine::query()->findOrFail($pile['first'][0]->id)->double_removed_on?->toDateString());
        // And the ones that only read differently are still listed for a person to compare.
        $left = $kinds($doubles->forDriver($pile['driver']->id));
        $this->assertSame('look:date', $left[$reread->id] ?? null);
        $this->assertSame('look:amount', $left[$pile['off']->id] ?? null);
        $this->assertCount(2, $left);
    }

    public function test_an_older_bill_answers_for_one_newer_bill_only(): void
    {
        $driver = $this->driverWithCash('Nabil');
        $this->enter($driver, 5.0, '2026-10-01', '2026-11-18');
        $this->enter($driver, 8.0, '2026-10-02', '2026-11-18');
        // Entered again, and with them a REAL second 5.000 bill of the same day.
        $this->enter($driver, 5.0, '2026-10-01', '2026-12-21');
        $this->enter($driver, 8.0, '2026-10-02', '2026-12-21');
        $real = $this->enter($driver, 5.0, '2026-10-01', '2026-12-21');

        $pairs = app(PettyDoubleBills::class)->forDriver($driver->id);

        $this->assertCount(2, $pairs);
        $this->assertNotContains($real->id, array_map(static fn (array $p): ?int => $p['extra']['line_id'], $pairs));
    }

    public function test_without_change_it_only_lists(): void
    {
        $pile = $this->pileEnteredAgain();
        $bills = LimoPettyLine::query()->count();

        $this->run_()
            ->expectsOutputToContain('driver ' . $pile['driver']->id . ' Salim | he holds 35.251')
            ->expectsOutputToContain('with the 3 sure ones gone (24.250): he holds 59.501')
            ->expectsOutputToContain('2026-12-21 = 5 bills')
            ->expectsOutputToContain('ALL: sure 3 = 24.250 | needs a look 1')
            ->expectsOutputToContain('drivers ' . $pile['driver']->id . ', expect 3.')
            ->expectsOutputToContain('Listed only. Nothing was changed.')
            ->assertSuccessful();

        $this->assertSame($bills, LimoPettyLine::query()->count());
        $this->assertSame($bills, LimoExpense::query()->count());
    }

    public function test_deleting_needs_the_drivers_who_decided_and_the_right_count(): void
    {
        $pile = $this->pileEnteredAgain();
        $id = (string) $pile['driver']->id;
        $bills = LimoPettyLine::query()->count();

        // Nothing for everybody at once.
        $this->run_(['--change' => true, '--said-by' => (string) $this->owner->id, '--expect' => '3'])->assertFailed();
        // Somebody must have decided.
        $this->run_(['--change' => true, '--driver' => [$id], '--expect' => '3'])->assertFailed();
        // The number the list gave, or nothing.
        $this->run_(['--change' => true, '--driver' => [$id], '--said-by' => (string) $this->owner->id])->assertFailed();
        $this->run_(['--change' => true, '--driver' => [$id], '--said-by' => (string) $this->owner->id, '--expect' => '4'])
            ->expectsOutputToContain('Expected 4 bills, found 3. Nothing was changed.')->assertFailed();

        $this->assertSame($bills, LimoPettyLine::query()->count());
        $this->assertSame($bills, LimoExpense::query()->count());
    }

    public function test_the_newer_copies_are_deleted_from_his_cash_and_from_expenses(): void
    {
        $pile = $this->pileEnteredAgain();
        $other = $this->pileEnteredAgain('Other');
        $id = (string) $pile['driver']->id;
        $petty = app(PettyCash::class);
        $before = $petty->driverAccount($pile['driver']->id)['holds'];
        $otherBefore = $petty->driverAccount($other['driver']->id)['holds'];
        $extraExpenses = array_map(static fn (LimoPettyLine $l): int => (int) $l->expense_id, $pile['again']);

        $this->run_(['--change' => true, '--driver' => [$id], '--said-by' => (string) $this->owner->id, '--expect' => '3'])
            ->expectsOutputToContain('DELETED: 3 extra copies, 24.250')
            ->assertSuccessful();

        // The newer copies are gone from both places; the older ones and the rest stay.
        foreach ($pile['again'] as $line) {
            $this->assertNull(LimoPettyLine::query()->find($line->id));
        }
        $this->assertSame(0, LimoExpense::query()->whereIn('id', $extraExpenses)->count());
        foreach ([...$pile['first'], $pile['off'], $pile['fresh']] as $line) {
            $kept = LimoPettyLine::query()->find($line->id);
            $this->assertNotNull($kept);
            $this->assertNotNull(LimoExpense::query()->find($kept->expense_id));
        }
        $this->assertEqualsWithDelta($before + 24.25, $petty->driverAccount($pile['driver']->id)['holds'], 0.001);
        // A driver who was not named is not touched.
        $this->assertEqualsWithDelta($otherBefore, $petty->driverAccount($other['driver']->id)['holds'], 0.001);

        // Each bill is in the activity log under who decided, and the run itself too.
        $this->assertSame(4, ActivityLog::query()->where('action', 'petty_bill_removed')->where('user_name', 'Owner O')->count());
        // A second run finds nothing more to delete.
        $this->run_(['--driver' => [$id]])->expectsOutputToContain('ALL: sure 0 = 0.000 | needs a look 1')->assertSuccessful();
    }

    public function test_one_that_needs_a_look_is_deleted_only_when_its_line_is_named(): void
    {
        $pile = $this->pileEnteredAgain();
        $id = (string) $pile['driver']->id;
        $owner = (string) $this->owner->id;

        // A line that is not an extra copy stops the whole run.
        $this->run_(['--change' => true, '--driver' => [$id], '--said-by' => $owner, '--expect' => '4', '--also' => [(string) $pile['fresh']->id]])->assertFailed();
        $this->assertNotNull(LimoPettyLine::query()->find($pile['again'][0]->id));

        $this->run_(['--change' => true, '--driver' => [$id], '--said-by' => $owner, '--expect' => '4', '--also' => [(string) $pile['off']->id]])
            ->expectsOutputToContain('DELETED: 4 extra copies, 27.400')
            ->assertSuccessful();

        $this->assertNull(LimoPettyLine::query()->find($pile['off']->id));
        $this->assertNotNull(LimoPettyLine::query()->find($pile['first'][3]->id));
        $this->assertNotNull(LimoPettyLine::query()->find($pile['fresh']->id));
    }

    public function test_a_bill_a_closing_locked_is_listed_but_never_deleted(): void
    {
        $pile = $this->pileEnteredAgain();
        $id = (string) $pile['driver']->id;
        $this->actingAs($this->owner);
        $this->assertNotNull(app(PettyCash::class)->close($pile['driver']->id, 'Owner O'));
        $bills = LimoPettyLine::query()->count();

        $this->run_(['--driver' => [$id]])
            ->expectsOutputToContain('CANNOT BE DELETED: locked')
            ->expectsOutputToContain('ALL: sure 0 = 0.000')
            ->assertSuccessful();
        $this->run_(['--change' => true, '--driver' => [$id], '--said-by' => (string) $this->owner->id, '--expect' => '0'])
            ->expectsOutputToContain('Nothing to delete.')->assertSuccessful();

        $this->assertSame($bills, LimoPettyLine::query()->count());
        $this->assertNotNull(app(PettyDoubleBills::class)->removeExtra($pile['driver']->id, $pile['again'][0]->id, 'Owner O'));
        $this->assertSame($bills, LimoPettyLine::query()->count());
    }

    public function test_an_older_copy_that_is_not_on_his_cash_is_only_pointed_out(): void
    {
        $pile = $this->pileEnteredAgain();
        // An older paper that the office took off his cash; its second entry is on his cash.
        Carbon::setTestNow('2026-11-18 12:00:00');
        $offCash = $this->expense($pile['driver'], 9.999, '2026-10-09');

        $pairs = app(PettyDoubleBills::class)->forDriver($pile['driver']->id);
        $mine = array_values(array_filter($pairs, static fn (array $p): bool => $p['extra']['line_id'] === $pile['fresh']->id));

        $this->assertCount(1, $mine);
        $this->assertSame(PettyDoubleBills::LOOK, $mine[0]['kind']);
        $this->assertSame(PettyDoubleBills::WHY_OFF_CASH, $mine[0]['why']);
        $this->assertNull($mine[0]['keep']['line_id']);
        $this->assertSame($offCash->id, $mine[0]['keep']['expense_id']);

        // Which of the two is right is for a person: neither the page's button nor the command deletes it.
        $this->assertNotNull(app(PettyDoubleBills::class)->removeExtra($pile['driver']->id, $pile['fresh']->id, 'Owner O'));
        $this->run_(['--change' => true, '--driver' => [(string) $pile['driver']->id], '--said-by' => (string) $this->owner->id, '--expect' => '4', '--also' => [(string) $pile['fresh']->id]])
            ->assertFailed();
        $this->assertNotNull(LimoPettyLine::query()->find($pile['fresh']->id));
    }

    public function test_the_one_press_delete_takes_only_a_line_that_is_an_extra_copy(): void
    {
        $pile = $this->pileEnteredAgain();
        $doubles = app(PettyDoubleBills::class);
        $this->actingAs($this->owner);

        // The older copy, and a bill that is in no pair, are refused.
        $this->assertNotNull($doubles->removeExtra($pile['driver']->id, $pile['first'][0]->id, 'Owner O'));
        $this->assertNotNull($doubles->removeExtra($pile['driver']->id, $pile['fresh']->id, 'Owner O'));
        // Another driver's line is refused too.
        $other = $this->pileEnteredAgain('Other');
        $this->assertNotNull($doubles->removeExtra($pile['driver']->id, $other['again'][0]->id, 'Owner O'));

        $this->assertNull($doubles->removeExtra($pile['driver']->id, $pile['again'][0]->id, 'Owner O'));
        $this->assertNull(LimoPettyLine::query()->find($pile['again'][0]->id));
        $this->assertNotNull(LimoPettyLine::query()->find($pile['first'][0]->id));
    }

    public function test_the_drivers_page_lists_them_and_deletes_the_second_entry(): void
    {
        $pile = $this->pileEnteredAgain();
        $this->actingAs($this->owner);
        $petty = app(PettyCash::class);
        $before = $petty->driverAccount($pile['driver']->id)['holds'];

        $page = Livewire::test(PettyDriverAccount::class, ['driver' => $pile['driver']->id])
            ->assertSeeHtml('data-account-doubles')
            ->assertSee('4 bills look entered twice')
            ->assertSeeHtml('data-double="' . $pile['again'][0]->id . '"')
            ->assertSeeHtml('data-delete-all-doubles')
            ->assertDontSeeHtml('data-double="' . $pile['fresh']->id . '"');

        // A line that is not a second entry cannot be deleted through this button.
        $page->call('deleteDouble', $pile['first'][0]->id);
        $page->call('deleteDouble', $pile['fresh']->id);
        $this->assertNotNull(LimoPettyLine::query()->find($pile['first'][0]->id));
        $this->assertNotNull(LimoPettyLine::query()->find($pile['fresh']->id));

        $expense = (int) $pile['again'][0]->expense_id;
        $page->call('deleteDouble', $pile['again'][0]->id)
            ->assertSee('The second entry is deleted. The first one stays.')
            ->assertDontSeeHtml('data-double="' . $pile['again'][0]->id . '"');
        $this->assertNull(LimoPettyLine::query()->find($pile['again'][0]->id));
        $this->assertNull(LimoExpense::query()->find($expense));
        $this->assertNotNull(LimoPettyLine::query()->find($pile['first'][0]->id));
        $this->assertEqualsWithDelta($before + 5.0, $petty->driverAccount($pile['driver']->id)['holds'], 0.001);
    }

    public function test_delete_all_takes_only_the_sure_ones(): void
    {
        $pile = $this->pileEnteredAgain();
        $this->actingAs($this->owner);

        Livewire::test(PettyDriverAccount::class, ['driver' => $pile['driver']->id])
            ->call('deleteAllDoubles')
            ->assertSee('3 second entries are deleted.')
            // The one that reads a little differently is still there for a person to compare.
            ->assertSeeHtml('data-double="' . $pile['off']->id . '"')
            ->assertDontSeeHtml('data-delete-all-doubles');

        foreach ($pile['again'] as $line) {
            $this->assertNull(LimoPettyLine::query()->find($line->id));
        }
        foreach ([...$pile['first'], $pile['off'], $pile['fresh']] as $line) {
            $this->assertNotNull(LimoPettyLine::query()->find($line->id));
        }
    }

    public function test_two_different_bills_is_remembered_and_never_listed_again(): void
    {
        $pile = $this->pileEnteredAgain();
        $this->actingAs($this->owner);

        Livewire::test(PettyDriverAccount::class, ['driver' => $pile['driver']->id])
            ->call('notDouble', $pile['off']->id)
            ->assertSee('Noted: they are two different bills.')
            ->assertDontSeeHtml('data-double="' . $pile['off']->id . '"')
            ->assertSee('3 bills look entered twice');

        $line = LimoPettyLine::query()->findOrFail($pile['off']->id);
        $this->assertNotNull($line->not_double_at);
        $this->assertSame('Owner O', $line->not_double_by);
        // Nothing was deleted, and the command leaves it alone too.
        $this->assertNotNull(LimoExpense::query()->find($line->expense_id));
        $this->run_(['--change' => true, '--driver' => [(string) $pile['driver']->id], '--said-by' => (string) $this->owner->id, '--expect' => '4', '--also' => [(string) $pile['off']->id]])
            ->assertFailed();
        $this->assertNotNull(LimoPettyLine::query()->find($pile['off']->id));
    }

    public function test_only_who_may_delete_a_bill_gets_the_buttons(): void
    {
        $pile = $this->pileEnteredAgain();

        // A manager sees the list, without the delete buttons, and cannot call them.
        $manager = User::factory()->create(['name' => 'Manager M', 'is_admin' => true]);
        $this->actingAs($manager);
        Livewire::test(PettyDriverAccount::class, ['driver' => $pile['driver']->id])
            ->assertSeeHtml('data-account-doubles')
            ->assertDontSeeHtml('data-delete-double')
            ->assertDontSeeHtml('data-delete-all-doubles')
            ->call('deleteDouble', $pile['again'][0]->id)
            ->assertForbidden();
        Livewire::test(PettyDriverAccount::class, ['driver' => $pile['driver']->id])->call('deleteAllDoubles')->assertForbidden();
        $this->assertNotNull(LimoPettyLine::query()->find($pile['again'][0]->id));

        // For now the accountant deletes a bill, so the buttons are hers too.
        $accountant = User::factory()->create(['name' => 'Accountant A', 'is_admin' => true, 'is_accountant' => true]);
        $this->actingAs($accountant);
        Livewire::test(PettyDriverAccount::class, ['driver' => $pile['driver']->id])
            ->assertSeeHtml('data-delete-double')
            ->call('deleteDouble', $pile['again'][0]->id);
        $this->assertNull(LimoPettyLine::query()->find($pile['again'][0]->id));
    }

    public function test_a_driver_with_nothing_entered_twice_has_no_list(): void
    {
        $driver = $this->driverWithCash('Karim');
        $this->enter($driver, 10.0, '2026-10-05', '2026-11-23');
        $this->enter($driver, 12.5, '2026-11-09', '2026-12-15');
        $this->actingAs($this->owner);

        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])->assertDontSeeHtml('data-account-doubles');
    }
}
