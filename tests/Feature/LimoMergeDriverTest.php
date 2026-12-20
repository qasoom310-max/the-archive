<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Modules\Limousine\Console\MergeDriver;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Services\PettyCash;
use Tests\TestCase;

/**
 * One man entered twice in the drivers' register: `limo:merge-driver` puts
 * everything of the duplicate on the right driver and switches the duplicate
 * off. His petty cash then reads as one account.
 */
final class LimoMergeDriverTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private LimoDriver $right;

    private LimoDriver $duplicate;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
        // A module's commands register at boot, before this test installed it.
        $this->app->make(Kernel::class)->registerCommand(new MergeDriver());

        $this->owner = User::factory()->create(['name' => 'Owner O', 'is_admin' => true, 'is_super_admin' => true]);
        $this->right = LimoDriver::query()->create(['name' => 'Hasan Makhlooq', 'phone' => '39000001']);
        $this->duplicate = LimoDriver::query()->create(['name' => 'Hassan Makhlooq']);

        $petty = app(PettyCash::class);
        $petty->topUp(1000, '2026-10-01', null, 'Owner O');
        $petty->setLimit($this->right->id, 500, 'Owner O');
        $petty->setLimit($this->duplicate->id, 50, 'Owner O');
        $petty->issue($this->right, 371, '2026-10-07', null, 'Office');
        // On the duplicate: 20 of cash, and bills worth more than that.
        $cash = $petty->issue($this->duplicate, 20, '2026-10-04', null, 'Office');
        $this->assertNotNull($cash);
        $cash->lines()->create(['date' => '2026-10-05', 'category' => 'Fuel', 'amount' => 60]);

        LimoExpense::query()->create(['date' => '2026-10-06', 'category' => 'fuel', 'amount' => 12, 'driver_id' => $this->duplicate->id]);
        $booking = LimoBooking::query()->create(['fare' => 30, 'pax_name' => 'Helen']);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Airport', 'to_location' => 'Hotel',
            'start_at' => '2026-10-06 09:00:00', 'days' => 1, 'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30,
            'driver_id' => $this->duplicate->id,
        ]);
    }

    /** @param  array<string, mixed>  $more */
    private function run_(array $more = []): \Illuminate\Testing\PendingCommand
    {
        $command = $this->artisan('limo:merge-driver', ['--from' => (string) $this->duplicate->id, '--to' => (string) $this->right->id] + $more);
        $this->assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $command);

        return $command;
    }

    public function test_without_change_it_only_counts(): void
    {
        $this->run_()->expectsOutputToContain('Listed only. Nothing was changed.')->assertSuccessful();

        $this->assertSame(1, LimoLeg::query()->where('driver_id', $this->duplicate->id)->count());
        $this->assertTrue((bool) $this->duplicate->refresh()->active);
    }

    public function test_it_needs_someone_who_decided(): void
    {
        $this->run_(['--change' => true])->assertFailed();

        $this->assertSame(1, LimoPettyAdvance::query()->where('driver_id', $this->duplicate->id)->count());
    }

    public function test_everything_goes_to_the_right_driver_and_the_duplicate_is_switched_off(): void
    {
        $petty = app(PettyCash::class);
        $this->assertSame(371.0, $petty->driverAccount($this->right->id)['holds']);
        $this->assertSame(-40.0, $petty->driverAccount($this->duplicate->id)['holds']);
        $office = $petty->floatBalance();

        $this->run_(['--change' => true, '--said-by' => (string) $this->owner->id])->assertSuccessful();

        foreach ([LimoLeg::class, LimoExpense::class, LimoPettyAdvance::class] as $model) {
            $this->assertSame(0, $model::query()->where('driver_id', $this->duplicate->id)->count(), $model);
        }
        $this->assertSame(1, LimoLeg::query()->where('driver_id', $this->right->id)->count());
        $this->assertSame(2, LimoPettyAdvance::query()->where('driver_id', $this->right->id)->count());

        // One account: 371 + 20 given, 60 of bills.
        $this->assertSame(331.0, $petty->driverAccount($this->right->id)['holds']);
        $this->assertSame(0.0, $petty->driverAccount($this->duplicate->id)['holds']);
        $this->assertSame($office, $petty->floatBalance());
        // His own limit stays; the duplicate's is dropped.
        $this->assertSame(500.0, $petty->limitFor($this->right->id));
        $this->assertFalse((bool) $this->duplicate->refresh()->active);

        // A second run finds nothing left to move and breaks nothing.
        $this->run_(['--change' => true, '--said-by' => (string) $this->owner->id])->expectsOutputToContain('Records to move: 0')->assertSuccessful();
        $this->assertSame(331.0, $petty->driverAccount($this->right->id)['holds']);
    }

    public function test_the_same_driver_twice_is_refused(): void
    {
        $this->artisan('limo:merge-driver', ['--from' => (string) $this->right->id, '--to' => (string) $this->right->id, '--change' => true, '--said-by' => (string) $this->owner->id])
            ->assertFailed();
    }
}
