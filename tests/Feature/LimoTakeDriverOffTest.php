<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoTripRun;
use Modules\Limousine\Services\TripCrew;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * A trip goes active the moment it gets a driver. When its time moves or the
 * plan changes, the office takes the car and driver off and the trip waits in
 * the queue with neither until they are named nearer the time.
 */
final class LimoTakeDriverOffTest extends TestCase
{
    use DatabaseMigrations;

    private LimoBooking $booking;

    private LimoLeg $leg;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
        $this->grantEveryone('limousine.booking');

        $driver = LimoDriver::query()->create(['name' => 'Sam']);
        $car = Vehicle::query()->create(['name' => 'GMC Yukon', 'plate_no' => '45213', 'active' => true]);
        $this->booking = LimoBooking::query()->create([
            'customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co'])->id,
            'fare' => 30, 'pax_name' => 'Mr Demo', 'status' => LimoBooking::STATUS_ACTIVE,
            'requested_by' => 'Customer', 'prepared_by' => 'Office',
        ]);
        $this->leg = $this->booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_ACTIVE,
            'from_location' => 'Airport', 'to_location' => 'Stadium', 'start_at' => '2026-12-12 18:00:00', 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'estimated_hours' => 1, 'vehicle_details' => 'Sedan',
            'driver_id' => $driver->id, 'driver' => 'Sam', 'car_id' => $car->id, 'vehicle' => 'GMC Yukon',
        ]);
        $this->leg->forceFill(['crew_notified_at' => now(), 'crew_notified_for' => ':' . $driver->id])->save();

        $this->actingAs(User::factory()->create(['name' => 'Staff']));
    }

    public function test_changing_the_time_can_take_the_driver_off(): void
    {
        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->call('openRetime', $this->leg->id)
            ->assertSeeHtml('data-retime-release')
            ->set('retimeStartAt', '2026-12-14T18:00')
            ->set('retimeReleaseDriver', true)
            ->call('saveRetime')
            ->assertHasNoErrors()
            ->assertRedirect(url('/app/limousine/booking/' . $this->booking->id));

        $leg = $this->leg->fresh();
        $this->assertSame('2026-12-14 18:00', $leg?->start_at?->format('Y-m-d H:i'));
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg?->status);
        $this->assertNull($leg?->driver_id);
        $this->assertNull($leg?->driver);
        $this->assertNull($leg?->car_id);
        $this->assertNull($leg?->vehicle);
        $this->assertNull($leg?->crew_notified_for);
        $this->assertSame(LimoBooking::STATUS_QUEUE, $this->booking->fresh()?->status);
        $this->assertDatabaseHas('activity_logs', ['subject' => 'Trip ' . $leg?->reference]);

        // Back in the queue, the trip is no longer locked: the page opens it for editing.
        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertDontSeeHtml('data-leg-locked');
    }

    public function test_the_driver_can_be_taken_off_without_moving_the_time(): void
    {
        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->call('openRetime', $this->leg->id)
            ->set('retimeReleaseDriver', true)
            ->call('saveRetime');

        $leg = $this->leg->fresh();
        $this->assertSame('2026-12-12 18:00', $leg?->start_at?->format('Y-m-d H:i'));
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg?->status);
        $this->assertNull($leg?->driver_id);
    }

    public function test_the_assign_dialog_takes_the_driver_off(): void
    {
        Livewire::test(Bookings::class)
            ->call('openAssign', $this->leg->id)
            ->assertSeeHtml('data-release-driver')
            ->call('releaseAssignedDriver')
            ->assertHasNoErrors()
            ->assertSet('assigningId', null);

        $leg = $this->leg->fresh();
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg?->status);
        $this->assertNull($leg?->driver_id);
        $this->assertNull($leg?->driver_payment);
        $this->assertNull($leg?->car_id);
    }

    public function test_another_companys_car_is_taken_off_too(): void
    {
        $this->leg->forceFill(['car_id' => null, 'vehicle' => 'Lexus, white, 99887', 'outside_company' => 'Gulf Cars', 'outside_cost' => 20])->save();

        $box = Livewire::test(Bookings::class)
            ->call('openAssign', $this->leg->id)
            ->call('releaseAssignedDriver')
            ->assertHasNoErrors()
            // The company and what we pay them go with the car, so it is
            // asked first, in the box (2026-12-19). Nothing has changed yet.
            ->assertSet('assignAskSwitch', 'release');
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $this->leg->fresh()?->status);
        $this->assertNotNull($this->leg->fresh()->outside_company);

        $box->call('confirmSwitch')->assertHasNoErrors();

        $leg = $this->leg->fresh();
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg?->status);
        $this->assertFalse((bool) $leg?->hasCar());
        $this->assertNull($leg?->outside_company);
        $this->assertNull($leg?->outside_cost);
    }

    public function test_a_trip_the_driver_has_started_stays_active(): void
    {
        LimoTripRun::query()->create(['leg_id' => $this->leg->id, 'driver_id' => $this->leg->driver_id, 'started_at' => Carbon::now()]);

        $result = app(TripCrew::class)->releaseDriver($this->leg->fresh() ?? $this->leg);

        $this->assertFalse($result['released'] ?? false);
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $this->leg->fresh()?->status);
    }

    public function test_swapping_to_another_driver_keeps_the_trip_active(): void
    {
        $other = LimoDriver::query()->create(['name' => 'Ali']);

        Livewire::test(Bookings::class)
            ->call('openAssign', $this->leg->id)
            ->set('assignDriver', (string) $other->id)
            ->call('saveAssign');

        $leg = $this->leg->fresh();
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg?->status);
        $this->assertSame($other->id, $leg?->driver_id);
    }
}
