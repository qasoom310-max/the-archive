<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoTripRun;
use Tests\TestCase;

/**
 * A trip goes active (and locked) the moment it gets a driver, often the day
 * before it runs. Its date and time can still be changed on their own until
 * the driver presses Start trip.
 */
final class LimoTripRetimeTest extends TestCase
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
        $this->booking = LimoBooking::query()->create([
            'customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co'])->id,
            'fare' => 30, 'pax_name' => 'Mr Demo', 'status' => LimoBooking::STATUS_ACTIVE,
            'requested_by' => 'Customer', 'prepared_by' => 'Office',
        ]);
        $this->leg = $this->booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_ACTIVE,
            'from_location' => 'Airport', 'to_location' => 'Stadium', 'start_at' => '2026-11-29 08:40:00', 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'estimated_hours' => 1, 'vehicle_details' => 'Sedan',
            'driver_id' => $driver->id, 'driver' => 'Sam',
        ]);
        $this->leg->forceFill(['crew_notified_at' => now(), 'crew_notified_for' => '1:' . $driver->id])->save();

        $this->actingAs(User::factory()->create(['name' => 'Staff']));
    }

    public function test_staff_move_an_active_trip_to_another_day(): void
    {
        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertSeeHtml('data-retime-leg')
            ->call('openRetime', $this->leg->id)
            ->assertSet('retimeStartAt', '2026-11-29T08:40')
            ->assertSeeHtml('data-retime-dialog')
            ->set('retimeStartAt', '2026-11-30T08:40')
            ->call('saveRetime')
            ->assertHasNoErrors()
            ->assertSet('retimeLegId', null)
            ->assertSet('legs.0.start_at', '2026-11-30T08:40')
            // The page's copy follows, so saving the booking afterwards is not
            // read as a change to the locked trip.
            ->set('notes', 'Moved to tomorrow')
            ->call('save')
            ->assertHasNoErrors();

        $leg = $this->leg->fresh();
        $this->assertSame('2026-11-30 08:40', $leg?->start_at?->format('Y-m-d H:i'));
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg?->status);
        $this->assertNotNull($leg?->driver_id);
        $this->assertNull($leg?->crew_notified_for);
        $this->assertDatabaseHas('activity_logs', ['action' => 'updated', 'subject' => 'Booking ' . $this->booking->reference]);
    }

    public function test_only_the_time_changes_not_the_rest_of_the_trip(): void
    {
        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->set('legs.0.rate', '99')
            ->call('openRetime', $this->leg->id)
            ->set('retimeStartAt', '2026-11-30T09:00')
            ->call('saveRetime');

        $this->assertSame(30.0, (float) $this->leg->fresh()?->rate);
    }

    public function test_no_button_once_the_driver_has_started(): void
    {
        LimoTripRun::query()->create(['leg_id' => $this->leg->id, 'driver_id' => $this->leg->driver_id, 'started_at' => Carbon::now()]);

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertDontSeeHtml('data-retime-leg')
            ->call('openRetime', $this->leg->id)
            ->assertSet('retimeLegId', null);

        $this->assertSame('2026-11-29 08:40', $this->leg->fresh()?->start_at?->format('Y-m-d H:i'));
    }

    public function test_a_completed_trip_cannot_be_moved(): void
    {
        $this->leg->forceFill(['status' => LimoLeg::STATUS_COMPLETED])->save();

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertDontSeeHtml('data-retime-leg')
            ->call('openRetime', $this->leg->id)
            ->assertSet('retimeLegId', null);
    }

    public function test_a_trip_of_another_booking_cannot_be_moved_from_here(): void
    {
        $other = LimoBooking::query()->create(['customer_id' => $this->booking->customer_id, 'fare' => 10, 'requested_by' => 'Customer', 'prepared_by' => 'Office']);
        $otherLeg = $other->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_ACTIVE,
            'from_location' => 'A', 'to_location' => 'B', 'start_at' => '2026-11-29 10:00:00', 'days' => 1,
            'rate' => 10, 'rate_basis' => 'trip', 'net_amount' => 10,
        ]);

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->call('openRetime', $otherLeg->id)
            ->assertSet('retimeLegId', null);
    }
}
