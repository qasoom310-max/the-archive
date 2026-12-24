<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Reports\MonthlyMoneyMoved;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Livewire\Pages\MonthlyProfit;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Limousine\Support\YourMoney;
use Modules\Rental\Livewire\CarInstallments;
use Modules\Rental\Models\CarFinance;
use Modules\Rental\Models\CarFinancePayment;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * A car installment marked paid is money that went out: it stands on its own
 * line in Profit & Expenses, by the day it was paid. What is still to pay this
 * month is money to keep in the bank: "Still owed today" and "Your money" put
 * it aside.
 */
final class CarInstallmentsMoneyTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingManager::class)->flush();
        Setting::set('currency.default', 'BHD');
        Carbon::setTestNow('2026-12-24 10:00:00');

        // Limousine brings Rent A Car with it.
        app(ModuleManager::class)->install('limousine');
        Setting::set('company.business_type', 'rental_limousine');
        Route::middleware('web')->group(base_path('Modules/Rental/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();

        $this->owner = User::factory()->create(['name' => 'Owner One', 'is_admin' => true, 'is_super_admin' => true]);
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

    private function onInstallments(Vehicle $car, string $first, string $last, float $monthly = 150): CarFinance
    {
        return CarFinance::query()->create([
            'vehicle_id' => $car->id, 'kind' => CarFinance::KIND_INSTALLMENTS, 'payee' => 'Bank One',
            'monthly_amount' => $monthly, 'first_due_on' => $first, 'last_due_on' => $last,
        ]);
    }

    private function paid(CarFinance $finance, string $due, string $paidOn, float $amount = 150): CarFinancePayment
    {
        return CarFinancePayment::query()->create([
            'car_finance_id' => $finance->id, 'due_on' => $due, 'amount' => $amount, 'paid_on' => $paidOn,
            'transaction_no' => 'TXN-' . $due, 'confirmed_by_user_id' => $this->owner->id, 'confirmed_at' => Carbon::now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function moved(string $period = '2026-12'): array
    {
        return app(MonthlyMoneyMoved::class)->forMonth($period);
    }

    /**
     * @param  array<string, mixed>  $moved
     * @return array<string, float|null>
     */
    private function out(array $moved): array
    {
        return array_column($moved['out'], 'amount', 'key');
    }

    public function test_with_no_car_of_our_own_there_is_no_line(): void
    {
        $this->car('Their Car', ['is_outside' => true]);

        $this->assertArrayNotHasKey('car_installments', $this->out($this->moved()));
        $this->assertArrayNotHasKey('car_installments', array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], null, 'key'));
    }

    public function test_cars_nobody_answered_make_the_line_not_counted_and_never_zero(): void
    {
        $this->car('Car One');
        $this->car('Car Two');
        $this->car('Off Car', ['active' => false]);

        $moved = $this->moved();
        $this->assertArrayHasKey('car_installments', $this->out($moved));
        $this->assertNull($this->out($moved)['car_installments']);
        $this->assertContains('car_installments', $moved['missing_out']);
        $this->assertSame(2, $moved['cars_not_answered']);

        Livewire::test(MonthlyProfit::class, ['month' => '2026-12'])
            ->assertOk()
            ->assertSeeHtml('data-line="car_installments"')
            ->assertSee('Cars we own that still wait for an answer on the Car installments page: 2.');
    }

    public function test_once_every_car_is_answered_cash_the_line_is_gone(): void
    {
        foreach (['Car One', 'Car Two'] as $name) {
            CarFinance::query()->create(['vehicle_id' => $this->car($name)->id, 'kind' => CarFinance::KIND_CASH]);
        }

        $moved = $this->moved();
        $this->assertArrayNotHasKey('car_installments', $this->out($moved));
        $this->assertNotContains('car_installments', $moved['missing_out']);
    }

    public function test_a_payment_is_counted_in_the_month_it_was_paid_and_a_payment_taken_back_is_not(): void
    {
        $a = $this->onInstallments($this->car('Car One'), '2026-11-20', '2027-03-20');
        $b = $this->onInstallments($this->car('Car Two'), '2026-12-05', '2027-02-05', 200.5);

        // November's installment paid late, in December: it left the bank in December.
        $this->paid($a, '2026-11-20', '2026-12-02');
        $this->paid($a, '2026-12-20', '2026-12-20');
        $this->paid($b, '2026-12-05', '2026-12-05', 200.5);
        // January's, paid ahead on the last day of the year, then one in January.
        $this->paid($b, '2027-01-05', '2026-12-31', 200.5);
        $this->paid($a, '2027-01-20', '2027-01-03');
        // Taken back: not money that went out.
        $this->paid($a, '2027-02-20', '2026-12-15')->update(['cancelled_at' => Carbon::now(), 'cancelled_by_user_id' => $this->owner->id]);

        $december = $this->moved('2026-12');
        $this->assertSame(701.0, $this->out($december)['car_installments']);
        $this->assertSame(701.0, $december['total_out']);
        $this->assertNotContains('car_installments', $december['missing_out']);

        $this->assertSame(150.0, $this->out($this->moved('2027-01'))['car_installments']);
        // In use and nothing paid: a true zero.
        $this->assertSame(0.0, $this->out($this->moved('2027-02'))['car_installments']);

        Livewire::test(MonthlyProfit::class, ['month' => '2026-12'])
            ->assertOk()
            ->assertSee('Installments marked paid on the Car installments page, by the day each was paid.')
            ->assertSee('701.00 BD')
            ->assertSeeHtml('data-open-car-installments');
    }

    public function test_a_month_before_the_page_was_first_used_is_not_counted(): void
    {
        $finance = $this->onInstallments($this->car('Car One'), '2026-12-28', '2027-03-28');

        // Answered in December 2026: November was not written down here.
        $november = $this->moved('2026-11');
        $this->assertNull($this->out($november)['car_installments']);
        $this->assertSame('2026-12', $november['since']['car_installments']);
        $this->assertSame(0.0, $this->out($this->moved('2026-12'))['car_installments']);

        // A payment typed with an earlier day moves the first month back to it.
        $this->paid($finance, '2026-12-28', '2026-11-30');
        $this->assertSame(150.0, $this->out($this->moved('2026-11'))['car_installments']);
        $this->assertNull($this->out($this->moved('2026-10'))['car_installments']);
    }

    public function test_what_is_due_up_to_the_end_of_the_month_is_owed_today_like_on_the_page(): void
    {
        // Late (20 Nov and 20 Dec), due on the 28th, and one only in January.
        $late = $this->onInstallments($this->car('Car One'), '2026-11-20', '2027-03-20');
        $this->onInstallments($this->car('Car Two'), '2026-12-28', '2027-02-28', 200);
        $this->onInstallments($this->car('Car Three'), '2027-01-05', '2027-04-05', 90);

        $owed = app(MonthlyMoneyMoved::class)->owedToday();
        $rows = array_column($owed['rows'], null, 'key');
        $this->assertSame(500.0, $rows['car_installments']['amount']);
        $this->assertSame(MonthlyMoneyMoved::COUNTED, $rows['car_installments']['state']);
        $this->assertSame(500.0, Livewire::test(CarInstallments::class)->viewData('dueThisMonth'));

        // One late installment paid: it leaves the figure on both pages.
        $this->paid($late, '2026-11-20', '2026-12-24');
        $this->assertSame(350.0, array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], null, 'key')['car_installments']['amount']);
        $this->assertSame(350.0, Livewire::test(CarInstallments::class)->viewData('dueThisMonth'));

        Livewire::test(MonthlyProfit::class, ['month' => '2026-12'])
            ->assertOk()
            ->assertSeeHtml('data-owed="car_installments"')
            ->assertSee('Car installments not paid yet, up to the end of this month');
    }

    public function test_your_money_puts_this_months_and_the_next_two_weeks_installments_aside(): void
    {
        if (! Schema::hasTable('limo_safety_money')) {
            $this->markTestSkipped('Your money is not in this database.');
        }

        $this->onInstallments($this->car('Car One'), '2026-12-28', '2027-02-28', 200);
        // 24 December + 14 days = 7 January: the 5th is inside, the 20th is not.
        $this->onInstallments($this->car('Car Two'), '2027-01-05', '2027-04-05', 90);
        $this->onInstallments($this->car('Car Three'), '2027-01-20', '2027-04-20', 70);

        $parts = array_column(app(YourMoney::class)->picture()['aside']['parts'], 'fils', 'key');
        $this->assertSame(200000, $parts['car_installments'] ?? null);
        $this->assertSame(90000, $parts['car_installments_next'] ?? null);

        // On the 10th, January is more than two weeks away.
        $early = array_column(app(YourMoney::class)->picture(Carbon::parse('2026-12-10 12:00:00'))['aside']['parts'], 'fils', 'key');
        $this->assertSame(200000, $early['car_installments'] ?? null);
        $this->assertArrayNotHasKey('car_installments_next', $early);
    }

    public function test_the_new_lines_read_in_arabic(): void
    {
        $finance = $this->onInstallments($this->car('Car One'), '2026-12-05', '2027-02-05');
        $this->paid($finance, '2026-12-05', '2026-12-06');
        app()->setLocale('ar');

        Livewire::test(MonthlyProfit::class, ['month' => '2026-12'])
            ->assertOk()
            ->assertSee(__('Car installments'))
            ->assertSee(__('Installments marked paid on the Car installments page, by the day each was paid.'))
            ->assertDontSee('Installments marked paid')
            ->assertDontSee('Car installments not paid yet');
    }
}
