<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Livewire\PettyDriverAccount;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoPettyMove;
use Modules\Limousine\Models\LimoPettyTopup;
use Modules\Limousine\Services\PettyCash as PettyCashService;
use Tests\TestCase;

/**
 * A driver's OPENING BALANCE (the owner, 2026-12-31): what stood between him
 * and the office on the day before his account started here. He held our
 * cash, or we owed him. It changes what he holds and nothing else: no money
 * leaves or enters the office cash. One per driver, entered by the owner or
 * the accountant, and cancelled by them until his next closing.
 */
final class LimoPettyOpeningBalanceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
        Carbon::setTestNow('2026-12-31 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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

    private function petty(): PettyCashService
    {
        return app(PettyCashService::class);
    }

    /** A driver given 100 on 3 October out of an office cash of 200, with a 30 bill counted on it. */
    private function driverWithCash(): LimoDriver
    {
        $driver = LimoDriver::query()->create(['name' => 'Hassan', 'phone' => '39000001']);
        $this->petty()->topUp(200, '2026-10-01', null, 'Qassim');
        $advance = $this->petty()->issue($driver, 100, '2026-10-03', null, 'Mohmd');
        $this->assertNotNull($advance);
        $advance->lines()->create(['date' => '2026-10-05', 'category' => 'fuel', 'description' => 'Fuel', 'amount' => 30]);

        return $driver;
    }

    /** With openings: top-ups + he-held − we-owed = office cash + what drivers hold + bills + not collected. */
    private function assertBooksAddUp(): void
    {
        $petty = $this->petty();
        $moves = static fn (string $kind): float => (float) LimoPettyMove::query()->where('kind', $kind)->whereNull('voided_at')->sum('amount');

        $this->assertEqualsWithDelta(
            (float) LimoPettyTopup::query()->sum('amount') + $moves(LimoPettyMove::KIND_OPENING_HELD) - $moves(LimoPettyMove::KIND_OPENING_OWED),
            $petty->floatBalance() + array_sum($petty->driverBalances())
                + (float) \Modules\Limousine\Models\LimoPettyLine::query()->sum('amount') + $moves(LimoPettyMove::KIND_WRITTEN_OFF),
            0.0005,
        );
    }

    public function test_he_held_our_cash_raises_what_he_holds_and_leaves_the_office_cash(): void
    {
        $driver = $this->driverWithCash();
        $petty = $this->petty();
        $this->assertSame(70.0, $petty->driverAccount($driver->id)['holds']);
        $office = $petty->floatBalance();

        $move = $petty->enterOpening($driver->id, true, 50, '2026-09-30', 'From the old book', 'Qassim');

        $this->assertNotNull($move);
        $account = $petty->driverAccount($driver->id);
        $this->assertSame(50.0, $account['opening']);
        $this->assertSame(120.0, $account['holds'], 'Cash given 100 + opening 50 − bill 30.');
        $this->assertSame(120.0, $petty->driverBalances()[$driver->id]);
        $this->assertSame(120.0, $petty->outstanding());
        $this->assertSame($office, $petty->floatBalance(), 'No money left or entered the office cash.');
        $this->assertSame(0.0, $account['written_off'], 'An opening balance is never "not collected".');
        $this->assertSame(0.0, $account['returned']);
        $this->assertBooksAddUp();
    }

    public function test_we_owed_him_lowers_what_he_holds(): void
    {
        $driver = $this->driverWithCash();
        $petty = $this->petty();

        $this->assertNotNull($petty->enterOpening($driver->id, false, 95.5, '2026-09-30', null, 'Qassim'));

        $account = $petty->driverAccount($driver->id);
        $this->assertSame(-95.5, $account['opening']);
        $this->assertSame(-25.5, $account['holds'], 'Cash given 100 − we owed 95.5 − bill 30.');
        $this->assertSame(25.5, $petty->owedToDrivers());
        $this->assertSame(0.0, $petty->outstanding());
        $this->assertBooksAddUp();
    }

    public function test_one_per_driver_and_never_dated_after_today(): void
    {
        $driver = $this->driverWithCash();
        $petty = $this->petty();

        $this->assertNull($petty->enterOpening($driver->id, true, 50, '2027-01-01', null, 'Qassim'), 'A date after today is refused.');
        $this->assertNull($petty->enterOpening($driver->id, true, 0, '2026-09-30', null, 'Qassim'), 'No amount, no entry.');

        $first = $petty->enterOpening($driver->id, true, 50, '2026-09-30', null, 'Qassim');
        $this->assertNotNull($first);
        $this->assertNull($petty->enterOpening($driver->id, false, 10, '2026-09-30', null, 'Qassim'), 'A second one is refused.');
        $this->assertNotNull($petty->openingProblem($driver->id, 10, '2026-09-30'));

        // A wrong one is cancelled, then the right one goes in. The cancelled one stays on record.
        $this->assertTrue($petty->voidMove($first, 'Qassim'));
        $this->assertSame(70.0, $petty->driverAccount($driver->id)['holds']);
        $this->assertNotNull($petty->enterOpening($driver->id, true, 60, '2026-09-30', null, 'Qassim'));
        $this->assertSame(130.0, $petty->driverAccount($driver->id)['holds']);
        $this->assertSame(2, LimoPettyMove::query()->where('driver_id', $driver->id)->count());
    }

    public function test_his_page_lists_it_as_the_first_row_and_a_closing_locks_it(): void
    {
        $driver = $this->driverWithCash();
        $petty = $this->petty();
        $move = $petty->enterOpening($driver->id, true, 50, $petty->openingDay($driver->id), null, 'Qassim');
        $this->assertNotNull($move);
        $this->assertSame('2026-10-02', $move->date?->toDateString(), 'The day before his first cash.');

        $rows = $petty->openItems($driver->id);
        $this->assertSame(['opening', 'given', 'bill'], array_column($rows, 'kind'));
        $this->assertSame([50.0, 150.0, 120.0], array_column($rows, 'balance'), 'It starts from nothing and is counted once.');
        $this->assertSame(50.0, $rows[0]['in']);
        $this->assertSame($move->id, $rows[0]['move_id']);

        $plan = $petty->closingPlan($driver->id);
        $this->assertSame(50.0, $plan['opening_entry']);
        $this->assertSame(50.0, $plan['opening']);
        $this->assertSame(120.0, $plan['carried']);

        $closing = $petty->close($driver->id, 'Amal');
        $this->assertNotNull($closing);
        $this->assertEqualsWithDelta($closing->carried, $closing->opening + $closing->given - $closing->bills - $closing->returned - $closing->written_off, 0.0005, 'The closing adds up.');
        $this->assertSame(0.0, $closing->written_off);

        $this->assertFalse($petty->voidMove($move->refresh(), 'Qassim'), 'A closing locks it.');
        $after = $petty->closingPlan($driver->id);
        $this->assertSame(0.0, $after['opening_entry']);
        $this->assertSame(120.0, $after['opening'], 'Carried from the closing, opening balance inside.');
        $this->assertSame([], $petty->openItems($driver->id));

        // The slip names it on its own line, and what was carried from before stays apart.
        $this->asOwner();
        \Illuminate\Support\Facades\Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        \Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
        $this->get('/app/limousine/petty_cash/closing/' . $closing->id)->assertOk()
            ->assertSeeInOrder(['Opening balance', 'He held our cash before we started here', 'Carried from before', '0.00', 'Opening balance', '50.00', 'He holds, carried forward', '120.00']);

        // His statement, on the screen, printed and in Excel, starts from it.
        Livewire::test(\Modules\Limousine\Livewire\PettyCash::class)->set('tab', 'driver')->set('statementMonth', 'all')->set('statementDriver', $driver->id)
            ->assertSeeInOrder(['Opening balance', '50.00', 'Cash given', '100.00']);
        $this->get('/app/limousine/petty_cash/driver-statement/print?driver=' . $driver->id . '&month=all')->assertOk()
            ->assertSeeInOrder(['Opening balance', '50.00']);
        $this->get('/app/limousine/petty_cash/driver-statement/excel?driver=' . $driver->id . '&month=all')->assertOk();

        // Undo the closing: it is open again and can be cancelled.
        $this->assertTrue($petty->reverseClosing($closing, 'Qassim'));
        $this->assertTrue($petty->voidMove($move->refresh(), 'Qassim'));
        $this->assertSame(70.0, $petty->driverAccount($driver->id)['holds']);
    }

    public function test_we_owed_him_is_a_row_that_takes_off_and_the_statement_shows_it(): void
    {
        $driver = $this->driverWithCash();
        $petty = $this->petty();
        $petty->enterOpening($driver->id, false, 40, '2026-09-30', 'Old book page 12', 'Amal');

        $rows = $petty->openItems($driver->id);
        $this->assertSame('opening', $rows[0]['kind']);
        $this->assertSame(40.0, $rows[0]['out']);
        $this->assertSame([-40.0, 60.0, 30.0], array_column($rows, 'balance'));
        $this->assertStringContainsString('We owed him before we started here', $rows[0]['detail']);
        $this->assertStringContainsString('Amal', $rows[0]['detail']);
        $this->assertStringContainsString('Old book page 12', $rows[0]['detail']);

        // On his statement it is the balance the statement starts from: "cash
        // given" and "bills" stay what they say, and it is never "not collected".
        $all = $petty->driverStatement($driver->id);
        $this->assertSame(-40.0, $all['opening']);
        $this->assertSame(['given', 'bill'], array_column($all['rows'], 'kind'));
        $this->assertSame([60.0, 30.0], array_column($all['rows'], 'balance'));
        $this->assertSame(100.0, $all['in']);
        $this->assertSame(30.0, $all['out']);
        $this->assertSame(30.0, $all['closing']);

        // A period that ends before its date does not know it yet.
        $august = $petty->driverStatement($driver->id, Carbon::parse('2026-08-01'), Carbon::parse('2026-08-31'));
        $this->assertSame(0.0, $august['opening']);
        $this->assertSame(0.0, $august['closing']);

        // From October on, it is in the balance the month opens with.
        $october = $petty->driverStatement($driver->id, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'));
        $this->assertSame(-40.0, $october['opening']);
        $this->assertSame(30.0, $october['closing']);
    }

    public function test_the_month_report_carries_it_in_and_never_counts_it_as_not_collected(): void
    {
        $driver = $this->driverWithCash();
        $petty = $this->petty();
        $petty->enterOpening($driver->id, true, 50, '2026-09-30', null, 'Qassim');

        $october = $petty->monthByDriver(Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'));
        $row = $october['rows'][0];
        $this->assertSame(50.0, $row['opening']);
        $this->assertSame(100.0, $row['given']);
        $this->assertSame(30.0, $row['bills']);
        $this->assertSame(0.0, $row['written_off']);
        $this->assertSame(0.0, $row['returned']);
        $this->assertSame(120.0, $row['closing']);

        // The month it is dated in: carried in, not a movement of that month.
        $september = $petty->monthByDriver(Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'));
        $this->assertCount(1, $september['rows']);
        $this->assertSame(50.0, $september['rows'][0]['opening']);
        $this->assertSame(0.0, $september['rows'][0]['written_off']);
        $this->assertSame(50.0, $september['rows'][0]['closing']);

        // Before its date it is not there at all.
        $this->assertSame([], $petty->monthByDriver(Carbon::parse('2026-08-01'), Carbon::parse('2026-08-31'))['rows']);
    }

    public function test_cash_he_held_from_before_can_be_handed_back_into_the_office_cash(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Ali', 'phone' => '39000002']);
        $petty = $this->petty();
        $this->assertSame('2026-12-30', $petty->openingDay($driver->id), 'Never given cash: yesterday.');
        $petty->enterOpening($driver->id, true, 80, '2026-09-30', null, 'Qassim');
        $this->assertSame(0.0, $petty->floatBalance());
        $this->assertSame(80.0, $petty->driverBalances()[$driver->id], 'A driver with only an opening balance is on the list.');
        $this->asOwner();
        Livewire::test(\Modules\Limousine\Livewire\PettyCash::class)->assertSee('Ali')
            ->set('tab', 'driver')->set('statementMonth', 'all')->set('statementDriver', $driver->id)
            ->assertSeeInOrder(['Opening balance', '80.00', 'Holds now', '80.00']);

        // More than he holds is still refused; what he holds comes back as real cash.
        $this->assertNull($petty->recordReturn($driver->id, 90, '2026-12-31', null, 'Amal'));
        $this->assertNotNull($petty->recordReturn($driver->id, 80, '2026-12-31', null, 'Amal'));

        $this->assertSame(80.0, $petty->floatBalance());
        $this->assertSame(0.0, $petty->driverAccount($driver->id)['holds']);
        $this->assertBooksAddUp();
    }

    public function test_the_owner_enters_it_from_the_drivers_page(): void
    {
        $driver = $this->driverWithCash();
        $this->asOwner();

        $page = Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->assertSeeHtml('data-opening-balance')
            ->assertDontSeeHtml('data-account-opening')
            ->call('open', 'opening')
            ->assertSet('date', '2026-10-02')
            ->assertSet('way', 'held')
            ->assertSee('It does not take money from the office cash.')
            ->set('amount', '50')
            ->set('notes', 'From the old book')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('dialog', '')
            ->assertSee('Opening balance saved')
            ->assertSee('The office cash is not changed.')
            ->assertSeeHtml('data-account-opening')
            ->assertSeeHtml('data-account-row="opening"')
            ->assertDontSeeHtml('data-opening-balance');

        $move = LimoPettyMove::query()->where('driver_id', $driver->id)->firstOrFail();
        $this->assertSame(LimoPettyMove::KIND_OPENING_HELD, $move->kind);
        $this->assertSame('Qassim', $move->by);
        $this->assertSame(120.0, $this->petty()->driverAccount($driver->id)['holds']);
        $this->assertSame(1, ActivityLog::query()->where('action', 'petty_opening_entered')->where('user_name', 'Qassim')->count());

        // A second one is refused on the screen too, even when the dialog is forced open.
        $page->call('open', 'opening')->set('amount', '10')->call('save')->assertHasErrors('amount');
        $this->assertSame(1, LimoPettyMove::query()->where('driver_id', $driver->id)->whereNull('voided_at')->count());
    }

    public function test_the_accountant_enters_we_owed_him_and_cancels_it_and_the_desk_cannot(): void
    {
        $driver = $this->driverWithCash();
        $this->asAccountant();

        $page = Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->call('open', 'opening')
            ->set('way', 'owed')
            ->assertSee('It comes off what he holds.')
            ->set('amount', '40')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('we owed Hassan');

        $move = LimoPettyMove::query()->where('driver_id', $driver->id)->firstOrFail();
        $this->assertSame(LimoPettyMove::KIND_OPENING_OWED, $move->kind);
        $this->assertSame(30.0, $this->petty()->driverAccount($driver->id)['holds']);

        // She cancels her own entry: kept on record, no longer counted, and logged under her name.
        $page->call('voidMove', $move->id)->assertSee('The entry is cancelled and no longer counts.');
        $this->assertNotNull($move->refresh()->voided_at);
        $this->assertSame('Amal', $move->voided_by);
        $this->assertSame(70.0, $this->petty()->driverAccount($driver->id)['holds']);
        $this->assertSame(1, ActivityLog::query()->where('action', 'petty_opening_cancelled')->where('user_name', 'Amal')->count());

        // Cancelling cash returned stays the owner's: the new rule opens nothing else to her.
        $returned = $this->petty()->recordReturn($driver->id, 10, '2026-12-31', null, 'Amal');
        $this->assertNotNull($returned);
        $page->call('voidMove', $returned->id)->assertForbidden();

        // Whoever runs the desk without being the owner or the accountant: no opening balance.
        $entry = $this->petty()->enterOpening($driver->id, true, 5, '2026-09-30', null, 'Qassim');
        $this->assertNotNull($entry);
        $this->asManager();
        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->assertDontSeeHtml('data-opening-balance')
            ->call('open', 'opening')->assertForbidden();
        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])->call('voidMove', $entry->id)->assertForbidden();
        $this->assertNull($entry->refresh()->voided_at);
    }

    public function test_a_date_after_today_is_refused_on_the_screen(): void
    {
        $driver = $this->driverWithCash();
        $this->asOwner();

        Livewire::test(PettyDriverAccount::class, ['driver' => $driver->id])
            ->call('open', 'opening')
            ->set('amount', '50')
            ->set('date', '2027-01-05')
            ->call('save')
            ->assertHasErrors('amount')
            ->assertSee('The date is after today.');

        $this->assertSame(0, LimoPettyMove::query()->count());
    }
}
