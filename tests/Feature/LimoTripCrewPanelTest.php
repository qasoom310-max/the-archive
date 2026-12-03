<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\TripCrewPanel;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * The Car & driver box on the booking page, the held-back booking page and the
 * trip record: operations open trips from their task list and must see who
 * drives in which car, and assign, start and complete the trip right there
 * instead of going back to the Bookings list's 3-dot menu.
 */
final class LimoTripCrewPanelTest extends TestCase
{
    use DatabaseMigrations;

    private const ADDRESS = 'Secret Tower, Road 1234, Seef';

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
        // A module's routes load at boot, before this test installed it.
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
    }

    private function signIn(bool $tripDetailsLocked = false): User
    {
        $user = User::factory()->create(['is_admin' => true]);
        $user->forceFill(['trip_details_locked' => $tripDetailsLocked])->save();
        $this->actingAs($user);

        return $user;
    }

    private function trip(string $reference = '20501', string $status = LimoLeg::STATUS_CONFIRMED): LimoLeg
    {
        $customer = LimoCustomer::query()->create(['name' => 'Gulf Travel', 'phone' => '17000000']);
        $booking = LimoBooking::query()->create([
            'reference' => 'BK/' . $reference,
            'customer_id' => $customer->id,
            'pickup_at' => now()->addDay(),
            'status' => $status,
        ]);

        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $booking->id,
            'sequence' => 0,
            'reference' => $reference,
            'status' => $status,
            'start_at' => now()->addDay(),
            'from_location' => self::ADDRESS,
            'to_location' => 'Bahrain Airport',
            'rate' => 20, 'net_amount' => 20,
        ]);
        $leg->forceFill(['from_country' => 'BH', 'to_country' => 'BH'])->saveQuietly();

        return $leg->fresh() ?? $leg;
    }

    /** @return array{0: Vehicle, 1: LimoDriver} */
    private function carAndDriver(): array
    {
        $car = new Vehicle();
        $car->forceFill(['name' => 'GMC Yukon', 'color' => 'Black', 'plate_no' => '45213', 'status' => 'available'])->save();
        $driver = new LimoDriver();
        $driver->forceFill(['name' => 'Rashid', 'phone' => '+973 3311 2233', 'active' => true])->save();

        return [$car, $driver];
    }

    public function test_the_box_shows_the_car_and_the_drivers_name_and_phone(): void
    {
        $this->signIn();
        $leg = $this->trip();
        [$car, $driver] = $this->carAndDriver();
        $leg->forceFill(['car_id' => $car->id, 'driver_id' => $driver->id])->saveQuietly();

        Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id])
            ->assertSeeHtml('data-trip-crew-panel')
            ->assertSee('GMC Yukon (Black)')
            ->assertSee('45213')
            ->assertSee('Rashid')
            ->assertSeeHtml('href="tel:+973 3311 2233"')
            ->assertSeeHtml('https://wa.me/97333112233')
            ->assertSee('Change car & driver')
            ->assertSeeHtml('data-crew-next="active"');
    }

    public function test_a_trip_with_no_crew_says_so_and_offers_to_assign(): void
    {
        $this->signIn();
        $leg = $this->trip();

        Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id])
            ->assertSee('Not assigned')
            ->assertSeeHtml('data-crew-assign');
    }

    public function test_the_car_and_driver_are_assigned_from_the_box(): void
    {
        $this->signIn();
        $leg = $this->trip();
        [$car, $driver] = $this->carAndDriver();

        Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id])
            ->call('openAssign', $leg->id)
            ->assertSet('assigningId', $leg->id)
            ->set('assignCar', (string) $car->id)
            ->set('assignDriver', (string) $driver->id)
            ->call('saveAssign')
            ->assertHasNoErrors()
            ->assertSet('assigningId', null)
            ->assertNotSet('notice', '')
            ->assertDispatched('trip-crew-changed');

        $leg->refresh();
        $this->assertSame($car->id, $leg->car_id);
        $this->assertSame($driver->id, $leg->driver_id);
    }

    public function test_the_trip_is_started_and_completed_from_the_box(): void
    {
        $this->signIn();
        $leg = $this->trip();
        [$car, $driver] = $this->carAndDriver();
        $leg->forceFill(['car_id' => $car->id, 'driver_id' => $driver->id])->saveQuietly();

        $panel = Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id])
            ->call('advanceLeg', $leg->id, LimoLeg::STATUS_ACTIVE);
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg->fresh()?->status);

        $panel->assertSeeHtml('data-crew-next="completed"')
            ->call('advanceLeg', $leg->id, LimoLeg::STATUS_COMPLETED);
        $leg->refresh();
        $this->assertSame(LimoLeg::STATUS_COMPLETED, $leg->status);
        $this->assertSame(LimoBooking::STATUS_COMPLETED, LimoBooking::query()->find($leg->legable_id)?->status);
    }

    public function test_starting_a_trip_with_no_crew_opens_the_assign_dialog_first(): void
    {
        $this->signIn();
        $leg = $this->trip();

        Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id])
            ->call('advanceLeg', $leg->id, LimoLeg::STATUS_ACTIVE)
            ->assertSet('assigningId', $leg->id)
            ->assertSet('startAfterAssign', true);

        $this->assertSame(LimoLeg::STATUS_CONFIRMED, $leg->fresh()?->status);
    }

    public function test_the_box_cannot_act_on_a_trip_of_another_booking(): void
    {
        $this->signIn();
        $mine = $this->trip('20501');
        $other = $this->trip('20502');

        Livewire::test(TripCrewPanel::class, ['booking' => (int) $mine->legable_id])
            ->call('openAssign', $other->id)
            ->assertSet('assigningId', null)
            ->call('advanceLeg', $other->id, LimoLeg::STATUS_ACTIVE)
            ->assertSet('assigningId', null);

        $this->assertSame(LimoLeg::STATUS_CONFIRMED, $other->fresh()?->status);
    }

    public function test_the_unwrapped_actions_cannot_be_called_from_the_browser(): void
    {
        $this->signIn();
        $mine = $this->trip('20501');
        $other = $this->trip('20502');

        $this->expectException(\Throwable::class);
        Livewire::test(TripCrewPanel::class, ['booking' => (int) $mine->legable_id])
            ->call('advanceLegFor', $other->id, LimoLeg::STATUS_COMPLETED);
    }

    public function test_the_booking_page_carries_the_box(): void
    {
        $this->signIn();
        $leg = $this->trip();

        $this->get('/app/limousine/booking/' . $leg->legable_id)
            ->assertOk()
            ->assertSeeHtml('data-trip-crew-panel');
    }

    public function test_the_booking_page_follows_a_trip_moved_on_in_the_box(): void
    {
        $this->signIn();
        $leg = $this->trip();
        [$car, $driver] = $this->carAndDriver();
        $leg->forceFill(['car_id' => $car->id, 'driver_id' => $driver->id])->saveQuietly();

        $page = Livewire::test(BookingForm::class, ['id' => $leg->legable_id])
            ->assertSet('status', LimoBooking::STATUS_CONFIRMED);

        $leg->forceFill(['status' => LimoLeg::STATUS_ACTIVE])->save();
        LimoBooking::query()->find($leg->legable_id)?->syncStatusFromLegs();

        $page->dispatch('trip-crew-changed')
            ->assertSet('status', LimoBooking::STATUS_ACTIVE);
    }

    public function test_a_held_back_booking_is_assigned_in_place_and_then_opens(): void
    {
        $this->signIn(tripDetailsLocked: true);
        $leg = $this->trip();
        [$car, $driver] = $this->carAndDriver();

        Livewire::test(BookingForm::class, ['id' => $leg->legable_id])
            ->assertSet('crewLocked', true);
        $this->get('/app/limousine/booking/' . $leg->legable_id)
            ->assertOk()
            ->assertSeeHtml('data-booking-locked')
            ->assertSeeHtml('data-trip-crew-panel');

        Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id, 'held' => true])
            // Still held back: the box says only the country.
            ->assertDontSee(self::ADDRESS)
            ->assertSee('Bahrain')
            ->call('openAssign', $leg->id)
            ->set('assignCar', (string) $car->id)
            ->set('assignDriver', (string) $driver->id)
            ->call('saveAssign')
            ->assertHasNoErrors()
            ->assertRedirect('/app/limousine/booking/' . $leg->legable_id);
    }

    public function test_the_trip_record_shows_the_box_for_its_own_trip_only(): void
    {
        $this->signIn();
        $leg = $this->trip();
        $second = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $leg->legable_id,
            'sequence' => 1,
            'reference' => '20599',
            'status' => LimoLeg::STATUS_CONFIRMED,
            'start_at' => now()->addDays(2),
            'from_location' => 'Bahrain Airport',
            'rate' => 20, 'net_amount' => 20,
        ]);

        $this->get('/app/limousine/trip-record/' . $leg->id)
            ->assertOk()
            ->assertSeeHtml('data-trip-crew-panel');

        Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id, 'leg' => $leg->id])
            ->assertSee('20501')
            ->assertDontSee('20599')
            ->assertSeeHtml('data-crew-open-booking')
            ->call('openAssign', $second->id)
            ->assertSet('assigningId', null);
    }
}
