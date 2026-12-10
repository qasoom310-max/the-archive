<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Team\DutyCatalog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\TripAdditionsPanel;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExtra;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoTripAddition;
use Tests\TestCase;

/**
 * A trip that has ended locks a day later, so what the customer took after it
 * (a new leg, extra time, an extra) could not reach the bill. Operations add
 * it from the booking page; customer service marks it seen, for knowledge only.
 */
final class LimoTripAdditionsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
    }

    private function staff(string $name = 'Ali', bool $owner = false): User
    {
        $user = User::factory()->create(['name' => $name, 'is_admin' => true]);
        $user->forceFill(['is_super_admin' => $owner])->save();

        return $user;
    }

    /** A completed trip, ended $daysAgo days ago (locked after one), sold for 20 BD a car. */
    private function endedTrip(int $daysAgo = 2, ?float $final = null, int $cars = 1): LimoLeg
    {
        $customer = LimoCustomer::query()->create(['name' => 'Gulf Travel', 'phone' => '17000000', 'email' => 'desk@example.com']);
        $booking = LimoBooking::query()->create([
            'reference' => 'BK/T1',
            'customer_id' => $customer->id,
            'pickup_at' => now()->subDays($daysAgo),
            'status' => LimoBooking::STATUS_COMPLETED,
            'pax_name' => 'Guest', 'requested_by' => 'Office', 'prepared_by' => 'Ali', 'payment_method' => 'Cash',
            'num_cars' => $cars,
        ]);
        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $booking->id,
            'sequence' => 0,
            'reference' => '30001',
            'status' => LimoLeg::STATUS_COMPLETED,
            'service_type' => LimoLeg::TYPE_CHAUFFEUR,
            'start_at' => now()->subDays($daysAgo)->subHours(5),
            'from_location' => 'Seef Mall',
            'hours' => 4,
            'rate' => 5, 'rate_basis' => LimoLeg::BASIS_HOUR, 'units' => $cars, 'vehicle_details' => 'GMC Yukon',
            'line_total' => 20 * $cars, 'net_amount' => $final ?? 20 * $cars, 'final_amount' => $final,
        ]);
        $leg->forceFill(['completed_at' => now()->subDays($daysAgo)])->saveQuietly();
        $booking->recalcTotal();
        $booking->save();
        $booking->syncInvoice();

        return $leg->fresh() ?? $leg;
    }

    private function booking(LimoLeg $leg): LimoBooking
    {
        return LimoBooking::query()->findOrFail($leg->legable_id);
    }

    public function test_operations_add_extra_time_to_a_locked_trip_and_the_bill_follows(): void
    {
        $leg = $this->endedTrip();
        $this->actingAs($this->staff());

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->assertSee('Add to trip 30001')
            ->call('openAdd', $leg->id)
            ->set('kind', 'time')
            ->set('hours', '2')
            ->assertSet('amount', '10') // priced at the trip's hourly rate
            ->set('note', 'Waited at the hotel')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect('/app/limousine/booking/' . $leg->legable_id);

        $leg->refresh();
        $this->assertSame(30.0, (float) $leg->net_amount);
        $this->assertSame(10.0, (float) $leg->extras_total);
        $this->assertSame('Extra time 2 h', $leg->extraLines()[0]['name']);
        $this->assertSame(30.0, (float) $this->booking($leg)->fare);
        $this->assertSame(30.0, (float) LimoInvoice::query()->where('booking_id', $leg->legable_id)->value('total'));

        $addition = LimoTripAddition::query()->sole();
        $this->assertSame('Ali', $addition->added_by);
        $this->assertNull($addition->seen_at);
    }

    public function test_a_trip_sold_at_a_final_deal_keeps_the_extra_on_top(): void
    {
        $leg = $this->endedTrip(final: 18.0);
        $this->actingAs($this->staff());

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'other')
            ->set('description', 'Waiting at the hotel')
            ->set('amount', '7')
            ->call('save')
            ->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame(25.0, (float) $leg->final_amount);
        $this->assertSame(25.0, (float) $leg->net_amount);
    }

    public function test_the_driver_can_be_paid_extra_for_it(): void
    {
        $leg = $this->endedTrip();
        $driver = new LimoDriver();
        $driver->forceFill(['name' => 'Rashid', 'active' => true])->save();
        $leg->forceFill(['driver_id' => $driver->id, 'driver' => 'Rashid', 'driver_payment' => 8])->saveQuietly();
        $this->actingAs($this->staff());

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'time')
            ->set('hours', '1')
            ->set('amount', '5')
            ->set('driverExtra', '2')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(10.0, (float) $leg->fresh()?->driver_payment);
    }

    public function test_an_extra_with_a_fixed_price_is_charged_at_the_list_price(): void
    {
        $leg = $this->endedTrip();
        $seat = LimoExtra::query()->create(['name' => ['en' => 'Child seat'], 'price' => 5, 'price_editable' => false]);
        $this->actingAs($this->staff());

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'extra')
            ->set('extraId', (string) $seat->id)
            ->set('quantity', '2')
            ->assertSet('amount', '10')
            ->set('amount', '1') // typed over a price the office may not change
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(30.0, (float) $leg->fresh()?->net_amount);
    }

    public function test_a_new_leg_becomes_a_completed_trip_on_the_same_booking(): void
    {
        $leg = $this->endedTrip();
        $this->actingAs($this->staff());

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'leg')
            ->set('legType', LimoLeg::TYPE_TRANSFER)
            ->set('legFrom', 'Seef Mall')
            ->set('legTo', 'Bahrain Airport')
            ->set('legStart', now()->subDays(2)->format('Y-m-d\TH:i'))
            ->set('amount', '15')
            ->call('save')
            ->assertHasNoErrors();

        $booking = $this->booking($leg);
        $new = $booking->legs()->where('id', '!=', $leg->id)->sole();
        $this->assertSame(LimoLeg::STATUS_COMPLETED, $new->status);
        $this->assertNotEmpty($new->reference);
        $this->assertSame(15.0, (float) $new->net_amount);
        $this->assertSame(35.0, (float) $booking->fare);
        $this->assertSame(LimoBooking::STATUS_COMPLETED, $booking->status);
        $this->assertSame($new->id, LimoTripAddition::query()->sole()->new_leg_id);
    }

    public function test_a_new_leg_cannot_be_dated_in_the_future(): void
    {
        $leg = $this->endedTrip();
        $this->actingAs($this->staff());

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'leg')
            ->set('legFrom', 'Seef Mall')
            ->set('legTo', 'Bahrain Airport')
            ->set('legStart', now()->addDays(2)->format('Y-m-d\TH:i'))
            ->set('amount', '15')
            ->call('save')
            ->assertHasErrors('legStart');

        $this->assertSame(0, LimoTripAddition::query()->count());
    }

    public function test_the_team_has_30_days_and_the_owner_has_no_limit(): void
    {
        $leg = $this->endedTrip(daysAgo: 31);

        $this->actingAs($this->staff());
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->assertDontSee('Add to trip 30001')
            ->assertSee('more than 30 days ago')
            ->call('openAdd', $leg->id)
            ->assertSet('addingTo', null);

        $this->actingAs($this->staff('Qassim', owner: true));
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'other')
            ->set('description', 'Late toll')
            ->set('amount', '3')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(1, LimoTripAddition::query()->count());
    }

    public function test_a_trip_not_yet_completed_offers_nothing(): void
    {
        $leg = $this->endedTrip();
        $leg->forceFill(['status' => LimoLeg::STATUS_ACTIVE])->saveQuietly();
        $this->actingAs($this->staff());

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->assertDontSee('Add to trip 30001')
            ->call('openAdd', $leg->id)
            ->assertSet('addingTo', null);
    }

    public function test_customer_service_sees_it_on_their_duty_list_and_marks_it_seen(): void
    {
        $leg = $this->endedTrip();
        $ali = $this->staff('Ali');
        $this->actingAs($ali);
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'other')->set('description', 'Extra stop')->set('amount', '4')
            ->call('save');
        $addition = LimoTripAddition::query()->sole();

        $items = app(DutyCatalog::class)->items('limo.trip_additions_seen', now());
        $this->assertCount(1, $items);
        $this->assertSame('30001', $items[0]->ref);

        // Whoever added it cannot mark it seen for customer service.
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('markSeen', $addition->id);
        $this->assertNull($addition->fresh()?->seen_at);

        $this->actingAs($this->staff('Mac'));
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('markSeen', $addition->id)
            ->assertSee('Seen by Mac');

        $this->assertSame('Mac', $addition->fresh()?->seen_by);
        $this->assertSame([], app(DutyCatalog::class)->items('limo.trip_additions_seen', now()));
        // Seen is for knowledge only: the charge stood all along.
        $this->assertSame(24.0, (float) $this->booking($leg)->fare);
    }

    public function test_customer_service_sends_the_updated_invoice(): void
    {
        $leg = $this->endedTrip();
        $this->actingAs($this->staff());
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'other')->set('description', 'Extra stop')->set('amount', '4')
            ->call('save');

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->assertSee('Send updated invoice')
            ->call('sendInvoice')
            ->assertSee('The updated invoice is on its way');

        $this->assertNotNull(LimoTripAddition::query()->sole()->invoice_sent_at);
    }

    public function test_another_bookings_trip_cannot_be_reached(): void
    {
        $leg = $this->endedTrip();
        $this->actingAs($this->staff());

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id + 999])
            ->call('openAdd', $leg->id)
            ->assertSet('addingTo', null);
    }

    private function addNewLeg(LimoLeg $leg, string $amount = '15'): void
    {
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'leg')
            ->set('legFrom', 'Seef Mall')
            ->set('legTo', 'Bahrain Airport')
            ->set('legStart', ($leg->start_at ?? now())->copy()->addHours(6)->format('Y-m-d\TH:i'))
            ->set('amount', $amount)
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_on_a_two_car_booking_the_new_leg_keeps_its_price_when_the_booking_is_saved(): void
    {
        $leg = $this->endedTrip(cars: 2);
        $this->actingAs($this->staff());
        $this->addNewLeg($leg, '15');
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'other')->set('description', 'Parking')->set('amount', '3')
            ->call('save')->assertHasNoErrors();

        // An ordinary save of the booking afterwards (a comment).
        Livewire::test(BookingForm::class, ['id' => $leg->legable_id])
            ->set('notes', 'Called the customer')
            ->call('save')
            ->assertHasNoErrors();

        $booking = $this->booking($leg);
        $new = $booking->legs()->where('id', '!=', $leg->id)->sole();
        $this->assertSame(15.0, (float) $new->net_amount);
        $this->assertSame(43.0, (float) $leg->fresh()?->net_amount);
        $this->assertSame(58.0, (float) $booking->fare);
        // The added line kept its tie to the addition through the save.
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->assertDontSee('No longer on the bill');
    }

    public function test_a_page_opened_before_the_addition_cannot_save_over_it(): void
    {
        $leg = $this->endedTrip(daysAgo: 0);
        $this->actingAs($this->staff());
        $stale = Livewire::test(BookingForm::class, ['id' => $leg->legable_id]);

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'other')->set('description', 'Parking')->set('amount', '3')
            ->call('save')->assertHasNoErrors();

        $stale->set('notes', 'Old page')->call('save')->assertHasErrors('correctionReason');
        $this->assertSame(23.0, (float) $leg->fresh()?->net_amount);
    }

    public function test_a_new_leg_does_not_start_a_fresh_30_days(): void
    {
        $leg = $this->endedTrip(daysAgo: 29);
        $this->actingAs($this->staff());
        $this->addNewLeg($leg);
        $new = $this->booking($leg)->legs()->where('id', '!=', $leg->id)->sole();

        Carbon::setTestNow(now()->addDays(2));
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $new->id)
            ->assertSet('addingTo', null);
        Carbon::setTestNow();
    }

    public function test_a_car_or_driver_that_does_not_exist_is_refused(): void
    {
        $leg = $this->endedTrip();
        $this->actingAs($this->staff());

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'leg')
            ->set('legFrom', 'Seef Mall')->set('legTo', 'Bahrain Airport')
            ->set('legStart', ($leg->start_at ?? now())->format('Y-m-d\TH:i'))
            ->set('legCar', '999999')->set('legDriver', '999999')
            ->set('legCarDetails', '')
            ->set('amount', '15')
            ->call('save')
            ->assertHasErrors(['legCar', 'legDriver', 'legCarDetails']);
    }

    public function test_a_new_leg_cannot_be_dated_before_the_trip_it_followed(): void
    {
        $leg = $this->endedTrip();
        $this->actingAs($this->staff());

        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'leg')
            ->set('legFrom', 'Seef Mall')->set('legTo', 'Bahrain Airport')
            ->set('legStart', now()->subMonths(3)->format('Y-m-d\TH:i'))
            ->set('amount', '15')
            ->call('save')
            ->assertHasErrors('legStart');
    }

    public function test_deleting_the_booking_takes_its_additions_off_the_task_list(): void
    {
        $leg = $this->endedTrip();
        $this->actingAs($this->staff('Qassim', owner: true));
        Livewire::test(TripAdditionsPanel::class, ['booking' => $leg->legable_id])
            ->call('openAdd', $leg->id)
            ->set('kind', 'other')->set('description', 'Parking')->set('amount', '3')
            ->call('save')->assertHasNoErrors();

        app(\Modules\Limousine\Services\RecordDeleter::class)->delete('booking', [$leg->legable_id], 'Entered twice');

        $this->assertSame(0, LimoTripAddition::query()->count());
        $this->assertSame([], app(DutyCatalog::class)->items('limo.trip_additions_seen', now()));
    }
}
