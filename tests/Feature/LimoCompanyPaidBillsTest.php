<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Modules\Limousine\Console\CompanyPaidBills;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Models\LimoPettyMove;
use Modules\Limousine\Models\LimoPettyTopup;
use Modules\Limousine\Services\PettyCash;
use Tests\TestCase;

/**
 * limo:company-paid-bills, the way back for many bills at once from "Not
 * from the cash we gave him (the office paid it)" on a driver's bills (the
 * button read "The company paid it, not his cash" until 2026-12-20).
 *
 * Pressed by mistake for a month of bills, that mark leaves the driver holding
 * cash he has already spent. The command lists the marked bills and, when
 * asked, records the chosen ones as the page's "I hold the paper: paid from
 * the cash we gave him" does: all of the chosen bills, or none. One bill at a
 * time is put back on his page itself: see LimoPettyCashTest.
 */
final class LimoCompanyPaidBillsTest extends TestCase
{
    use DatabaseMigrations;

    private User $accountant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 12:00:00');
        app(ModuleManager::class)->install('limousine');
        // A module's commands register at boot, before this test installed it.
        $this->app->make(Kernel::class)->registerCommand(new CompanyPaidBills());

        $this->accountant = User::factory()->create(['name' => 'Accountant A', 'is_admin' => true, 'is_accountant' => true]);
        $this->owner = User::factory()->create(['name' => 'Owner O', 'is_admin' => true, 'is_super_admin' => true]);
        $this->petty()->topUp(1000, '2026-10-01', null, 'Owner O');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function petty(): PettyCash
    {
        return app(PettyCash::class);
    }

    /** A driver holding cash. */
    private function driver(string $name, float $cash = 100): LimoDriver
    {
        $driver = LimoDriver::query()->create(['name' => $name, 'phone' => '39000001']);
        if ($cash > 0) {
            $this->assertNotNull($this->petty()->issue($driver, $cash, '2026-10-02', null, 'Desk D'));
        }

        return $driver;
    }

    /** A bill in Expenses under a driver's name; with `$paper` the office already holds its original. */
    private function bill(LimoDriver $driver, float $amount, bool $paper = false, string $date = '2026-10-05'): LimoExpense
    {
        $expense = new LimoExpense();
        // Created the way Scan a bill does: the screen decides the petty cash itself.
        $expense->countOnPettyCash = false;
        $expense->fill(['date' => $date, 'category' => 'fuel', 'amount' => $amount, 'payee' => 'Station', 'driver_id' => $driver->id]);
        $expense->save();
        if ($paper) {
            $expense->forceFill(['original_received_at' => '2026-10-06 09:00:00', 'original_received_by' => 'Desk D'])->saveQuietly();
        }

        return LimoExpense::query()->findOrFail($expense->id);
    }

    /** "Not from the cash we gave him (the office paid it)", pressed by somebody at some time. */
    private function mark(LimoExpense $bill, string $by = 'Accountant A', string $at = '2026-12-20 11:35:00'): void
    {
        Carbon::setTestNow($at);
        $this->petty()->excludeExpense($bill, $by);
        Carbon::setTestNow('2026-12-20 12:00:00');
    }

    private function marked(LimoExpense $bill): bool
    {
        return $bill->fresh()?->getAttribute('petty_excluded_at') !== null;
    }

    private function holds(LimoDriver $driver): float
    {
        return $this->petty()->driverAccount((int) $driver->id)['holds'];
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
        );
    }

    public function test_it_lists_the_marked_bills_and_changes_nothing(): void
    {
        $one = $this->driver('Driver One');
        $two = $this->driver('Driver Two');
        $a = $this->bill($one, 40);
        $b = $this->bill($one, 25, date: '2026-10-09');
        $c = $this->bill($two, 12, paper: true);
        $waiting = $this->bill($two, 7);
        foreach ([$a, $b, $c] as $bill) {
            $this->mark($bill);
        }

        $this->artisan('limo:company-paid-bills')
            ->expectsOutputToContain('chosen here: 3, 77.000')
            ->expectsOutputToContain('by Accountant A | driver ' . $one->id . ' Driver One | 2 bills, 65.000 | marked 11:35:00 to 11:35:00 | bills dated 2026-10-05 to 2026-10-09 | paper not on file: 2')
            ->expectsOutputToContain('driver ' . $one->id . ' Driver One | now: he holds 100.000 | with these 2 bills (65.000): he holds 35.000')
            ->expectsOutputToContain('Listed only. Nothing was changed.')
            ->assertExitCode(0);

        foreach ([$a, $b, $c] as $bill) {
            $this->assertTrue($this->marked($bill));
        }
        $this->assertSame(0, LimoPettyLine::query()->count());
        $this->assertNull($a->fresh()?->original_received_at);
        $this->assertFalse($this->marked($waiting));
    }

    public function test_from_his_cash_records_each_bill_as_the_page_would(): void
    {
        $one = $this->driver('Driver One');
        $two = $this->driver('Driver Two');
        $a = $this->bill($one, 40);
        $b = $this->bill($one, 25);
        $withPaper = $this->bill($two, 12, paper: true);
        foreach ([$a, $b, $withPaper] as $bill) {
            $this->mark($bill);
        }

        $this->artisan('limo:company-paid-bills', ['--from-his-cash' => true, '--said-by' => (string) $this->owner->id, '--expect' => '3'])
            ->expectsOutputToContain('CHANGED: 3 bills, 77.000, now count as paid from the cash we gave him. The office holds the papers, said by Owner O.')
            ->expectsOutputToContain('driver ' . $one->id . ' Driver One | before: he holds 100.000 | 2 bills (65.000) | after: he holds 35.000')
            ->expectsOutputToContain('was marked 2026-12-20 11:35:00 by Accountant A | paper: recorded now, said by Owner O')
            ->expectsOutputToContain('paper: already on file')
            ->assertExitCode(0);

        foreach ([$a, $b, $withPaper] as $bill) {
            $this->assertFalse($this->marked($bill));
            $this->assertSame(1, LimoPettyLine::query()->where('expense_id', $bill->id)->count());
        }
        $this->assertSame(35.0, $this->holds($one));
        $this->assertSame(88.0, $this->holds($two));

        // Who said the paper is held: the person named for the bills that had none on file...
        $this->assertSame('Owner O', $a->fresh()?->original_received_by);
        $this->assertSame('2026-12-20 12:00:00', $a->fresh()?->original_received_at?->toDateTimeString());
        // ...and the record already on file is left as it was.
        $this->assertSame('Desk D', $withPaper->fresh()?->original_received_by);
        $this->assertSame('2026-10-06 09:00:00', $withPaper->fresh()?->original_received_at?->toDateTimeString());
        // The bill sits on his cash on its own date, as one pressed on his page does.
        $this->assertSame('2026-10-05', LimoPettyLine::query()->where('expense_id', $a->id)->firstOrFail()->date?->toDateString());
        $this->assertBooksAddUp();

        // A second run finds nothing left to change.
        $this->artisan('limo:company-paid-bills', ['--from-his-cash' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('No bill is marked. Nothing to change.')
            ->assertExitCode(0);
        $this->assertSame(3, LimoPettyLine::query()->count());
    }

    /** Bills worth more than his cash: the page reads "we owe him", and so does the report. */
    public function test_bills_above_his_cash_read_as_owed_to_him(): void
    {
        $one = $this->driver('Driver One', cash: 50);
        $this->mark($this->bill($one, 80));

        $this->artisan('limo:company-paid-bills')
            ->expectsOutputToContain('now: he holds 50.000 | with these 1 bills (80.000): we owe him 30.000')
            ->assertExitCode(0);

        $this->artisan('limo:company-paid-bills', ['--from-his-cash' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('before: he holds 50.000 | 1 bills (80.000) | after: we owe him 30.000')
            ->assertExitCode(0);
        $this->assertSame(-30.0, $this->holds($one));
        $this->assertBooksAddUp();
    }

    public function test_only_the_chosen_driver_marker_and_time_are_changed(): void
    {
        $one = $this->driver('Driver One');
        $two = $this->driver('Driver Two');
        $chosen = $this->bill($one, 10);
        $otherDriver = $this->bill($two, 11);
        $otherPerson = $this->bill($one, 12);
        $earlier = $this->bill($one, 13);
        $later = $this->bill($one, 14);
        $this->mark($chosen, at: '2026-12-20 11:35:59');
        $this->mark($otherDriver);
        $this->mark($otherPerson, by: 'Owner O');
        $this->mark($earlier, at: '2026-12-19 15:41:00');
        $this->mark($later, at: '2026-12-20 11:36:00');

        $this->artisan('limo:company-paid-bills', [
            '--driver' => [(string) $one->id],
            '--marked-by' => (string) $this->accountant->id,
            '--from' => '2026-12-20T11:00',
            '--to' => '2026-12-20 11:35',
            '--from-his-cash' => true,
            '--said-by' => (string) $this->owner->id,
            '--expect' => '1',
        ])->expectsOutputToContain('CHANGED: 1 bills, 10.000')->assertExitCode(0);

        $this->assertFalse($this->marked($chosen));
        foreach ([$otherDriver, $otherPerson, $earlier, $later] as $bill) {
            $this->assertTrue($this->marked($bill));
        }
        $this->assertSame([$chosen->id], LimoPettyLine::query()->pluck('expense_id')->all());
    }

    public function test_another_number_of_bills_than_expected_changes_nothing(): void
    {
        $one = $this->driver('Driver One');
        $a = $this->bill($one, 40);
        $b = $this->bill($one, 25);
        $this->mark($a);
        $this->mark($b);

        $this->artisan('limo:company-paid-bills', ['--from-his-cash' => true, '--said-by' => (string) $this->owner->id, '--expect' => '3'])
            ->expectsOutputToContain('Expected 3 bills, found 2. Nothing was changed.')
            ->assertExitCode(1);

        $this->assertTrue($this->marked($a));
        $this->assertTrue($this->marked($b));
        $this->assertSame(0, LimoPettyLine::query()->count());
        $this->assertSame(100.0, $this->holds($one));
    }

    public function test_somebody_must_say_the_office_holds_the_papers(): void
    {
        $one = $this->driver('Driver One');
        $bill = $this->bill($one, 40);
        $this->mark($bill);

        $this->artisan('limo:company-paid-bills', ['--from-his-cash' => true])
            ->expectsOutputToContain('Somebody must say the office holds the papers. Nothing was changed.')
            ->assertExitCode(1);
        $this->artisan('limo:company-paid-bills', ['--from-his-cash' => true, '--said-by' => '99999'])
            ->expectsOutputToContain('Nothing was changed.')
            ->assertExitCode(1);

        $this->assertTrue($this->marked($bill));
        $this->assertNull($bill->fresh()?->original_received_at);
        $this->assertSame(0, LimoPettyLine::query()->count());
    }

    /** Half a correction is a second mistake: one bill that cannot be changed undoes all of them. */
    public function test_one_bill_that_cannot_be_changed_stops_all_of_them(): void
    {
        $one = $this->driver('Driver One');
        $neverGivenCash = $this->driver('Driver Three', cash: 0);
        $fine = $this->bill($one, 40);
        $stuck = $this->bill($neverGivenCash, 9);
        $this->mark($fine);
        $this->mark($stuck);

        $this->artisan('limo:company-paid-bills', ['--from-his-cash' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('1 of 2 bills could not be changed, so NOTHING was changed:')
            // One line per bill left: which bill, whose, and why.
            ->expectsOutputToContain('Driver Three | dated 2026-10-05 | 9.000 | was marked 2026-12-20 11:35:00 by Accountant A | he was never given cash')
            ->assertExitCode(1);

        $this->assertTrue($this->marked($fine));
        $this->assertTrue($this->marked($stuck));
        $this->assertNull($fine->fresh()?->original_received_at);
        $this->assertSame(0, LimoPettyLine::query()->count());
        $this->assertSame(100.0, $this->holds($one));
    }

    public function test_a_wrong_filter_or_workspace_is_refused(): void
    {
        $one = $this->driver('Driver One');
        $bill = $this->bill($one, 40);
        $this->mark($bill);

        $this->artisan('limo:company-paid-bills', ['--workspace' => '987654', '--from-his-cash' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('There is no workspace 987654. Nothing was changed.')
            ->assertExitCode(1);
        $this->artisan('limo:company-paid-bills', ['--from' => '2026-02-31 10:00', '--from-his-cash' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('--from is not a real day and time. Nothing was changed.')
            ->assertExitCode(1);
        $this->artisan('limo:company-paid-bills', ['--to' => 'today', '--from-his-cash' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('--to must look like 2026-12-20 11:30. Nothing was changed.')
            ->assertExitCode(1);
        $this->artisan('limo:company-paid-bills', ['--driver' => ['one'], '--from-his-cash' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('A driver must be given by his number. Nothing was changed.')
            ->assertExitCode(1);
        $this->artisan('limo:company-paid-bills', ['--marked-by' => '99999', '--from-his-cash' => true, '--said-by' => (string) $this->owner->id])
            ->expectsOutputToContain('--marked-by must be the number of a user here. Nothing was changed.')
            ->assertExitCode(1);

        $this->assertTrue($this->marked($bill));
        $this->assertSame(0, LimoPettyLine::query()->count());
    }

    /** A bill the owner took off a driver's cash carries the same mark, and comes back the same way. */
    public function test_a_bill_already_on_a_cash_is_never_chosen(): void
    {
        $one = $this->driver('Driver One');
        $onCash = $this->bill($one, 15, paper: true);
        $this->assertNotNull($this->petty()->countWaitingBill($onCash, 'Accountant A'));
        $marked = $this->bill($one, 20);
        $this->mark($marked);

        $this->artisan('limo:company-paid-bills', ['--from-his-cash' => true, '--said-by' => (string) $this->owner->id, '--expect' => '1'])
            ->expectsOutputToContain('CHANGED: 1 bills, 20.000')
            ->assertExitCode(0);

        $this->assertSame(1, LimoPettyLine::query()->where('expense_id', $onCash->id)->count());
        $this->assertSame(65.0, $this->holds($one));
        $this->assertBooksAddUp();
    }
}
