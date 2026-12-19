<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Money\Currencies;
use App\Erp\Reports\MonthlyMoneyMoved;
use App\Erp\Reports\OtherCompanyPayments;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Erp\Vat\VatReturn;
use App\Livewire\Pages\MonthlyProfit;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Providers\LimousineServiceProvider;
use Modules\Limousine\Services\PettyCash;
use Modules\Limousine\Support\CompanyPaymentsReader;
use Modules\Limousine\Support\DriverBalances;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\TripCommissions;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalMaintenance;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * Profit & Expenses for a limousine / rent a car business: the money that
 * really came in and went out, by the day it moved.
 *
 * One test per rule that can go wrong: a bill counted twice, cash changing
 * hands counted as a cost, a cancelled payment, the wrong rental money, a job
 * not started yet, a 0 printed where nobody writes the cost down, a missing
 * table, and a person who lost the page.
 */
final class MonthlyMoneyMovedTest extends TestCase
{
    use DatabaseMigrations;

    private const MONTH = '2026-12';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        app(SettingManager::class)->flush();
        Carbon::setTestNow('2026-12-19 10:00:00');

        // Limousine brings Rent A Car with it; the shop's tables are not here.
        // The business is a car business: with no type chosen the block only
        // shows once a booking or an order exists (tested on its own below).
        app(ModuleManager::class)->install('limousine');
        Setting::set('company.business_type', 'rental_limousine');

        $this->owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------------ bills

    public function test_a_petty_cash_bill_with_an_expense_behind_it_is_counted_once(): void
    {
        $petty = app(PettyCash::class);
        $driver = $this->driver();
        $petty->topUp(500, '2026-12-01', null, 'Owner');
        $advance = $petty->issue($driver, 100, '2026-12-02', null, 'Manager');
        $this->assertNotNull($advance);

        // A bill typed on the petty cash page: no expense behind it yet.
        $advance->lines()->create(['date' => '2026-12-03', 'category' => 'Fuel', 'amount' => 30]);

        // A bill scanned into Expenses, then put on his cash: the petty line
        // and the expense are the same money.
        $scanned = $this->expense('2026-12-04', 'wash', 20, $driver->id);
        $this->assertNotNull($petty->countWaitingBill($scanned, 'Accounts', paperInHand: true));
        $this->assertSame(2, $advance->lines()->count());

        $before = $this->moved();
        $this->assertSame(50.0, $this->line($before, 'bills'));
        $this->assertSame(['fuel' => 30.0, 'wash' => 20.0], $this->types($before));

        // Closing writes the typed bill into Expenses. The month must not move.
        $this->assertNotNull($petty->close($driver->id, 'Accounts'));
        $this->assertSame(2, LimoExpense::query()->count());

        $after = $this->moved();
        $this->assertSame(50.0, $this->line($after, 'bills'));
        $this->assertSame(['fuel' => 30.0, 'wash' => 20.0], $this->types($after));
    }

    public function test_top_ups_and_cash_given_to_drivers_or_handed_back_are_never_counted(): void
    {
        $petty = app(PettyCash::class);
        $driver = $this->driver();
        $petty->topUp(500, '2026-12-01', null, 'Owner');
        $this->assertNotNull($petty->issue($driver, 100, '2026-12-02', null, 'Manager'));
        $this->assertNotNull($petty->recordReturn($driver->id, 50, '2026-12-05', null, 'Accounts'));

        // Cash moved three times and not one bill exists: the book is unused.
        $this->assertNull($this->line($this->moved(), 'bills'));

        $this->expense('2026-12-06', 'fuel', 10);

        $moved = $this->moved();
        $this->assertSame(10.0, $this->line($moved, 'bills'));
        $this->assertSame(10.0, $moved['total_out']);
    }

    public function test_petty_cash_the_owner_did_not_collect_counts_until_it_is_taken_back(): void
    {
        $petty = app(PettyCash::class);
        $driver = $this->driver();
        $petty->topUp(500, '2026-12-01', null, 'Owner');
        $this->assertNotNull($petty->issue($driver, 100, '2026-12-02', null, 'Manager'));
        $this->expense('2026-12-06', 'fuel', 10);

        $lost = $petty->writeOff($driver->id, 15, '2026-12-07', 'Lost on the road', 'Owner');
        $this->assertNotNull($lost);

        $moved = $this->moved();
        $this->assertSame(25.0, $this->line($moved, 'bills'));
        $this->assertSame(['fuel' => 10.0, 'written_off' => 15.0], $this->types($moved));

        $this->assertTrue($petty->voidMove($lost, 'Owner'));
        $this->assertSame(10.0, $this->line($this->moved(), 'bills'));
    }

    public function test_bills_of_a_petty_cash_closed_before_the_link_was_kept_are_not_counted_twice(): void
    {
        $driver = $this->driver();

        // As a petty cash closed before 23 Nov 2026 was left: its bill written
        // into Expenses, and no note of that expense on the bill.
        $old = $this->row('limo_petty_advances', [
            'reference' => 'PC-OLD', 'driver_id' => $driver->id, 'date' => '2026-12-01', 'amount' => 100,
            'status' => LimoPettyAdvance::STATUS_CLEARED, 'settled_at' => '2026-12-10 12:00:00',
        ]);
        $this->row('limo_petty_lines', ['advance_id' => $old, 'date' => '2026-12-03', 'category' => 'Fuel', 'amount' => 30]);
        $this->expense('2026-12-03', 'fuel', 30, $driver->id);

        // A petty cash imported as already closed: one made-up bill for its
        // old receipts total, with no expense at all.
        $imported = $this->row('limo_petty_advances', [
            'reference' => 'PC-IMP', 'driver_id' => $driver->id, 'date' => '2026-06-01', 'amount' => 400,
            'status' => LimoPettyAdvance::STATUS_CLEARED, 'settled_at' => '2026-12-15 12:00:00',
        ]);
        $this->row('limo_petty_lines', [
            'advance_id' => $imported, 'date' => '2026-12-15', 'category' => 'Other',
            'description' => 'Receipts total from before (bills not listed)', 'amount' => 400,
        ]);

        $this->assertSame(30.0, $this->line($this->moved(), 'bills'));
    }

    // -------------------------------------------------------------- drivers

    public function test_a_cancelled_driver_payment_is_left_out(): void
    {
        $driver = $this->driver();
        $this->row('limo_driver_payments', ['driver_id' => $driver->id, 'amount' => 40, 'paid_on' => '2026-12-05']);
        $this->row('limo_driver_payments', ['driver_id' => $driver->id, 'amount' => 25, 'paid_on' => '2026-12-06', 'cancelled_at' => '2026-12-07 09:00:00']);
        $this->row('limo_driver_payments', ['driver_id' => $driver->id, 'amount' => 10, 'paid_on' => '2026-11-30']);
        // Paid on the last day of the month: still this month.
        $this->row('limo_driver_payments', ['driver_id' => $driver->id, 'amount' => 5, 'paid_on' => '2026-12-31']);

        $this->assertSame(45.0, $this->line($this->moved(), 'drivers'));
        $this->assertSame(10.0, $this->line($this->moved('2026-11'), 'drivers'));
    }

    // -------------------------------------------------------------- money in

    public function test_limousine_money_in_is_receipts_by_their_date_with_the_part_not_confirmed(): void
    {
        $this->row('limo_receipts', ['date' => '2026-12-01', 'amount' => 50, 'confirmed_at' => '2026-12-01 12:00:00']);
        $this->row('limo_receipts', ['date' => '2026-12-31', 'amount' => 70, 'confirmed_at' => null]);
        $this->row('limo_receipts', ['date' => '2026-11-30', 'amount' => 900, 'confirmed_at' => null]);
        $this->row('limo_receipts', ['date' => '2027-01-01', 'amount' => 800, 'confirmed_at' => null]);

        $moved = $this->moved();

        $this->assertSame(120.0, $this->line($moved, 'limousine'));
        $this->assertSame(70.0, $moved['unconfirmed']);

        $line = $this->part($this->page()->html(), 'data-line="limousine"');
        $this->assertStringContainsString('Of this, not yet confirmed by Accounts:', $line);
        $this->assertStringContainsString(Currencies::format(70.0), $line);

        // A month with no receipt has no part to speak of.
        $this->assertSame(0.0, $this->line($this->moved('2026-10'), 'limousine'));
        $this->page('2026-10')->assertDontSeeHtml('data-unconfirmed');
    }

    public function test_rent_a_car_counts_new_money_on_receipts_and_only_real_money_typed_on_orders(): void
    {
        $order = $this->order();

        // A receipt counts the NEW money it brought; an older one, its amount.
        $this->row('rental_receipts', ['date' => '2026-12-02', 'amount' => 100, 'new_money' => 100]);
        $this->row('rental_receipts', ['date' => '2026-12-03', 'amount' => 80, 'new_money' => 0]);
        $this->row('rental_receipts', ['date' => '2026-12-04', 'amount' => 50, 'new_money' => null]);
        $this->row('rental_receipts', ['date' => '2026-11-04', 'amount' => 700, 'new_money' => 700]);

        // Typed on the order: a payment and a correction are money; a coupon
        // and the line a receipt leaves are not.
        $this->row('rental_order_payments', ['order_id' => $order->id, 'date' => '2026-12-05', 'amount' => 60, 'kind' => 'payment']);
        $this->row('rental_order_payments', ['order_id' => $order->id, 'date' => '2026-12-06', 'amount' => -10, 'kind' => 'correction']);
        $this->row('rental_order_payments', ['order_id' => $order->id, 'date' => '2026-12-07', 'amount' => 30, 'kind' => 'credit']);
        $this->row('rental_order_payments', ['order_id' => $order->id, 'date' => '2026-12-08', 'amount' => 100, 'kind' => 'receipt']);
        // Money on an order that no longer exists is not counted, as on the Daily Summary.
        $this->row('rental_order_payments', ['order_id' => 987654, 'date' => '2026-12-09', 'amount' => 500, 'kind' => 'payment']);

        $moved = $this->moved();

        $this->assertSame(200.0, $this->line($moved, 'rental'));
        $this->assertSame(150.0, $moved['rental_in']['receipts']);
        $this->assertSame(50.0, $moved['rental_in']['typed']);
        $this->assertFalse($moved['rental_in']['early']);

        // Before December 2026 money typed on orders had no date: the month says so.
        $this->assertTrue($this->moved('2026-11')['rental_in']['early']);
        $this->page('2026-11')->assertSeeHtml('data-early-note');
        $this->page(self::MONTH)->assertDontSeeHtml('data-early-note');
    }

    // ----------------------------------------------------------- maintenance

    public function test_car_maintenance_counts_only_jobs_in_progress_or_done(): void
    {
        $costs = [
            RentalMaintenance::STATUS_PENDING => 1000,
            RentalMaintenance::STATUS_APPROVED => 2000,
            RentalMaintenance::STATUS_IN_PROGRESS => 30,
            RentalMaintenance::STATUS_DONE => 45,
            RentalMaintenance::STATUS_DECLINED => 4000,
            RentalMaintenance::STATUS_CANCELLED => 8000,
        ];
        foreach ($costs as $status => $cost) {
            $this->row('rental_maintenance', ['date' => '2026-12-10', 'cost' => $cost, 'status' => $status]);
        }
        $this->row('rental_maintenance', ['date' => '2026-11-10', 'cost' => 600, 'status' => RentalMaintenance::STATUS_DONE]);

        $this->assertSame(75.0, $this->line($this->moved(), 'maintenance'));
    }

    public function test_a_job_only_asked_for_does_not_make_the_maintenance_book_used(): void
    {
        $this->row('rental_maintenance', ['date' => '2026-12-10', 'cost' => 1000, 'status' => RentalMaintenance::STATUS_PENDING]);

        $this->assertNull($this->line($this->moved(), 'maintenance'));
    }

    // ---------------------------------------- "not counted yet" is never a 0

    public function test_a_book_never_used_prints_not_counted_yet_and_never_zero(): void
    {
        $moved = $this->moved();

        foreach (['limousine', 'rental', 'drivers', 'other_companies', 'bills', 'maintenance', 'salaries', 'monthly_bills'] as $key) {
            $this->assertNull($this->line($moved, $key), "{$key} must have no amount");
        }
        $this->assertSame(['limousine', 'rental'], $moved['missing_in']);
        $this->assertSame(['drivers', 'other_companies', 'bills', 'maintenance', 'salaries', 'monthly_bills'], $moved['missing_out']);
        // Nothing has a figure, so no total and nothing "left" to print either.
        $this->assertNull($moved['total_in']);
        $this->assertNull($moved['total_out']);
        $this->assertNull($moved['left']);
        $this->assertNull($moved['unconfirmed']);

        $page = $this->page();
        $page->assertOk();
        $html = $page->html();
        $zero = e(Currencies::format(0.0));

        foreach (['limousine', 'rental', 'drivers', 'other_companies', 'bills', 'maintenance', 'salaries', 'monthly_bills'] as $key) {
            $line = $this->part($html, 'data-line="' . $key . '"');
            $this->assertStringContainsString('not counted yet', $line, "{$key} must say it is not counted");
            $this->assertStringNotContainsString($zero, $line, "{$key} must not print a zero");
            // ...and it is repeated in the "Not counted yet" list.
            $this->assertStringContainsString('data-missing="' . $key . '"', $html);
        }

        foreach (['data-total-in', 'data-total-out', 'data-money-left'] as $box) {
            $text = $this->section($html, $box);
            $this->assertStringContainsString('not counted yet', $text, "{$box} must say it is not counted");
            $this->assertStringNotContainsString($zero, $text, "{$box} must not print a zero");
        }

        // The whole month's part holds no zero at all: every zero would be a guess.
        $this->assertStringNotContainsString($zero, $this->between($html, 'data-money-moved', 'data-owed-today'));

        // The sentence says which book is empty.
        $this->page()
            ->assertSee('No payment to a driver has ever been recorded on the Driver payments page.')
            ->assertSee('No staff are set up on Payroll.')
            ->assertSee('No monthly bill is set up in the list at the bottom of this page.');
    }

    public function test_a_book_in_use_with_nothing_this_month_prints_zero(): void
    {
        // Every book has been used, in November. December is empty.
        $driver = $this->driver();
        $this->row('limo_receipts', ['date' => '2026-11-10', 'amount' => 50, 'confirmed_at' => '2026-11-10 12:00:00']);
        $this->row('rental_receipts', ['date' => '2026-11-10', 'amount' => 50, 'new_money' => 50]);
        $this->row('limo_driver_payments', ['driver_id' => $driver->id, 'amount' => 10, 'paid_on' => '2026-11-10']);
        $this->expense('2026-11-10', 'fuel', 10);
        $this->row('rental_maintenance', ['date' => '2026-11-10', 'cost' => 20, 'status' => RentalMaintenance::STATUS_DONE]);
        $staff = Employee::query()->create(['name' => 'Staff one', 'basic_salary' => 300]);
        $this->row('payslips', ['employee_id' => $staff->id, 'period' => '2026-11', 'net' => 300, 'paid_on' => '2026-11-28']);
        $bill = Expense::query()->create(['name' => 'Office rent', 'category' => 'rent', 'amount' => 400]);
        ExpensePayment::query()->create(['expense_id' => $bill->id, 'name' => 'Office rent', 'period' => '2026-11', 'amount' => 400, 'paid_on' => '2026-11-01']);

        $moved = $this->moved();

        foreach (['limousine', 'rental', 'drivers', 'bills', 'maintenance', 'salaries', 'monthly_bills'] as $key) {
            $this->assertSame(0.0, $this->line($moved, $key), "{$key} is a true zero");
        }
        $this->assertSame([], $moved['missing_in']);
        // Payments to other companies have no record at all yet.
        $this->assertSame(['other_companies'], $moved['missing_out']);
        $this->assertSame(0.0, $moved['total_in']);
        $this->assertSame(0.0, $moved['total_out']);
        $this->assertSame(0.0, $moved['left']);

        $html = $this->page()->html();
        $zero = e(Currencies::format(0.0));

        foreach (['limousine', 'rental', 'drivers', 'bills', 'maintenance', 'salaries', 'monthly_bills'] as $key) {
            $line = $this->part($html, 'data-line="' . $key . '"');
            $this->assertStringContainsString($zero, $line, "{$key} must print its zero");
            $this->assertStringNotContainsString('not counted yet', $line);
        }

        // A total that leaves a line out says so beside it; one that does not, does not.
        $this->assertStringContainsString($zero, $this->section($html, 'data-total-out'));
        $this->assertStringContainsString('Without the lines not counted yet.', $this->section($html, 'data-total-out'));
        $this->assertStringContainsString($zero, $this->section($html, 'data-total-in'));
        $this->assertStringNotContainsString('Without the lines not counted yet.', $this->section($html, 'data-total-in'));
    }

    public function test_staff_and_bills_set_up_but_never_marked_paid_are_not_counted_yet(): void
    {
        // Set up, but salaries and rent are paid by hand and never marked
        // paid here. A 0 would say nothing was paid and make "left" too high.
        Employee::query()->create(['name' => 'Staff one', 'basic_salary' => 300]);
        Expense::query()->create(['name' => 'Office rent', 'category' => 'rent', 'amount' => 400]);
        $this->row('limo_receipts', ['date' => '2026-12-10', 'amount' => 50, 'confirmed_at' => '2026-12-10 12:00:00']);

        $moved = $this->moved();

        $this->assertNull($this->line($moved, 'salaries'));
        $this->assertNull($this->line($moved, 'monthly_bills'));
        $this->assertContains('salaries', $moved['missing_out']);
        $this->assertContains('monthly_bills', $moved['missing_out']);

        $html = $this->page()->html();
        foreach (['salaries', 'monthly_bills'] as $key) {
            $line = $this->part($html, 'data-line="' . $key . '"');
            $this->assertStringContainsString('not counted yet', $line);
            $this->assertStringNotContainsString(e(Currencies::format(0.0)), $line);
        }
        // The sentence says the book is set up and what is missing from it.
        $this->assertStringContainsString('Staff are set up on Payroll, but no salary has ever been marked paid there.', $this->part($html, 'data-line="salaries"'));
        $this->assertStringContainsString('Bills are in the list at the bottom of this page, but none has ever been marked paid.', $this->part($html, 'data-line="monthly_bills"'));
        // Both are named beside "left", which is too high without them.
        $caution = $this->section($html, 'data-left-caution');
        $this->assertStringContainsString('Salaries', $caution);
        $this->assertStringContainsString('Monthly bills', $caution);
    }

    public function test_a_month_before_a_book_was_first_used_is_not_counted_yet(): void
    {
        // Driver pay, salaries and monthly bills are first written down in
        // December. November's were paid too, only not through these books.
        $driver = $this->driver();
        $this->row('limo_driver_payments', ['driver_id' => $driver->id, 'amount' => 10, 'paid_on' => '2026-12-05']);
        $staff = Employee::query()->create(['name' => 'Staff one', 'basic_salary' => 300]);
        $this->row('payslips', ['employee_id' => $staff->id, 'period' => '2026-12', 'net' => 300, 'paid_on' => '2026-12-28']);
        $bill = Expense::query()->create(['name' => 'Office rent', 'category' => 'rent', 'amount' => 400]);
        ExpensePayment::query()->create(['expense_id' => $bill->id, 'name' => 'Office rent', 'period' => '2026-12', 'amount' => 400, 'paid_on' => '2026-12-01']);

        $november = $this->moved('2026-11');
        foreach (['drivers', 'salaries', 'monthly_bills'] as $key) {
            $this->assertNull($this->line($november, $key), "{$key} was not written down yet in November");
            $this->assertContains($key, $november['missing_out']);
        }

        $html = $this->page('2026-11')->html();
        foreach (['drivers', 'salaries', 'monthly_bills'] as $key) {
            $line = $this->part($html, 'data-line="' . $key . '"');
            $this->assertStringContainsString('not counted yet', $line);
            $this->assertStringContainsString('The first record here is from December 2026. Earlier months are not counted.', $line);
        }

        // From the first month on, the figure; and a later empty month is a true zero.
        $december = $this->moved('2026-12');
        $this->assertSame(10.0, $this->line($december, 'drivers'));
        $this->assertSame(300.0, $this->line($december, 'salaries'));
        $this->assertSame(400.0, $this->line($december, 'monthly_bills'));
        $january = $this->moved('2027-01');
        foreach (['drivers', 'salaries', 'monthly_bills'] as $key) {
            $this->assertSame(0.0, $this->line($january, $key));
        }
    }

    public function test_left_is_what_came_in_less_what_went_out_and_says_beside_it_when_it_is_too_high(): void
    {
        $driver = $this->driver();
        $this->row('limo_receipts', ['date' => '2026-12-03', 'amount' => 300, 'confirmed_at' => '2026-12-03 12:00:00']);
        $this->row('limo_driver_payments', ['driver_id' => $driver->id, 'amount' => 40, 'paid_on' => '2026-12-05']);
        $this->expense('2026-12-06', 'fuel', 10);

        $moved = $this->moved();

        $this->assertSame(300.0, $moved['total_in']);
        $this->assertSame(50.0, $moved['total_out']);
        $this->assertSame(250.0, $moved['left']);
        $this->assertSame(['rental'], $moved['missing_in']);
        $this->assertSame(['other_companies', 'maintenance', 'salaries', 'monthly_bills'], $moved['missing_out']);

        // The caution sits inside the same box as the figure, naming the lines.
        $left = $this->section($this->page()->html(), 'data-money-left');
        $this->assertStringContainsString(e(Currencies::format(250.0)), $left);
        $this->assertStringContainsString('This figure is too high.', $left);
        $this->assertStringContainsString('Other companies (their cars)', $left);
        $this->assertStringContainsString('Salaries', $left);
        $this->assertStringContainsString('Some money that came in is missing from it.', $left);
        $this->assertStringContainsString('Rent A Car', $left);
    }

    // -------------------------------------------------------------- warnings

    public function test_it_warns_when_bills_hold_driver_pay_salaries_or_rent_beside_their_own_line(): void
    {
        $this->expense('2026-12-06', 'driver_pay', 30);
        $this->expense('2026-12-06', 'salaries', 200);
        $this->expense('2026-12-06', 'rent', 400);

        // The other books are unused: the bill is the only record, so there is
        // nothing it could be counted twice with.
        $alone = $this->moved();
        $this->assertSame([], $alone['warnings']);

        // ...and the page says that part IS counted, inside Bills, on each
        // line that has no figure of its own and beside "left".
        $html = $this->page()->html();
        foreach (['drivers', 'salaries', 'monthly_bills'] as $key) {
            $this->assertStringContainsString('data-in-bills="' . $key . '"', $this->part($html, 'data-line="' . $key . '"'));
        }
        $this->assertStringContainsString('typed as a bill under &quot;Salaries&quot; this month is counted in Bills above.', $this->part($html, 'data-line="salaries"'));
        $this->assertStringContainsString('of it is counted in Bills)', $this->section($html, 'data-left-caution'));

        // Now each of the three has a line of its own with a figure.
        $this->row('limo_driver_payments', ['driver_id' => $this->driver()->id, 'amount' => 25, 'paid_on' => '2026-12-08']);
        $staff = Employee::query()->create(['name' => 'Staff one', 'basic_salary' => 300]);
        $this->row('payslips', ['employee_id' => $staff->id, 'period' => '2026-11', 'net' => 300, 'paid_on' => '2026-11-28']);
        $bill = Expense::query()->create(['name' => 'Office rent', 'category' => 'rent', 'amount' => 400]);
        ExpensePayment::query()->create(['expense_id' => $bill->id, 'name' => 'Office rent', 'period' => '2026-11', 'amount' => 400, 'paid_on' => '2026-11-01']);

        $beside = $this->moved();
        $warnings = array_column($beside['warnings'], null, 'key');

        $this->assertSame(['driver_pay', 'salaries', 'rent'], array_keys($warnings));
        $this->assertSame(['key' => 'driver_pay', 'bills' => 30.0, 'line' => 25.0], $warnings['driver_pay']);
        $this->assertSame(['key' => 'salaries', 'bills' => 200.0, 'line' => 0.0], $warnings['salaries']);
        $this->assertSame(['key' => 'rent', 'bills' => 400.0, 'line' => 0.0], $warnings['rent']);
        $this->assertStringNotContainsString('data-in-bills', $this->page()->html());

        $this->page()
            ->assertSeeHtml('data-warning="driver_pay"')
            ->assertSeeHtml('data-warning="salaries"')
            ->assertSeeHtml('data-warning="rent"')
            ->assertSee('Check these: the same money may be counted twice');

        // The figures are warned about, never "fixed": Bills still holds all three.
        $this->assertSame(630.0, $this->line($this->moved(), 'bills'));
    }

    public function test_it_warns_when_a_garage_bill_may_sit_in_both_books(): void
    {
        $this->expense('2026-12-06', 'maintenance', 50);
        $this->expense('2026-12-07', 'spare_parts', 20);
        // A job in another month: nothing of this month to count twice.
        $this->row('rental_maintenance', ['date' => '2026-11-10', 'cost' => 90, 'status' => RentalMaintenance::STATUS_DONE]);

        $this->assertSame([], $this->moved()['warnings']);

        $this->row('rental_maintenance', ['date' => '2026-12-10', 'cost' => 100, 'status' => RentalMaintenance::STATUS_DONE]);

        $this->assertSame(
            [['key' => 'maintenance', 'bills' => 70.0, 'line' => 100.0]],
            $this->moved()['warnings'],
        );
        $this->page()->assertSeeHtml('data-warning="maintenance"');
    }

    public function test_it_warns_when_a_monthly_bill_filed_as_salaries_sits_beside_salary_slips(): void
    {
        $employee = Employee::query()->create(['name' => 'Staff one', 'basic_salary' => 300]);
        $this->row('payslips', ['employee_id' => $employee->id, 'period' => self::MONTH, 'net' => 250, 'paid_on' => '2026-12-28']);
        $bill = Expense::query()->create(['name' => 'Staff pay', 'category' => 'salaries', 'amount' => 300]);
        ExpensePayment::query()->create(['expense_id' => $bill->id, 'name' => 'Staff pay', 'period' => self::MONTH, 'amount' => 300, 'paid_on' => '2026-12-28']);

        $moved = $this->moved();

        $this->assertSame(250.0, $this->line($moved, 'salaries'));
        $this->assertSame(300.0, $this->line($moved, 'monthly_bills'));
        $this->assertSame([['key' => 'salary_bill', 'bills' => 300.0, 'line' => 250.0]], $moved['warnings']);
    }

    // ------------------------------------------------- other companies' cars

    public function test_other_companies_is_not_counted_yet_and_shows_what_the_trips_say(): void
    {
        $car = Vehicle::query()->create(['name' => 'Sedan one', 'daily_rate' => 10]);

        // Limousine: two trips of this month ran in another company's car.
        $this->trip('2026-12-05 09:00:00', ['outside_company' => 'Other company one', 'outside_cost' => 35]);
        $this->trip('2026-12-06 09:00:00', ['outside_company' => 'Other company one']);
        // Not counted: our own car, a cancelled trip, a quotation, another month.
        $this->trip('2026-12-07 09:00:00', ['car_id' => $car->id, 'outside_cost' => 500]);
        $this->trip('2026-12-08 09:00:00', ['outside_company' => 'Other company one', 'outside_cost' => 600, 'status' => LimoLeg::STATUS_CANCELLED]);
        $this->trip('2026-12-09 09:00:00', ['outside_company' => 'Other company one', 'outside_cost' => 700], quotation: true);
        $this->trip('2026-11-09 09:00:00', ['outside_company' => 'Other company one', 'outside_cost' => 800]);

        // Rent A Car: one order with a cost, one on a rented-in car with none.
        $rentedIn = Vehicle::query()->create(['name' => 'Rented in', 'daily_rate' => 10, 'is_outside' => true]);
        $this->order(['start_date' => '2026-12-04'], ['outside_cost' => 60]);
        $this->order(['start_date' => '2026-12-05', 'vehicle_id' => $rentedIn->id]);
        $this->order(['start_date' => '2026-12-06'], ['outside_cost' => 900, 'state' => RentalOrder::STATE_CANCELLED]);

        $moved = $this->moved();

        $this->assertNull($this->line($moved, 'other_companies'));
        $this->assertContains('other_companies', $moved['missing_out']);
        $this->assertSame(
            ['trips' => 2, 'cost' => 35.0, 'no_amount' => 1, 'orders' => 1, 'order_cost' => 60.0, 'orders_no_amount' => 1],
            $moved['other_companies'],
        );

        $line = $this->listOf($this->page()->html(), 'data-other-companies');
        $this->assertStringContainsString(e("Trips this month in another company's car: 2"), $line);
        $this->assertStringContainsString(Currencies::format(35.0), $line);
        $this->assertStringContainsString('Trips with no amount typed: 1', $line);
        $this->assertStringContainsString(Currencies::format(60.0), $line);
        $this->assertStringContainsString('Orders on a rented-in car with no cost typed: 1', $line);

        // A month with none says so in words, not in a row of zeros.
        $quiet = $this->listOf($this->page('2026-10')->html(), 'data-other-companies');
        $this->assertStringContainsString(e("No trip this month ran in another company's car."), $quiet);
        $this->assertStringContainsString('No Rent A Car order this month used a car rented in from another company.', $quiet);
        $this->assertStringNotContainsString(Currencies::format(0.0), $quiet);
    }

    public function test_a_reader_of_payments_to_other_companies_plugs_in_without_touching_the_report(): void
    {
        // Nothing is bound today: the line has no amount.
        $this->assertNull($this->line($this->moved(), 'other_companies'));

        $this->app->bind(OtherCompanyPayments::class, static fn (): OtherCompanyPayments => new class implements OtherCompanyPayments
        {
            public function paidBetween(string $first, string $last): float
            {
                return [$first, $last] === ['2026-12-01', '2026-12-31'] ? 75.0 : 0.0;
            }

            public function owedToday(): float
            {
                return 12.0;
            }
        });

        $moved = $this->moved();
        $this->assertSame(75.0, $this->line($moved, 'other_companies'));
        $this->assertNotContains('other_companies', $moved['missing_out']);
        $this->assertSame(75.0, $moved['total_out']);

        $owed = array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], null, 'key');
        $this->assertSame(12.0, $owed['other_companies']['amount']);
        $this->assertSame(MonthlyMoneyMoved::COUNTED, $owed['other_companies']['state']);
        $this->assertFalse($moved['other_companies_pending']);
    }

    public function test_a_payment_record_that_was_never_used_is_still_not_counted_and_says_so_in_its_own_words(): void
    {
        // Today, with no record at all, the page says the page for it is being built.
        $this->assertTrue($this->moved()['other_companies_pending']);
        $this->page()->assertSee('The page for them is being built.');

        // A record that exists but holds no payment yet: still no figure, never a 0.
        $this->app->bind(OtherCompanyPayments::class, static fn (): OtherCompanyPayments => new NoOtherCompanyPaymentsYet());

        $moved = $this->moved();
        $this->assertNull($this->line($moved, 'other_companies'));
        $this->assertFalse($moved['other_companies_pending']);

        $owed = array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], null, 'key');
        $this->assertNull($owed['other_companies']['amount']);
        $this->assertSame(MonthlyMoneyMoved::UNUSED, $owed['other_companies']['state']);

        $this->page()
            ->assertSee('No payment to another company has ever been recorded here.')
            ->assertDontSee('The page for them is being built.');
    }

    public function test_money_to_pay_feeds_the_other_companies_line_and_what_they_are_still_owed(): void
    {
        // The Limousine app plugs its reader in. (Its provider is not loaded
        // inside a test, which is why the tests above see nothing bound.)
        $this->app->register(LimousineServiceProvider::class);
        $this->assertInstanceOf(CompanyPaymentsReader::class, app(OtherCompanyPayments::class));

        // Two companies ran a trip this month: 35 and 40.
        $this->trip('2026-12-05 09:00:00', ['outside_company' => 'Other company one', 'outside_cost' => 35]);
        $this->trip('2026-12-06 09:00:00', ['outside_company' => 'Other company two', 'outside_cost' => 40]);

        // Nothing paid yet. Paid is not a 0; what is owed is already known.
        $moved = $this->moved();
        $this->assertNull($this->line($moved, 'other_companies'));
        $this->assertContains('other_companies', $moved['missing_out']);
        $this->assertFalse($moved['other_companies_pending']);
        $owed = array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], null, 'key');
        $this->assertSame(75.0, $owed['other_companies']['amount']);
        $this->assertSame(MonthlyMoneyMoved::COUNTED, $owed['other_companies']['state']);
        $this->page()
            ->assertSee('No payment to another company has ever been recorded here.')
            ->assertDontSee('The page for them is being built.')
            ->assertDontSee('Payments to other companies recorded on the Money to pay page, by the day each was paid.');

        // Company one is paid 20 this month and 7.5 last month.
        $this->payout(['amount' => 20, 'paid_on' => '2026-12-10']);
        $this->payout(['amount' => 7.5, 'paid_on' => '2026-11-28']);
        // Never in a month's figure: a payment taken back, a Start clean
        // answer (money from before the list, on no known day), and money
        // paid to a driver, which has its own line.
        $this->payout(['amount' => 300, 'paid_on' => '2026-12-11', 'cancelled_at' => '2026-12-12 09:00:00', 'cancel_reason' => 'Wrong company']);
        $this->payout(['amount' => 5, 'paid_on' => '2026-12-12', 'kind' => LimoPayout::KIND_BEFORE_START, 'method' => null]);
        $this->payout(['amount' => 900, 'paid_on' => '2026-12-13', 'payee_kind' => LimoPayout::PAYEE_DRIVER, 'company_key' => null, 'payee_name' => 'Driver one']);

        $moved = $this->moved();
        $this->assertSame(20.0, $this->line($moved, 'other_companies'));
        $this->assertNotContains('other_companies', $moved['missing_out']);
        $this->assertSame(7.5, $this->line($this->moved('2026-11'), 'other_companies'));
        // Once the record is in use, a month with no payment is a true 0.
        $this->assertSame(0.0, $this->line($this->moved('2026-10'), 'other_companies'));

        // Still owed: company one's 35 less all that stands against it
        // (20 + 7.5 + the 5 from before the start), and company two's 40.
        $owed = array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], null, 'key');
        $this->assertSame(42.5, $owed['other_companies']['amount']);

        // It is the Money to pay list's own figure for companies.
        $listed = 0.0;
        foreach (app(MoneyOwed::class)->waiting() as $name) {
            $listed += $name['kind'] === LimoPayout::PAYEE_COMPANY ? $name['amount'] : 0.0;
        }
        $this->assertSame(42.5, $listed);

        // The page says where each figure comes from, and what is not in it.
        $this->page()
            ->assertSee('Payments to other companies recorded on the Money to pay page, by the day each was paid.')
            ->assertSee('Do not also type such a payment as a bill, or it is counted twice.')
            ->assertSee('What is paid for a Rent A Car car rented in is not recorded anywhere, so it is not in this figure.')
            ->assertSee('For limousine trips in their cars: the same figure as the companies on the Money to pay page.')
            ->assertSee('Rent A Car cars rented in are not in it.')
            ->assertDontSee('No payment to another company has ever been recorded here.');
    }

    public function test_a_limousine_only_business_is_not_told_about_rent_a_car_under_other_companies(): void
    {
        Setting::set('company.business_type', 'limousine');
        app(SettingManager::class)->flush();
        $this->app->register(LimousineServiceProvider::class);

        $this->trip('2026-12-05 09:00:00', ['outside_company' => 'Other company one', 'outside_cost' => 35]);
        $this->payout(['amount' => 20, 'paid_on' => '2026-12-10']);

        $this->page()
            ->assertSee('Payments to other companies recorded on the Money to pay page, by the day each was paid.')
            ->assertSee('For limousine trips in their cars: the same figure as the companies on the Money to pay page.')
            ->assertDontSee('What is paid for a Rent A Car car rented in is not recorded anywhere, so it is not in this figure.')
            ->assertDontSee('Rent A Car cars rented in are not in it.');
    }

    public function test_the_reader_says_nothing_in_a_database_without_the_money_to_pay_tables(): void
    {
        // The reader is plugged in for every database the Limousine app is
        // installed beside; one that has not had the tables yet must still open.
        $this->app->register(LimousineServiceProvider::class);
        $this->trip('2026-12-05 09:00:00', ['outside_company' => 'Other company one', 'outside_cost' => 35]);
        Schema::dropIfExists('limo_payout_trips');
        Schema::dropIfExists('limo_payouts');

        $reader = app(OtherCompanyPayments::class);
        $this->assertNull($reader->paidBetween('2026-12-01', '2026-12-31'));
        $this->assertNull($reader->owedToday());

        $moved = $this->moved();
        $this->assertNull($this->line($moved, 'other_companies'));
        $owed = array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], null, 'key');
        $this->assertNull($owed['other_companies']['amount']);
        $this->assertSame(MonthlyMoneyMoved::UNUSED, $owed['other_companies']['state']);
        $this->page()->assertOk()->assertSee('No payment to another company has ever been recorded here.');
    }

    // ------------------------------------------------------ not counted yet

    public function test_refunds_decided_and_bookings_marked_paid_with_no_money_are_listed(): void
    {
        // Marked paid by hand: no receipt, no advance.
        $this->booking(['fare' => 50, 'advance' => 0, 'payment_status' => LimoBooking::PAYMENT_PAID, 'pickup_at' => '2026-12-10 09:00:00']);
        // Paid with its money recorded: not listed.
        $this->booking(['fare' => 80, 'advance' => 80, 'payment_status' => LimoBooking::PAYMENT_PAID, 'pickup_at' => '2026-12-11 09:00:00']);
        // Not paid at all, cancelled, or another month: not listed.
        $this->booking(['fare' => 70, 'advance' => 0, 'payment_status' => LimoBooking::PAYMENT_UNPAID, 'pickup_at' => '2026-12-12 09:00:00']);
        $this->booking(['fare' => 60, 'advance' => 0, 'payment_status' => LimoBooking::PAYMENT_PAID, 'status' => LimoBooking::STATUS_CANCELLED, 'pickup_at' => '2026-12-13 09:00:00']);
        $this->booking(['fare' => 90, 'advance' => 0, 'payment_status' => LimoBooking::PAYMENT_PAID, 'pickup_at' => '2026-11-13 09:00:00']);

        // A trip cancelled this month with 20 to go back to the customer.
        $refunded = $this->trip('2026-12-20 09:00:00', ['status' => LimoLeg::STATUS_CANCELLED]);
        $refunded->forceFill(['refund_outcome' => LimoLeg::REFUND_REFUNDED, 'refund_amount' => 20, 'cancelled_at' => '2026-12-15 10:00:00'])->saveQuietly();
        // Cancelled last month, and one turned into a coupon: not this month's refund.
        $earlier = $this->trip('2026-12-21 09:00:00', ['status' => LimoLeg::STATUS_CANCELLED]);
        $earlier->forceFill(['refund_outcome' => LimoLeg::REFUND_REFUNDED, 'refund_amount' => 300, 'cancelled_at' => '2026-11-15 10:00:00'])->saveQuietly();
        $coupon = $this->trip('2026-12-22 09:00:00', ['status' => LimoLeg::STATUS_CANCELLED]);
        $coupon->forceFill(['refund_outcome' => LimoLeg::REFUND_COUPON, 'refund_amount' => 400, 'cancelled_at' => '2026-12-15 10:00:00'])->saveQuietly();

        $moved = $this->moved();

        $this->assertSame(['count' => 1, 'shortfall' => 50.0], $moved['paid_no_receipt']);
        $this->assertSame(['count' => 1, 'amount' => 20.0], $moved['refunds']);

        // A month with neither: said in words, and the "paid with no money" line is not there.
        $this->assertSame(['count' => 0, 'amount' => 0.0], $this->moved('2026-10')['refunds']);
        $this->page('2026-10')->assertSee('No refund was decided this month.')->assertDontSeeHtml('data-paid-no-receipt');

        $this->page()
            ->assertSeeHtml('data-paid-no-receipt')
            ->assertSeeHtml('data-refunds')
            ->assertSee('Refunds paid back to customers.')
            ->assertSee('Deposits taken from customers and given back.')
            ->assertSee('VAT paid to the government.')
            ->assertSee('Car instalments.')
            ->assertSee('Insurance and registration.')
            ->assertSee('Bank and card fees.')
            ->assertSee('Traffic fines.')
            ->assertSee('Money the owner takes out.');
    }

    public function test_records_with_no_date_are_said_to_be_in_no_month(): void
    {
        $this->row('limo_receipts', ['date' => null, 'amount' => 40, 'confirmed_at' => null]);
        $this->row('limo_receipts', ['date' => '2026-12-02', 'amount' => 10, 'confirmed_at' => null]);
        $this->row('limo_expenses', ['date' => null, 'category' => 'fuel', 'amount' => 7]);

        $moved = $this->moved();

        $this->assertSame(10.0, $this->line($moved, 'limousine'));
        $this->assertSame(['in_count' => 1, 'in_amount' => 40.0, 'out_count' => 1, 'out_amount' => 7.0], $moved['undated']);
        $this->page()->assertSeeHtml('data-undated-in')->assertSeeHtml('data-undated-out');
    }

    // ------------------------------------------------------ still owed today

    public function test_still_owed_today_reads_each_figure_from_the_class_its_own_page_uses(): void
    {
        // Drivers: one trip driven (30), one still ahead (99), 10 already paid.
        $driver = $this->driver(['pay_type' => LimoDriver::PAY_TYPE_COMMISSION]);
        $this->trip('2026-12-10 09:00:00', ['driver_id' => $driver->id, 'driver_payment' => 30]);
        $this->trip('2026-12-25 09:00:00', ['driver_id' => $driver->id, 'driver_payment' => 99, 'status' => LimoLeg::STATUS_CONFIRMED]);
        $this->row('limo_driver_payments', ['driver_id' => $driver->id, 'amount' => 10, 'paid_on' => '2026-12-12']);

        // People who brought jobs: one commission owed, one already paid.
        $agent = LimoAgent::query()->create(['name' => 'Agent one']);
        $this->trip('2026-12-11 09:00:00', ['agent_id' => $agent->id, 'agent_commission' => 15]);
        $paid = $this->trip('2026-12-12 09:00:00', ['agent_id' => $agent->id, 'agent_commission' => 40]);
        $paid->forceFill(['agent_paid_at' => '2026-12-13 10:00:00'])->saveQuietly();

        // Deposits: still out (100), back 20 days ago (50, due), back 3 days
        // ago (30), and one already given back (70, not owed).
        $this->order(['deposit' => 100, 'state' => RentalOrder::STATE_ACTIVE]);
        $this->order(['deposit' => 50, 'state' => RentalOrder::STATE_CLOSED], ['returned_at' => Carbon::now()->subDays(20)]);
        $this->order(['deposit' => 30, 'state' => RentalOrder::STATE_CLOSED], ['returned_at' => Carbon::now()->subDays(3)]);
        $this->order(['deposit' => 70, 'state' => RentalOrder::STATE_CLOSED], ['returned_at' => Carbon::now()->subDays(20), 'deposit_status' => RentalOrder::DEPOSIT_REFUNDED]);

        // Monthly bills: one not paid for this month (100), one paid, one not in use.
        Expense::query()->create(['name' => 'Office rent', 'category' => 'rent', 'amount' => 100]);
        $paidBill = Expense::query()->create(['name' => 'Electricity', 'category' => 'utilities', 'amount' => 60]);
        ExpensePayment::query()->create(['expense_id' => $paidBill->id, 'name' => 'Electricity', 'period' => self::MONTH, 'amount' => 60, 'paid_on' => '2026-12-05']);
        Expense::query()->create(['name' => 'Old bill', 'category' => 'other', 'amount' => 500, 'active' => false]);

        // Salaries: one not paid (300), one paid, one who left.
        Employee::query()->create(['name' => 'Staff one', 'basic_salary' => 300]);
        $paidStaff = Employee::query()->create(['name' => 'Staff two', 'basic_salary' => 200]);
        $this->row('payslips', ['employee_id' => $paidStaff->id, 'period' => self::MONTH, 'net' => 200, 'paid_on' => '2026-12-18']);
        Employee::query()->create(['name' => 'Staff three', 'basic_salary' => 900, 'active' => false]);

        $owed = app(MonthlyMoneyMoved::class)->owedToday();
        $rows = array_column($owed['rows'], null, 'key');

        $this->assertSame(['drivers', 'agents', 'deposits', 'vat', 'monthly_bills', 'salaries', 'other_companies'], array_keys($rows));
        $this->assertSame('2026-12-19', $owed['as_of']);

        // Each figure is the one its own page shows.
        $driversPage = round(array_sum(array_map(static fn (array $b): float => max(0.0, $b['owed']), app(DriverBalances::class)->all())), 3);
        $this->assertSame(20.0, $driversPage);
        $this->assertSame($driversPage, $rows['drivers']['amount']);

        $this->assertSame(15.0, (float) TripCommissions::owedQuery()->sum('agent_commission'));
        $this->assertSame(15.0, $rows['agents']['amount']);

        $this->assertSame(180.0, $rows['deposits']['amount']);
        $this->assertSame(['count' => 3, 'due_count' => 1, 'due' => 50.0], $owed['deposits']);

        $vat = VatReturn::current();
        $this->assertSame(round(max(0.0, (float) $vat->report()['totals']['vat_due']), 3), $rows['vat']['amount']);
        $this->assertSame($vat->dueDate()->toDateString(), $owed['vat_periods']['vat']['due_on'] ?? null);

        $this->assertSame(100.0, $rows['monthly_bills']['amount']);
        $this->assertSame(300.0, $rows['salaries']['amount']);

        $this->assertNull($rows['other_companies']['amount']);
        $this->assertSame(MonthlyMoneyMoved::PENDING, $rows['other_companies']['state']);

        $this->assertSame(
            round(20.0 + 15.0 + 180.0 + (float) $rows['vat']['amount'] + 100.0 + 300.0, 3),
            $owed['total'],
        );

        $html = $this->page()->html();
        $box = $this->section($html, 'data-owed-today');
        $this->assertStringContainsString(Currencies::format(180.0), $box);
        $total = $this->section($html, 'data-owed-total');
        $this->assertStringContainsString(Currencies::format($owed['total']), $total);
        $this->assertStringContainsString('It is more than this. Not in the total:', $total);
        $this->assertStringContainsString('Other companies (their cars)', $total);
        // Refunds and "customers still owe you" are deliberately not in this box.
        $this->assertStringNotContainsString('Refund', $box);
        $this->assertStringNotContainsString('owe you', $box);
    }

    public function test_vat_of_the_period_just_ended_stays_owed_until_its_payment_day(): void
    {
        // A rental in December that carries VAT: it belongs to October to December.
        $this->order(['start_date' => '2026-12-05', 'end_date' => '2026-12-08'], ['vat_amount' => 12]);
        $due = round(max(0.0, (float) (new VatReturn(2026, 4))->report()['totals']['vat_due']), 3);
        $this->assertGreaterThan(0.0, $due);

        // In December that is the period running now: one VAT row.
        $rows = array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], null, 'key');
        $this->assertArrayNotHasKey('vat_before', $rows);
        $this->assertSame($due, $rows['vat']['amount']);

        // In January the new period has nothing yet, and the old one is not
        // due until the 31st: nothing records that it was paid, so it stays.
        Carbon::setTestNow('2027-01-10 10:00:00');
        $owed = app(MonthlyMoneyMoved::class)->owedToday();
        $rows = array_column($owed['rows'], null, 'key');

        $this->assertSame($due, $rows['vat_before']['amount']);
        $this->assertSame(['from' => '2026-10-01', 'to' => '2026-12-31', 'due_on' => '2027-01-31'], $owed['vat_periods']['vat_before']);
        $this->assertSame(0.0, $rows['vat']['amount']);
        $this->assertSame(['from' => '2027-01-01', 'to' => '2027-03-31', 'due_on' => '2027-04-30'], $owed['vat_periods']['vat']);
        // Inside the total: it is money not to spend.
        $this->assertSame($due, $owed['total']);

        $box = $this->part($this->page('2027-01')->html(), 'data-owed="vat_before"');
        $this->assertStringContainsString('VAT for the period before, if not paid yet', $box);
        $this->assertStringContainsString(e(Currencies::format($due)), $box);
        $this->assertStringContainsString('Whether it was paid is not recorded here.', $box);

        // Still there on its payment day; gone the day after.
        Carbon::setTestNow('2027-01-31 23:00:00');
        $this->assertContains('vat_before', array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], 'key'));
        Carbon::setTestNow('2027-02-01 08:00:00');
        $this->assertNotContains('vat_before', array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], 'key'));

        // A person who may not see VAT gets one hidden row, never a second one.
        Carbon::setTestNow('2027-01-10 10:00:00');
        $hidden = array_column(app(MonthlyMoneyMoved::class)->owedToday(false)['rows'], 'state', 'key');
        $this->assertSame(MonthlyMoneyMoved::HIDDEN, $hidden['vat']);
        $this->assertArrayNotHasKey('vat_before', $hidden);
    }

    public function test_an_owed_row_nobody_writes_down_says_so_instead_of_zero(): void
    {
        $rows = array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], null, 'key');

        foreach (['drivers', 'agents', 'deposits', 'monthly_bills', 'salaries'] as $key) {
            $this->assertNull($rows[$key]['amount'], "{$key} must have no amount");
            $this->assertSame(MonthlyMoneyMoved::UNUSED, $rows[$key]['state']);
        }

        $html = $this->page()->html();
        foreach (['drivers', 'agents', 'deposits', 'monthly_bills', 'salaries', 'other_companies'] as $key) {
            $row = $this->part($html, 'data-owed="' . $key . '"');
            $this->assertStringContainsString('not counted yet', $row);
            $this->assertStringNotContainsString(e(Currencies::format(0.0)), $row);
        }
    }

    public function test_the_vat_figure_is_kept_from_people_who_cannot_open_the_vat_return(): void
    {
        // The owner sees it.
        $this->page()->assertDontSee('Only the people who can open the VAT return see this figure.');

        // An admin who is neither the owner nor Accounts opens the page, not the VAT.
        $admin = User::factory()->create(['is_admin' => true]);
        $this->assertTrue($admin->seesReportPage('profit'));
        $this->assertFalse($admin->seesReportPage('vat_return'));
        $this->actingAs($admin);

        $page = $this->page();
        $page->assertOk()->assertSee('Only the people who can open the VAT return see this figure.');

        /** @var array{rows: list<array{key: string, amount: float|null, state: string}>} $owed */
        $owed = $page->viewData('owed');
        $vat = array_column($owed['rows'], null, 'key')['vat'];
        $this->assertNull($vat['amount']);
        $this->assertSame(MonthlyMoneyMoved::HIDDEN, $vat['state']);

        // Nothing owed has a figure for this viewer: the total is not a 0 either.
        $total = $this->section($page->html(), 'data-owed-total');
        $this->assertStringContainsString('not counted yet', $total);
        $this->assertStringNotContainsString(e(Currencies::format(0.0)), $total);
    }

    public function test_marking_a_monthly_bill_paid_draws_the_owed_box_again(): void
    {
        $bill = Expense::query()->create(['name' => 'Office rent', 'category' => 'rent', 'amount' => 100]);

        $page = $this->page();
        $this->assertSame(100.0, $this->owedRow($page->viewData('owed'), 'monthly_bills'));

        // Changing the month keeps the box: it is about today.
        $page->set('month', '2026-11');
        $this->assertSame(100.0, $this->owedRow($page->viewData('owed'), 'monthly_bills'));

        $page->set('month', self::MONTH)
            ->call('openPay', $bill->id)
            ->set('payAmount', '100')
            ->set('payDate', '2026-12-19')
            ->call('savePay')
            ->assertHasNoErrors();

        $this->assertSame(0.0, $this->owedRow($page->viewData('owed'), 'monthly_bills'));
        $this->assertSame(100.0, $this->line($page->viewData('moved'), 'monthly_bills'));

        $page->call('unmarkPaid', $bill->id);
        $this->assertSame(100.0, $this->owedRow($page->viewData('owed'), 'monthly_bills'));
    }

    // ------------------------------------------------ which business sees what

    public function test_a_shop_only_database_sees_the_page_exactly_as_before(): void
    {
        // The main database holds every module's tables, with money in them:
        // tables alone must not bring the block to a shop.
        app(ModuleManager::class)->install('pos');
        $this->row('limo_receipts', ['date' => '2026-12-02', 'amount' => 999, 'confirmed_at' => null]);
        Setting::set('company.business_type', 'cafe');

        $this->assertFalse(app(MonthlyMoneyMoved::class)->applies());

        $page = $this->page();
        $page->assertOk();
        $this->assertNull($page->viewData('moved'));
        $this->assertNull($page->viewData('owed'));
        $this->assertTrue($page->viewData('showShop'));
        $this->assertNull($page->get('owedToday'));

        $page
            ->assertSee('Real monthly profit: sales minus cost of goods sold minus your expenses.')
            ->assertSee('Cost of goods sold')
            ->assertSee('Gross Profit')
            ->assertSee('Net Profit')
            ->assertSee('Delivery (we paid)')
            ->assertSee('Recurring expenses')
            ->assertDontSeeHtml('data-money-moved')
            ->assertDontSee('Money that came in this month')
            ->assertDontSee('Still owed today, do not spend')
            ->assertDontSee('not counted yet')
            ->assertDontSee('Monthly bills');
    }

    public function test_a_database_with_no_business_type_shows_the_block_only_once_it_has_a_booking_or_an_order(): void
    {
        // The old settings: no type chosen, so every app reads as on. A shop
        // in that state must not be shown the car lines.
        Setting::set('company.business_type', '');
        app(SettingManager::class)->flush();

        $this->assertFalse(app(MonthlyMoneyMoved::class)->applies());
        $this->assertNull($this->page()->viewData('moved'));

        // Its first booking makes it a car business.
        $this->booking();

        $sections = app(MonthlyMoneyMoved::class)->sections();
        $this->assertTrue($sections['limousine']);
        $this->assertFalse($sections['rental']);
        $this->assertNotNull($this->page()->viewData('moved'));
    }

    public function test_a_car_business_sees_the_new_part_and_not_the_shops_cards(): void
    {
        app(ModuleManager::class)->install('pos');
        Setting::set('company.business_type', 'rental_limousine');

        $page = $this->page();
        $page->assertOk();
        $this->assertFalse($page->viewData('showShop'));
        $this->assertNotNull($page->viewData('moved'));
        $this->assertNotNull($page->get('owedToday'));

        $page
            ->assertSeeHtml('data-money-moved')
            ->assertSee('What came in, what went out and what is left, month by month.')
            ->assertSee('Money that came in this month')
            ->assertSee('Money that went out this month')
            ->assertSee("Left from this month's money")
            ->assertSee('Not counted yet')
            ->assertSee('Still owed today, do not spend')
            ->assertSee('Monthly bills')
            ->assertDontSeeHtml('data-shop-note')
            ->assertDontSee('Cost of goods sold')
            ->assertDontSee('Gross Profit')
            ->assertDontSee('Net Profit')
            ->assertDontSee('Real monthly profit: sales minus cost of goods sold minus your expenses.');
    }

    public function test_a_database_that_runs_both_shows_both_and_says_shop_money_is_not_inside(): void
    {
        // A business that runs a shop and cars together: everything is on.
        app(ModuleManager::class)->install('pos');
        Setting::set('company.business_type', 'general');

        $page = $this->page();
        $page->assertOk();
        $this->assertTrue($page->viewData('showShop'));
        $this->assertNotNull($page->viewData('moved'));

        $page
            ->assertSee('Net Profit')
            ->assertSee('Cost of goods sold')
            ->assertSeeHtml('data-money-moved')
            ->assertSeeHtml('data-shop-note')
            ->assertSee('Shop sales and stock purchases are not inside this part. They are in the cards above.')
            // The shop's cards and this part both take salaries and monthly bills off.
            ->assertSee('Salaries and monthly bills are taken off in both parts, so do not add the two results together.');
    }

    public function test_a_limousine_business_has_no_rent_a_car_lines(): void
    {
        Setting::set('company.business_type', 'limousine');

        $moved = $this->moved();

        $this->assertSame(['limousine'], array_column($moved['in'], 'key'));
        // The shared garage book is empty, so its line is not shown at all here.
        $this->assertSame(['drivers', 'other_companies', 'bills', 'salaries', 'monthly_bills'], array_column($moved['out'], 'key'));
        $this->assertFalse($moved['car_bills_have_no_page']);
        $this->assertNotContains('deposits', array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], 'key'));

        // The fleet is shared: once a garage job is in the book it is counted.
        $this->row('rental_maintenance', ['date' => '2026-12-10', 'cost' => 45, 'status' => RentalMaintenance::STATUS_DONE]);
        $this->assertSame(45.0, $this->line($this->moved(), 'maintenance'));
    }

    public function test_a_rent_a_car_business_has_no_limousine_lines_and_is_told_car_bills_have_no_page(): void
    {
        Setting::set('company.business_type', 'rental');
        // Limousine money in the tables must not leak into a rental business.
        $this->row('limo_receipts', ['date' => '2026-12-02', 'amount' => 999, 'confirmed_at' => null]);
        $this->expense('2026-12-06', 'fuel', 888);

        $moved = $this->moved();

        $this->assertSame(['rental'], array_column($moved['in'], 'key'));
        $this->assertSame(['other_companies', 'maintenance', 'salaries', 'monthly_bills'], array_column($moved['out'], 'key'));
        $this->assertNull($moved['total_in']);
        $this->assertNull($moved['total_out']);
        $this->assertNull($moved['left']);
        $this->assertNull($moved['refunds']);
        $this->assertNull($moved['paid_no_receipt']);
        $this->assertTrue($moved['car_bills_have_no_page']);
        $this->assertSame(['deposits', 'vat', 'monthly_bills', 'salaries', 'other_companies'], array_column(app(MonthlyMoneyMoved::class)->owedToday()['rows'], 'key'));

        $this->page()->assertOk()->assertSeeHtml('data-no-car-bills')->assertDontSeeHtml('data-line="bills"');
    }

    public function test_a_database_missing_the_newest_tables_still_opens(): void
    {
        $this->expense('2026-12-06', 'fuel', 10);
        $this->row('limo_receipts', ['date' => '2026-12-02', 'amount' => 80, 'confirmed_at' => null]);

        // A database a few updates behind: the petty running account, driver
        // payments and money typed on orders are not there yet.
        foreach (['limo_petty_moves', 'limo_petty_closings', 'limo_petty_limits', 'limo_driver_payments', 'rental_order_payments'] as $table) {
            Schema::dropIfExists($table);
            $this->assertFalse(Schema::hasTable($table));
        }
        Schema::table('limo_petty_lines', static function (Blueprint $table): void {
            $table->dropIndex(['expense_id']);
            $table->dropIndex(['closing_id']);
        });
        Schema::table('limo_petty_lines', static function (Blueprint $table): void {
            $table->dropColumn(['expense_id', 'locked_at', 'closing_id']);
        });
        $this->assertFalse(Schema::hasColumn('limo_petty_lines', 'expense_id'));

        $moved = $this->moved();

        $this->assertSame(80.0, $this->line($moved, 'limousine'));
        $this->assertSame(10.0, $this->line($moved, 'bills'));
        // No table to read: "not counted yet", not an error and not a 0.
        $this->assertNull($this->line($moved, 'drivers'));
        $this->assertNull($this->line($moved, 'rental'));

        $this->page()->assertOk()->assertSeeHtml('data-money-moved')->assertSeeHtml('data-owed-today');
    }

    // ---------------------------------------------------------------- access

    public function test_a_person_without_the_page_is_refused_on_mount_and_on_each_action(): void
    {
        $bill = Expense::query()->create(['name' => 'Office rent', 'category' => 'rent', 'amount' => 100]);
        $staff = User::factory()->create();
        $this->assertFalse($staff->seesReportPage('profit'));

        // On opening the page.
        $this->actingAs($staff);
        Livewire::test(MonthlyProfit::class)->assertForbidden();
        $this->get('/reports/profit')->assertForbidden();

        // A person who had the page open and has since lost it: every round
        // trip is refused, changing the month included.
        $steps = [
            static fn ($page) => $page->set('month', '2026-11'),
            static fn ($page) => $page->call('openAddBill'),
            static fn ($page) => $page->call('addBill'),
            static fn ($page) => $page->call('removeBill', $bill->id),
            static fn ($page) => $page->call('openPay', $bill->id),
            static fn ($page) => $page->call('savePay'),
            static fn ($page) => $page->call('closePay'),
            static fn ($page) => $page->call('unmarkPaid', $bill->id),
        ];

        foreach ($steps as $step) {
            $this->actingAs($this->owner);
            $page = Livewire::test(MonthlyProfit::class);
            $page->assertOk();

            $this->actingAs($staff);
            $step($page)->assertForbidden();
        }

        $this->assertSame(1, Expense::query()->count());
        $this->assertSame(0, ExpensePayment::query()->count());
    }

    public function test_a_person_given_the_page_by_name_sees_it_without_a_way_into_payroll(): void
    {
        Employee::query()->create(['name' => 'Staff one', 'basic_salary' => 300]);

        // The owner has the link to Payroll, where salaries are entered.
        $this->page()->assertSeeHtml('data-open-payroll')->assertSeeHtml('data-open-bills');

        $named = User::factory()->create(['report_pages' => ['profit']]);
        $this->assertFalse($named->seesOwnerReports());
        $this->actingAs($named);

        $this->page()->assertOk()->assertSeeHtml('data-money-moved')->assertDontSeeHtml('data-open-payroll');
    }

    public function test_the_owed_box_cannot_be_set_from_the_browser(): void
    {
        $page = $this->page();
        $this->assertNotNull($page->get('owedToday'));

        // The figures are worked out on the server; a tampered page cannot hand its own in.
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('owedToday', ['rows' => [], 'total' => 0.0]);
    }

    // ------------------------------------------------------- look and language

    public function test_the_part_draws_in_the_modern_look_and_in_arabic(): void
    {
        $this->row('limo_receipts', ['date' => '2026-12-02', 'amount' => 80, 'confirmed_at' => null]);

        config(['erp.ui_default' => 'modern']);
        $this->get('/reports/profit')
            ->assertOk()
            ->assertSee('ui-modern', false)
            ->assertSee('data-money-moved', false)
            ->assertSee('Money that came in this month');

        config(['erp.ui_default' => 'classic']);
        $this->get('/reports/profit')
            ->assertOk()
            ->assertDontSee('ui-modern', false)
            ->assertSee('data-money-moved', false);

        app()->setLocale('ar');
        $this->page()
            ->assertOk()
            ->assertSee('المال الذي دخل هذا الشهر')
            ->assertSee('المال الذي خرج هذا الشهر')
            ->assertSee('المتبقي من مال هذا الشهر')
            ->assertSee('لم يُحسب بعد')
            ->assertSee('مستحق علينا اليوم، لا تصرفه')
            ->assertDontSee('Money that came in this month')
            ->assertDontSee('not counted yet');
    }

    // --------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private function moved(string $period = self::MONTH): array
    {
        return app(MonthlyMoneyMoved::class)->forMonth($period);
    }

    /** The page, on a month. */
    private function page(string $period = self::MONTH): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test(MonthlyProfit::class, ['month' => $period]);
    }

    /**
     * One line's amount; fails when the line is not on the page at all.
     *
     * @param  array<string, mixed>  $moved
     */
    private function line(array $moved, string $key): ?float
    {
        foreach ([...$moved['in'], ...$moved['out']] as $line) {
            if ($line['key'] === $key) {
                return $line['amount'];
            }
        }

        $this->fail("The line [{$key}] is not in the block.");
    }

    /**
     * @param  array<string, mixed>  $moved
     * @return array<string, float>
     */
    private function types(array $moved): array
    {
        return array_column($moved['bill_types'], 'amount', 'key');
    }

    /**
     * @param  array<string, mixed>  $owed
     */
    private function owedRow(array $owed, string $key): ?float
    {
        return array_column($owed['rows'], null, 'key')[$key]['amount'];
    }

    /** One list item of the page, by an attribute it carries (up to its first closing tag). */
    private function part(string $html, string $attribute): string
    {
        $this->assertSame(1, preg_match('/<li[^>]*' . preg_quote($attribute, '/') . '.*?<\/li>/s', $html, $found), "Nothing on the page carries {$attribute}.");

        return $found[0];
    }

    /** One list of the page, by an attribute it carries (a list with no list inside it). */
    private function listOf(string $html, string $attribute): string
    {
        $this->assertSame(1, preg_match('/<ul[^>]*' . preg_quote($attribute, '/') . '.*?<\/ul>/s', $html, $found), "No list on the page carries {$attribute}.");

        return $found[0];
    }

    /** A whole box of the page: from the attribute it carries to the next box. */
    private function section(string $html, string $attribute): string
    {
        $from = strpos($html, $attribute);
        $this->assertNotFalse($from, "Nothing on the page carries {$attribute}.");

        $rest = substr($html, $from + strlen($attribute));
        $next = preg_match('/data-(money-in|money-out|total-in|total-out|money-left|money-warnings|not-counted|owed-today|owed-total)\b|<\/section>/', $rest, $found, PREG_OFFSET_CAPTURE) === 1
            ? $found[0][1]
            : strlen($rest);

        return substr($rest, 0, $next);
    }

    /** The page from one mark to another. */
    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $end = strpos($html, $to);
        $this->assertNotFalse($start, "Nothing on the page carries {$from}.");
        $this->assertNotFalse($end, "Nothing on the page carries {$to}.");
        $this->assertGreaterThan($start, $end);

        return substr($html, $start, $end - $start);
    }

    /**
     * One row straight into a book, as that book's own page leaves it.
     *
     * @param  array<string, mixed>  $values
     */
    private function row(string $table, array $values): int
    {
        return (int) DB::table($table)->insertGetId($values + ['created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * A payment on the Money to pay page, to "Other company one" unless said otherwise.
     *
     * @param  array<string, mixed>  $values
     */
    private function payout(array $values): int
    {
        return $this->row('limo_payouts', $values + [
            'payee_kind' => LimoPayout::PAYEE_COMPANY,
            'company_key' => MoneyOwed::companyKey('Other company one'),
            'payee_name' => 'Other company one',
            'kind' => LimoPayout::KIND_PAYMENT,
            'method' => 'transfer',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function driver(array $attributes = []): LimoDriver
    {
        return LimoDriver::query()->create($attributes + ['name' => 'Driver ' . uniqid(), 'phone' => '30000001']);
    }

    /** A bill in Limousine Expenses, not put on anybody's petty cash. */
    private function expense(string $date, string $category, float $amount, ?int $driverId = null): LimoExpense
    {
        $expense = new LimoExpense();
        $expense->countOnPettyCash = false;
        $expense->fill(['date' => $date, 'category' => $category, 'amount' => $amount, 'payee' => 'Supplier one', 'driver_id' => $driverId]);
        $expense->save();

        return $expense;
    }

    /**
     * A limousine booking left exactly as given (its own sums are not re-run).
     *
     * @param  array<string, mixed>  $state
     */
    private function booking(array $state = []): LimoBooking
    {
        $booking = LimoBooking::query()->create([
            'customer_id' => LimoCustomer::query()->create(['name' => 'Customer ' . uniqid()])->id,
            'status' => LimoBooking::STATUS_QUEUE,
        ]);
        if ($state !== []) {
            $booking->forceFill($state)->saveQuietly();
        }

        return $booking;
    }

    /**
     * One trip of a booking (or of a quotation, which keeps its trips in the same table).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function trip(string $at, array $attributes = [], bool $quotation = false): LimoLeg
    {
        $owner = $quotation
            ? LimoQuotation::query()->create(['customer_id' => LimoCustomer::query()->create(['name' => 'Customer ' . uniqid()])->id])
            : $this->booking();

        return LimoLeg::query()->create($attributes + [
            'legable_type' => $owner::class, 'legable_id' => $owner->id, 'sequence' => 0,
            'status' => $quotation ? null : LimoLeg::STATUS_COMPLETED, 'start_at' => $at,
            'service_type' => LimoLeg::TYPE_TRANSFER, 'from_location' => 'Hotel', 'to_location' => 'Airport',
            'vehicle_details' => 'Sedan', 'rate' => 40, 'net_amount' => 40,
        ]);
    }

    /**
     * A rental order; `$state` is forced on afterwards, past the order's own sums.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $state
     */
    private function order(array $attributes = [], array $state = []): RentalOrder
    {
        $order = RentalOrder::query()->create($attributes + [
            'customer_id' => RentalCustomer::query()->create(['name' => 'Customer ' . uniqid()])->id,
            'vehicle_id' => Vehicle::query()->create(['name' => 'Sedan ' . uniqid(), 'daily_rate' => 10])->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-04',
            'rate_type' => 'daily', 'rate' => 10,
            'state' => RentalOrder::STATE_ACTIVE,
        ]);
        if ($state !== []) {
            $order->forceFill($state)->saveQuietly();
        }

        return $order;
    }
}

/** A payment record that is plugged in and has never been used. */
final class NoOtherCompanyPaymentsYet implements OtherCompanyPayments
{
    public function paidBetween(string $first, string $last): null
    {
        return null;
    }

    public function owedToday(): null
    {
        return null;
    }
}
