<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Exceptions\RecordInUseException;
use App\Erp\Modules\ModuleManager;
use App\Erp\Navigation\ModuleMenu;
use App\Erp\Settings\SettingManager;
use App\Erp\Settings\Setting;
use App\Livewire\Pages\Dashboard;
use App\Models\Ir\IrModule;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Rental\Livewire\CarInstallments;
use Modules\Rental\Models\CarFinance;
use Modules\Rental\Models\CarFinancePayment;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * Car installments: every car we own, bought in cash or by installments, what
 * is still to pay on it, and the Paid button that closes one installment with
 * the bank's transaction number. For the owner and the accountant only.
 */
final class RentalCarInstallmentsTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $accountant;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingManager::class)->flush();
        Setting::set('currency.default', 'BHD');
        app(ModuleManager::class)->install('rental');
        Route::middleware('web')->group(base_path('Modules/Rental/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00'));

        $this->owner = User::factory()->create(['name' => 'Owner One', 'is_admin' => true, 'is_super_admin' => true]);
        $this->accountant = User::factory()->create(['name' => 'Accountant One', 'is_accountant' => true]);
        $this->staff = User::factory()->create(['name' => 'Staff One']);
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $with */
    private function car(string $name, array $with = []): Vehicle
    {
        return Vehicle::query()->create(array_merge(['name' => $name, 'plate_no' => (string) random_int(100000, 999999), 'daily_rate' => 10], $with));
    }

    /** A car on installments, typed through the page. */
    private function onInstallments(Vehicle $car, string $next, string $last, string $monthly = '150', string $lastAmount = ''): CarFinance
    {
        Livewire::test(CarInstallments::class)
            ->call('openSet', $car->id)
            ->set('kind', CarFinance::KIND_INSTALLMENTS)
            ->set('payee', 'Bank One')
            ->set('monthly', $monthly)
            ->set('nextDue', $next)
            ->set('lastDue', $last)
            ->set('lastAmount', $lastAmount)
            ->call('saveSet')
            ->assertHasNoErrors();

        return CarFinance::query()->where('vehicle_id', $car->id)->sole();
    }

    private function pay(CarFinance $finance, string $txn, ?string $amount = null, ?string $date = null): Testable
    {
        $page = Livewire::test(CarInstallments::class)->call('openPay', $finance->id);
        if ($amount !== null) {
            $page->set('payAmount', $amount);
        }
        if ($date !== null) {
            $page->set('payDate', $date);
        }

        return $page->set('payTxn', $txn)->call('savePay');
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function carGroups(bool $showOff = false): array
    {
        /** @var array<string, list<array<string, mixed>>> $groups */
        $groups = Livewire::test(CarInstallments::class)->set('showOff', $showOff)->viewData('groups');

        return $groups;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function names(array $rows): array
    {
        return array_map(static fn (array $r): string => (string) $r['vehicle']->name, $rows);
    }

    public function test_only_the_owner_and_the_accountant_open_the_page_and_every_button_checks_again(): void
    {
        $car = $this->car('Car One');
        $finance = $this->onInstallments($car, '2026-12-28', '2027-03-28');

        // Being an administrator, or being given the whole app, does not open it.
        $this->grantEveryone('rental.vehicle', 'rental.order', CarFinance::MODEL_KEY);
        $admin = User::factory()->create(['is_admin' => true]);
        foreach ([$this->staff, $admin] as $user) {
            $this->actingAs($user);
            $this->get('/app/rental/car_installments')->assertForbidden();
            Livewire::test(CarInstallments::class)->assertForbidden();
        }

        // A page opened while allowed stops answering once the person is not.
        foreach ([
            ['openSet', $car->id], ['saveSet'], ['closeSet'], ['openPay', $finance->id], ['savePay'], ['closePay'],
            ['openStatement', $finance->id], ['closeStatement'], ['cancelPayment', 1],
        ] as $call) {
            $this->actingAs($this->owner);
            $page = Livewire::test(CarInstallments::class)->assertOk();
            $this->actingAs($admin);
            $page->call(...$call)->assertForbidden();
        }

        $this->actingAs($this->accountant);
        $this->get('/app/rental/car_installments')->assertOk()->assertSee('Car installments')->assertSee('Car One');
        $this->actingAs($this->owner);
        $this->get('/app/rental/car_installments')->assertOk();

        $this->assertSame(0, CarFinancePayment::query()->count());
    }

    public function test_the_tab_and_the_home_button_show_for_the_owner_and_the_accountant_only(): void
    {
        $module = IrModule::query()->where('name', 'rental')->firstOrFail();
        $menu = app(ModuleMenu::class);
        $this->grantEveryone('rental.vehicle', CarFinance::MODEL_KEY);
        $admin = User::factory()->create(['is_admin' => true]);
        $tile = 'data-tile="/app/rental/car_installments"';

        foreach ([$this->owner, $this->accountant] as $user) {
            $item = collect($menu->items($module, $user))->firstWhere('model', CarFinance::MODEL_KEY);
            $this->assertNotNull($item);
            $this->assertSame(url('/app/rental/car_installments'), $item['url']);

            $this->actingAs($user);
            Livewire::test(Dashboard::class)->assertOk()->assertSeeHtml($tile)->assertSee('Balance on our cars');
        }

        foreach ([$this->staff, $admin] as $user) {
            $this->assertNotContains('Car installments', array_column($menu->items($module, $user), 'label'));
            $this->actingAs($user);
            Livewire::test(Dashboard::class)->assertOk()->assertDontSeeHtml($tile);
        }

        // Where Rent A Car does not run, the button is not there.
        Setting::set('company.business_type', 'cafe');
        app(SettingManager::class)->flush();
        $this->actingAs($this->owner);
        Livewire::test(Dashboard::class)->assertOk()->assertDontSeeHtml($tile);
    }

    public function test_each_car_lands_in_its_group_and_another_companys_car_is_never_listed(): void
    {
        $new = $this->car('Not Answered');
        $cash = $this->car('Bought Cash');
        $late = $this->car('Pays Late');
        $soon = $this->car('Pays Soon');
        $this->car('Outside Car', ['is_outside' => true]);

        Livewire::test(CarInstallments::class)->call('openSet', $cash->id)->set('kind', CarFinance::KIND_CASH)->call('saveSet')->assertHasNoErrors();
        $this->onInstallments($soon, '2026-12-28', '2027-02-28');
        $this->onInstallments($late, '2026-12-05', '2027-01-05');

        $groups = $this->carGroups();
        $this->assertSame(['Not Answered'], $this->names($groups['unanswered']));
        $this->assertSame(['Bought Cash'], $this->names($groups['cash']));
        // The payment that comes first is on top: the late one.
        $this->assertSame(['Pays Late', 'Pays Soon'], $this->names($groups['installments']));
        $this->assertSame([], $groups['finished']);

        $page = Livewire::test(CarInstallments::class);
        // This month: the late 150 and the 150 of the 28th. Everything: 2 + 3 payments.
        $this->assertSame(300.0, $page->viewData('dueThisMonth'));
        $this->assertSame(750.0, $page->viewData('balance'));
        $this->assertSame(1, $page->viewData('late'));
        $page->assertSee('Late: 150.00 BD was due on')->assertDontSee('Outside Car');

        // Another company's car cannot be answered at all.
        $outside = Vehicle::query()->where('name', 'Outside Car')->sole();
        Livewire::test(CarInstallments::class)->call('openSet', $outside->id)->assertSet('settingVehicleId', null);
        $this->assertSame($new->id, $groups['unanswered'][0]['vehicle']->id);
    }

    public function test_the_payments_left_and_the_balance_are_counted_from_the_two_dates(): void
    {
        // The 31st falls on the last day of a shorter month, and the last
        // payment keeps the day typed for it.
        $dates = array_map(
            static fn (Carbon $d): string => $d->toDateString(),
            CarFinance::dueDates(Carbon::parse('2027-01-31'), Carbon::parse('2027-05-15')),
        );
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-15'], $dates);
        $this->assertSame(['2027-01-10'], array_map(
            static fn (Carbon $d): string => $d->toDateString(),
            CarFinance::dueDates(Carbon::parse('2027-01-10'), Carbon::parse('2027-01-10')),
        ));

        // Four payments, the last one different: 3 x 150 + 90.5.
        $finance = $this->onInstallments($this->car('Car One'), '2026-12-28', '2027-03-20', '150', '90.5');
        $this->assertSame(4, $finance->paymentsLeft());
        $this->assertSame(540.5, $finance->balance());
        $this->assertSame(90.5, $finance->installments()[3]['amount']);
        $this->assertSame('2027-03-20', $finance->installments()[3]['due_on']->toDateString());

        // A last amount equal to the monthly one is not kept as "different".
        $same = $this->onInstallments($this->car('Car Two'), '2026-12-28', '2027-01-28', '150', '150');
        $this->assertNull($same->last_amount);
        $this->assertSame(300.0, $same->balance());
    }

    public function test_wrong_dates_and_empty_boxes_are_refused(): void
    {
        $car = $this->car('Car One');
        $form = fn (): Testable => Livewire::test(CarInstallments::class)->call('openSet', $car->id);

        $form()->call('saveSet')->assertHasErrors('kind');
        $form()->set('kind', CarFinance::KIND_INSTALLMENTS)->call('saveSet')->assertHasErrors(['payee', 'monthly', 'nextDue', 'lastDue']);

        $filled = fn (string $next, string $last): Testable => $form()
            ->set('kind', CarFinance::KIND_INSTALLMENTS)->set('payee', 'Bank One')->set('monthly', '150')
            ->set('nextDue', $next)->set('lastDue', $last)->call('saveSet');

        $filled('2027-02-10', '2027-01-10')->assertHasErrors('lastDue');
        // One payment left means the same date twice, not two days of one month.
        $filled('2027-01-10', '2027-01-25')->assertHasErrors('lastDue');
        $filled('2027-01-10', '2050-01-10')->assertHasErrors('lastDue');
        $form()->set('kind', CarFinance::KIND_INSTALLMENTS)->set('payee', 'Bank One')->set('monthly', '0')
            ->set('nextDue', '2027-01-10')->set('lastDue', '2027-03-10')->call('saveSet')->assertHasErrors('monthly');

        $this->assertSame(0, CarFinance::query()->count());
    }

    public function test_paid_closes_the_oldest_installment_and_saves_who_confirmed_and_when(): void
    {
        $finance = $this->onInstallments($this->car('Car One'), '2026-12-05', '2027-02-05');

        // The transaction number is a must.
        $this->pay($finance, '   ')->assertHasErrors('payTxn');
        Livewire::test(CarInstallments::class)->call('openPay', $finance->id)->set('payTxn', 'TXN-1')->set('payDate', '2026-12-25')->call('savePay')->assertHasErrors('payDate');
        $this->assertSame(0, CarFinancePayment::query()->count());

        // The accountant presses Paid: the box opens with the installment's amount and today.
        $this->actingAs($this->accountant);
        Carbon::setTestNow(Carbon::parse('2026-12-24 14:35:00'));
        Livewire::test(CarInstallments::class)->call('openPay', $finance->id)
            ->assertSet('payAmount', '150')->assertSet('payDate', '2026-12-24')
            ->set('payTxn', ' TXN-1001 ')->call('savePay')->assertHasNoErrors()->assertSet('payingId', null);

        $payment = CarFinancePayment::query()->sole();
        $this->assertSame('2026-12-05', $payment->due_on->toDateString());
        $this->assertSame(150.0, $payment->amount);
        $this->assertSame('2026-12-24', $payment->paid_on->toDateString());
        $this->assertSame('TXN-1001', $payment->transaction_no);
        $this->assertSame($this->accountant->id, $payment->confirmed_by_user_id);
        $this->assertSame('2026-12-24 14:35:00', $payment->confirmed_at->toDateTimeString());

        $finance->refresh();
        $this->assertSame(2, $finance->paymentsLeft());
        $this->assertSame(300.0, $finance->balance());
        $this->assertSame('2027-01-05', $finance->nextDue()['due_on']->toDateString() ?? null);
        $this->assertSame(0, $finance->lateCount(Carbon::now()->startOfDay()));

        // The statement says the transaction number, who confirmed, and the time.
        Livewire::test(CarInstallments::class)->call('openStatement', $finance->id)
            ->assertSee('TXN-1001')->assertSee('Accountant One')->assertSee('24-Dec-2026 14:35')
            ->assertSee('Paid 150.00 BD on');

        // One transfer pays one installment: the same number again is refused, in any letter case.
        $this->pay($finance, 'txn-1001')->assertHasErrors('payTxn');
        $this->assertSame(1, CarFinancePayment::query()->count());
    }

    public function test_an_amount_that_is_not_the_installments_is_asked_about_once(): void
    {
        $finance = $this->onInstallments($this->car('Car One'), '2026-12-28', '2027-02-28');

        $page = Livewire::test(CarInstallments::class)->call('openPay', $finance->id)->set('payAmount', '1500')->set('payTxn', 'TXN-1');
        $page->call('savePay')->assertHasErrors('payAmount');
        $this->assertSame(0, CarFinancePayment::query()->count());

        // Corrected: saved at once, with no second question.
        $page->set('payAmount', '150')->call('savePay')->assertHasNoErrors();
        $this->assertSame(150.0, CarFinancePayment::query()->sole()->amount);

        // Really different: the second press saves it as typed.
        $page = Livewire::test(CarInstallments::class)->call('openPay', $finance->id)->set('payAmount', '155.5')->set('payTxn', 'TXN-2');
        $page->call('savePay')->assertHasErrors('payAmount');
        $page->call('savePay')->assertHasNoErrors();
        $this->assertSame(155.5, CarFinancePayment::query()->where('transaction_no', 'TXN-2')->sole()->amount);
    }

    public function test_after_the_last_payment_the_car_moves_to_finished(): void
    {
        $car = $this->car('Car One');
        $finance = $this->onInstallments($car, '2026-12-28', '2027-01-20', '150', '80');

        $this->pay($finance, 'TXN-1')->assertHasNoErrors();
        // The last one opens with its own amount.
        Livewire::test(CarInstallments::class)->call('openPay', $finance->id)->assertSet('payAmount', '80')
            ->set('payTxn', 'TXN-2')->call('savePay')->assertHasNoErrors();

        $groups = $this->carGroups();
        $this->assertSame([], $groups['installments']);
        $this->assertSame(['Car One'], $this->names($groups['finished']));
        $this->assertTrue($finance->refresh()->isFinished());
        $this->assertSame(0.0, $finance->balance());

        // Nothing is left to pay: the Paid box does not open again.
        Livewire::test(CarInstallments::class)->call('openPay', $finance->id)->assertSet('payingId', null);
    }

    public function test_only_the_owner_takes_a_payment_back_and_the_line_stays_on_the_statement(): void
    {
        $finance = $this->onInstallments($this->car('Car One'), '2026-12-05', '2027-02-05');
        $this->pay($finance, 'TXN-1')->assertHasNoErrors();
        $payment = CarFinancePayment::query()->sole();

        $this->actingAs($this->accountant);
        Livewire::test(CarInstallments::class)->call('openStatement', $finance->id)
            ->assertDontSeeHtml('data-take-back')
            ->call('cancelPayment', $payment->id)->assertForbidden();
        $this->assertNull($payment->refresh()->cancelled_at);

        $this->actingAs($this->owner);
        Carbon::setTestNow(Carbon::parse('2026-12-24 16:00:00'));
        Livewire::test(CarInstallments::class)->call('openStatement', $finance->id)
            ->assertSeeHtml('data-take-back="' . $payment->id . '"')
            ->call('cancelPayment', $payment->id)
            ->assertSeeHtml('data-taken-back')->assertSee('taken back by Owner One');

        $payment->refresh();
        $this->assertSame('2026-12-24 16:00:00', $payment->cancelled_at?->toDateTimeString());
        $this->assertSame($this->owner->id, $payment->cancelled_by_user_id);
        $this->assertSame(1, CarFinancePayment::query()->count());

        // That month is to pay again, and the same transaction number may be used for it.
        $finance->refresh();
        $this->assertSame(3, $finance->paymentsLeft());
        $this->assertSame('2026-12-05', $finance->nextDue()['due_on']->toDateString() ?? null);
        $this->pay($finance, 'TXN-1')->assertHasNoErrors();
        $this->assertSame(2, $finance->refresh()->paymentsLeft());
    }

    public function test_once_a_payment_is_marked_the_first_date_stays_and_cash_is_refused(): void
    {
        $car = $this->car('Car One');
        $finance = $this->onInstallments($car, '2026-12-05', '2027-03-05');
        $this->pay($finance, 'TXN-1')->assertHasNoErrors();
        $this->pay($finance, 'TXN-2', date: '2026-12-24')->assertHasNoErrors();

        // The first date is shown, not asked: whatever arrives for it is ignored.
        Livewire::test(CarInstallments::class)->call('openSet', $car->id)
            ->assertSet('firstLocked', true)
            ->set('nextDue', '2027-06-01')->set('lastDue', '2027-05-05')->set('monthly', '160')
            ->call('saveSet')->assertHasNoErrors();
        $finance->refresh();
        $this->assertSame('2026-12-05', $finance->first_due_on?->toDateString());
        $this->assertSame('2027-05-05', $finance->last_due_on?->toDateString());
        // Dec and Jan are paid; Feb to May at the new amount.
        $this->assertSame(4, $finance->paymentsLeft());
        $this->assertSame(640.0, $finance->balance());

        // The last payment cannot move before a month already paid.
        Livewire::test(CarInstallments::class)->call('openSet', $car->id)->set('lastDue', '2026-12-05')->call('saveSet')->assertHasErrors('lastDue');
        // And the car cannot become "Cash" while payments are marked on it.
        Livewire::test(CarInstallments::class)->call('openSet', $car->id)->set('kind', CarFinance::KIND_CASH)->call('saveSet')->assertHasErrors('kind');
        $this->assertTrue($finance->refresh()->isInstallments());
    }

    public function test_a_switched_off_car_is_hidden_unless_money_is_still_owed_on_it(): void
    {
        $this->car('On Car');
        $this->car('Off Car', ['active' => false]);
        $owing = $this->car('Off Owing', ['active' => false]);
        $this->onInstallments($owing, '2026-12-28', '2027-02-28');

        $page = Livewire::test(CarInstallments::class);
        $this->assertSame(1, $page->viewData('hiddenOff'));
        $this->assertSame(['On Car'], $this->names($page->viewData('groups')['unanswered']));
        $this->assertSame(['Off Owing'], $this->names($page->viewData('groups')['installments']));
        $page->assertSee('Show the 1 cars that are switched off');

        $this->assertSame(['Off Car', 'On Car'], $this->names($this->carGroups(showOff: true)['unanswered']));
    }

    public function test_a_car_ticked_outside_after_its_installments_were_typed_stays_in_sight(): void
    {
        $car = $this->car('Car One');
        $this->onInstallments($car, '2026-12-28', '2027-02-28');
        $car->update(['is_outside' => true]);

        $page = Livewire::test(CarInstallments::class);
        $this->assertSame(['Car One'], $this->names($page->viewData('groups')['installments']));
        $this->assertSame(450.0, $page->viewData('balance'));
    }

    public function test_a_car_with_an_answer_cannot_be_deleted(): void
    {
        $car = $this->car('Car One');
        $this->onInstallments($car, '2026-12-28', '2027-02-28');

        $this->expectException(RecordInUseException::class);
        $car->delete();
    }

    public function test_the_page_reads_in_arabic(): void
    {
        $this->onInstallments($this->car('Car One'), '2026-12-05', '2027-02-05');
        app()->setLocale('ar');

        Livewire::test(CarInstallments::class)
            ->assertSee(__('Car installments'))
            ->assertSee(__('On installments'))
            ->assertDontSee('Balance on all cars')
            ->assertDontSee('payments left');
    }
}
