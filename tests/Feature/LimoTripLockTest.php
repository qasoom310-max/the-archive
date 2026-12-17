<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoTripRun;
use Modules\Limousine\Services\TripCrew;
use Modules\Limousine\Support\TripLock;
use Tests\TestCase;

/**
 * Closed trips (completed more than two days ago) and cancelled trips are
 * locked: staff keep comments and payments, never the job's terms; the owner
 * and the Accountant may correct with a logged reason. An ACTIVE trip is open
 * (the owner's call, 2026-12-17): it turns active as soon as it has a driver,
 * often a day before it runs.
 */
final class LimoTripLockTest extends TestCase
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

        $this->booking = LimoBooking::query()->create([
            'customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co'])->id,
            'fare' => 30, 'pax_name' => 'Mr Demo', 'status' => LimoBooking::STATUS_COMPLETED,
            'requested_by' => 'Customer', 'prepared_by' => 'Office',
        ]);
        $this->leg = $this->booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_COMPLETED,
            'from_location' => 'Hotel', 'to_location' => 'Airport', 'start_at' => now()->subDay(), 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'estimated_hours' => 1, 'vehicle_details' => 'Sedan',
        ]);
    }

    private function staff(): User
    {
        return User::factory()->create(['name' => 'Staff']);
    }

    public function test_staff_cannot_change_a_completed_trip_but_can_write_comments(): void
    {
        $this->actingAs($this->staff());

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertSeeHtml('data-booking-locked')
            ->assertSeeHtml('data-leg-locked')
            ->set('pax_name', 'Someone Else')
            ->call('save')
            ->assertHasErrors('correctionReason');
        $this->assertSame('Mr Demo', $this->booking->fresh()?->pax_name);

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->set('legs.0.from_location', 'Elsewhere')
            ->call('save')
            ->assertHasErrors('correctionReason');
        $this->assertSame('Hotel', $this->leg->fresh()?->from_location);

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->set('notes', 'Customer asked for a receipt copy')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('Customer asked for a receipt copy', $this->booking->fresh()?->notes);
    }

    public function test_the_accountant_corrects_with_a_reason_that_is_logged(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Huda', 'is_accountant' => true]));

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertSeeHtml('data-correction-reason')
            ->set('pax_name', 'Mrs Demo')
            ->call('save')->assertHasErrors('correctionReason')
            ->set('correctionReason', 'Wrong passenger name on the invoice')
            ->call('save')->assertHasNoErrors();

        $this->assertSame('Mrs Demo', $this->booking->fresh()?->pax_name);
        $this->assertDatabaseHas('activity_logs', ['action' => 'booking_corrected']);
    }

    public function test_staff_cannot_cancel_or_reassign_a_completed_trip(): void
    {
        $this->actingAs($this->staff());

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])->call('cancelBooking');
        $this->assertSame(LimoLeg::STATUS_COMPLETED, $this->leg->fresh()?->status);

        $driver = LimoDriver::query()->create(['name' => 'Sam']);
        $result = app(TripCrew::class)->assign($this->leg->fresh() ?? $this->leg, null, (int) $driver->id);
        $this->assertNotSame([], $result['errors']);
        $this->assertNull($this->leg->fresh()?->driver_id);
    }

    public function test_an_upcoming_trip_stays_editable(): void
    {
        $this->leg->forceFill(['status' => LimoLeg::STATUS_CONFIRMED, 'start_at' => now()->addDay()])->save();
        $this->booking->forceFill(['status' => LimoBooking::STATUS_CONFIRMED])->save();
        $this->actingAs($this->staff());

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertDontSeeHtml('data-booking-locked')
            ->set('pax_name', 'Someone Else')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('Someone Else', $this->booking->fresh()?->pax_name);
    }

    public function test_an_active_trip_stays_editable_for_staff(): void
    {
        // Given a driver the day before: active, but its time has not come.
        $this->leg->forceFill(['status' => LimoLeg::STATUS_ACTIVE, 'start_at' => now()->addDay()])->save();
        $this->booking->forceFill(['status' => LimoBooking::STATUS_ACTIVE])->save();
        $this->actingAs($this->staff());

        $this->assertNull(TripLock::of($this->leg->fresh()));
        $this->assertFalse(TripLock::bookingHasLock($this->booking));

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertDontSeeHtml('data-booking-locked')
            ->assertDontSeeHtml('data-leg-locked')
            ->set('pax_name', 'Someone Else')
            ->set('legs.0.to_location', 'Seef Mall')
            ->set('legs.0.rate', '45')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Someone Else', $this->booking->fresh()?->pax_name);
        $leg = $this->leg->fresh();
        $this->assertSame('Seef Mall', $leg?->to_location);
        $this->assertEqualsWithDelta(45.0, (float) $leg?->rate, 0.001);
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg?->status);
    }

    public function test_a_trip_the_driver_is_on_stays_editable_too(): void
    {
        // A chauffeur job runs for days: still active, still open.
        $this->leg->forceFill(['status' => LimoLeg::STATUS_ACTIVE, 'start_at' => now()->subHours(3)])->save();
        $this->booking->forceFill(['status' => LimoBooking::STATUS_ACTIVE])->save();
        LimoTripRun::query()->create(['leg_id' => $this->leg->id, 'driver_id' => 1, 'started_at' => now()->subHours(3)]);
        $this->actingAs($this->staff());

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertDontSeeHtml('data-booking-locked')
            ->set('legs.0.to_location', 'Riffa')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('Riffa', $this->leg->fresh()?->to_location);
    }

    public function test_staff_cannot_cancel_a_booking_whose_driver_has_started(): void
    {
        $this->leg->forceFill(['status' => LimoLeg::STATUS_ACTIVE, 'start_at' => now()->addDay()])->save();
        $this->booking->forceFill(['status' => LimoBooking::STATUS_ACTIVE])->save();

        // Only given a driver: not on the road, so not held for the owner.
        $this->assertFalse(TripLock::running($this->leg->fresh()));
        $this->assertFalse(TripLock::bookingHasActive($this->booking));

        LimoTripRun::query()->create(['leg_id' => $this->leg->id, 'driver_id' => 1, 'started_at' => now()]);
        $this->assertTrue(TripLock::running($this->leg->fresh()));
        $this->assertTrue(TripLock::bookingHasActive($this->booking));

        $this->actingAs($this->staff());
        Livewire::test(BookingForm::class, ['id' => $this->booking->id])->call('cancelBooking');
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $this->leg->fresh()?->status);

        Livewire::test(Bookings::class)->call('openCancel', $this->leg->id)->set('cancelReason', 'Customer changed plans')->call('confirmCancel');
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $this->leg->fresh()?->status);
    }
}
