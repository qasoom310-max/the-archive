<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Tenancy\WorkspaceManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Console\UnlinkedDrivers;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Tests\TestCase;

/**
 * limo:unlinked-drivers counts the trips whose driver is only a typed name.
 *
 * Such a trip looks crewed and still copies the full message with no links,
 * because there is no driver from the register to make links for. The command
 * says how many there are and lists the ones still to be done, so somebody
 * can assign their drivers. It only reads.
 */
final class LimoUnlinkedDriversTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-13 10:00:00');
        app(ModuleManager::class)->install('limousine');
        // A module's commands register at boot, before this test installed it.
        $this->app->make(Kernel::class)->registerCommand(new UnlinkedDrivers());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function trip(string $reference, string $startAt, string $status, ?string $typedDriver, ?int $driverId = null): LimoLeg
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
        $leg->forceFill(['status' => $status, 'driver' => $typedDriver, 'driver_id' => $driverId])->saveQuietly();

        return $leg;
    }

    public function test_it_counts_typed_name_drivers_and_lists_the_trips_still_to_be_done(): void
    {
        $driver = new LimoDriver();
        $driver->forceFill(['name' => 'Linked Driver', 'active' => true])->save();

        $this->trip('40001', '2026-12-14 09:00:00', LimoLeg::STATUS_CONFIRMED, 'Typed Ahmed');            // to be done
        $this->trip('40002', '2026-12-13 18:00:00', LimoLeg::STATUS_ACTIVE, 'Typed Yousif');              // to be done, later today
        $this->trip('40003', '2026-12-01 09:00:00', LimoLeg::STATUS_COMPLETED, 'Typed Old');              // done
        $this->trip('40004', '2026-12-20 09:00:00', LimoLeg::STATUS_CANCELLED, 'Typed Cancelled');        // cancelled
        $this->trip('40005', '2026-12-12 09:00:00', LimoLeg::STATUS_CONFIRMED, 'Typed Yesterday');        // open, but its time has passed
        $this->trip('40006', '2026-12-15 09:00:00', LimoLeg::STATUS_CONFIRMED, 'Linked Driver', (int) $driver->id); // linked: not counted
        $this->trip('40007', '2026-12-15 10:00:00', LimoLeg::STATUS_CONFIRMED, null);                     // nobody: not counted
        $this->trip('40008', '2026-12-15 11:00:00', LimoLeg::STATUS_CONFIRMED, '   ');                    // blank: not counted

        $this->artisan('limo:unlinked-drivers')
            ->expectsOutputToContain('Trips with a typed driver name and no driver linked: 5')
            ->expectsOutputToContain('still to be done (not completed or cancelled, pick-up from now on): 2')
            ->expectsOutputToContain('past or closed: 3')
            ->expectsOutputToContain('40002 | 2026-12-13 18:00:00 | Typed Yousif')
            ->expectsOutputToContain('40001 | 2026-12-14 09:00:00 | Typed Ahmed')
            ->doesntExpectOutputToContain('Typed Old')
            ->doesntExpectOutputToContain('Typed Cancelled')
            ->doesntExpectOutputToContain('Typed Yesterday')
            ->doesntExpectOutputToContain('Linked Driver')
            // Nothing about the customer leaves the database.
            ->doesntExpectOutputToContain('Private Customer Name')
            ->doesntExpectOutputToContain('Private Address 55')
            ->assertSuccessful();
    }

    public function test_it_changes_nothing(): void
    {
        $this->trip('40001', '2026-12-14 09:00:00', LimoLeg::STATUS_CONFIRMED, 'Typed Ahmed');
        $before = DB::table('limo_legs')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();

        // The list of databases records Main the first time it is read (a
        // fresh install only; on a running system it is there already).
        app(WorkspaceManager::class)->all();

        DB::enableQueryLog();
        $this->artisan('limo:unlinked-drivers')->assertSuccessful();
        $writes = array_filter(
            array_column(DB::getQueryLog(), 'query'),
            static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete|replace|alter|drop|create)\b/i', $sql) === 1,
        );
        DB::disableQueryLog();

        $this->assertSame([], array_values($writes), 'The count must only read.');
        $this->assertSame($before, DB::table('limo_legs')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all());
    }

    public function test_a_database_with_none_says_so(): void
    {
        $this->trip('40007', '2026-12-15 10:00:00', LimoLeg::STATUS_CONFIRMED, null);

        $this->artisan('limo:unlinked-drivers')
            ->expectsOutputToContain('Trips with a typed driver name and no driver linked: 0')
            ->assertSuccessful();
    }
}
