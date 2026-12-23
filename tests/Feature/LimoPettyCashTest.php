<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Limousine\Livewire\PettyAdvancePage;
use Modules\Limousine\Livewire\PettyCash;
use Modules\Limousine\Livewire\PettyDriverAccount;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyClosing;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Models\LimoPettyMove;
use Modules\Limousine\Models\LimoPettyTopup;
use Modules\Limousine\Services\PettyCash as PettyCashService;
use Tests\TestCase;

/**
 * Petty cash as ONE RUNNING ACCOUNT PER DRIVER (the owner, 2026-12-15).
 *
 * What a driver holds is all the cash given to him, less his bills, less
 * cash he handed back, less what the owner decided not to collect. Below
 * zero we owe him, and that is only shown: nobody is paid from the office
 * cash for it. The office record is the truth: nobody confirms a hand-over.
 * A bill counts only when the office holds its original paper.
 */
final class LimoPettyCashTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
    }

    private function asManager(): User
    {
        $user = User::factory()->create(['is_admin' => true, 'name' => 'Mohmd']);
        $this->actingAs($user);

        return $user;
    }

    private function asAccountant(): User
    {
        $user = User::factory()->create(['is_admin' => true, 'is_accountant' => true, 'name' => 'Amal']);
        $this->actingAs($user);

        return $user;
    }

    private function asOwner(): User
    {
        $user = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'name' => 'Qassim']);
        $this->actingAs($user);

        return $user;
    }

    private function driver(string $name = 'Hassan'): LimoDriver
    {
        return LimoDriver::query()->create(['name' => $name, 'phone' => '39000001']);
    }

    private function petty(): PettyCashService
    {
        return app(PettyCashService::class);
    }

    /** Office cash topped up and cash given to a new driver. */
    private function issued(float $topUp = 200, float $amount = 100): LimoPettyAdvance
    {
        $this->petty()->topUp($topUp, '2026-09-01', null, 'Qassim');

        $advance = $this->petty()->issue($this->driver(), $amount, '2026-09-02', null, 'Mohmd');
        $this->assertNotNull($advance);

        return $advance;
    }

    /** A bill in Expenses for a driver; with `$paper` the office holds its original. */
    private function bill(LimoDriver $driver, float $amount, bool $paper = true, string $date = '2026-09-03'): LimoExpense
    {
        $expense = new LimoExpense();
        // Created the way Scan a bill does: the screen decides the petty cash itself.
        $expense->countOnPettyCash = false;
        $expense->fill(['date' => $date, 'category' => 'fuel', 'amount' => $amount, 'payee' => 'Station', 'driver_id' => $driver->id]);
        $expense->save();
        if ($paper) {
            $expense->forceFill(['original_received_at' => now(), 'original_received_by' => 'Amal'])->saveQuietly();
        }

        return LimoExpense::query()->findOrFail($expense->id);
    }

    /** The books always add up: top-ups = office cash + what drivers hold + bills + not collected. */
    private function assertBooksAddUp(): void
    {
        $petty = $this->petty();
        $this->assertEqualsWithDelta(
            (float) LimoPettyTopup::query()->sum('amount'),
            $petty->floatBalance() + array_sum($petty->driverBalances())
                + (float) LimoPettyLine::query()->sum('amount')
                + (float) LimoPettyMove::query()->where('kind', 'written_off')->whereNull('voided_at')->sum('amount'),
            0.001,
            'Top-ups must equal office cash + drivers + bills + not collected.',
        );
    }

    public function test_office_cash_is_topups_less_cash_given(): void
    {
        $this->asManager();
        $advance = $this->issued(topUp: 200, amount: 100);

        $this->assertEqualsWithDelta(100.0, $this->petty()->floatBalance(), 0.001);
        $this->assertEqualsWithDelta(100.0, $this->petty()->outstanding(), 0.001);
        // The office record is the truth: nobody confirms it afterwards.
        $this->assertSame(LimoPettyAdvance::STATUS_CONFIRMED, $advance->status);
        $this->assertBooksAddUp();
    }

    /** The desk opens on one row per driver with the one figure. */
    public function test_the_desk_lists_one_row_per_driver_with_what_he_holds(): void
    {
        $this->asManager();
        $petty = $this->petty();
        $petty->topUp(500, '2026-09-01', null, 'Qassim');
        $sohail = $this->driver('Sohail');
        $ali = $this->driver('Ali Makhlooq');
        $petty->issue($sohail, 50, '2026-09-02', null, 'Mohmd');
        $petty->issue($ali, 30, '2026-09-03', null, 'Mohmd');
        $petty->issue($sohail, 20, '2026-09-05', null, 'Mohmd');

        $component = Livewire::test(PettyCash::class);
        $groups = collect($component->viewData('groups'));

        $this->assertCount(2, $groups);
        $this->assertEqualsWithDelta(70.0, $groups->firstWhere('name', 'Sohail')['holds'], 0.001);
        $this->assertEqualsWithDelta(100.0, $groups->firstWhere('name', 'Sohail')['limit'], 0.001);
        // Most cash held first.
        $this->assertSame('Sohail', $groups->first()['name']);
        $component->assertSeeHtml('data-petty-driver="' . $sohail->id . '"')
            ->assertSeeHtml('data-driver-account-link')
            ->assertDontSee('Confirm hand-over')
            ->assertDontSee('Settle');
    }

    public function test_cash_the_office_does_not_hold_cannot_be_given(): void
    {
        $this->asManager();
        $this->petty()->topUp(50, '2026-09-01', null, 'Qassim');

        Livewire::test(PettyCash::class)
            ->call('openIssue')
            ->set('issueDriverId', $this->driver()->id)
            ->set('issueAmount', '80')
            ->call('saveIssue')
            ->assertHasErrors('issueAmount')
            ->assertSee('The office cash does not hold that much');

        $this->assertSame(0, LimoPettyAdvance::query()->count());
    }

    public function test_giving_cash_is_the_managers_not_every_staff_members(): void
    {
        $this->grantEveryone('limousine.petty_cash');
        $this->actingAs(User::factory()->create());
        $driver = $this->driver();

        Livewire::test(PettyCash::class)->call('openIssue')->assertForbidden();
        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->assertDontSeeHtml('data-give-cash')
            ->call('open', 'give')->assertForbidden();
        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])->call('open', 'close')->assertForbidden();
    }

    /** The supervisor accountant (not an admin) runs the whole desk. */
    public function test_the_supervisor_accountant_has_every_petty_cash_option(): void
    {
        $this->grantEveryone('limousine.petty_cash');
        $this->actingAs(User::factory()->create(['is_accountant' => true, 'name' => 'Amal']));
        $driver = $this->driver();

        Livewire::test(PettyCash::class)
            ->assertSee(__('Top up office cash'))
            ->assertSee(__('Give cash'))
            ->assertSee(__('Import'))
            ->call('openTopUp')
            ->set('topAmount', '200')
            ->call('saveTopUp')
            ->assertHasNoErrors()
            ->call('openIssue')
            ->set('issueDriverId', $driver->id)
            ->set('issueAmount', '100')
            ->call('saveIssue')
            ->assertHasNoErrors();

        $advance = LimoPettyAdvance::query()->firstOrFail();
        $this->assertEqualsWithDelta(100.0, $this->petty()->floatBalance(), 0.001);

        Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])
            ->call('openCategory')
            ->set('newCategory', 'Tyre puncture')
            ->call('saveCategory')
            ->assertHasNoErrors();

        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->call('open', 'close')->call('save')->assertHasNoErrors();

        $this->assertSame(LimoPettyAdvance::STATUS_CLEARED, $advance->fresh()?->status);
    }

    /** A supervisor given the desk in full gets every option; another supervisor does not. */
    public function test_a_supervisor_granted_the_petty_cash_desk_has_every_option(): void
    {
        $this->grantEveryone('limousine.petty_cash');
        $driver = $this->driver();

        $this->actingAs(User::factory()->create(['name' => 'Other supervisor']));
        Livewire::test(PettyCash::class)->assertDontSee(__('Give cash'))->call('openIssue')->assertForbidden();

        $abbas = User::factory()->create(['name' => 'Abbas', 'petty_cash_full' => true]);
        $this->assertFalse($abbas->isAccountant(), 'Not made an accountant.');
        $this->assertFalse($abbas->canConfirmPayments(), 'No payment-confirmation power elsewhere.');
        $this->actingAs($abbas);

        Livewire::test(PettyCash::class)
            ->assertSee(__('Top up office cash'))
            ->assertSee(__('Give cash'))
            ->call('openTopUp')->set('topAmount', '200')->call('saveTopUp')->assertHasNoErrors()
            ->call('openIssue')->set('issueDriverId', $driver->id)->set('issueAmount', '100')->call('saveIssue')->assertHasNoErrors();

        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->call('open', 'returned')->set('amount', '40')->call('save')->assertHasNoErrors()
            ->call('open', 'close')->call('save')->assertHasNoErrors();

        $this->assertSame(LimoPettyAdvance::STATUS_CLEARED, LimoPettyAdvance::query()->firstOrFail()->status);
        $this->assertEqualsWithDelta(60.0, $this->petty()->driverAccount($driver->id)['holds'], 0.001);
    }

    public function test_the_migration_grants_abbas_the_desk_by_email(): void
    {
        $abbas = User::factory()->create(['email' => 'HamdanAbbas98@gmail.com']);
        $other = User::factory()->create();

        $migration = require base_path('database/migrations/2026_10_05_100001_add_petty_cash_full_to_users.php');
        $migration->up(); // column already there: only re-grants, idempotent

        $this->assertTrue($abbas->fresh()?->hasFullPettyCash());
        $this->assertFalse($other->fresh()?->hasFullPettyCash());
    }


    /** Each driver may hold 100 unless his own limit says otherwise; the limit is changed on his page. */
    public function test_a_driver_cannot_be_given_more_than_his_limit(): void
    {
        $this->asManager();
        $petty = $this->petty();
        $petty->topUp(1000, '2026-09-01', null, 'Qassim');
        $driver = $this->driver('Sohail');

        $this->assertNotNull($petty->issue($driver, 70, '2026-09-02', null, 'Mohmd'));
        // 70 held + 40 would be 110: over the 100 he may hold.
        $this->assertNull($petty->issue($driver, 40, '2026-09-03', null, 'Mohmd'));
        $this->assertStringContainsString('30.00', (string) $petty->issueProblem($driver, 40));

        $page = Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->assertSeeHtml('data-account-limit')
            ->call('open', 'give')->set('amount', '40')->call('save')
            ->assertHasErrors('amount')
            ->assertSee('Change his limit on his page');
        $this->assertSame(1, LimoPettyAdvance::query()->count());

        // The limit is raised for this driver only, and then the cash goes.
        $page->call('open', 'limit')->assertSet('amount', '100')->set('amount', '150')->call('save')->assertHasNoErrors()
            ->call('open', 'give')->set('amount', '40')->call('save')->assertHasNoErrors()
            ->assertSee('given to Sohail');

        $this->assertEqualsWithDelta(150.0, $petty->limitFor($driver->id), 0.001);
        $this->assertEqualsWithDelta(100.0, $petty->limitFor($this->driver('Other')->id), 0.001);
        $this->assertEqualsWithDelta(110.0, $petty->driverAccount($driver->id)['holds'], 0.001);
        $this->assertBooksAddUp();
    }

    /** The owner's rule: a bill counts only when the office holds its original paper. */
    public function test_a_bill_counts_only_when_the_office_holds_its_paper(): void
    {
        $this->asAccountant();
        $sam = $this->driver('Sam');
        $petty = $this->petty();
        $petty->topUp(500, now()->toDateString(), null, 'Owner');
        $petty->issue($sam, 50, now()->subDays(3)->toDateString(), null, 'Abbas');
        $new = $petty->issue($sam, 30, now()->toDateString(), null, 'Abbas');
        $this->assertNotNull($new);

        // Typed in Expenses, no paper recorded: nothing comes off; it waits on his page.
        $typed = LimoExpense::query()->create(['date' => now()->toDateString(), 'category' => 'fuel', 'amount' => 12, 'payee' => 'Station', 'driver_id' => $sam->id]);
        $this->assertSame(80.0, $petty->outstanding());
        $this->assertCount(1, $petty->unlinkedExpensesForDriver($sam->id));

        $page = Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSeeHtml('data-waiting-bill="' . $typed->id . '"')
            ->assertSee('Paper not received')
            ->assertSeeHtml('data-count-bill-paper');

        // Without saying the paper is in hand it is refused.
        $page->call('countBill', $typed->id, false);
        $this->assertSame(80.0, $petty->outstanding());

        // "I hold the paper": recorded under the accountant's name, and it counts.
        $page->call('countBill', $typed->id, true)->assertSee('now counts as paid from the cash we gave him');
        $this->assertSame(68.0, $petty->outstanding());
        $this->assertSame('Amal', $typed->fresh()?->original_received_by);

        // The paper arriving later on another bill counts it by itself, once.
        $later = LimoExpense::query()->create(['date' => now()->toDateString(), 'category' => 'parking', 'amount' => 3, 'payee' => 'Car park', 'driver_id' => $sam->id]);
        $this->assertSame(68.0, $petty->outstanding());
        $later->forceFill(['original_received_at' => now(), 'original_received_by' => 'Amal'])->save();
        $this->assertSame(65.0, $petty->outstanding());
        $later->forceFill(['notes' => 'checked'])->save();
        $this->assertSame(65.0, $petty->outstanding());
        $this->assertSame(2, LimoPettyLine::query()->count());

        // A corrected amount follows while the bill is open.
        $later->forceFill(['amount' => 5])->save();
        $this->assertSame(63.0, $petty->outstanding());
        $this->assertBooksAddUp();
    }

    /** "Not from the cash we gave him (the office paid it)" is remembered: the bill is never swept onto his cash. */
    public function test_a_bill_the_company_paid_never_lands_on_his_cash(): void
    {
        $this->asAccountant();
        $sam = $this->driver('Sam');
        $petty = $this->petty();
        $petty->topUp(500, '2026-09-01', null, 'Owner');
        $petty->issue($sam, 50, '2026-09-02', null, 'Abbas');
        $company = $this->bill($sam, 20);
        $his = $this->bill($sam, 8);

        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSeeHtml('data-add-all-bills')
            ->call('excludeBill', $company->id)
            ->assertSee('is marked: not from the cash we gave him')
            ->assertDontSeeHtml('data-waiting-bill="' . $company->id . '"')
            ->call('addAllBills');

        $this->assertNotNull($company->fresh()?->getAttribute('petty_excluded_at'));
        $this->assertSame(42.0, $petty->driverAccount($sam->id)['holds']);
        $this->assertSame([$his->id], LimoPettyLine::query()->pluck('expense_id')->all());

        // Saving it again later does not sneak it on either.
        $again = LimoExpense::query()->findOrFail($company->id);
        $again->forceFill(['notes' => 'edited'])->save();
        $this->assertSame(42.0, $petty->driverAccount($sam->id)['holds']);
    }

    /**
     * The way back (the owner, 2026-12-20, after a month of bills was marked
     * by a slip with nothing on screen to undo it): a marked bill stays listed
     * with who marked it, and "Put back" makes it undecided again. Nothing
     * counts and no paper is claimed by putting it back.
     */
    public function test_a_bill_marked_by_mistake_is_listed_and_can_be_put_back(): void
    {
        $accountant = $this->asAccountant();
        $sam = $this->driver('Sam');
        $petty = $this->petty();
        $petty->topUp(500, '2026-09-01', null, 'Owner');
        $petty->issue($sam, 50, '2026-09-02', null, 'Desk');
        $slip = $this->bill($sam, 20);
        $this->bill($sam, 8, paper: false);

        $page = Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSee('Paid from the cash we gave him')
            ->assertSee('I hold the paper: paid from the cash we gave him')
            ->assertSee('Not from the cash we gave him (the office paid it)')
            ->assertDontSeeHtml('data-account-marked')
            ->call('excludeBill', $slip->id)
            ->assertSee('Press Put back in the list below')
            ->assertDontSeeHtml('data-waiting-bill="' . $slip->id . '"')
            ->assertSeeHtml('data-marked-bill="' . $slip->id . '"')
            ->assertSee('1 bill marked: not from the cash we gave him')
            ->assertSee('Marked by ' . $accountant->name)
            ->assertSeeHtml('data-put-back');

        $this->assertSame([$slip->id], $petty->excludedExpensesForDriver($sam->id)->modelKeys());
        $this->assertSame(50.0, $petty->driverAccount($sam->id)['holds']);

        $page->call('putBackBill', $slip->id)
            ->assertSee('is back with the bills to decide')
            ->assertSeeHtml('data-waiting-bill="' . $slip->id . '"')
            ->assertDontSeeHtml('data-account-marked');

        $back = $slip->fresh();
        $this->assertNotNull($back);
        $this->assertNull($back->getAttribute('petty_excluded_at'));
        $this->assertNull($back->getAttribute('petty_excluded_by'));
        $this->assertSame(0, LimoPettyLine::query()->count());
        $this->assertSame(50.0, $petty->driverAccount($sam->id)['holds']);
        $this->assertCount(2, $petty->unlinkedExpensesForDriver($sam->id));
        $this->assertCount(0, $petty->excludedExpensesForDriver($sam->id));

        // Decided again, the right way this time.
        $page->call('countBill', $slip->id, false)->assertSee('now counts as paid from the cash we gave him');
        $this->assertSame(30.0, $petty->driverAccount($sam->id)['holds']);

        // A press on a bill that is not marked any more changes nothing.
        $page->call('putBackBill', $slip->id)->assertSee('not in this list any more');
        // Nor does the menu action on a bill already on his cash: it is not marked, and the page does not say it is.
        $page->call('excludeBill', $slip->id)->assertSee('is not waiting to be decided any more');
        $this->assertNull($slip->fresh()?->getAttribute('petty_excluded_at'));
        $this->assertSame(30.0, $petty->driverAccount($sam->id)['holds']);
        $this->assertSame(1, LimoPettyLine::query()->count());
        $this->assertBooksAddUp();
    }

    /** Who puts a bill back: whoever marked it, or the owner. A bill the owner took off his cash stays the owner's call. */
    public function test_only_who_marked_a_bill_or_the_owner_puts_it_back(): void
    {
        $owner = $this->asOwner();
        $sam = $this->driver('Sam');
        $petty = $this->petty();
        $petty->topUp(500, '2026-09-01', null, 'Owner');
        $advance = $petty->issue($sam, 50, '2026-09-02', null, 'Desk');
        $this->assertNotNull($advance);
        $taken = $this->bill($sam, 20);
        $line = $petty->addExpenseAsReceipt($advance, $taken);
        $this->assertNotNull($line);

        // The owner takes a bill off his cash: it is listed under the owner's name.
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->call('removeBill', $line->id, false)
            ->assertSeeHtml('data-marked-bill="' . $taken->id . '"')
            ->assertSee('Marked by ' . $owner->name)
            ->assertSeeHtml('data-put-back');
        $this->assertSame(50.0, $petty->driverAccount($sam->id)['holds']);

        // The accountant sees it without the button, and is refused.
        $this->asAccountant();
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSeeHtml('data-marked-bill="' . $taken->id . '"')
            ->assertDontSeeHtml('data-put-back')
            ->assertSee('Only ' . $owner->name . ' or the owner can put it back')
            ->call('putBackBill', $taken->id)
            ->assertForbidden();
        $this->assertSame($owner->name, $taken->fresh()?->getAttribute('petty_excluded_by'));

        // Pressing the menu action on it again does not put her name on the owner's mark, and says so.
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->call('excludeBill', $taken->id)
            ->assertSee('is not waiting to be decided any more')
            ->assertDontSee('Press Put back in the list below');
        $this->assertSame($owner->name, $taken->fresh()?->getAttribute('petty_excluded_by'));

        // Her own mark she takes back herself.
        $hers = $this->bill($sam, 8);
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->call('excludeBill', $hers->id)
            ->assertSeeHtml('data-put-back')
            ->call('putBackBill', $hers->id)
            ->assertSee('is back with the bills to decide');
        $this->assertNull($hers->fresh()?->getAttribute('petty_excluded_at'));

        // The desk without the accountant's power decides no bills, so it puts none back.
        $this->asManager();
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSeeHtml('data-marked-bill="' . $taken->id . '"')
            ->assertDontSeeHtml('data-put-back')
            ->assertDontSeeHtml('data-marked-not-yours')
            ->call('putBackBill', $taken->id)
            ->assertForbidden();
        $this->assertNotNull($taken->fresh()?->getAttribute('petty_excluded_at'));

        // The owner puts it back: it waits to be decided, nothing counted.
        $this->actingAs($owner);
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->call('putBackBill', $taken->id)
            ->assertSee('is back with the bills to decide')
            ->assertSeeHtml('data-waiting-bill="' . $taken->id . '"');
        $this->assertNull($taken->fresh()?->getAttribute('petty_excluded_at'));
        $this->assertSame(50.0, $petty->driverAccount($sam->id)['holds']);
        $this->assertBooksAddUp();
    }

    /** The marked list is the driver's own bills of the period his page reads, the latest mark first. */
    public function test_the_marked_list_holds_only_his_bills_of_the_period_his_page_reads(): void
    {
        $this->asAccountant();
        $sam = $this->driver('Sam');
        $other = $this->driver('Other');
        $petty = $this->petty();
        $petty->topUp(500, '2026-09-01', null, 'Owner');
        $petty->issue($sam, 50, '2026-09-02', null, 'Desk');
        $petty->issue($other, 50, '2026-09-02', null, 'Desk');

        $first = $this->bill($sam, 5);
        $second = $this->bill($sam, 6);
        $old = $this->bill($sam, 7, date: '2026-07-15');
        $others = $this->bill($other, 9);

        try {
            Carbon::setTestNow('2026-09-10 10:00:00');
            $petty->excludeExpense($first, 'Accountant A');
            $petty->excludeExpense($old, 'Accountant A');
            $petty->excludeExpense($others, 'Accountant A');
            Carbon::setTestNow('2026-09-10 11:00:00');
            $petty->excludeExpense($second, 'Accountant A');
        } finally {
            Carbon::setTestNow();
        }

        // The latest mark first. The bill from before the period is in neither list, as before.
        $this->assertSame([$second->id, $first->id], $petty->excludedExpensesForDriver($sam->id)->modelKeys());
        $this->assertCount(0, $petty->unlinkedExpensesForDriver($sam->id));
        $this->assertSame([$others->id], $petty->excludedExpensesForDriver($other->id)->modelKeys());
        // A driver never given cash has no list.
        $new = $this->driver('New');
        $petty->excludeExpense($this->bill($new, 3), 'Accountant A');
        $this->assertCount(0, $petty->excludedExpensesForDriver($new->id));

        // From Sam's page another driver's bill is not shown and cannot be put back.
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSee('2 bills marked: not from the cash we gave him')
            ->assertDontSeeHtml('data-marked-bill="' . $others->id . '"')
            ->call('putBackBill', $others->id)
            ->assertSee('not in this list any more');
        $this->assertNotNull($others->fresh()?->getAttribute('petty_excluded_at'));

        // A bill on his cash is never in the list, whatever its mark says.
        $advance = $petty->filingAdvance($sam->id);
        $this->assertNotNull($advance);
        $this->assertNotNull($petty->addExpenseAsReceipt($advance, $first));
        $this->assertSame([$second->id], $petty->excludedExpensesForDriver($sam->id)->modelKeys());
        $this->assertFalse($petty->putBackExpense(LimoExpense::query()->findOrFail($first->id)));
    }

    /**
     * The owner's case (Hasan Shukri, 2026-12-15): settled one by one he got a
     * "+" on one petty cash and "−" on others. His account is ONE figure:
     * all his cash against all his bills. Nothing was paid, nothing is lost.
     */
    public function test_cash_settled_one_by_one_before_reads_as_one_net_figure(): void
    {
        $this->asAccountant();
        $hasan = $this->driver('Hasan Shukri');
        $petty = $this->petty();
        $petty->topUp(500, '2026-09-01', null, 'Owner');

        // As the old flow left them: 50 given with 56 of bills (+6), 50 with 40 (−10), 30 with 25 (−5).
        foreach ([[50, 56], [50, 40], [30, 25]] as $i => [$given, $bills]) {
            $advance = LimoPettyAdvance::query()->create([
                'driver_id' => $hasan->id, 'date' => '2026-09-0' . ($i + 2), 'amount' => $given, 'status' => LimoPettyAdvance::STATUS_CLEARED,
                'receipts_total' => $bills, 'shortfall' => max(0, $given - $bills), 'excess' => max(0, $bills - $given),
                'settled_at' => '2026-09-10 10:00:00', 'settled_by' => 'Amal',
            ]);
            $advance->lines()->create(['date' => '2026-09-05', 'category' => 'Fuel', 'amount' => $bills, 'locked_at' => now()]);
        }

        $account = $petty->driverAccount($hasan->id);
        // 130 given, 121 of bills: he holds 9. Not "+6 to pay him" and "15 lost".
        $this->assertSame(9.0, $account['holds']);
        $this->assertSame(15.0, $account['old_short']);
        $this->assertSame(6.0, $account['old_over']);
        // The 6 "over" never left the office cash.
        $this->assertSame(370.0, $petty->floatBalance());
        $this->assertBooksAddUp();

        // A bill of that time that was never put on his cash is not dug up now.
        $this->bill($hasan, 3, date: '2026-09-04');
        $this->assertCount(0, $petty->unlinkedExpensesForDriver($hasan->id));

        Livewire::test(PettyDriverAccount::class, ['driver' => $hasan->id])
            ->assertSee('He holds')
            ->assertSee('9.00')
            ->assertSeeHtml('data-account-old')
            ->assertSee('Neither was paid or taken');

        Livewire::test(PettyCash::class)->assertSeeHtml('data-holds-now="' . $hasan->id . '"');
    }

    /** Bills over his cash: we owe him. It is shown, never paid out, and comes off the next cash. */
    public function test_what_we_owe_a_driver_is_shown_and_never_paid_out(): void
    {
        $this->asAccountant();
        $sam = $this->driver('Sam');
        $petty = $this->petty();
        $petty->topUp(300, '2026-09-01', null, 'Owner');
        $advance = $petty->issue($sam, 50, '2026-09-02', null, 'Abbas');
        $this->assertNotNull($advance);
        $this->assertNotNull($petty->addExpenseAsReceipt($advance, $this->bill($sam, 57.5)));

        $this->assertSame(-7.5, $petty->driverAccount($sam->id)['holds']);
        $this->assertSame(7.5, $petty->owedToDrivers());
        $this->assertSame(0.0, $petty->outstanding());
        // No cash left the office for it.
        $this->assertSame(250.0, $petty->floatBalance());

        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSee('We owe him')
            ->assertSee('It is not paid out')
            ->assertDontSeeHtml('data-cash-returned')
            ->call('open', 'close')
            ->assertSee('We owe him, carried forward')
            ->call('save');
        Livewire::test(PettyCash::class)->assertSeeHtml('data-owed-card')->assertSee('7.50');

        $closing = $petty->lastClosing($sam->id);
        $this->assertSame(-7.5, $closing?->carried);

        // The next cash he is given absorbs it: 30 given, he holds 22.5.
        $this->assertNotNull($petty->issue($sam, 30, '2026-09-10', null, 'Abbas'));
        $this->assertSame(22.5, $petty->driverAccount($sam->id)['holds']);
        $this->assertSame(-7.5, $petty->closingPlan($sam->id)['opening']);
        $this->assertBooksAddUp();
    }

    public function test_cash_a_driver_hands_back_goes_into_the_office_cash(): void
    {
        $this->asAccountant();
        $advance = $this->issued(topUp: 200, amount: 50);
        $driver = LimoDriver::query()->findOrFail($advance->driver_id);
        $petty = $this->petty();
        $this->assertNotNull($petty->addExpenseAsReceipt($advance, $this->bill($driver, 42)));

        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->call('open', 'returned')
            // What he holds is offered; more than that is refused.
            ->assertSet('amount', '8')
            ->set('amount', '9')->call('save')->assertHasErrors('amount')
            ->set('amount', '8')->call('save')->assertHasNoErrors()
            ->assertSee('received back from Hassan')
            ->assertSee('Clear: nothing either way');

        $this->assertSame(0.0, $petty->driverAccount($driver->id)['holds']);
        $this->assertSame(158.0, $petty->floatBalance());
        $this->assertSame(['topup', 'advance', 'returned'], array_column($petty->statement()['rows'], 'kind'));
        $this->assertBooksAddUp();

        // Entered by mistake: only the owner cancels it; it stays on record.
        $move = LimoPettyMove::query()->firstOrFail();
        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])->call('voidMove', $move->id)->assertForbidden();
        $this->asOwner();
        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])->call('voidMove', $move->id)->assertSee('no longer counts');
        $this->assertNotNull($move->fresh()?->voided_at);
        $this->assertSame(8.0, $petty->driverAccount($driver->id)['holds']);
        $this->assertSame(150.0, $petty->floatBalance());
        $this->assertBooksAddUp();
    }

    /** Cash that will not be collected: the owner alone, with a reason, never from salary. */
    public function test_only_the_owner_decides_cash_is_not_collected(): void
    {
        $this->asAccountant();
        $advance = $this->issued(topUp: 200, amount: 50);
        $driver = LimoDriver::query()->findOrFail($advance->driver_id);

        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->assertDontSeeHtml('data-not-collected')
            ->call('open', 'written_off')->assertForbidden();

        $this->asOwner();
        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->assertSeeHtml('data-not-collected')
            ->call('open', 'written_off')->set('amount', '8')
            ->call('save')->assertHasErrors('notes')
            ->set('notes', 'Lost receipts, agreed')->call('save')->assertHasNoErrors()
            ->assertSee('not deducted from his salary');

        $this->assertSame(42.0, $this->petty()->driverAccount($driver->id)['holds']);
        // Not collected is not cash: the office cash does not move.
        $this->assertSame(150.0, $this->petty()->floatBalance());
        $this->assertBooksAddUp();
    }

    /** Closing records the figures, locks everything before it and carries the rest forward. */
    public function test_closing_locks_the_period_and_carries_what_he_holds(): void
    {
        $this->asAccountant();
        $advance = $this->issued(topUp: 300, amount: 50);
        $driver = LimoDriver::query()->findOrFail($advance->driver_id);
        $petty = $this->petty();
        $first = $this->bill($driver, 42);
        $this->assertNotNull($petty->addExpenseAsReceipt($advance, $first));
        $undecided = $this->bill($driver, 5, paper: false);

        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->assertSeeHtml('data-close-account')
            ->call('open', 'close')
            ->assertSeeHtml('data-closing-plan')
            ->assertSee('He holds, carried forward')
            // A bill nobody decided is left out, said before closing.
            ->assertSeeHtml('data-close-waiting')
            ->call('save')
            ->assertSee('Everything before it is locked')
            ->assertSeeHtml('data-closing-slip');

        $closing = LimoPettyClosing::query()->firstOrFail();
        $this->assertSame([0.0, 50.0, 42.0, 0.0, 8.0], [$closing->opening, $closing->given, $closing->bills, $closing->returned, $closing->carried]);
        $this->assertSame('Amal', $closing->closed_by);
        $this->assertTrue($advance->fresh()?->isCleared());
        $this->assertNotNull(LimoPettyLine::query()->firstOrFail()->locked_at);

        // Locked: a later edit of the bill no longer moves what was closed.
        $first->forceFill(['amount' => 99])->save();
        $this->assertSame(8.0, $petty->driverAccount($driver->id)['holds']);

        // Nothing new: a second close does nothing.
        $this->assertNull($petty->close($driver->id, 'Amal'));

        // The undecided bill is not lost by the closing: it still waits on his page.
        $this->assertSame([$undecided->id], $petty->unlinkedExpensesForDriver($driver->id)->pluck('id')->all());

        // His account runs on: the late bill is filed under his closed cash and counts.
        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->assertSeeHtml('data-waiting-bill="' . $undecided->id . '"')
            ->call('countBill', $undecided->id, true);
        $this->assertSame(3.0, $petty->driverAccount($driver->id)['holds']);
        $open = $petty->openItems($driver->id);
        $this->assertSame(['bill'], array_column($open, 'kind'));
        $this->assertSame(3.0, $open[0]['balance']);
        $this->assertSame(8.0, $petty->closingPlan($driver->id)['opening']);

        // The next closing starts where the last one ended.
        $second = $petty->close($driver->id, 'Amal');
        $this->assertSame([8.0, 5.0, 3.0], [$second?->opening, $second?->bills, $second?->carried]);
        $this->assertBooksAddUp();
    }

    public function test_only_the_owner_undoes_a_closing_and_only_the_latest(): void
    {
        $this->asAccountant();
        $advance = $this->issued(topUp: 300, amount: 50);
        $driver = LimoDriver::query()->findOrFail($advance->driver_id);
        $petty = $this->petty();
        $this->assertNotNull($petty->addExpenseAsReceipt($advance, $this->bill($driver, 42)));
        $first = $petty->close($driver->id, 'Amal');
        $this->assertNotNull($petty->issue($driver, 20, '2026-09-20', null, 'Mohmd'));
        $second = $petty->close($driver->id, 'Amal');
        $this->assertNotNull($first);
        $this->assertNotNull($second);

        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->assertDontSeeHtml('data-undo-closing')
            ->call('undoClosing', $second->id)->assertForbidden();

        $this->asOwner();
        $page = Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])->assertSeeHtml('data-undo-closing');
        // Not the older one while a newer one stands.
        $page->call('undoClosing', $first->id)->assertSee('Only the latest closing can be undone');
        $this->assertNull($first->fresh()?->reversed_at);

        $page->call('undoClosing', $second->id)->assertSee('is undone');
        $this->assertNotNull($second->fresh()?->reversed_at);
        // What the second closing locked is open again; the first stays locked.
        $this->assertFalse(LimoPettyAdvance::query()->where('amount', 20)->firstOrFail()->isCleared());
        $this->assertTrue($advance->fresh()?->isCleared());
        $this->assertNotNull(LimoPettyLine::query()->firstOrFail()->locked_at);
        $this->assertSame($first->id, $petty->lastClosing($driver->id)?->id);
        $this->assertSame(28.0, $petty->driverAccount($driver->id)['holds']);
        $this->assertBooksAddUp();
    }

    /**
     * The owner and, on his word (2026-12-22), the accountant take an open
     * bill off a driver's cash. "Delete the bill" is offered to both since
     * his word of 2026-12-23 (its own test, below); here the owner uses it.
     * A bill a closing locked stays for everybody.
     */
    public function test_the_owner_and_the_accountant_take_a_bill_off_a_drivers_cash(): void
    {
        $manager = $this->asManager();
        $sam = $this->driver('Sam');
        $petty = $this->petty();
        $petty->topUp(500, now()->toDateString(), null, 'Owner');
        $advance = $petty->issue($sam, 50, now()->toDateString(), null, 'Abbas');
        $this->assertNotNull($advance);
        // Dated today: his page reads his bills from a month before his first cash.
        $wrong = $this->bill($sam, 12, date: now()->toDateString());
        $kept = $this->bill($sam, 3, date: now()->toDateString());
        $petty->addExpenseAsReceipt($advance, $wrong);
        $petty->addExpenseAsReceipt($advance, $kept);
        $typed = $advance->lines()->create(['date' => now()->toDateString(), 'category' => 'Parking', 'description' => 'Airport', 'amount' => 2]);
        $lines = LimoPettyLine::query()->orderBy('id')->get();
        $this->assertCount(3, $lines);

        // A manager, and somebody granted the desk in full, see no Remove and cannot call it, on either page.
        $deskInFull = User::factory()->create(['is_admin' => true, 'petty_cash_full' => true, 'name' => 'Abbas H']);
        foreach ([$manager, $deskInFull] as $other) {
            $this->actingAs($other);
            $this->assertFalse(PettyCashService::mayRemoveBill($other));
            Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])
                ->assertDontSeeHtml('data-remove-line')
                ->call('removeLine', $lines[0]->id)->assertForbidden();
            Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
                ->assertDontSeeHtml('data-remove-bill')
                ->call('removeBill', $lines[0]->id, false)->assertForbidden();
        }
        $this->assertSame(3, LimoPettyLine::query()->count());

        // The accountant sees "take it off" on both pages; cancelling an entry stays the owner's.
        $this->asAccountant();
        Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])
            ->assertSeeHtml('data-remove-line');
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSeeHtml('data-remove-bill')->assertDontSeeHtml('data-void-move');
        $this->assertNotNull($wrong->fresh());
        $this->assertSame(3, LimoPettyLine::query()->count());

        // She takes a scanned bill off: the expense stays, marked under her name…
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->call('removeBill', $lines[1]->id, false)->assertSee('The bill is off his cash.');
        $this->assertSame(2, LimoPettyLine::query()->count());
        $this->assertSame('Amal', $kept->fresh()?->getAttribute('petty_excluded_by'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'petty_bill_removed', 'user_name' => 'Amal', 'description' => 'Taken off his cash: the expense stays in Expenses']);
        // …so she can put it back herself: it waits to be decided again.
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSeeHtml('data-put-back')
            ->call('putBackBill', $kept->id);
        $this->assertNull($kept->fresh()?->getAttribute('petty_excluded_at'));
        $this->assertCount(1, $petty->unlinkedExpensesForDriver($sam->id));
        $this->assertNotNull($petty->countWaitingBill($kept->fresh() ?? $kept, 'Amal'));

        // A bill typed on the cash page has no expense: off it goes, and the log keeps what it was.
        Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])->call('removeLine', $typed->id);
        $this->assertNull($typed->fresh());
        $log = \Illuminate\Support\Facades\DB::table('activity_logs')->where('action', 'petty_bill_removed')->where('description', 'like', 'Typed bill removed%')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('Parking Airport · 2.000', (string) $log->subject);
        $this->assertSame('Amal', $log->user_name);
        $this->assertSame(35.0, $petty->outstanding());

        // The owner: "Delete the bill" takes it off AND deletes the expense…
        $this->asOwner();
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSeeHtml('data-remove-bill')->assertSeeHtml('data-delete-bill')
            ->call('removeBill', $lines[0]->id, true);
        $this->assertNull($wrong->fresh());
        $this->assertSame(47.0, $petty->outstanding());

        // …"Remove" takes it off the cash, leaves the expense, and it is not offered back.
        $keptLine = LimoPettyLine::query()->where('expense_id', $kept->id)->firstOrFail();
        Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])
            ->assertSeeHtml('data-remove-line')->assertSeeHtml('data-delete-bill')
            ->call('removeLine', $keptLine->id);
        $this->assertNotNull($kept->fresh());
        $this->assertSame(0, LimoPettyLine::query()->count());
        $this->assertSame(50.0, $petty->outstanding());
        $this->assertCount(0, $petty->unlinkedExpensesForDriver($sam->id));

        // Once a closing locked a bill, even the owner must undo the closing first.
        $locked = $petty->addExpenseAsReceipt($advance, $this->bill($sam, 4));
        $this->assertNotNull($locked);
        $petty->close($sam->id, 'Amal');
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])->call('removeBill', $locked->id, false)->assertSee('locked by a closing');
        $this->assertSame(1, LimoPettyLine::query()->count());
    }

    /**
     * For now the accountant also has "Delete the bill" (the owner's word of
     * 2026-12-23, while bills entered twice are cleared): a double comes off
     * the driver's cash AND out of Expenses in one press, on either page, and
     * the activity log keeps who did it and what the bill was. Nobody else
     * gains it, a bill a closing locked stays, and she still cancels no entry.
     * When he takes it back, {@see PettyCashService::mayDeleteBill()} goes
     * back to the owner alone and this test turns into "she cannot".
     */
    public function test_for_now_the_accountant_deletes_a_double_bill_from_a_drivers_cash_and_from_expenses(): void
    {
        $manager = $this->asManager();
        $sam = $this->driver('Sam');
        $petty = $this->petty();
        $petty->topUp(500, now()->toDateString(), null, 'Owner');
        $advance = $petty->issue($sam, 50, now()->toDateString(), null, 'Abbas');
        $this->assertNotNull($advance);
        // The same bill entered three times: one is real, two are doubles.
        $real = $this->bill($sam, 12, date: now()->toDateString());
        $double = $this->bill($sam, 12, date: now()->toDateString());
        $third = $this->bill($sam, 12, date: now()->toDateString());
        foreach ([$real, $double, $third] as $bill) {
            $petty->addExpenseAsReceipt($advance, $bill);
        }
        $lines = LimoPettyLine::query()->orderBy('id')->get();
        $this->assertCount(3, $lines);
        $this->assertSame(14.0, $petty->outstanding());

        // A manager, and somebody granted the desk in full: no button, and the call is refused, on either page.
        $deskInFull = User::factory()->create(['is_admin' => true, 'petty_cash_full' => true, 'name' => 'Abbas H']);
        foreach ([$manager, $deskInFull] as $other) {
            $this->actingAs($other);
            $this->assertFalse(PettyCashService::mayDeleteBill($other));
            Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])
                ->assertDontSeeHtml('data-delete-bill')
                ->call('removeLine', $lines[1]->id, true)->assertForbidden();
            Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
                ->assertDontSeeHtml('data-delete-bill')
                ->call('removeBill', $lines[1]->id, true)->assertForbidden();
        }
        $this->assertSame(3, LimoPettyLine::query()->count());
        $this->assertSame(3, LimoExpense::query()->count());

        // The accountant, on the driver's page: the double is gone from his cash and from Expenses.
        $amal = $this->asAccountant();
        $this->assertTrue(PettyCashService::mayDeleteBill($amal));
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSeeHtml('data-delete-bill')->assertDontSeeHtml('data-void-move')
            ->call('removeBill', $lines[1]->id, true)->assertSee('The bill is off his cash.');
        $this->assertNull($double->fresh());
        $this->assertNull($lines[1]->fresh());
        $this->assertSame(26.0, $petty->outstanding());
        $log = DB::table('activity_logs')->where('action', 'petty_bill_removed')->where('description', 'Bill deleted from Expenses too')->first();
        $this->assertNotNull($log);
        $this->assertSame('Amal', $log->user_name);
        $this->assertStringContainsString('Sam', (string) $log->subject);
        $this->assertStringContainsString('12.000', (string) $log->subject);

        // …and on the cash given page.
        Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])
            ->assertSeeHtml('data-delete-bill')
            ->call('removeLine', $lines[2]->id, true);
        $this->assertNull($third->fresh());
        $this->assertSame(38.0, $petty->outstanding());

        // The real bill is untouched, nothing waits to be decided, nothing is marked "not from his cash".
        $this->assertNotNull($real->fresh());
        $this->assertNull($real->fresh()?->getAttribute('petty_excluded_at'));
        $this->assertSame(1, LimoPettyLine::query()->count());
        $this->assertSame(1, LimoExpense::query()->count());
        $this->assertCount(0, $petty->unlinkedExpensesForDriver($sam->id));

        // A bill a closing locked stays, for her as for everybody.
        $petty->close($sam->id, 'Amal');
        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->call('removeBill', $lines[0]->id, true)->assertSee('locked by a closing');
        $this->assertNotNull($real->fresh());
        $this->assertSame(1, LimoPettyLine::query()->count());
    }

    public function test_a_line_can_name_the_car_and_keeps_it_as_a_snapshot(): void
    {
        $this->asAccountant();
        $car = \Modules\Rental\Models\Vehicle::query()->create(['name' => 'GMC Yukon', 'plate_no' => '12345']);
        $advance = $this->issued(amount: 100);

        Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])
            ->assertSeeHtml('data-open-driver-page')
            ->assertDontSee('Settle')
            ->assertDontSee('Confirm hand-over')
            ->set('lineDate', '2026-09-02')->set('lineCategory', 'Fuel')
            ->set('lineAmount', '50')->set('lineCarId', (string) $car->id)
            ->call('addLine')
            ->assertHasNoErrors();

        $line = $advance->fresh()?->lines()->firstOrFail();
        $this->assertSame($car->id, $line->car_id);
        $this->assertStringContainsString('GMC Yukon', (string) $line->vehicle);

        // The bill keeps saying which car even after the car is renamed.
        $car->forceFill(['name' => 'Sold Unit'])->save();
        $this->assertStringContainsString('GMC Yukon', (string) $line->fresh()?->vehicle);

        // Closing writes a typed bill into the expense ledger, once, under its driver.
        $this->petty()->close((int) $advance->driver_id, 'Amal');
        $expense = LimoExpense::query()->firstOrFail();
        $this->assertStringContainsString('GMC Yukon', (string) $expense->notes);
        $this->assertSame($advance->driver_id, $expense->driver_id);
        $this->assertSame('Hassan', $expense->payee);
        $this->assertSame(1, LimoPettyLine::query()->count());
        $this->assertSame(50.0, $this->petty()->driverAccount((int) $advance->driver_id)['holds']);

        // A closed petty cash takes no more typed bills.
        Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])
            ->set('lineDate', '2026-09-02')->set('lineCategory', 'Fuel')->set('lineAmount', '5')
            ->call('addLine');
        $this->assertSame(1, LimoPettyLine::query()->count());
    }

    public function test_the_owner_grows_the_category_list_from_the_page(): void
    {
        $this->asManager();
        $advance = $this->issued();

        Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])
            ->call('openCategory')
            ->set('newCategory', 'Car decoration')
            ->call('saveCategory')
            ->assertHasNoErrors()
            // Selected and immediately usable on the next line.
            ->assertSet('lineCategory', 'Car decoration')
            ->set('lineDate', '2026-09-02')->set('lineAmount', '12')
            ->call('addLine')
            ->assertHasNoErrors();

        $this->assertSame('Car decoration', $advance->fresh()?->lines()->firstOrFail()->category);
    }

    public function test_an_invented_category_files_under_other_keeping_its_name(): void
    {
        $this->asAccountant();
        \Modules\Limousine\Models\LimoPettyCategory::query()->create(['name' => 'Car decoration']);

        $advance = $this->issued(amount: 100);
        $advance->lines()->create(['date' => '2026-09-02', 'category' => 'Car decoration', 'amount' => 30]);
        $advance->lines()->create(['date' => '2026-09-02', 'category' => 'Spare parts', 'amount' => 10]);
        $this->petty()->close((int) $advance->driver_id, 'Amal');

        // The ledger's taxonomy is fixed, so the name rides in the notes.
        $expense = LimoExpense::query()->where('category', 'other')->firstOrFail();
        $this->assertStringContainsString('Car decoration', (string) $expense->notes);
        $this->assertSame(1, LimoExpense::query()->where('category', 'spare_parts')->count());

        // Written once: closing again later never writes them a second time.
        $this->petty()->issue(LimoDriver::query()->findOrFail($advance->driver_id), 10, '2026-09-09', null, 'Mohmd');
        $this->petty()->close((int) $advance->driver_id, 'Amal');
        $this->assertSame(2, LimoExpense::query()->count());
    }

    public function test_a_made_up_category_is_refused_on_a_line(): void
    {
        $this->asManager();
        $advance = $this->issued();

        // The select is a convenience; the rule is the owner's table.
        Livewire::test(PettyAdvancePage::class, ['id' => $advance->id])
            ->set('lineDate', '2026-09-02')->set('lineCategory', 'Nonsense')->set('lineAmount', '10')
            ->call('addLine')
            ->assertHasErrors('lineCategory');
    }

    /** One month, every driver side by side, by the date of each movement. */
    public function test_the_month_table_shows_every_driver_by_the_date_of_the_movement(): void
    {
        $this->asAccountant();
        $petty = $this->petty();
        $petty->topUp(1000, '2026-08-01', null, 'Qassim');
        $hasan = $this->driver('Hasan');
        $sohail = $this->driver('Sohail');
        $idle = $this->driver('Idle');
        $petty->setLimit($hasan->id, 500, 'Qassim');

        // Hasan: 40 in September, then 371 in October with one bill and 5 back.
        $petty->issue($hasan, 40, '2026-09-20', null, 'Mohmd');
        $october = $petty->issue($hasan, 371, '2026-10-07', null, 'Mohmd');
        $this->assertNotNull($october);
        $october->lines()->create(['date' => '2026-10-09', 'category' => 'Fuel', 'amount' => 84]);
        $petty->recordReturn($hasan->id, 5, '2026-10-30', null, 'Amal');
        // Closed in December: the month table still files it under October.
        $petty->close($hasan->id, 'Amal');
        // Sohail: only November.
        $petty->issue($sohail, 30, '2026-11-02', null, 'Mohmd');

        $month = $petty->monthByDriver(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'));

        $this->assertCount(1, $month['rows']);
        $row = $month['rows'][0];
        $this->assertSame('Hasan', $row['name']);
        $this->assertSame(40.0, $row['opening']);
        $this->assertSame(371.0, $row['given']);
        $this->assertSame(84.0, $row['bills']);
        $this->assertSame(5.0, $row['returned']);
        $this->assertSame(322.0, $row['closing']);
        $this->assertSame(['Fuel' => 84.0], $month['by_category']);
        // The end of the last month is what he holds today.
        $now = $petty->monthByDriver(now()->startOfMonth(), now()->endOfMonth());
        $this->assertSame($petty->driverAccount($hasan->id)['holds'], collect($now['rows'])->firstWhere('driver_id', $hasan->id)['closing'] ?? null);
        $this->assertNull(collect($now['rows'])->firstWhere('driver_id', $idle->id));

        Livewire::test(PettyCash::class)
            ->set('tab', 'report')
            ->set('month', '2026-10')
            ->assertSeeHtml('data-month-by-driver')
            ->assertSee('Hasan')
            ->assertSee('371.00')
            ->assertSee('322.00')
            ->assertDontSee('Sohail')
            ->assertDontSee('From salary');
    }

    /** Cash recorded on a second spelling of the same driver goes to the right one. */
    public function test_cash_on_the_wrong_driver_is_moved_to_the_right_one(): void
    {
        $this->asOwner();
        $petty = $this->petty();
        $petty->topUp(1000, '2026-10-01', null, 'Qassim');
        $right = $this->driver('Hasan Makhlooq');
        $wrong = $this->driver('Hassan Makhlooq');
        $petty->setLimit($right->id, 500, 'Qassim');
        $petty->issue($right, 371, '2026-10-07', null, 'Mohmd');
        $first = $petty->issue($wrong, 10, '2026-10-04', null, 'Mohmd');
        $second = $petty->issue($wrong, 10, '2026-10-05', null, 'Mohmd');
        $withBill = $petty->issue($wrong, 7, '2026-10-06', null, 'Mohmd');
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotNull($withBill);
        $withBill->lines()->create(['date' => '2026-10-06', 'category' => 'Fuel', 'amount' => 3]);
        // Both were closed before anyone noticed.
        $petty->close($right->id, 'Amal');
        $closing = $petty->close($wrong->id, 'Amal');
        $this->assertNotNull($closing);

        $this->assertNull($petty->moveAdvance($first, $right->id, 'Qassim'));
        // Cash with a bill on it stays where it is.
        $this->assertNotNull($petty->moveAdvance($withBill, $right->id, 'Qassim'));

        $this->assertSame(381.0, $petty->driverAccount($right->id)['holds']);
        $this->assertSame(14.0, $petty->driverAccount($wrong->id)['holds']);
        $this->assertSame(381.0, $petty->monthByDriver(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'))['rows'][0]['given']);
        // It is open on the right driver, so his next closing takes it.
        $plan = $petty->closingPlan($right->id);
        $this->assertSame(10.0, $plan['given']);
        $this->assertSame(371.0, $plan['opening']);
        $this->assertStringContainsString((string) $first->reference, (string) $closing->refresh()->notes);
        $this->assertBooksAddUp();

        // The command: a wrong --from stops it, the right one moves the rest.
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->registerCommand(new \Modules\Limousine\Console\MovePettyCash());
        $this->artisan('limo:move-petty-cash', ['--cash' => [(string) $second->reference], '--from' => (string) $right->id, '--to' => (string) $wrong->id, '--change' => true, '--said-by' => (string) auth()->id()])
            ->assertFailed();
        $this->artisan('limo:move-petty-cash', ['--cash' => [(string) $second->reference], '--from' => (string) $wrong->id, '--to' => (string) $right->id])
            ->assertSuccessful();
        $this->assertSame(381.0, $petty->driverAccount($right->id)['holds']);
        $this->artisan('limo:move-petty-cash', ['--cash' => [(string) $second->reference], '--from' => (string) $wrong->id, '--to' => (string) $right->id, '--change' => true, '--said-by' => (string) auth()->id()])
            ->assertSuccessful();
        $this->assertSame(391.0, $petty->driverAccount($right->id)['holds']);
        $this->assertSame(4.0, $petty->driverAccount($wrong->id)['holds']);
        $this->assertBooksAddUp();
    }

    /**
     * The owner could not find Delete (it was only inside the cash's own page,
     * under three dots). It sits beside each cash given on the Driver
     * statement and on the driver's page, and opens the delete box directly.
     * For the owner and, on his word (2026-12-22), the accountant: she enters
     * the cash, so she corrects a double entry herself. Nobody else.
     */
    public function test_delete_sits_beside_each_cash_given_for_the_owner_and_the_accountant(): void
    {
        $manager = $this->asManager();
        $petty = $this->petty();
        $petty->topUp(500, '2026-10-01', null, 'Qassim');
        $abbas = $this->driver('Abbas');
        $petty->setLimit($abbas->id, 400, 'Qassim');
        $cash = $petty->issue($abbas, 20, '2026-10-06', null, 'Amal');
        $this->assertNotNull($cash);
        $cash->lines()->create(['date' => '2026-10-07', 'category' => 'Parking', 'amount' => 2]);
        $link = '/app/limousine/petty_cash/' . $cash->id . '?delete=1';

        // A manager, and somebody granted the petty cash desk in full, see no
        // Delete, and the link opens nothing for them.
        $deskInFull = User::factory()->create(['is_admin' => true, 'petty_cash_full' => true, 'name' => 'Abbas H']);
        foreach ([$manager, $deskInFull] as $other) {
            $this->actingAs($other);
            $this->assertFalse(PettyCashService::mayDeleteCash($other));
            Livewire::test(PettyCash::class)->set('tab', 'driver')->set('statementDriver', $abbas->id)->set('statementMonth', 'all')
                ->assertDontSee('data-statement-delete', false);
            Livewire::test(PettyDriverAccount::class, ['driver' => $abbas->id])->assertDontSee('data-account-delete-cash', false);
            Livewire::withQueryParams(['delete' => '1'])->test(PettyAdvancePage::class, ['id' => $cash->id])
                ->assertSet('deleting', false)->assertDontSeeHtml('data-delete-cash');
        }

        // The accountant sees it in all three places.
        $this->asAccountant();
        Livewire::test(PettyCash::class)->set('tab', 'driver')->set('statementDriver', $abbas->id)->set('statementMonth', 'all')
            ->assertSee('data-statement-delete', false)->assertSee($link, false);
        Livewire::test(PettyDriverAccount::class, ['driver' => $abbas->id])
            ->assertSee('data-account-delete-cash', false)->assertSee($link, false)
            // Cancelling a returned or not-collected entry stays the owner's.
            ->assertDontSee('data-void-move', false);
        Livewire::withQueryParams(['delete' => '1'])->test(PettyAdvancePage::class, ['id' => $cash->id])
            ->assertSet('deleting', true)->assertSeeHtml('data-delete-cash');

        $this->asOwner();
        Livewire::test(PettyCash::class)->set('tab', 'driver')->set('statementDriver', $abbas->id)->set('statementMonth', 'all')
            ->assertSee('data-statement-delete', false)->assertSee($link, false);
        Livewire::test(PettyDriverAccount::class, ['driver' => $abbas->id])
            ->assertSee('data-account-delete-cash', false)->assertSee($link, false)->assertSee('data-remove-bill', false);
        Livewire::withQueryParams(['delete' => '1'])->test(PettyAdvancePage::class, ['id' => $cash->id])->assertSet('deleting', true);
    }

    public function test_only_the_owner_and_the_accountant_delete_cash_given_and_a_drivers_only_cash_stays_while_it_has_bills(): void
    {
        $this->asManager();
        $petty = $this->petty();
        $petty->topUp(500, '2026-10-01', null, 'Qassim');
        $abbas = $this->driver('Abbas');
        $petty->setLimit($abbas->id, 400, 'Qassim');
        $real = $petty->issue($abbas, 85, '2026-10-06', null, 'Abbas');
        $twice = $petty->issue($abbas, 85, '2026-10-06', 'TOLLS', 'Amal');
        $this->assertNotNull($real);
        $this->assertNotNull($twice);
        $real->lines()->create(['date' => '2026-10-06', 'category' => 'Tolls', 'amount' => 85]);

        // A manager neither sees the option nor can run it.
        Livewire::test(PettyAdvancePage::class, ['id' => $twice->id])
            ->assertDontSeeHtml('data-delete-cash')
            ->call('openDelete')->assertForbidden();
        Livewire::test(PettyAdvancePage::class, ['id' => $twice->id])
            ->set('deleteReason', 'Entered twice')->call('deleteCash')->assertForbidden();
        $this->assertNotNull($twice->fresh());

        // The accountant can (the owner's word, 2026-12-22), under her own name.
        $this->asAccountant();
        // A reason is needed.
        Livewire::test(PettyAdvancePage::class, ['id' => $twice->id])
            ->assertSeeHtml('data-delete-cash')
            ->call('openDelete')->call('deleteCash')->assertHasErrors('deleteReason');
        $office = $petty->floatBalance();
        Livewire::test(PettyAdvancePage::class, ['id' => $twice->id])
            ->call('openDelete')
            // No bills on it: nothing is said about bills.
            ->assertDontSeeHtml('data-delete-bills-move')->assertDontSeeHtml('data-delete-bills-stay')
            ->set('deleteReason', 'Entered twice')->call('deleteCash')
            ->assertHasNoErrors()
            ->assertRedirect(url('/app/limousine/petty_cash/driver/' . $abbas->id));

        $this->assertNull($twice->fresh());
        $this->assertSame(0.0, $petty->driverAccount($abbas->id)['holds']);
        $this->assertSame($office + 85.0, $petty->floatBalance());
        $this->assertDatabaseHas('activity_logs', ['action' => 'petty_cash_deleted', 'description' => 'Entered twice', 'user_name' => 'Amal']);

        // What is left is his only cash, and it has a bill: the bill has no
        // other cash to go to, so the box says so and offers no Delete.
        $this->asOwner();
        Livewire::test(PettyAdvancePage::class, ['id' => $real->id])
            ->call('openDelete')
            // No Delete button, and no reason is asked for what cannot be deleted.
            ->assertSeeHtml('data-delete-bills-stay')->assertDontSeeHtml('data-delete-confirm')->assertDontSeeHtml('data-delete-reason')
            ->set('deleteReason', 'Entered twice')->call('deleteCash')->assertHasErrors('deleteReason');
        $this->assertNotNull($real->fresh());
        $this->assertSame(1, LimoPettyLine::query()->where('advance_id', $real->id)->count());
        $this->assertBooksAddUp();
    }

    /**
     * A bill lands on a driver's oldest open cash by itself, so the cash typed
     * twice is often the one holding his bills. Deleting it must not lose
     * them, and must not ask the owner to move them one by one.
     */
    public function test_deleting_cash_given_moves_its_bills_to_his_other_cash(): void
    {
        $this->asOwner();
        $petty = $this->petty();
        $petty->topUp(500, '2026-10-01', null, 'Qassim');
        $hasan = $this->driver('Hasan');
        $petty->setLimit($hasan->id, 400, 'Qassim');
        $twice = $petty->issue($hasan, 100, '2026-10-04', null, 'Amal');
        $real = $petty->issue($hasan, 100, '2026-10-05', null, 'Abbas');
        $this->assertNotNull($twice);
        $this->assertNotNull($real);

        // A scanned bill files under his oldest open cash (the double entry),
        // and one more is typed there by hand.
        $scanned = $this->bill($hasan, 20, date: '2026-10-06');
        $this->assertNotNull($petty->countWaitingBill($scanned, 'Amal'));
        $twice->lines()->create(['date' => '2026-10-07', 'category' => 'Parking', 'amount' => 5]);
        $this->assertSame(2, $twice->lines()->count());
        $this->assertSame(175.0, $petty->driverAccount($hasan->id)['holds']);
        $office = $petty->floatBalance();

        Livewire::test(PettyAdvancePage::class, ['id' => $twice->id])
            ->call('openDelete')
            // Said before he presses: the bills move, and where to.
            ->assertSeeHtml('data-delete-bills-move')->assertSee((string) $real->reference)
            ->assertSeeHtml('data-delete-confirm')
            ->set('deleteReason', 'Entered twice')->call('deleteCash')
            ->assertHasNoErrors()
            ->assertRedirect(url('/app/limousine/petty_cash/driver/' . $hasan->id));

        $this->assertNull($twice->fresh());
        // Both bills are on his other cash now, the scanned one still tied to its expense.
        $this->assertSame(2, LimoPettyLine::query()->where('advance_id', $real->id)->count());
        $this->assertSame(2, LimoPettyLine::query()->count());
        $this->assertDatabaseHas('limo_petty_lines', ['expense_id' => $scanned->id, 'advance_id' => $real->id]);
        // The bill still counts: it was not answered "not from his cash" and is not waiting again.
        $this->assertNull($scanned->fresh()?->getAttribute('petty_excluded_at'));
        $this->assertCount(0, $petty->unlinkedExpensesForDriver($hasan->id));
        // He holds the deleted amount less, and nothing else moved.
        $this->assertSame(75.0, $petty->driverAccount($hasan->id)['holds']);
        $this->assertSame($office + 100.0, $petty->floatBalance());
        // The log keeps where the bills went.
        $log = \Illuminate\Support\Facades\DB::table('activity_logs')->where('action', 'petty_cash_deleted')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('2 bills (25.000) moved to ' . $real->reference, (string) $log->subject);
        $this->assertBooksAddUp();
    }

    /** Bills a closing locked move too, as they are: still locked, still in that closing. */
    public function test_deleting_closed_cash_keeps_its_bills_locked_on_his_other_cash(): void
    {
        $this->asOwner();
        $petty = $this->petty();
        $petty->topUp(500, '2026-10-01', null, 'Qassim');
        $hasan = $this->driver('Hasan');
        $petty->setLimit($hasan->id, 400, 'Qassim');
        $twice = $petty->issue($hasan, 100, '2026-10-04', null, 'Amal');
        $real = $petty->issue($hasan, 100, '2026-10-05', null, 'Abbas');
        $this->assertNotNull($twice);
        $this->assertNotNull($real);
        $scanned = $this->bill($hasan, 20, date: '2026-10-06');
        $this->assertNotNull($petty->countWaitingBill($scanned, 'Amal'));

        $closing = $petty->close($hasan->id, 'Qassim');
        $this->assertNotNull($closing);
        $line = LimoPettyLine::query()->where('expense_id', $scanned->id)->firstOrFail();
        $this->assertNotNull($line->locked_at);
        $this->assertSame(180.0, $petty->driverAccount($hasan->id)['holds']);

        $moved = null;
        $this->assertNull($petty->deleteAdvance($twice, 'Qassim', 'Entered twice', $moved));
        $this->assertSame(['count' => 1, 'total' => 20.0, 'to' => (string) $real->reference], $moved);

        $line->refresh();
        $this->assertSame((int) $real->id, (int) $line->advance_id);
        $this->assertNotNull($line->locked_at);
        $this->assertSame((int) $closing->id, (int) $line->closing_id);
        $this->assertSame(80.0, $petty->driverAccount($hasan->id)['holds']);
        $this->assertStringContainsString('Its 1 bills (20.000) moved to ' . $real->reference, (string) $closing->fresh()?->notes);
        // His next closing opens on what he really holds.
        $this->assertSame(80.0, $petty->closingPlan($hasan->id)['carried']);
        $this->assertBooksAddUp();
    }

    /** A month opens on everything before it, so opening + in − out = closing. */
    public function test_a_months_statement_carries_the_balance_brought_forward(): void
    {
        $this->asManager();
        $petty = $this->petty();
        $hassan = $this->driver();
        $petty->setLimit($hassan->id, 200, 'Qassim');
        $petty->topUp(300, '2026-08-20', null, 'Qassim');
        $this->assertNotNull($petty->issue($hassan, 120, '2026-08-25', null, 'Mohmd'));
        $this->assertNotNull($petty->recordReturn($hassan->id, 20, '2026-08-28', null, 'Amal'));
        $petty->topUp(200, '2026-09-01', null, 'Qassim');
        $petty->issue($this->driver('Sohail'), 30, '2026-09-30', null, 'Mohmd');
        $petty->topUp(999, '2026-10-01', null, 'Qassim');

        $sep = $petty->statement(Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'));

        $this->assertEqualsWithDelta(200.0, $sep['opening'], 0.001);
        $this->assertEqualsWithDelta(200.0, $sep['in'], 0.001);
        $this->assertEqualsWithDelta(30.0, $sep['out'], 0.001);
        $this->assertEqualsWithDelta(370.0, $sep['closing'], 0.001);
        $this->assertCount(2, $sep['rows']);
        $this->assertEqualsWithDelta($petty->floatBalance(), $petty->statement()['closing'], 0.001);
    }

    public function test_the_office_cash_card_opens_the_full_details(): void
    {
        $this->asManager();
        $petty = $this->petty();
        $petty->topUp(250, now()->format('Y-m-d'), 'From the safe', 'Qassim');
        $petty->issue($this->driver('Hassan'), 40, now()->format('Y-m-d'), null, 'Mohmd');

        Livewire::test(PettyCash::class)
            ->assertSee('Full details')
            ->call('$set', 'tab', 'float')
            ->assertSee('How the office cash adds up')
            ->assertSee('From the safe')
            ->assertSee('Given to driver')
            ->assertSee('Hassan')
            ->assertSee('210.00')
            ->call('$set', 'floatMonth', 'all')
            ->assertSee('All time')
            ->call('shiftFloatMonth', -1)
            ->assertSet('floatMonth', now()->format('Y-m'))
            ->call('shiftFloatMonth', -1)
            ->assertSet('floatMonth', now()->subMonthNoOverflow()->format('Y-m'));
    }

    /** A driver never given cash has no account: his bills are not touched. */
    public function test_a_driver_with_no_cash_is_not_touched(): void
    {
        $this->asAccountant();
        $sam = $this->driver('Sam');
        $this->petty()->topUp(100, '2026-09-01', null, 'Owner');
        $bill = LimoExpense::query()->create(['date' => '2026-09-02', 'category' => 'fuel', 'amount' => 12, 'driver_id' => $sam->id]);
        $bill->forceFill(['original_received_at' => now()])->save();

        $this->assertSame(0, LimoPettyLine::query()->count());
        $this->assertCount(0, $this->petty()->unlinkedExpensesForDriver($sam->id));
        $this->assertNull($this->petty()->countWaitingBill($bill, 'Amal', true));
        $this->assertSame([], $this->petty()->driverBalances());

        Livewire::test(PettyDriverAccount::class, ['driver' => $sam->id])
            ->assertSee('Clear: nothing either way')
            ->assertSee('No cash given to this driver yet.')
            ->assertDontSeeHtml('data-close-account');
    }

    /** Imported as already cleared, with a receipts total and no bills: the upgrade writes one bill, once. */
    public function test_the_upgrade_keeps_imported_cash_adding_up_and_locks_closed_bills(): void
    {
        $this->asAccountant();
        $sam = $this->driver('Sam');
        $this->petty()->topUp(500, '2026-08-01', null, 'Owner');
        $imported = LimoPettyAdvance::query()->create([
            'driver_id' => $sam->id, 'date' => '2026-08-05', 'amount' => 60, 'status' => LimoPettyAdvance::STATUS_CLEARED,
            'receipts_total' => 55, 'shortfall' => 5, 'settled_at' => '2026-08-20 09:00:00', 'settled_by' => 'Import',
        ]);
        $settled = LimoPettyAdvance::query()->create([
            'driver_id' => $sam->id, 'date' => '2026-08-06', 'amount' => 40, 'status' => LimoPettyAdvance::STATUS_CLEARED,
            'receipts_total' => 40, 'settled_at' => '2026-08-21 09:00:00', 'settled_by' => 'Amal',
        ]);
        $listed = $settled->lines()->create(['date' => '2026-08-06', 'category' => 'Fuel', 'amount' => 40]);

        // As the tables were before the upgrade.
        \Illuminate\Support\Facades\Schema::table('limo_petty_lines', static function ($table): void {
            $table->dropIndex(['closing_id']);
            $table->dropColumn(['locked_at', 'closing_id']);
        });

        $migration = require base_path('Modules/Limousine/database/migrations/2026_12_15_950097_limo_petty_running_account.php');
        $migration->up();
        $migration->up(); // again: adds nothing

        $this->assertSame(2, LimoPettyLine::query()->count());
        $gap = LimoPettyLine::query()->where('advance_id', $imported->id)->firstOrFail();
        $this->assertSame(55.0, $gap->amount);
        $this->assertNotNull($gap->locked_at);
        $this->assertNotNull($listed->fresh()?->locked_at);
        // 100 given, 95 of bills: he holds the 5 that settling alone had written off.
        $this->assertSame(5.0, $this->petty()->driverAccount($sam->id)['holds']);
        $this->assertBooksAddUp();
    }

    /** The audit statement: cash given, each bill with its expense and original, returned cash, the balance. */
    public function test_a_driver_cash_statement_shows_every_movement_with_a_running_balance(): void
    {
        $this->asAccountant();
        $sam = $this->driver('Sam');
        $petty = $this->petty();
        $petty->topUp(500, '2026-10-01', null, 'Owner');
        $october = $petty->issue($sam, 40, '2026-10-20', null, 'Abbas');
        $this->assertNotNull($october);

        $bill = LimoExpense::query()->create(['date' => '2026-10-25', 'category' => 'fuel', 'net_amount' => 10, 'vat_rate' => 10, 'payee' => 'Station', 'driver_id' => $sam->id]);
        $bill->forceFill(['original_received_at' => '2026-10-26 10:00:00', 'original_received_by' => 'Amal'])->save();
        $this->assertNotNull($petty->issue($sam, 50, '2026-11-05', null, 'Abbas'));
        $parking = LimoExpense::query()->create(['date' => '2026-11-10', 'category' => 'parking', 'amount' => 4, 'payee' => 'Car park', 'driver_id' => $sam->id]);
        $parking->forceFill(['original_received_at' => '2026-11-11 10:00:00', 'original_received_by' => 'Amal'])->save();
        $this->assertNotNull($petty->recordReturn($sam->id, 5, '2026-11-20', null, 'Amal'));

        $s = $petty->driverStatement($sam->id, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        // October: given 40, bill 11 → opening 29.
        $this->assertSame(29.0, $s['opening']);
        $this->assertSame(50.0, $s['in']);
        $this->assertSame(9.0, $s['out']);
        $this->assertSame(70.0, $s['closing']);
        $this->assertSame(['given', 'bill', 'returned'], array_column($s['rows'], 'kind'));
        $this->assertSame(79.0, $s['rows'][0]['balance']);

        $all = $petty->driverStatement($sam->id);
        $this->assertSame('Amal · 2026-10-26', $all['rows'][1]['original']);
        $this->assertSame(1.0, $all['rows'][1]['vat']);
        $this->assertSame((string) $bill->reference, $all['rows'][1]['expense']);
        $this->assertSame(70.0, $all['closing']);
        $this->assertSame($petty->driverAccount($sam->id)['holds'], $all['closing']);
    }

    public function test_the_statement_tab_its_print_and_excel_and_the_closing_slip(): void
    {
        $this->asAccountant();
        $sam = $this->driver('Sam Statement');
        $petty = $this->petty();
        $petty->topUp(100, now()->toDateString(), null, 'Owner');
        $petty->issue($sam, 30, now()->toDateString(), null, 'Abbas');

        Livewire::test(PettyCash::class)
            ->set('tab', 'driver')
            ->assertSee('Choose a driver to see his cash statement.')
            ->set('statementDriver', $sam->id)
            ->assertSeeHtml('data-statement-row="given"')
            ->assertSeeHtml('data-statement-closing');
        Livewire::test(PettyCash::class)->set('tab', 'cleared')->assertSee('Sam Statement')->assertSee('Open');

        $closing = $petty->close($sam->id, 'Amal');
        $this->assertNotNull($closing);

        \Illuminate\Support\Facades\Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        \Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
        $this->get('/app/limousine/petty_cash/driver-statement/print?driver=' . $sam->id . '&month=all')->assertOk()->assertSee('Sam Statement')->assertSee('Cash given');
        $this->get('/app/limousine/petty_cash/driver-statement/excel?driver=' . $sam->id . '&month=all')->assertOk();
        $this->get('/app/limousine/petty_cash/closing/' . $closing->id)->assertOk()
            ->assertSee($closing->number())->assertSee('Sam Statement')->assertSee('He holds, carried forward')->assertSee('30.00');

        // The slip is the office's: not for someone without the petty cash desk.
        $this->actingAs(User::factory()->create());
        $this->get('/app/limousine/petty_cash/closing/' . $closing->id)->assertForbidden();
    }
}
