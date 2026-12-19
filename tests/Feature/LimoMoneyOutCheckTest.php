<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\SettingManager;
use App\Erp\Tenancy\WorkspaceManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Console\MoneyOutCheck;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverPayment;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Tests\TestCase;

/**
 * limo:money-out-check says, in totals only, how the money we owe for trips
 * is being written down.
 *
 * A trip in another company's car has two amount boxes ("What we pay them"
 * and "Commission"); only the second reaches the Driver payments page. The
 * command counts which was filled, what the Driver payments and Commissions
 * pages hold, and petty cash and expenses by type. It also reads, in totals,
 * the cash box as its page adds it up, money received by week, the bills that
 * come back, Rent A Car, VAT and the invoices not paid. It only reads, and it
 * prints no name.
 */
final class LimoMoneyOutCheckTest extends TestCase
{
    use DatabaseMigrations;

    private LimoDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingManager::class)->flush();
        // A Sunday, so the running week opens today and has nothing in it yet.
        Carbon::setTestNow('2026-12-13 10:00:00');
        app(ModuleManager::class)->install('limousine');
        // A module's commands register at boot, before this test installed it.
        $this->app->make(Kernel::class)->registerCommand(new MoneyOutCheck());

        $this->driver = LimoDriver::query()->create(['name' => 'Private Driver Sam', 'pay_type' => LimoDriver::PAY_TYPE_COMMISSION, 'commission_amount' => 20]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function trip(string $reference, string $startAt, array $with = [], string $status = LimoLeg::STATUS_CONFIRMED): LimoLeg
    {
        $customer = LimoCustomer::query()->firstOrCreate(['name' => 'Private Customer Name']);
        $booking = LimoBooking::query()->create([
            'reference' => 'BK/' . $reference,
            'customer_id' => $customer->id,
            'pickup_at' => $startAt,
            'status' => LimoBooking::STATUS_CONFIRMED,
        ]);
        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $booking->id,
            'sequence' => 0,
            'reference' => $reference,
            'status' => LimoLeg::STATUS_CONFIRMED,
            'start_at' => $startAt,
            'from_location' => 'Private Address 55',
            'to_location' => 'Bahrain Airport',
            'rate' => 10, 'net_amount' => 10,
        ]);
        $leg->forceFill(['status' => $status] + $with)->saveQuietly();

        return $leg;
    }

    /**
     * @return array<string, mixed>
     */
    private function otherCompany(string $company, ?float $cost): array
    {
        return ['car_id' => null, 'vehicle' => 'GMC Yukon, black', 'outside_company' => $company, 'outside_cost' => $cost];
    }

    public function test_it_says_which_amount_box_was_filled_on_another_companys_car(): void
    {
        // The car's cost only: on the trip and nowhere else.
        $this->trip('50001', '2026-12-01 09:00:00', $this->otherCompany('Secret Limo Co', 40.0));
        // The commission only, with a driver linked: this one reaches Driver payments.
        $this->trip('50002', '2026-12-02 09:00:00', $this->otherCompany('secret limo co.', null) + ['driver_id' => $this->driver->id, 'driver' => 'Private Driver Sam', 'driver_payment' => 25.0]);
        // Both, on a trip still ahead.
        $this->trip('50003', '2026-12-25 09:00:00', $this->otherCompany('Another Firm', 30.0) + ['driver_id' => $this->driver->id, 'driver' => 'Private Driver Sam', 'driver_payment' => 10.0]);
        // Neither, and the driver is only a typed name.
        $this->trip('50004', '2026-12-03 09:00:00', $this->otherCompany('Another Firm', null) + ['driver' => 'Typed Name Only']);
        // Our own car with a commission.
        $this->trip('50005', '2026-12-04 09:00:00', ['driver_id' => $this->driver->id, 'driver' => 'Private Driver Sam', 'driver_payment' => 15.0]);
        // Not counted: before the day trips count from, and a cancelled one.
        $this->trip('50006', '2026-10-15 09:00:00', $this->otherCompany('Old Firm', 99.0));
        $this->trip('50007', '2026-12-05 09:00:00', $this->otherCompany('Cancelled Firm', 77.0), LimoLeg::STATUS_CANCELLED);

        $this->artisan('limo:money-out-check')
            ->expectsOutputToContain("pick-up from 1-Nov-2026: 5 (4 driven, 1 still ahead).")
            ->expectsOutputToContain('trips: 4 (3 driven, 1 still ahead)')
            ->expectsOutputToContain('"What we pay them" filled: 2 trips, 70.000 BD | left empty: 2')
            ->expectsOutputToContain('"Commission" filled: 2 trips, 35.000 BD | left empty: 2')
            ->expectsOutputToContain('both filled: 1 | neither filled: 1')
            ->expectsOutputToContain('driver: linked 2 | a typed name only 1 | none 1')
            ->expectsOutputToContain('company names as typed: 3 (2 when capitals, spaces and dots are ignored)')
            ->expectsOutputToContain("the car's cost, shown on no page: 40.000 BD on 1 trips already driven; 30.000 BD on 1 trips still ahead")
            ->expectsOutputToContain('the commission on these trips, inside Driver payments: 25.000 BD on 1 trips already driven')
            ->expectsOutputToContain('with a commission for the driver: 1 trips, 15.000 BD')
            // No name of anybody leaves the database.
            ->doesntExpectOutputToContain('Secret Limo')
            ->doesntExpectOutputToContain('Another Firm')
            ->doesntExpectOutputToContain('Private Driver Sam')
            ->doesntExpectOutputToContain('Typed Name Only')
            ->doesntExpectOutputToContain('Private Customer Name')
            ->doesntExpectOutputToContain('Private Address 55')
            ->assertSuccessful();
    }

    public function test_it_totals_the_driver_payments_and_commissions_pages(): void
    {
        $this->trip('50011', '2026-12-01 09:00:00', ['driver_id' => $this->driver->id, 'driver' => 'Private Driver Sam', 'driver_payment' => 30.0]);
        $this->trip('50012', '2026-12-02 09:00:00', ['driver_id' => $this->driver->id, 'driver' => 'Private Driver Sam', 'driver_payment' => 20.0]);
        // Given to a commission driver, and nobody typed what he is paid.
        $this->trip('50013', '2026-12-03 09:00:00', ['driver_id' => $this->driver->id, 'driver' => 'Private Driver Sam']);
        // Not driven yet: booked ahead, not owed.
        $this->trip('50014', '2026-12-20 09:00:00', ['driver_id' => $this->driver->id, 'driver' => 'Private Driver Sam', 'driver_payment' => 12.0]);

        LimoDriverPayment::query()->create(['driver_id' => $this->driver->id, 'amount' => 20, 'paid_on' => '2026-12-05']);

        $agent = LimoAgent::query()->create(['name' => 'Private Agent Noor']);
        $this->trip('50015', '2026-12-04 09:00:00', ['agent_id' => $agent->id, 'agent_commission' => 5.0]);
        $this->trip('50016', '2026-12-06 09:00:00', ['agent_id' => $agent->id]);
        $this->trip('50017', '2026-12-07 09:00:00', ['agent_id' => $agent->id, 'agent_commission' => 8.0, 'agent_paid_at' => '2026-12-08 12:00:00']);

        $this->artisan('limo:money-out-check')
            ->expectsOutputToContain('drivers on it: 1')
            ->expectsOutputToContain('earned so far: 50.000 BD | paid: 20.000 BD | owed now: 30.000 BD to 1 drivers | paid ahead: 0.000 BD')
            ->expectsOutputToContain('booked ahead (trips not driven yet): 12.000 BD')
            ->expectsOutputToContain('payments recorded: 1 (20.000 BD), the last on 5-Dec-2026 | cancelled: 0')
            ->expectsOutputToContain('trips given to a commission driver with NO amount: 1')
            ->expectsOutputToContain('a commission typed with no driver linked (never reaches this page): 0 trips, 0.000 BD')
            ->expectsOutputToContain('trips with a person named: 3 | of them with NO amount: 1')
            ->expectsOutputToContain('owed now: 5.000 BD on 1 trips')
            ->expectsOutputToContain('marked paid: 1 trips, 8.000 BD, the last on 8-Dec-2026')
            ->doesntExpectOutputToContain('Private Agent Noor')
            ->doesntExpectOutputToContain('Private Driver Sam')
            ->assertSuccessful();
    }

    public function test_it_totals_petty_cash_and_expenses_by_type_for_eight_weeks(): void
    {
        DB::table('limo_petty_topups')->insert([
            ['date' => '2026-12-07', 'amount' => 800, 'created_at' => now(), 'updated_at' => now()],
            // Before the eight weeks: left out.
            ['date' => '2026-10-01', 'amount' => 999, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $advance = DB::table('limo_petty_advances')->insertGetId([
            'reference' => 'PC/T1', 'driver_id' => $this->driver->id, 'date' => '2026-12-08', 'amount' => 100, 'status' => 'issued',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('limo_petty_lines')->insert([
            ['advance_id' => $advance, 'date' => '2026-12-08', 'category' => 'Fuel', 'amount' => 30, 'created_at' => now(), 'updated_at' => now()],
            ['advance_id' => $advance, 'date' => '2026-12-09', 'category' => 'Fuel', 'amount' => 20.5, 'created_at' => now(), 'updated_at' => now()],
            ['advance_id' => $advance, 'date' => '2026-12-09', 'category' => 'Parking', 'amount' => 4, 'created_at' => now(), 'updated_at' => now()],
            ['advance_id' => $advance, 'date' => '2026-11-30', 'category' => 'Tolls', 'amount' => 6, 'created_at' => now(), 'updated_at' => now()],
        ]);

        LimoExpense::query()->create(['date' => '2026-12-08', 'category' => 'fuel', 'payee' => 'Private Station', 'net_amount' => 50]);
        LimoExpense::query()->create(['date' => '2026-12-09', 'category' => 'rent', 'payee' => 'Private Landlord', 'net_amount' => 400]);
        LimoExpense::query()->create(['date' => '2026-09-01', 'category' => 'rent', 'payee' => 'Private Landlord', 'net_amount' => 400]);

        $this->artisan('limo:money-out-check')
            ->expectsOutputToContain('E. Petty cash, the last 8 weeks (a week starts on Sunday)')
            ->expectsOutputToContain('week of 25-Oct: put into the float 0.000 BD | given to drivers 0.000 BD | bills handed back 0.000 BD')
            ->expectsOutputToContain('week of 29-Nov: put into the float 0.000 BD | given to drivers 0.000 BD | bills handed back 6.000 BD')
            ->expectsOutputToContain('week of 6-Dec: put into the float 800.000 BD | given to drivers 100.000 BD | bills handed back 54.500 BD')
            ->expectsOutputToContain('all 8 weeks: put into the float 800.000 BD | given to drivers 100.000 BD | bills handed back 60.500 BD')
            ->expectsOutputToContain('Fuel: 50.500 BD (2 bills)')
            ->expectsOutputToContain('Tolls: 6.000 BD (1 bills)')
            ->expectsOutputToContain('Parking: 4.000 BD (1 bills)')
            ->expectsOutputToContain('all of them: 450.000 BD on 2 bills')
            ->expectsOutputToContain('rent: 400.000 BD (1 bills)')
            ->expectsOutputToContain('fuel: 50.000 BD (1 bills)')
            ->doesntExpectOutputToContain('Private Station')
            ->doesntExpectOutputToContain('Private Landlord')
            ->assertSuccessful();
    }

    public function test_it_tells_a_real_missing_amount_from_a_driver_marked_by_mistake(): void
    {
        // Sam is paid by the trip: two of his three trips have an amount.
        $this->trip('50041', '2026-12-01 09:00:00', ['driver_id' => $this->driver->id, 'driver_payment' => 30.0]);
        $this->trip('50042', '2026-12-02 09:00:00', ['driver_id' => $this->driver->id, 'driver_payment' => 20.0]);
        $this->trip('50043', '2026-12-03 09:00:00', ['driver_id' => $this->driver->id]);

        // Omar carries the same mark, but one trip in four has an amount.
        $omar = LimoDriver::query()->create(['name' => 'Private Driver Omar', 'pay_type' => LimoDriver::PAY_TYPE_COMMISSION, 'commission_amount' => 5]);
        $this->trip('50044', '2026-12-01 10:00:00', ['driver_id' => $omar->id, 'driver_payment' => 5.0]);
        $this->trip('50045', '2026-12-02 10:00:00', ['driver_id' => $omar->id]);
        $this->trip('50046', '2026-12-03 10:00:00', ['driver_id' => $omar->id]);
        $this->trip('50047', '2026-12-04 10:00:00', ['driver_id' => $omar->id]);

        // Zed carries it with no amount on any trip; Idle has no trip at all.
        $zed = LimoDriver::query()->create(['name' => 'Private Driver Zed', 'pay_type' => LimoDriver::PAY_TYPE_COMMISSION]);
        $this->trip('50048', '2026-12-05 10:00:00', ['driver_id' => $zed->id]);
        $this->trip('50049', '2026-12-06 10:00:00', ['driver_id' => $zed->id]);
        LimoDriver::query()->create(['name' => 'Private Driver Idle', 'pay_type' => LimoDriver::PAY_TYPE_COMMISSION]);

        // On salary: never counted.
        $salaried = LimoDriver::query()->create(['name' => 'Private Driver Paid Monthly']);
        $this->trip('50050', '2026-12-07 10:00:00', ['driver_id' => $salaried->id]);

        $this->artisan('limo:money-out-check')
            ->expectsOutputToContain('trips given to a commission driver with NO amount: 6')
            ->expectsOutputToContain('of those: 1 trips on 1 drivers with an amount on at least half their trips | 5 trips on 2 drivers with an amount on fewer than half')
            ->expectsOutputToContain('drivers marked as paid by the trip: 4 | with trips since the start: 3 | of them with no amount on any trip: 1')
            ->doesntExpectOutputToContain('Private Driver')
            ->assertSuccessful();
    }

    public function test_it_reads_petty_cash_the_way_its_page_adds_it_up(): void
    {
        $omar = LimoDriver::query()->create(['name' => 'Private Driver Omar']);
        $stamp = ['created_at' => now(), 'updated_at' => now()];

        DB::table('limo_petty_topups')->insert([
            ['date' => '2026-11-03', 'amount' => 1000] + $stamp,
            ['date' => '2026-12-07', 'amount' => 500] + $stamp,
        ]);
        $open = DB::table('limo_petty_advances')->insertGetId(['reference' => 'PC/T1', 'driver_id' => $this->driver->id, 'date' => '2026-11-05', 'amount' => 300, 'status' => 'issued'] + $stamp);
        $cleared = DB::table('limo_petty_advances')->insertGetId(['reference' => 'PC/T2', 'driver_id' => $omar->id, 'date' => '2026-12-01', 'amount' => 50, 'status' => 'cleared', 'shortfall' => 0, 'excess' => 30] + $stamp);
        DB::table('limo_petty_lines')->insert([
            ['advance_id' => $open, 'date' => '2026-11-06', 'category' => 'Fuel', 'amount' => 120] + $stamp,
            // More bills than cash: we owe this driver 30.
            ['advance_id' => $cleared, 'date' => '2026-12-02', 'category' => 'Fuel', 'amount' => 80] + $stamp,
        ]);
        DB::table('limo_petty_moves')->insert([
            ['driver_id' => $this->driver->id, 'kind' => 'returned', 'date' => '2026-11-20', 'amount' => 20, 'voided_at' => null] + $stamp,
            ['driver_id' => $this->driver->id, 'kind' => 'written_off', 'date' => '2026-11-21', 'amount' => 10, 'voided_at' => null] + $stamp,
            // Taken back: counts nowhere.
            ['driver_id' => $this->driver->id, 'kind' => 'returned', 'date' => '2026-11-22', 'amount' => 77, 'voided_at' => '2026-11-23 09:00:00'] + $stamp,
        ]);
        // A bill under the driver's name that nobody has put on his cash, or kept off it.
        LimoExpense::query()->create(['date' => '2026-11-10', 'category' => 'fuel', 'payee' => 'Private Station', 'net_amount' => 40, 'driver_id' => $this->driver->id]);

        $this->artisan('limo:money-out-check')
            ->expectsOutputToContain('G. Petty cash as its page adds it up today (all dates)')
            // 1,500 in, 350 given, 20 handed back.
            ->expectsOutputToContain('office cash: 1,170.000 BD')
            // 300 given, 120 bills, 20 back, 10 not collected.
            ->expectsOutputToContain('drivers hold now: 150.000 BD in 1 drivers | of them over 100.000 BD: 1 drivers holding 150.000 BD | the most one driver holds: 150.000 BD')
            ->expectsOutputToContain('we owe drivers: 30.000 BD to 1 drivers')
            ->expectsOutputToContain('put into the float: 1,500.000 BD in 2 top-ups, the first on 3-Nov-2026')
            ->expectsOutputToContain('given to drivers: 350.000 BD in 2 lots, the first on 5-Nov-2026')
            ->expectsOutputToContain('bills: 200.000 BD on 2 bills | cash handed back: 20.000 BD | not collected: 10.000 BD')
            ->expectsOutputToContain('cash given and not settled yet: 1 lots, 300.000 BD, the oldest from 5-Nov-2026')
            ->expectsOutputToContain("drivers' bills waiting for a decision (on nobody's cash yet): 1 bills, 40.000 BD")
            ->expectsOutputToContain('settled one by one before the running account (history only): short 0.000 BD | over 30.000 BD')
            ->expectsOutputToContain('driver accounts closed: 0')
            ->doesntExpectOutputToContain('Private Driver')
            ->doesntExpectOutputToContain('Private Station')
            ->assertSuccessful();
    }

    public function test_it_totals_money_received_by_week_the_way_the_daily_summary_does(): void
    {
        $stamp = ['created_at' => now(), 'updated_at' => now()];

        DB::table('limo_receipts')->insert([
            ['date' => '2026-12-07', 'amount' => 100, 'method' => 'cash', 'confirmed_at' => '2026-12-08 10:00:00'] + $stamp,
            ['date' => '2026-12-08', 'amount' => 250, 'method' => 'transfer', 'confirmed_at' => null] + $stamp,
            ['date' => '2026-11-30', 'amount' => 40, 'method' => 'benefit', 'confirmed_at' => '2026-12-01 10:00:00'] + $stamp,
            // Before the eight weeks: in no week, but still waiting to be confirmed.
            ['date' => '2026-09-01', 'amount' => 999, 'method' => 'cash', 'confirmed_at' => null] + $stamp,
        ]);

        DB::table('rental_receipts')->insert([
            // The order already showed 40 of this 70 received: 30 is new money.
            ['date' => '2026-12-09', 'amount' => 70, 'new_money' => 30, 'method' => 'cash'] + $stamp,
            // An older receipt, from before that rule: its amount counts.
            ['date' => '2026-12-09', 'amount' => 20, 'new_money' => null, 'method' => 'cash'] + $stamp,
        ]);
        $order = DB::table('rental_orders')->insertGetId(['reference' => 'RO/T1', 'state' => 'active', 'start_date' => '2026-12-09'] + $stamp);
        DB::table('rental_order_payments')->insert([
            ['order_id' => $order, 'date' => '2026-12-10', 'amount' => 60, 'kind' => 'payment'] + $stamp,
            ['order_id' => $order, 'date' => '2026-12-10', 'amount' => -10, 'kind' => 'correction'] + $stamp,
            // Coupon credit and the line a receipt writes are not money in.
            ['order_id' => $order, 'date' => '2026-12-10', 'amount' => 500, 'kind' => 'credit'] + $stamp,
            ['order_id' => $order, 'date' => '2026-12-10', 'amount' => 30, 'kind' => 'receipt'] + $stamp,
        ]);

        $this->artisan('limo:money-out-check')
            ->expectsOutputToContain('H. Money received, the last 8 weeks, as the Daily Summary counts it')
            ->expectsOutputToContain('week of 29-Nov: limousine 40.000 BD (confirmed 40.000 BD, in cash 0.000 BD) | Rent A Car 0.000 BD')
            ->expectsOutputToContain('week of 6-Dec: limousine 350.000 BD (confirmed 100.000 BD, in cash 100.000 BD) | Rent A Car 100.000 BD')
            ->expectsOutputToContain('all 8 weeks: limousine 390.000 BD (confirmed 140.000 BD, in cash 100.000 BD) | Rent A Car 100.000 BD')
            ->expectsOutputToContain('transfer: 250.000 BD (1 receipts)')
            ->expectsOutputToContain('cash: 100.000 BD (1 receipts)')
            ->expectsOutputToContain('benefit: 40.000 BD (1 receipts)')
            ->expectsOutputToContain('limousine receipts not confirmed yet (all dates): 2, 1,249.000 BD, the oldest from 1-Sep-2026')
            ->assertSuccessful();
    }

    public function test_it_says_whether_the_bills_that_come_back_and_salaries_are_in_the_system(): void
    {
        $stamp = ['created_at' => now(), 'updated_at' => now()];

        $rent = DB::table('expenses')->insertGetId(['name' => 'Private Office Rent', 'category' => 'rent', 'amount' => 500, 'due_day' => 1, 'active' => true] + $stamp);
        DB::table('expenses')->insert(['name' => 'Private Old Bill', 'category' => 'other', 'amount' => 80, 'active' => false] + $stamp);
        DB::table('expense_payments')->insert([
            ['expense_id' => $rent, 'name' => 'Private Office Rent', 'period' => '2026-12', 'amount' => 500, 'paid_on' => '2026-12-01'] + $stamp,
            ['expense_id' => $rent, 'name' => 'Private Office Rent', 'period' => '2026-10', 'amount' => 480, 'paid_on' => '2026-10-02'] + $stamp,
            // Older than the three months looked at.
            ['expense_id' => $rent, 'name' => 'Private Office Rent', 'period' => '2026-08', 'amount' => 999, 'paid_on' => '2026-08-02'] + $stamp,
        ]);

        $clerk = DB::table('employees')->insertGetId(['name' => 'Private Clerk Lina', 'basic_salary' => 300, 'active' => true] + $stamp);
        DB::table('employees')->insert(['name' => 'Private Clerk Gone', 'basic_salary' => 200, 'active' => false] + $stamp);
        DB::table('payslips')->insert(['employee_id' => $clerk, 'period' => '2026-11', 'net' => 310] + $stamp);

        $this->artisan('limo:money-out-check')
            ->expectsOutputToContain('I. Bills that come back and salaries, on the Profit & Expenses and Payroll pages')
            ->expectsOutputToContain('bills set up: 2 (1 in use), 500.000 BD a month when all are paid')
            ->expectsOutputToContain('marked paid for 2026-10 to 2026-12: 2 times, 980.000 BD')
            ->expectsOutputToContain('staff on Payroll: 2 (1 in use), basic salaries 300.000 BD a month')
            ->expectsOutputToContain('salary slips for 2026-10 to 2026-12: 1, 310.000 BD')
            ->doesntExpectOutputToContain('Private Office Rent')
            ->doesntExpectOutputToContain('Private Clerk')
            ->assertSuccessful();
    }

    public function test_it_totals_rented_in_cars_and_deposits_held_in_rent_a_car(): void
    {
        $stamp = ['created_at' => now(), 'updated_at' => now()];

        DB::table('rental_orders')->insert([
            // A car rented in, already out.
            ['reference' => 'RO/1', 'state' => 'active', 'start_date' => '2026-12-01', 'outside_cost' => 120, 'deposit' => 0, 'deposit_status' => 'held', 'returned_at' => null] + $stamp,
            // One not picked up yet.
            ['reference' => 'RO/2', 'state' => 'draft', 'start_date' => '2026-12-20', 'outside_cost' => 80, 'deposit' => 0, 'deposit_status' => 'held', 'returned_at' => null] + $stamp,
            // Cancelled, and one from before the day trips count from.
            ['reference' => 'RO/3', 'state' => 'cancelled', 'start_date' => '2026-12-02', 'outside_cost' => 999, 'deposit' => 0, 'deposit_status' => 'held', 'returned_at' => null] + $stamp,
            ['reference' => 'RO/4', 'state' => 'closed', 'start_date' => '2026-10-01', 'outside_cost' => 50, 'deposit' => 0, 'deposit_status' => 'held', 'returned_at' => null] + $stamp,
            // Deposits: back more than 14 days ago, back last week, still out.
            ['reference' => 'RO/5', 'state' => 'closed', 'start_date' => '2026-11-10', 'outside_cost' => 0, 'deposit' => 100, 'deposit_status' => 'held', 'returned_at' => '2026-11-20 10:00:00'] + $stamp,
            ['reference' => 'RO/6', 'state' => 'closed', 'start_date' => '2026-12-01', 'outside_cost' => 0, 'deposit' => 60, 'deposit_status' => 'held', 'returned_at' => '2026-12-10 10:00:00'] + $stamp,
            ['reference' => 'RO/7', 'state' => 'active', 'start_date' => '2026-12-05', 'outside_cost' => 0, 'deposit' => 40, 'deposit_status' => 'held', 'returned_at' => null] + $stamp,
            // Never went out, and one already given back.
            ['reference' => 'RO/8', 'state' => 'draft', 'start_date' => '2026-12-22', 'outside_cost' => 0, 'deposit' => 70, 'deposit_status' => 'held', 'returned_at' => null] + $stamp,
            ['reference' => 'RO/9', 'state' => 'closed', 'start_date' => '2026-11-12', 'outside_cost' => 0, 'deposit' => 30, 'deposit_status' => 'refunded', 'returned_at' => '2026-11-18 10:00:00'] + $stamp,
        ]);

        $this->artisan('limo:money-out-check')
            ->expectsOutputToContain('J. Rent A Car')
            ->expectsOutputToContain('cars rented in from another company, pick-up from 1-Nov-2026: 2 orders, their cost 200.000 BD | already out or back: 1 orders, 120.000 BD | still ahead: 1 orders, 80.000 BD')
            ->expectsOutputToContain('deposits we hold to give back: 3 orders, 200.000 BD | of them already due back: 1 orders, 100.000 BD')
            ->assertSuccessful();
    }

    public function test_it_reads_vat_for_this_period_and_the_one_before(): void
    {
        // 100 before VAT and 10 of VAT, on a trip inside the running quarter.
        $this->trip('50061', '2026-12-01 09:00:00', ['net_amount' => 110, 'vat' => 10]);

        $this->artisan('limo:money-out-check')
            ->expectsOutputToContain('K. VAT, as the VAT return page adds it up')
            ->expectsOutputToContain('this period, so far (1-Oct-2026 to 31-Dec-2026): on sales 10.000 BD | on bills 0.000 BD | VAT due 10.000 BD, due 31-Jan-2027')
            ->expectsOutputToContain('the period before (1-Jul-2026 to 30-Sep-2026): on sales 0.000 BD | on bills 0.000 BD | VAT due 0.000 BD, was due 31-Oct-2026')
            ->expectsOutputToContain('points that page lists for the accountant to check, this period: 0')
            ->assertSuccessful();
    }

    public function test_it_ages_the_limousine_invoices_not_fully_paid(): void
    {
        $stamp = ['created_at' => now(), 'updated_at' => now()];

        DB::table('limo_invoices')->insert([
            ['reference' => 'INV/1', 'issue_date' => '2026-12-01', 'total' => 100, 'amount_paid' => 30, 'status' => 'partial'] + $stamp,
            ['reference' => 'INV/2', 'issue_date' => '2026-10-20', 'total' => 50, 'amount_paid' => 0, 'status' => 'unpaid'] + $stamp,
            ['reference' => 'INV/3', 'issue_date' => '2026-06-01', 'total' => 200, 'amount_paid' => 0, 'status' => 'unpaid'] + $stamp,
            ['reference' => 'INV/4', 'issue_date' => null, 'total' => 20, 'amount_paid' => 5, 'status' => 'partial'] + $stamp,
            // Paid in full: not counted.
            ['reference' => 'INV/5', 'issue_date' => '2026-12-02', 'total' => 500, 'amount_paid' => 500, 'status' => 'paid'] + $stamp,
        ]);

        $this->artisan('limo:money-out-check')
            ->expectsOutputToContain('L. Limousine invoices not fully paid (the "Outstanding" on the Reports page, all dates)')
            ->expectsOutputToContain('all of them: 335.000 BD on 4 invoices')
            ->expectsOutputToContain('issued in the last 30 days: 70.000 BD (1) | 31 to 90 days ago: 50.000 BD (1) | more than 90 days ago: 200.000 BD (1) | no date: 15.000 BD (1)')
            ->assertSuccessful();
    }

    public function test_it_changes_nothing(): void
    {
        $this->trip('50021', '2026-12-01 09:00:00', $this->otherCompany('Secret Limo Co', 40.0) + ['driver_id' => $this->driver->id, 'driver' => 'Private Driver Sam', 'driver_payment' => 25.0]);
        LimoExpense::query()->create(['date' => '2026-12-08', 'category' => 'fuel', 'net_amount' => 50, 'driver_id' => $this->driver->id]);
        DB::table('limo_petty_topups')->insert(['date' => '2026-12-07', 'amount' => 800, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('limo_petty_advances')->insert(['reference' => 'PC/T9', 'driver_id' => $this->driver->id, 'date' => '2026-12-08', 'amount' => 100, 'status' => 'issued', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('limo_receipts')->insert(['date' => '2026-12-07', 'amount' => 100, 'method' => 'cash', 'created_at' => now(), 'updated_at' => now()]);

        // The list of databases records Main the first time it is read (a
        // fresh install only; on a running system it is there already).
        app(WorkspaceManager::class)->all();

        DB::enableQueryLog();
        $this->artisan('limo:money-out-check')->assertSuccessful();
        $writes = array_filter(
            array_column(DB::getQueryLog(), 'query'),
            static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete|replace|alter|drop|create)\b/i', $sql) === 1,
        );
        DB::disableQueryLog();

        $this->assertSame([], array_values($writes), 'The check must only read.');
    }
}
