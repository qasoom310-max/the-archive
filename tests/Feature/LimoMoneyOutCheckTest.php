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
 * pages hold, and petty cash and expenses by type. It only reads, and it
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

    public function test_it_changes_nothing(): void
    {
        $this->trip('50021', '2026-12-01 09:00:00', $this->otherCompany('Secret Limo Co', 40.0) + ['driver_id' => $this->driver->id, 'driver' => 'Private Driver Sam', 'driver_payment' => 25.0]);
        LimoExpense::query()->create(['date' => '2026-12-08', 'category' => 'fuel', 'net_amount' => 50]);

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
