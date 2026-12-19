<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Limousine\Livewire\MoneyPay;
use Modules\Limousine\Livewire\MoneyToPay;
use Modules\Limousine\Livewire\YourMoneyPage;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBankAmount;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPettyTopup;
use Modules\Limousine\Models\LimoSafetyMoney;
use Modules\Limousine\Models\LimoStartCleanAnswer;
use Modules\Limousine\Services\PayListWriter;
use Modules\Limousine\Services\YourMoneyWriter;
use Modules\Limousine\Support\KeptLastWeek;
use Modules\Limousine\Support\YourMoney;
use Tests\TestCase;

/**
 * The owner's "Your money" page: one figure ("Yours to spend today"), what is
 * missing while there is none, the five lines the figure is made of, and
 * "May I spend ...?". For the owner alone.
 *
 * Under it the second answer, "The business kept last week": the trips of the
 * last full week less five costs, and no figure while one cost is not counted.
 *
 * @phpstan-import-type Picture from YourMoney
 * @phpstan-import-type Kept from KeptLastWeek
 */
final class LimoYourMoneyTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $accountant;

    private User $staff;

    private LimoDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingManager::class)->flush();
        Setting::set('currency.default', 'BHD');
        app(ModuleManager::class)->install('limousine');
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
        // A Saturday.
        Carbon::setTestNow(Carbon::parse('2026-12-19 12:00:00'));
        Storage::fake(LimoPayout::PROOF_DISK);

        $this->owner = User::factory()->create(['name' => 'Owner One', 'is_admin' => true, 'is_super_admin' => true]);
        $this->accountant = User::factory()->create(['name' => 'Accountant One', 'is_accountant' => true]);
        $this->staff = User::factory()->create(['name' => 'Staff One']);
        $this->actingAs($this->owner);

        $this->driver = LimoDriver::query()->create(['name' => 'Driver One', 'pay_type' => LimoDriver::PAY_TYPE_COMMISSION, 'commission_amount' => 20]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The list started on this day: trips driven later are recorded properly. */
    private function listStartedOn(string $when): void
    {
        $answer = LimoStartCleanAnswer::query()->create([
            'payee_kind' => LimoPayout::PAYEE_COMPANY, 'company_key' => 'firstanswered', 'payee_name' => 'First Answered',
            'answer' => LimoStartCleanAnswer::ALL_PAID, 'system_amount' => 0, 'system_trips' => 0,
            'answered_by_user_id' => $this->owner->id,
        ]);
        $answer->forceFill(['created_at' => $when, 'updated_at' => $when])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function trip(string $when, array $with = []): LimoLeg
    {
        $customer = LimoCustomer::query()->firstOrCreate(['name' => 'Customer One']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'status' => LimoBooking::STATUS_CONFIRMED]);
        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => 0,
            'status' => Carbon::parse($when)->isFuture() ? LimoLeg::STATUS_CONFIRMED : LimoLeg::STATUS_COMPLETED,
            'start_at' => $when, 'service_type' => LimoLeg::TYPE_TRANSFER,
            'from_location' => 'Hotel One', 'to_location' => 'Airport',
            'rate' => 50, 'net_amount' => 50,
        ]);
        $leg->forceFill($with)->saveQuietly();

        return $leg->refresh();
    }

    private function driverTrip(string $when, ?float $pay): LimoLeg
    {
        return $this->trip($when, ['car_id' => 1, 'driver_id' => $this->driver->id, 'driver' => $this->driver->name, 'driver_payment' => $pay]);
    }

    /** A trip in another company's car, with their own driver. */
    private function companyTrip(string $when, string $company, ?float $cost): LimoLeg
    {
        return $this->trip($when, ['car_id' => null, 'vehicle' => 'GMC, black', 'outside_company' => $company, 'outside_cost' => $cost, 'their_driver' => true]);
    }

    private function bill(string $name, string $category, float $amount, ?int $dueDay): Expense
    {
        return Expense::query()->create(['name' => $name, 'category' => $category, 'amount' => $amount, 'due_day' => $dueDay, 'active' => true]);
    }

    /**
     * Everything the page needs is in the system: 85 waiting (a company 65, a
     * driver 20), and 500 of monthly bills (rent 200, salaries 300).
     */
    private function books(): void
    {
        $this->listStartedOn('2026-12-01 08:00:00');
        $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->driverTrip('2026-12-10 09:00:00', 20);
        $this->bill('Office rent', 'rent', 200, 25);
        $this->bill('Salaries', 'salaries', 300, null);
    }

    private function bank(string $amount): void
    {
        app(PayListWriter::class)->typeBank($this->owner, $amount);
    }

    /** @return Picture */
    private function picture(): array
    {
        return app(YourMoney::class)->picture();
    }

    /** Pay what the Pay page ticks for one name, with a proof. */
    private function pay(string $who, string $method = 'transfer'): void
    {
        $token = (string) $this->post('/app/limousine/money_to_pay/proof', ['file' => UploadedFile::fake()->image('transfer.jpg')])->assertOk()->json('token');

        Livewire::withQueryParams(['who' => $who])->test(MoneyPay::class)
            ->set('method', $method)
            ->call('attachProof', $token)
            ->call('save')
            ->assertHasNoErrors();
    }

    // ── Who opens it ────────────────────────────────────────────────────────

    public function test_the_page_is_the_owners_alone(): void
    {
        Livewire::test(YourMoneyPage::class)->assertOk();
        $this->get('/app/limousine/your_money')->assertOk()->assertSee('Your money')->assertSee('Yours to spend today');

        foreach ([$this->accountant, $this->staff, User::factory()->create(['is_admin' => true])] as $other) {
            $this->actingAs($other);
            Livewire::test(YourMoneyPage::class)->assertForbidden();
            $this->get('/app/limousine/your_money')->assertForbidden();
        }
    }

    public function test_every_action_checks_the_owner_again(): void
    {
        foreach (['openBank', 'saveBank', 'closeBank', 'openSafety', 'saveSafety', 'closeSafety', 'ask', 'clearAsk'] as $action) {
            // The page was opened by the owner; somebody else now sends its action.
            $this->actingAs($this->owner);
            $page = Livewire::test(YourMoneyPage::class)->assertOk()->set('bankAmount', '500')->set('safetyAmount', '500')->set('askAmount', '5');

            $this->actingAs($this->accountant);
            $page->call($action)->assertForbidden();
        }
        $this->assertSame(0, LimoBankAmount::query()->count());
        $this->assertSame(0, LimoSafetyMoney::query()->count());
    }

    public function test_money_to_pay_shows_the_way_in_to_the_owner_only(): void
    {
        Livewire::test(MoneyToPay::class)->assertOk()->assertSeeHtml('data-open-your-money');

        $this->actingAs($this->accountant);
        Livewire::test(MoneyToPay::class)->assertOk()->assertDontSeeHtml('data-open-your-money');
    }

    // ── Not known yet ───────────────────────────────────────────────────────

    public function test_the_first_day_says_not_known_yet_and_what_is_missing(): void
    {
        // Old trips nobody has answered Start clean for, no bank amount, no monthly bill.
        $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->driverTrip('2026-12-10 09:00:00', 20);

        $picture = $this->picture();
        $this->assertSame(YourMoney::UNKNOWN, $picture['state']);
        $this->assertNull($picture['spend']);
        $this->assertSame([YourMoney::MISSING_BANK, YourMoney::MISSING_START_CLEAN, YourMoney::MISSING_BILLS], $picture['missing']);
        $this->assertSame(2, $picture['waiting']['pending']);
        $this->assertSame(85000, $picture['waiting']['pending_fils']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('Not known yet')
            ->assertSee('3 things are missing.')
            ->assertSee('How much is in the bank?')
            ->assertSee('Nobody has typed it yet. The system cannot see the bank.')
            ->assertSee('Who is really waiting?')
            ->assertSee('2 names are not settled yet. They show 85.00 BD, but part of it may be paid already.')
            ->assertSee('What do you pay every month?')
            ->assertSee('What is known so far')
            ->assertDontSee('You can spend up to')
            // Nothing to ask about while there is no figure.
            ->assertDontSeeHtml('data-ask-form');
    }

    public function test_each_missing_thing_goes_once_it_is_in_the_system(): void
    {
        $this->listStartedOn('2026-12-01 08:00:00');
        $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->assertSame([YourMoney::MISSING_BANK, YourMoney::MISSING_BILLS], $this->picture()['missing']);

        // The bank amount, typed on the page itself.
        Livewire::test(YourMoneyPage::class)
            ->call('openBank')
            ->assertSeeHtml('data-bank-form')
            ->set('bankAmount', '2,000')
            ->call('saveBank')
            ->assertHasNoErrors()
            ->assertSee('Bank amount kept: 2,000.00 BD.')
            ->assertSee('1 thing is missing.');
        $this->assertSame([YourMoney::MISSING_BILLS], $this->picture()['missing']);
        // What is left before the bills, named for what it is: 2,000 less the 65 waiting.
        $this->assertSame(1935000, $this->picture()['so_far']);
        Livewire::test(YourMoneyPage::class)->assertSee('Before the monthly bills are counted, 1,935.00 BD is left. That is too high to act on.');

        // A monthly bill is in: salaries are still known from nowhere.
        $this->bill('Office rent', 'rent', 200, 25);
        $this->assertSame([YourMoney::MISSING_SALARIES], $this->picture()['missing']);
        Livewire::test(YourMoneyPage::class)
            ->assertSee('What do you pay in salaries?')
            ->assertSee('Before the salaries are counted, 1,735.00 BD is left. That is too high to act on.');

        // Staff on Payroll answer it...
        $employee = Employee::query()->create(['name' => 'Staff Member', 'basic_salary' => 100, 'active' => true]);
        $this->assertSame([], $this->picture()['missing']);
        $this->assertFalse($this->picture()['aside']['salaries_twice']);

        // ...and both at once would take the salaries off twice: the page says so.
        $salaries = $this->bill('Salaries', 'salaries', 300, null);
        $this->assertTrue($this->picture()['aside']['salaries_twice']);
        Livewire::test(YourMoneyPage::class)->assertSee('Salaries may be taken off twice')->assertSee('Check this');

        // A monthly bill for salaries alone, with nobody on Payroll, answers it too.
        $employee->delete();
        $this->assertSame([], $this->picture()['missing']);
        $this->assertFalse($this->picture()['aside']['salaries_twice']);
        $this->assertSame(YourMoney::CAN_SPEND, $this->picture()['state']);
        $salaries->delete();
        $this->assertSame([YourMoney::MISSING_SALARIES], $this->picture()['missing']);
    }

    public function test_yesterdays_bank_amount_is_not_in_the_bank_today(): void
    {
        $this->books();
        Carbon::setTestNow(Carbon::parse('2026-12-18 17:00:00'));
        $this->bank('2000');
        Carbon::setTestNow(Carbon::parse('2026-12-19 12:00:00'));

        $picture = $this->picture();
        $this->assertSame([YourMoney::MISSING_BANK], $picture['missing']);
        $this->assertFalse($picture['bank_today']);
        $this->assertNull($picture['spend']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('Not known yet')
            ->assertSee('Last typed: 2,000.00 BD on Fri 18 Dec. That is not today.')
            ->assertSee('Not typed today');
    }

    public function test_an_amount_that_is_not_plainly_a_number_is_refused(): void
    {
        Livewire::test(YourMoneyPage::class)
            ->call('openBank')->set('bankAmount', '2000 or so')->call('saveBank')->assertHasErrors(['bankAmount'])
            ->call('closeBank')
            ->call('openSafety')->set('safetyAmount', 'a lot')->call('saveSafety')->assertHasErrors(['safetyAmount']);

        $this->assertSame(0, LimoBankAmount::query()->count());
        $this->assertSame(0, LimoSafetyMoney::query()->count());
    }

    // ── The figure ──────────────────────────────────────────────────────────

    public function test_what_is_left_is_yours_to_spend_in_whole_dinars_rounded_down(): void
    {
        $this->books();
        $this->bank('2000.750');

        $picture = $this->picture();
        $this->assertSame([], $picture['missing']);
        $this->assertSame(YourMoney::CAN_SPEND, $picture['state']);
        $this->assertFalse($picture['about']);
        $this->assertSame(85000, $picture['waiting']['all']);
        $this->assertSame(2, $picture['waiting']['names']);
        $this->assertSame(500000, $picture['aside']['fils']);
        $this->assertSame(0, $picture['ahead']['fils']);
        // 2,000.750 − 85 − 500 = 1,415.750: the 750 fils are not counted.
        $this->assertSame(1415000, $picture['spend']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('You can spend up to 1,415.00 BD.')
            ->assertSee('Bank amount typed today at 12:00 by Owner One.')
            ->assertSee('Why this figure')
            ->assertSee('In the bank')
            ->assertSee('2,000.75 BD')
            ->assertSee('People are waiting')
            ->assertSee('Names on Money to pay: 2')
            ->assertSee('85.00 BD')
            ->assertSee('Put aside for bills')
            ->assertSee("This month's monthly bills not marked paid")
            ->assertSee('500.00 BD')
            ->assertSee('Put aside for trips ahead')
            ->assertSee('Safety money')
            ->assertSee('Not set: every dinar left over is shown as yours to spend.')
            ->assertSee('Paying someone who is waiting does not lower this figure. That money was already taken off.')
            // The first answer has its figure (the second one, further down, has its own).
            ->assertDontSeeHtml('data-spend-unknown')
            ->assertDontSeeHtml('data-missing');
    }

    public function test_safety_money_is_set_by_the_owner_and_comes_off(): void
    {
        $this->books();
        $this->bank('2000');
        $this->assertFalse($this->picture()['safety']['set']);

        Livewire::test(YourMoneyPage::class)
            ->call('openSafety')
            ->assertSeeHtml('data-safety-form')
            ->set('safetyAmount', '400')
            ->call('saveSafety')
            ->assertHasNoErrors()
            ->assertSee('Safety money kept: 400.00 BD.')
            ->assertSee('You can spend up to 1,015.00 BD.')
            ->assertSee('Set on Sat 19 Dec.');

        $row = LimoSafetyMoney::query()->sole();
        $this->assertSame(400.0, $row->amount);
        $this->assertSame($this->owner->id, $row->set_by_user_id);
        $this->assertSame(1015000, $this->picture()['spend']);

        // A new amount is a new row, and zero is an answer too.
        Livewire::test(YourMoneyPage::class)->call('openSafety')->set('safetyAmount', '0')->call('saveSafety')->assertHasNoErrors();
        $this->assertSame(2, LimoSafetyMoney::query()->count());
        $this->assertTrue($this->picture()['safety']['set']);
        $this->assertSame(1415000, $this->picture()['spend']);

        // The figure is not written to the activity list every admin reads.
        if (Schema::hasTable('activity_logs')) {
            $this->assertSame(0, DB::table('activity_logs')->where('description', 'like', '%400%')->count());
        }

        $this->expectException(AuthorizationException::class);
        app(YourMoneyWriter::class)->setSafety($this->accountant, '100');
    }

    public function test_the_page_says_so_when_nothing_is_free_or_something_is_not_covered(): void
    {
        $this->books();

        // Not enough for the people already waiting (85).
        $this->bank('50');
        $picture = $this->picture();
        $this->assertSame(YourMoney::CANNOT_PAY, $picture['state']);
        $this->assertSame(35000, $picture['short']);
        $this->assertSame(0, $picture['spend']);
        Livewire::test(YourMoneyPage::class)->assertSee('You cannot pay everyone who is waiting. 35.00 BD is missing.');

        // Enough for them, not for the bills: 300 − 85 − 500.
        $this->bank('300');
        $picture = $this->picture();
        $this->assertSame(YourMoney::NOT_COVERED, $picture['state']);
        $this->assertSame(285000, $picture['short']);
        Livewire::test(YourMoneyPage::class)->assertSee('Do not take money. The people waiting can be paid, but 285.00 BD is missing for the bills and the trips ahead.');

        // Everything covered and half a dinar over: nothing to take.
        $this->bank('585.500');
        $picture = $this->picture();
        $this->assertSame(YourMoney::NOTHING_FREE, $picture['state']);
        $this->assertSame(0, $picture['short']);
        Livewire::test(YourMoneyPage::class)->assertSee('Do not take money yet. Everything to pay is covered, but nothing is left over.');

        // Everything covered, but the safety money is not whole.
        app(YourMoneyWriter::class)->setSafety($this->owner, '400');
        $this->bank('700');
        $picture = $this->picture();
        $this->assertSame(YourMoney::NOTHING_FREE, $picture['state']);
        $this->assertSame(285000, $picture['short']);
        $this->assertSame(0, $picture['spend']);
        Livewire::test(YourMoneyPage::class)->assertSee('Do not take money yet. Everything to pay is covered, but your safety money is 285.00 BD short.');
    }

    // ── Paying never makes the figure grow ──────────────────────────────────

    public function test_paying_someone_who_is_waiting_does_not_change_the_figure(): void
    {
        $this->books();
        $this->bank('2000');
        $this->assertSame(1415000, $this->picture()['spend']);

        // The accountant sends Company A its 65 from the bank.
        Carbon::setTestNow(Carbon::parse('2026-12-19 13:00:00'));
        $this->pay('company:companya');

        $picture = $this->picture();
        $this->assertSame(20000, $picture['waiting']['all']);
        $this->assertSame(65.0, $picture['bank']['paid_since'] ?? null);
        $this->assertSame(1935.0, $picture['bank']['now'] ?? null);
        $this->assertSame(1415000, $picture['spend']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('You can spend up to 1,415.00 BD.')
            ->assertSee('Less: paid since it was typed')
            ->assertSee('1,935.00 BD');

        // Cancelling that payment puts both back.
        $payout = LimoPayout::query()->sole();
        Livewire::test(MoneyToPay::class)->call('openCancel', $payout->id)->set('cancelReason', 'Sent to the wrong company')->call('confirmCancel')->assertHasNoErrors();
        $picture = $this->picture();
        $this->assertSame(85000, $picture['waiting']['all']);
        $this->assertSame(0.0, $picture['bank']['paid_since'] ?? null);
        $this->assertSame(1415000, $picture['spend']);

        // Typing the bank afresh after a payment takes nothing off twice.
        $this->pay('company:companya');
        Carbon::setTestNow(Carbon::parse('2026-12-19 14:00:00'));
        $this->bank('1935');
        $picture = $this->picture();
        $this->assertSame(0.0, $picture['bank']['paid_since'] ?? null);
        $this->assertSame(1415000, $picture['spend']);
    }

    public function test_a_monthly_bill_marked_paid_comes_off_the_bank_and_off_the_bills(): void
    {
        $this->books();
        $this->bank('2000');
        $rent = Expense::query()->where('category', 'rent')->sole();

        // Marked paid today, after the bank was typed: the money has left it.
        Carbon::setTestNow(Carbon::parse('2026-12-19 13:00:00'));
        $paid = ExpensePayment::query()->create(['expense_id' => $rent->id, 'name' => $rent->name, 'period' => '2026-12', 'amount' => 200, 'paid_on' => '2026-12-19']);
        $picture = $this->picture();
        $this->assertSame(300000, $picture['aside']['fils']);
        $this->assertSame(1800.0, $picture['bank']['now'] ?? null);
        $this->assertSame(1415000, $picture['spend']);

        // Written down today for a payment made yesterday: the bank's own
        // figure already had it, so only the bill goes.
        $paid->update(['paid_on' => '2026-12-18']);
        $picture = $this->picture();
        $this->assertSame(2000.0, $picture['bank']['now'] ?? null);
        $this->assertSame(1615000, $picture['spend']);
    }

    // ── Put aside for bills ─────────────────────────────────────────────────

    public function test_next_months_bill_is_put_aside_once_its_day_is_within_two_weeks(): void
    {
        $this->books();
        $this->bank('2000');
        // Due on the 1st, and December's is paid already.
        $loan = $this->bill('Car payment', 'other', 120, 1);
        $december = ExpensePayment::query()->create(['expense_id' => $loan->id, 'name' => $loan->name, 'period' => '2026-12', 'amount' => 120, 'paid_on' => '2026-12-01']);
        $december->forceFill(['created_at' => '2026-12-01 09:00:00'])->saveQuietly();

        // 19 December: 1 January is 13 days away.
        $picture = $this->picture();
        $parts = array_column($picture['aside']['parts'], 'fils', 'key');
        $this->assertSame(120000, $parts['bills_next'] ?? null);
        $this->assertSame(500000, $parts['monthly_bills'] ?? null);
        $this->assertSame(620000, $picture['aside']['fils']);
        $this->assertSame(1295000, $picture['spend']);
        Livewire::test(YourMoneyPage::class)->assertSee("Next month's bills that fall due in the next 14 days")->assertSee('120.00 BD');

        // Paid ahead for January: nothing more to keep for it.
        ExpensePayment::query()->create(['expense_id' => $loan->id, 'name' => $loan->name, 'period' => '2027-01', 'amount' => 120, 'paid_on' => '2026-12-18']);
        $this->assertArrayNotHasKey('bills_next', array_column($this->picture()['aside']['parts'], 'fils', 'key'));

        // On 10 December the 1st was still three weeks away.
        ExpensePayment::query()->where('period', '2027-01')->delete();
        $early = app(YourMoney::class)->picture(Carbon::parse('2026-12-10 12:00:00'));
        $this->assertArrayNotHasKey('bills_next', array_column($early['aside']['parts'], 'fils', 'key'));
    }

    public function test_one_usual_week_of_petty_cash_is_put_aside(): void
    {
        $this->books();
        $this->bank('2000');
        $this->assertArrayNotHasKey('petty', array_column($this->picture()['aside']['parts'], 'fils', 'key'));

        // 160 into the box over the six weeks it has been in use.
        foreach (['2026-11-10', '2026-12-01'] as $date) {
            $topup = LimoPettyTopup::query()->create(['date' => $date, 'amount' => 80]);
            $topup->forceFill(['created_at' => $date . ' 09:00:00'])->saveQuietly();
        }

        $picture = $this->picture();
        $parts = array_column($picture['aside']['parts'], 'fils', 'key');
        $this->assertSame(26667, $parts['petty'] ?? null);
        $this->assertSame(526667, $picture['aside']['fils']);
        // 2,000 − 85 − 526.667 = 1,388.333.
        $this->assertSame(1388000, $picture['spend']);
        Livewire::test(YourMoneyPage::class)->assertSee('Petty cash, one usual week');
    }

    // ── Put aside for trips ahead ───────────────────────────────────────────

    public function test_trips_ahead_are_put_aside_typed_amounts_in_full_and_the_rest_at_the_usual_amount(): void
    {
        $this->books();
        $this->bank('2000');
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);

        // Amounts typed: counted in full (70 + 15 + 5).
        $this->companyTrip('2026-12-22 09:00:00', 'Company A', 70);
        $this->driverTrip('2026-12-23 09:00:00', 15);
        $this->trip('2026-12-24 09:00:00', ['car_id' => 1, 'driver_id' => $this->salaried()->id, 'agent_id' => $agent->id, 'agent_commission' => 5]);
        // Somebody is named, no amount: the usual amount of one (65 for a company, the driver's own 20).
        $this->companyTrip('2026-12-25 09:00:00', 'Company B', null);
        $this->driverTrip('2026-12-26 09:00:00', null);
        // Nobody on it yet.
        $this->trip('2026-12-27 09:00:00');
        // Not counted: cancelled, and past the two weeks.
        $this->companyTrip('2026-12-28 09:00:00', 'Company A', 90)->forceFill(['status' => LimoLeg::STATUS_CANCELLED])->saveQuietly();
        $this->companyTrip('2027-01-05 09:00:00', 'Company A', 90);

        $ahead = $this->picture()['ahead'];
        $this->assertSame(6, $ahead['trips']);
        $this->assertSame(3, $ahead['typed_trips']);
        $this->assertSame(90000, $ahead['typed_fils']);
        $this->assertSame(2, $ahead['guessed_trips']);
        $this->assertSame(85000, $ahead['guessed_fils']);
        $this->assertSame(0, $ahead['unknown_trips']);
        // Two trips were driven in the eight weeks: a company's 65 and a driver's
        // 20, so a trip cost 32.5 and 10 on average. One open trip is never put
        // aside for less than one usual company trip (65).
        $this->assertSame(1, $ahead['no_car']);
        $this->assertSame(65000, $ahead['no_car_fils']);
        $this->assertSame(1, $ahead['no_driver']);
        $this->assertSame(10000, $ahead['no_driver_fils']);
        $this->assertSame(250000, $ahead['fils']);

        $picture = $this->picture();
        $this->assertTrue($picture['about']);
        $this->assertSame(1165000, $picture['spend']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('You can spend up to about 1,165.00 BD.')
            ->assertSee('about 250.00 BD')
            ->assertSee('Trips booked for the next 14 days: 6.')
            ->assertSee('Trips with an amount typed: 3')
            ->assertSee('Trips with no amount typed, counted at the usual amount: 2')
            ->assertSee('Trips with no car yet: 1')
            ->assertSee('Trips with no driver yet: 1');
    }

    public function test_a_trip_with_no_amount_and_nothing_to_go_by_is_said_not_counted_as_zero(): void
    {
        // No trip has ever carried an amount for another company.
        $this->listStartedOn('2026-12-01 08:00:00');
        $this->bill('Office rent', 'rent', 200, 25);
        $this->bill('Salaries', 'salaries', 300, null);
        $this->bank('2000');
        $this->companyTrip('2026-12-25 09:00:00', 'Company B', null);

        $picture = $this->picture();
        $this->assertSame(1, $picture['ahead']['unknown_trips']);
        $this->assertSame(0, $picture['ahead']['fils']);
        $this->assertTrue($picture['about']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('You can spend up to about 1,500.00 BD.')
            ->assertSee('Trips with no amount typed that are not counted: 1.');
    }

    public function test_a_driven_trip_with_no_amount_typed_is_counted_at_the_usual_amount(): void
    {
        $this->books();
        $this->bank('2000');
        // Driven, paid per trip, nothing typed: not on Money to pay yet, but owed.
        $this->driverTrip('2026-12-15 09:00:00', null);

        $picture = $this->picture();
        $this->assertSame(85000, $picture['waiting']['fils']);
        $this->assertSame(1, $picture['waiting']['blocked_trips']);
        $this->assertSame(20000, $picture['waiting']['blocked_fils']);
        $this->assertSame(105000, $picture['waiting']['all']);
        $this->assertTrue($picture['about']);
        $this->assertSame(1395000, $picture['spend']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('You can spend up to about 1,395.00 BD.')
            ->assertSee('about 105.00 BD')
            ->assertSee('"About": some trips have no amount typed');
    }

    // ── May I spend ...? ────────────────────────────────────────────────────

    public function test_may_i_spend_answers_and_saves_nothing(): void
    {
        $this->books();
        $this->bank('2000');
        app(YourMoneyWriter::class)->setSafety($this->owner, '400');
        $this->assertSame(1015000, $this->picture()['spend']);
        $rows = [LimoBankAmount::query()->count(), LimoSafetyMoney::query()->count(), LimoPayout::query()->count()];

        $page = Livewire::test(YourMoneyPage::class)->assertSeeHtml('data-ask-form');

        $page->set('askAmount', '300')->call('ask')->assertHasNoErrors()
            ->assertSee('Yes. After spending 300.00 BD you still have 715.00 BD to spend.');

        // More than what is free, less than that plus the safety money.
        $page->set('askAmount', '1,200')->call('ask')->assertHasNoErrors()
            ->assertSee('Not from your money. You have 1,015.00 BD. The other 185.00 BD would come out of your safety money.');

        // More than that is somebody else's money.
        $page->set('askAmount', '2000')->call('ask')->assertHasNoErrors()
            ->assertSee('No. That would use money that belongs to drivers, other companies or bills. The most you can spend is 1,015.00 BD.');

        $page->set('askAmount', 'some')->call('ask')->assertHasErrors(['askAmount'])->assertDontSeeHtml('data-answer');
        $page->set('askAmount', '0')->call('ask')->assertHasErrors(['askAmount']);
        $page->set('askAmount', '300')->call('ask')->assertSeeHtml('data-answer="yes"')->call('clearAsk')->assertDontSeeHtml('data-answer');

        $this->assertSame($rows, [LimoBankAmount::query()->count(), LimoSafetyMoney::query()->count(), LimoPayout::query()->count()]);
        $this->assertSame(1015000, $this->picture()['spend']);
    }

    public function test_may_i_spend_has_no_yes_while_nothing_is_free_or_known(): void
    {
        $this->books();
        $this->assertSame('unknown', YourMoney::maySpend($this->picture(), 1000)['answer']);

        $this->bank('300');
        $this->assertSame(YourMoney::NOT_COVERED, $this->picture()['state']);
        $this->assertSame('not_now', YourMoney::maySpend($this->picture(), 1000)['answer']);
        Livewire::test(YourMoneyPage::class)->set('askAmount', '1')->call('ask')->assertSee('No. Nothing is yours to spend today.');
    }

    // ── The business kept last week ─────────────────────────────────────────

    /** @return Kept */
    private function kept(): array
    {
        return app(KeptLastWeek::class)->read();
    }

    /** A bill on the Expenses page. */
    private function expense(string $date, string $category, float $amount): LimoExpense
    {
        return LimoExpense::query()->create(['date' => $date, 'category' => $category, 'payee' => 'Shop One', 'net_amount' => $amount]);
    }

    /**
     * @param  Kept  $kept
     * @return array<string, int|null>
     */
    private function keptRows(array $kept): array
    {
        return array_column($kept['rows'], 'fils', 'key');
    }

    public function test_the_business_kept_last_week_is_the_trips_done_less_five_costs(): void
    {
        // Today is Saturday 19 December: last week ran from Sunday 6 to Saturday 12.
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);
        $salaried = $this->salaried()->id;

        // Four trips of 50 each before VAT.
        $this->companyTrip('2026-12-06 00:30:00', 'Company A', 30);
        $this->driverTrip('2026-12-08 09:00:00', 12);
        $this->trip('2026-12-09 09:00:00', ['car_id' => 1, 'driver_id' => $salaried, 'agent_id' => $agent->id, 'agent_commission' => 5, 'agent_paid_at' => '2026-12-10 10:00:00']);
        $this->trip('2026-12-12 23:30:00', ['car_id' => 1, 'driver_id' => $salaried, 'net_amount' => 55, 'vat' => 5]);
        // Not last week: the day before it, the day after it, and a cancelled trip.
        $this->companyTrip('2026-12-05 23:30:00', 'Company A', 99);
        $this->driverTrip('2026-12-13 00:30:00', 99);
        $this->companyTrip('2026-12-09 12:00:00', 'Company A', 99)->forceFill(['status' => LimoLeg::STATUS_CANCELLED])->saveQuietly();

        // Bills of that week, and one of another week.
        $this->expense('2026-12-08', 'fuel', 20);
        $this->expense('2026-12-14', 'fuel', 99);
        // A month: salaries 130 (30 a week), rent 52 (12 a week).
        $this->bill('Salaries', 'salaries', 130, null);
        $this->bill('Office rent', 'rent', 52, 25);

        $kept = $this->kept();
        $this->assertSame('2026-12-06 00:00:00', $kept['from']->toDateTimeString());
        $this->assertSame('2026-12-12 23:59:59', $kept['to']->toDateTimeString());
        $this->assertSame(4, $kept['trips']);
        $this->assertSame(200000, $kept['income']);
        $this->assertSame(['companies' => 30000, 'drivers' => 17000, 'bills' => 20000, 'salaries' => 30000, 'monthly' => 12000], $this->keptRows($kept));
        $this->assertSame(5, $kept['counted']);
        $this->assertTrue($kept['known']);
        $this->assertFalse($kept['about']);
        // 200 − 30 − 17 − 20 − 30 − 12.
        $this->assertSame(91000, $kept['kept']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('The business kept last week')
            ->assertSee('Sun 6 Dec to Sat 12 Dec')
            ->assertSee('91.00 BD')
            ->assertSee('From 200.00 BD of trips, after all five costs.')
            ->assertSee('Trips done last week: 4')
            ->assertSee("Other companies' cars")
            ->assertSee('Outside drivers and people who brought jobs')
            ->assertSee('Fuel, tolls and small bills')
            ->assertSee('Salaries, one week')
            ->assertSee('Rent, car payments, insurance, one week')
            ->assertSeeHtml('data-kept-known="1"')
            ->assertDontSeeHtml('data-kept-unknown')
            ->assertDontSeeHtml('data-kept-not-counted')
            ->assertDontSee('A loss of');
    }

    public function test_kept_has_no_figure_while_a_cost_is_not_counted(): void
    {
        $this->companyTrip('2026-12-07 09:00:00', 'Company A', 30);
        $this->driverTrip('2026-12-08 09:00:00', 12);

        // Nothing on the Expenses page ever, no monthly bill, no salary.
        $kept = $this->kept();
        $this->assertFalse($kept['known']);
        $this->assertNull($kept['kept']);
        $this->assertSame(2, $kept['counted']);
        $this->assertSame(['companies' => 30000, 'drivers' => 12000, 'bills' => null, 'salaries' => null, 'monthly' => null], $this->keptRows($kept));
        $this->assertSame(58000, $kept['before']);

        Livewire::test(YourMoneyPage::class)
            ->assertSeeHtml('data-kept-known="0"')
            ->assertSeeHtml('data-kept-unknown')
            ->assertSee('Costs counted: 2 of 5.')
            ->assertSee('Before the costs not counted yet, 58.00 BD is left. That is too high to go by.')
            ->assertSee('Not counted yet')
            ->assertDontSee('after all five costs');

        // The Expenses page is in use: a week with no bill is a true nothing.
        $this->expense('2026-11-20', 'fuel', 40);
        $this->assertSame(3, $this->kept()['counted']);
        $this->assertSame(0, $this->keptRows($this->kept())['bills']);

        // Rent is in: the monthly bills are counted, the salaries still are not.
        $this->bill('Office rent', 'rent', 52, 25);
        $kept = $this->kept();
        $this->assertSame(4, $kept['counted']);
        $this->assertSame(12000, $this->keptRows($kept)['monthly']);
        $this->assertNull($this->keptRows($kept)['salaries']);
        $this->assertFalse($kept['known']);
        Livewire::test(YourMoneyPage::class)->assertSee('Costs counted: 4 of 5.')
            ->assertSee('No staff on Payroll and no monthly bill for salaries, so salaries cannot be taken off.');

        // Salaries too: now there is a figure. 100 − 42 − 0 − 30 − 12.
        $this->bill('Salaries', 'salaries', 130, null);
        $kept = $this->kept();
        $this->assertTrue($kept['known']);
        $this->assertSame(16000, $kept['kept']);
    }

    public function test_staff_on_payroll_count_as_the_salaries_of_a_week(): void
    {
        $this->driverTrip('2026-12-08 09:00:00', 12);
        $this->expense('2026-11-20', 'fuel', 40);
        $this->bill('Office rent', 'rent', 52, 25);
        Employee::query()->create(['name' => 'Staff A', 'basic_salary' => 260, 'active' => true]);

        $kept = $this->kept();
        $this->assertTrue($kept['known']);
        // 260 a month is 60 a week.
        $this->assertSame(60000, $this->keptRows($kept)['salaries']);
        $this->assertSame(260000, $kept['month']['salaries']);
    }

    public function test_a_trip_with_no_amount_counts_at_the_usual_amount_and_kept_reads_about(): void
    {
        $this->expense('2026-11-20', 'fuel', 40);
        $this->bill('Salaries', 'salaries', 130, null);
        $this->bill('Office rent', 'rent', 52, 25);

        // Two trips with an amount: a company trip usually costs 50.
        $this->companyTrip('2026-12-07 09:00:00', 'Company A', 40);
        $this->companyTrip('2026-12-08 09:00:00', 'Company A', 60);
        // Somebody is named and nothing is typed.
        $this->companyTrip('2026-12-09 09:00:00', 'Company B', null);
        $this->driverTrip('2026-12-10 09:00:00', null);
        // Answered "nothing to pay": that is an answer, not a gap.
        $this->companyTrip('2026-12-11 09:00:00', 'Company C', null)->forceFill(['outside_cost_answer' => LimoLeg::PAY_NOTHING])->saveQuietly();

        $kept = $this->kept();
        $rows = array_column($kept['rows'], null, 'key');
        // 40 + 60 + the usual 50.
        $this->assertSame(150000, $rows['companies']['fils']);
        $this->assertTrue($rows['companies']['about']);
        $this->assertSame(['trips' => 4, 'guessed' => 1, 'unknown' => 0], $kept['companies']);
        // The driver's own amount for a trip.
        $this->assertSame(20000, $rows['drivers']['fils']);
        $this->assertTrue($rows['drivers']['about']);
        $this->assertTrue($kept['known']);
        $this->assertTrue($kept['about']);
        // 250 − 150 − 20 − 0 − 30 − 12.
        $this->assertSame(38000, $kept['kept']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('about 38.00 BD')
            ->assertSee('about 150.00 BD')
            ->assertSee('"About": some trips have no amount typed. The lines below show which.')
            ->assertSee('No amount typed, counted at the usual amount: 1');
    }

    public function test_a_trip_with_nothing_to_go_by_is_said_and_never_shown_as_counted(): void
    {
        $this->expense('2026-11-20', 'fuel', 40);
        $this->bill('Salaries', 'salaries', 130, null);
        $this->bill('Office rent', 'rent', 52, 25);
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);

        // No trip has ever carried an amount for another company.
        $this->companyTrip('2026-12-09 09:00:00', 'Company B', null);
        // Somebody brought the job and no commission was typed.
        $this->trip('2026-12-10 09:00:00', ['car_id' => 1, 'driver_id' => $this->salaried()->id, 'agent_id' => $agent->id]);

        $kept = $this->kept();
        $this->assertSame(1, $kept['companies']['unknown']);
        $this->assertSame(1, $kept['drivers']['agent_unknown']);
        $this->assertSame(0, $this->keptRows($kept)['companies']);
        $this->assertTrue($kept['about']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('about 58.00 BD')
            ->assertSee('No amount typed and not counted: 1. There is no usual amount to go by yet.')
            ->assertSee('Jobs brought by someone with no commission typed: 1. Not counted. Type the amount, or 0, on Money to pay.');
    }

    public function test_a_bill_with_a_line_of_its_own_is_not_counted_twice(): void
    {
        $this->driverTrip('2026-12-08 09:00:00', 12);
        $this->bill('Salaries', 'salaries', 130, null);
        $this->bill('Office rent', 'rent', 52, 25);

        $this->expense('2026-12-08', 'fuel', 20);
        $this->expense('2026-12-08', 'tolls', 3);
        // Typed on the Expenses page as well: each has its own line here.
        $this->expense('2026-12-08', 'driver_pay', 12);
        $this->expense('2026-12-09', 'salaries', 130);
        $this->expense('2026-12-09', 'rent', 52);
        $this->expense('2026-12-10', 'insurance', 40);

        $kept = $this->kept();
        $this->assertSame(23000, $this->keptRows($kept)['bills']);
        $this->assertSame(234000, $kept['bills']['left_out']);
        // 50 − 0 − 12 − 23 − 30 − 12.
        $this->assertSame(-27000, $kept['kept']);

        Livewire::test(YourMoneyPage::class)
            ->assertSee('Left out here, because each has a line of its own (driver pay, commission, salaries, rent, insurance): 234.00 BD')
            ->assertSee('A loss of 27.00 BD')
            ->assertSee('The trips brought 50.00 BD. The work cost more than that.')
            ->assertDontSee('after all five costs');
    }

    // ── Arabic, and a deploy that copies the code before it adds the table ──

    public function test_the_page_reads_in_arabic(): void
    {
        $this->books();
        $this->bank('2000');
        app()->setLocale('ar');

        Livewire::test(YourMoneyPage::class)
            ->assertOk()
            ->assertSee(__('Your money'))
            ->assertSee(__('Yours to spend today'))
            ->assertSee(__('Put aside for trips ahead'))
            ->assertSee(__('The business kept last week'))
            ->assertSee(__('Fuel, tolls and small bills'))
            ->assertDontSee('The business kept')
            ->assertDontSee('Yours to spend today')
            ->assertDontSee('Put aside for trips ahead')
            ->assertDontSee('People are waiting');
    }

    public function test_the_page_is_not_found_before_its_table_exists(): void
    {
        $this->books();
        Schema::drop('limo_safety_money');
        $this->assertFalse(YourMoney::tablesReady());

        Livewire::test(YourMoneyPage::class)->assertNotFound();
        Livewire::test(MoneyToPay::class)->assertOk()->assertSee('Company A')->assertDontSeeHtml('data-open-your-money');
    }

    /** A driver on a salary: such a driver's trip costs nothing more. */
    private function salaried(): LimoDriver
    {
        return LimoDriver::query()->firstOrCreate(['name' => 'Driver Salaried'], ['pay_type' => LimoDriver::PAY_TYPE_COMPANY]);
    }
}
