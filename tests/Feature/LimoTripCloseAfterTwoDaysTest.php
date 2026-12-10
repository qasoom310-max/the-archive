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
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Support\TripLock;
use Tests\TestCase;

/**
 * A completed trip closes two days after it was completed (the owner's rule,
 * 2026-12-10; one day before that): completed at 8 am on the 1st, closed
 * at 8 am on the 3rd.
 */
final class LimoTripCloseAfterTwoDaysTest extends TestCase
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
        Carbon::setTestNow(Carbon::parse('2026-12-01 08:00:00'));

        $this->booking = LimoBooking::query()->create([
            'customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co'])->id,
            'fare' => 30, 'pax_name' => 'Mr Demo', 'status' => LimoBooking::STATUS_ACTIVE,
            'requested_by' => 'Customer', 'prepared_by' => 'Office',
        ]);
        $this->leg = $this->booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_ACTIVE,
            'from_location' => 'Hotel', 'to_location' => 'Airport', 'start_at' => now()->subHours(2), 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'estimated_hours' => 1, 'vehicle_details' => 'Sedan',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_trip_completed_from_the_booking_page_stays_open_for_two_days(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Staff']));

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])->call('complete');

        $leg = $this->leg->fresh();
        $this->assertSame(LimoLeg::STATUS_COMPLETED, $leg?->status);
        $this->assertSame('2026-12-01 08:00:00', $leg?->completed_at?->format('Y-m-d H:i:s'));
        $this->assertNull(TripLock::of($leg));

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertDontSeeHtml('data-booking-locked')
            ->assertSeeHtml('data-trip-closing')
            ->assertSee('03-Dec-26 08:00')
            ->set('legs.0.to_location', 'Causeway')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('Causeway', $this->leg->fresh()?->to_location);

        // A day later (the old rule's closing time) it is still open, and a
        // minute before 8 am two days later too. At 8 am: closed.
        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00'));
        $this->assertNull(TripLock::of($this->leg->fresh() ?? $this->leg));
        $this->assertFalse(TripLock::bookingHasLock($this->booking));

        Carbon::setTestNow(Carbon::parse('2026-12-03 07:59:00'));
        $this->assertNull(TripLock::of($this->leg->fresh() ?? $this->leg));

        Carbon::setTestNow(Carbon::parse('2026-12-03 08:00:00'));
        $this->assertSame('full', TripLock::of($this->leg->fresh() ?? $this->leg));
        $this->assertTrue(TripLock::bookingHasLock($this->booking));

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertSeeHtml('data-booking-locked')
            ->assertDontSeeHtml('data-trip-closing')
            ->set('legs.0.to_location', 'Elsewhere')
            ->call('save')
            ->assertHasErrors('correctionReason');
        $this->assertSame('Causeway', $this->leg->fresh()?->to_location);
    }

    public function test_completing_one_trip_by_saving_it_records_the_time_and_leaving_completed_clears_it(): void
    {
        $this->leg->status = LimoLeg::STATUS_COMPLETED;
        $this->leg->save();
        $this->assertNotNull($this->leg->fresh()?->completed_at);
        $this->assertFalse(TripLock::bookingHasLock($this->booking));

        $this->leg->status = LimoLeg::STATUS_ACTIVE;
        $this->leg->save();
        $this->assertNull($this->leg->fresh()?->completed_at);
    }

    public function test_a_trip_completed_before_the_time_was_kept_stays_locked(): void
    {
        $this->leg->forceFill(['status' => LimoLeg::STATUS_COMPLETED])->saveQuietly();

        $this->assertNull($this->leg->fresh()?->completed_at);
        $this->assertSame('full', TripLock::of($this->leg->fresh() ?? $this->leg));
    }
}
