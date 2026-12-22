<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\InvoiceForm;
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Livewire\QuotationForm;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Services\QuotationPdf;
use Modules\Limousine\Support\QuoteLineCars;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * A quotation line can be for several cars of the same kind: "30 Mercedes
 * Vito" is one line with a number of cars, not thirty lines. When the
 * quotation becomes a booking, the line becomes one trip for each car, and
 * the trips add up to exactly what the line cost.
 */
final class LimoQuotationCarsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'name' => 'Office']));
        app(ModuleManager::class)->install('limousine');
    }

    /** A quotation with one pick & drop line, the way the office writes one. */
    private function form(string $cars = '1', string $rate = '25'): \Livewire\Features\SupportTesting\Testable
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Events', 'phone' => '17000000']);

        return Livewire::test(QuotationForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Organiser')
            ->set('legs.0.from_location', 'Airport')
            ->set('legs.0.to_location', 'Exhibition')
            ->set('legs.0.estimated_hours', '1')
            ->set('legs.0.start_at', now()->addDays(10)->format('Y-m-d\TH:i'))
            ->set('legs.0.car_details', 'Mercedes Vito')
            ->set('legs.0.rate', $rate)
            ->set('legs.0.units', $cars);
    }

    public function test_a_new_line_is_for_one_car(): void
    {
        Livewire::test(QuotationForm::class)
            ->assertSet('legs.0.units', '1')
            ->assertSeeHtml('data-leg-cars');
    }

    public function test_thirty_cars_cost_thirty_times_the_rate_on_one_line(): void
    {
        $component = $this->form('30');
        $this->assertSame(750.0, $component->instance()->grandTotal());

        $component->call('save')->assertHasNoErrors();

        $quote = LimoQuotation::query()->sole();
        $this->assertSame(750.0, $quote->fare);
        $leg = LimoLeg::query()->sole();
        $this->assertSame(30, $leg->units);
        $this->assertSame(750.0, $leg->line_total);
        $this->assertSame(750.0, $leg->net_amount);
        // The rate stays the price of one car.
        $this->assertSame(25.0, $leg->rate);
    }

    public function test_each_line_keeps_its_own_number_of_cars(): void
    {
        $this->form('30')
            ->call('addLeg')
            ->set('legs.1.from_location', 'Airport')
            ->set('legs.1.to_location', 'Hotel')
            ->set('legs.1.estimated_hours', '1')
            ->set('legs.1.start_at', now()->addDays(10)->format('Y-m-d\TH:i'))
            ->set('legs.1.car_details', 'Mercedes S-Class')
            ->set('legs.1.rate', '60')
            ->set('legs.1.units', '2')
            ->call('save')
            ->assertHasNoErrors();

        $legs = LimoLeg::query()->orderBy('sequence')->get();
        $this->assertSame([30, 2], $legs->pluck('units')->all());
        $this->assertSame([750.0, 120.0], $legs->pluck('net_amount')->all());
        $this->assertSame(870.0, LimoQuotation::query()->sole()->fare);
    }

    public function test_reopening_a_quotation_shows_each_lines_cars(): void
    {
        $this->form('30')->call('save')->assertHasNoErrors();

        Livewire::test(QuotationForm::class, ['id' => LimoQuotation::query()->sole()->id])
            ->assertSet('legs.0.units', '30');
    }

    public function test_hours_days_and_cars_all_multiply_a_chauffeur_line(): void
    {
        // 12 an hour, 8 hours a day, 3 days, 5 cars.
        $component = $this->form('5', '12')
            ->set('legs.0.service_type', 'chauffeur')
            ->set('legs.0.hours', '8')
            ->set('legs.0.days', '3');
        $this->assertSame(1440.0, $component->instance()->grandTotal());

        $component->call('save')->assertHasNoErrors();

        $this->assertSame(1440.0, LimoQuotation::query()->sole()->fare);
    }

    public function test_the_discount_and_vat_are_for_the_whole_line(): void
    {
        // 30 cars at 25 = 750, less 50, plus 70 VAT.
        $this->form('30')
            ->set('legs.0.discount', '50')
            ->set('legs.0.vat', '70')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(770.0, LimoQuotation::query()->sole()->fare);
    }

    public function test_extras_keep_their_own_count(): void
    {
        // Two child seats at 5 on a line of 30 cars: 750 + 10, not 750 + 300.
        $this->form('30')
            ->call('addLegExtra', 0)
            ->set('legExtras.0.0.extra', 'other')
            ->set('legExtras.0.0.name', 'Child seat')
            ->set('legExtras.0.0.price', '5')
            ->set('legExtras.0.0.qty', '2')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(760.0, LimoQuotation::query()->sole()->fare);
    }

    public function test_a_final_deal_can_reach_the_price_of_all_the_cars(): void
    {
        // 5 cars, 10 an hour, 4 hours = 200. A deal of 180 is allowed, 210 is not.
        $line = fn (string $deal) => $this->form('5', '10')
            ->set('legs.0.service_type', 'chauffeur')
            ->set('legs.0.hours', '4')
            ->set('legs.0.days', '1')
            ->set('legs.0.final_amount', $deal)
            ->call('save');

        $line('210')->assertHasErrors(['legs.0.final_amount']);
        $line('180')->assertHasNoErrors();

        $this->assertSame(180.0, LimoQuotation::query()->sole()->fare);
    }

    public function test_the_number_of_cars_must_be_one_or_more(): void
    {
        foreach (['0', '', '-2', '1.5'] as $bad) {
            $this->form($bad)->call('save')->assertHasErrors(['legs.0.units']);
        }
        $this->form((string) (QuoteLineCars::MAX_CARS + 1))->call('save')->assertHasErrors(['legs.0.units']);

        $this->assertSame(0, LimoQuotation::query()->count());
    }

    /** The quotation of {@see form()} with a second line for some more cars. */
    private function formWithTwoLines(string $first, string $second): \Livewire\Features\SupportTesting\Testable
    {
        return $this->form($first)
            ->call('addLeg')
            ->set('legs.1.from_location', 'Airport')
            ->set('legs.1.to_location', 'Hotel')
            ->set('legs.1.estimated_hours', '1')
            ->set('legs.1.start_at', now()->addDays(10)->format('Y-m-d\TH:i'))
            ->set('legs.1.car_details', 'Mercedes S-Class')
            ->set('legs.1.rate', '60')
            ->set('legs.1.units', $second);
    }

    public function test_one_quotation_is_for_fifty_cars_at_most_on_all_its_lines(): void
    {
        $this->assertSame(50, QuoteLineCars::MAX_CARS);

        // Two lines of thirty would be sixty trips on one booking.
        $this->formWithTwoLines('30', '30')->call('save')
            ->assertHasErrors(['legs.0.units', 'legs.1.units'])
            ->assertSee('One quotation can be for 50 cars at most on all its legs together');
        $this->assertSame(0, LimoQuotation::query()->count());

        // The line for one car is not the one to change.
        $this->formWithTwoLines('50', '1')->call('save')
            ->assertHasErrors(['legs.0.units'])
            ->assertHasNoErrors(['legs.1.units']);
        $this->assertSame(0, LimoQuotation::query()->count());

        // Said as it is typed, before any save: the price beside the box is already for fifty.
        $this->form('60')
            ->assertSeeHtml('data-too-many-cars')
            ->assertSee('One quotation can be for 50 cars at most on all its legs together')
            ->assertSee('50 cars, ');
        $this->formWithTwoLines('30', '30')->assertSeeHtml('data-too-many-cars');
        $this->form('50')->assertDontSeeHtml('data-too-many-cars');
        $this->formWithTwoLines('30', '20')->assertDontSeeHtml('data-too-many-cars');

        // Fifty in all goes through.
        $this->formWithTwoLines('30', '20')->call('save')->assertHasNoErrors();
        $this->assertSame([30, 20], LimoLeg::query()->orderBy('sequence')->pluck('units')->all());
        $this->assertSame(50, LimoQuotation::query()->with('legs')->sole()->tripCount());
    }

    public function test_a_number_still_being_typed_prices_as_one_car(): void
    {
        $this->assertSame(25.0, $this->form('')->instance()->grandTotal());
    }

    public function test_a_page_opened_before_lines_had_cars_saves_as_one_car(): void
    {
        $component = $this->form('1');
        // What a page left open across the change holds: a line with no count.
        $legs = $component->get('legs');
        unset($legs[0]['units']);

        $component->set('legs', $legs)->call('save')->assertHasNoErrors();

        $this->assertSame(1, LimoLeg::query()->sole()->units);
        $this->assertSame(25.0, LimoQuotation::query()->sole()->fare);
    }

    public function test_the_printed_quotation_shows_the_cars_the_rate_of_one_and_the_amount(): void
    {
        $this->form('30')->call('save')->assertHasNoErrors();

        $data = app(QuotationPdf::class)->viewData(LimoQuotation::query()->sole());

        $this->assertSame(30, $data['lines'][0]['unit']);
        $this->assertSame(25.0, $data['lines'][0]['rate']);
        $this->assertSame(750.0, $data['lines'][0]['amount']);
        $this->assertSame(750.0, $data['subtotal']);
        $this->assertSame(750.0, $data['total']);
    }

    public function test_a_booking_still_has_one_units_box_for_the_whole_job(): void
    {
        $component = Livewire::test(BookingForm::class);

        $this->assertArrayNotHasKey('units', $component->get('legs')[0]);
        $component->assertDontSeeHtml('data-leg-cars');

        // Its own Units box prices every trip, exactly as before.
        $component->set('units', '2')->set('legs.0.rate', '20');
        $this->assertSame(40.0, $component->instance()->grandTotal());
    }

    public function test_several_cars_must_say_which_car(): void
    {
        $this->form('30')->set('legs.0.car_details', '')->call('save')->assertHasErrors(['legs.0.car_details']);

        // One car may still go unnamed, as before.
        $this->form('1')->set('legs.0.car_details', '')->call('save')->assertHasNoErrors();
    }

    public function test_a_car_picked_from_the_fleet_names_the_cars(): void
    {
        $car = Vehicle::query()->create(['name' => 'Mercedes Vito', 'daily_rate' => 10, 'active' => true, 'status' => Vehicle::STATUS_AVAILABLE]);

        $this->form('3')->set('legs.0.car_details', '')->set('legs.0.car_id', (string) $car->id)->call('save')->assertHasNoErrors();
    }

    // ── When the quotation becomes a booking ──

    /** The booking the office gets by raising the invoice and pressing Create trip. */
    private function bookingFrom(LimoQuotation $quote): LimoBooking
    {
        $booking = $quote->convertToInvoice()->createTrip();
        $this->assertNotNull($booking);

        return $booking->refresh();
    }

    private function quoteFrom(\Livewire\Features\SupportTesting\Testable $form): LimoQuotation
    {
        $form->call('save')->assertHasNoErrors();

        return LimoQuotation::query()->with('legs')->latest('id')->firstOrFail();
    }

    /** Fill what a booking made from a quotation still lacks, and save it the way the office does. */
    private function saveBooking(LimoBooking $booking): void
    {
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->set('pax_name', 'Guest')
            ->set('payment_method', 'cash')
            ->call('save')
            ->assertHasNoErrors();
    }

    /** Every trip must agree with itself: the booking form prices it again from these on each save. */
    private function assertTripAddsUp(LimoLeg $trip): void
    {
        $worked = round(LimoLeg::netFor($trip->rate_basis, (float) $trip->rate, $trip->hours, $trip->days, (float) $trip->discount, (float) $trip->vat, 1) + (float) $trip->extras_total, 3);
        $this->assertSame($worked, round((float) $trip->net_amount, 3), 'A trip does not add up from its own rate, discount, VAT and extras.');
    }

    public function test_a_line_for_thirty_cars_becomes_thirty_trips_at_the_same_total(): void
    {
        $quote = $this->quoteFrom($this->form('30'));
        $booking = $this->bookingFrom($quote);

        $trips = $booking->legs;
        $this->assertCount(30, $trips);
        $this->assertSame(750.0, $booking->fare);
        $this->assertSame(1, $booking->num_cars);
        foreach ($trips as $trip) {
            $this->assertSame(1, $trip->units);
            $this->assertSame(25.0, $trip->net_amount);
            $this->assertSame(LimoLeg::STATUS_QUEUE, $trip->status);
            $this->assertSame('Mercedes Vito', $trip->vehicle_details);
        }
        // Thirty trips, thirty numbers, in order.
        $this->assertCount(30, $trips->pluck('reference')->filter()->unique());
        $this->assertSame(range(0, 29), $trips->pluck('sequence')->all());
        // The quotation keeps its one line, and the invoice its total.
        $this->assertSame(1, $quote->legs()->count());
        $this->assertSame(750.0, LimoInvoice::query()->sole()->total);
    }

    public function test_saving_the_booking_afterwards_keeps_the_price(): void
    {
        $booking = $this->bookingFrom($this->quoteFrom($this->form('30')));

        $this->saveBooking($booking);

        $this->assertSame(750.0, $booking->refresh()->fare);
        $this->assertSame(750.0, LimoInvoice::query()->sole()->total);
        $this->assertCount(30, $booking->legs);
    }

    public function test_the_discount_and_vat_are_shared_without_losing_a_fil(): void
    {
        // 30 cars at 25 = 750, less 100, plus 65.5 VAT = 715.5. Neither 100 nor 65.5 divides by 30.
        $booking = $this->bookingFrom($this->quoteFrom(
            $this->form('30')->set('legs.0.discount', '100')->set('legs.0.vat', '65.5'),
        ));

        $trips = $booking->legs;
        $this->assertSame(715.5, $booking->fare);
        $this->assertSame(715.5, round((float) $trips->sum('net_amount'), 3));
        $this->assertSame(100.0, round((float) $trips->sum('discount'), 3));
        $this->assertSame(65.5, round((float) $trips->sum('vat'), 3));
        $trips->each(fn (LimoLeg $trip) => $this->assertTripAddsUp($trip));

        $this->saveBooking($booking);

        $this->assertSame(715.5, $booking->refresh()->fare);
    }

    public function test_extras_stay_together_on_the_first_trip(): void
    {
        $booking = $this->bookingFrom($this->quoteFrom(
            $this->form('30')
                ->call('addLegExtra', 0)
                ->set('legExtras.0.0.extra', 'other')
                ->set('legExtras.0.0.name', 'Child seat')
                ->set('legExtras.0.0.price', '5')
                ->set('legExtras.0.0.qty', '2'),
        ));

        $trips = $booking->legs;
        $this->assertSame(760.0, $booking->fare);
        $this->assertSame(10.0, $trips[0]->extras_total);
        $this->assertSame('Child seat', $trips[0]->extras[0]['name'] ?? null);
        $this->assertSame(35.0, $trips[0]->net_amount);
        $this->assertSame(0.0, round((float) $trips->slice(1)->sum('extras_total'), 3));
        $this->assertNull($trips[1]->extras);

        $this->saveBooking($booking);

        $this->assertSame(760.0, $booking->refresh()->fare);
    }

    public function test_a_final_deal_is_shared_and_every_trip_can_still_be_saved(): void
    {
        // 3 cars, 10 an hour, 4 hours = 120. Agreed at 100: 33.334 + 33.333 + 33.333.
        $booking = $this->bookingFrom($this->quoteFrom(
            $this->form('3', '10')
                ->set('legs.0.service_type', 'chauffeur')
                ->set('legs.0.hours', '4')
                ->set('legs.0.days', '1')
                ->set('legs.0.final_amount', '100'),
        ));

        $trips = $booking->legs;
        $this->assertSame(100.0, $booking->fare);
        $this->assertSame([33.334, 33.333, 33.333], $trips->pluck('final_amount')->all());
        $this->assertSame([33.334, 33.333, 33.333], $trips->pluck('net_amount')->all());

        // The booking form accepts each trip's deal (never above its own price) and keeps the total.
        $this->saveBooking($booking);

        $this->assertSame(100.0, $booking->refresh()->fare);
    }

    public function test_the_commission_is_shared_out_over_the_trips(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Demo agent']);

        $booking = $this->bookingFrom($this->quoteFrom(
            $this->form('3')->set('legs.0.agent_id', (string) $agent->id)->set('legs.0.agent_commission', '10'),
        ));

        $trips = $booking->legs;
        $this->assertSame([$agent->id, $agent->id, $agent->id], $trips->pluck('agent_id')->all());
        $this->assertSame([3.334, 3.333, 3.333], $trips->pluck('agent_commission')->all());
    }

    public function test_a_picked_car_goes_on_the_first_trip_only(): void
    {
        $car = Vehicle::query()->create(['name' => 'Mercedes Vito', 'plate_no' => '123456', 'daily_rate' => 10, 'active' => true, 'status' => Vehicle::STATUS_AVAILABLE]);

        $booking = $this->bookingFrom($this->quoteFrom(
            $this->form('3')->set('legs.0.car_details', '')->set('legs.0.car_id', (string) $car->id),
        ));

        $trips = $booking->legs;
        // One car cannot run three trips at once.
        $this->assertSame([$car->id, null, null], $trips->pluck('car_id')->all());
        // Every trip still says what was asked for: the car's name, not its plate.
        $this->assertSame(['Mercedes Vito', 'Mercedes Vito', 'Mercedes Vito'], $trips->pluck('vehicle_details')->all());
    }

    public function test_each_line_becomes_as_many_trips_as_it_has_cars(): void
    {
        $quote = $this->quoteFrom(
            $this->form('30')
                ->call('addLeg')
                ->set('legs.1.from_location', 'Airport')
                ->set('legs.1.to_location', 'Hotel')
                ->set('legs.1.estimated_hours', '1')
                ->set('legs.1.start_at', now()->addDays(10)->format('Y-m-d\TH:i'))
                ->set('legs.1.car_details', 'Mercedes S-Class')
                ->set('legs.1.rate', '60')
                ->set('legs.1.units', '2'),
        );
        $this->assertSame(32, $quote->tripCount());

        $booking = $this->bookingFrom($quote);

        $this->assertCount(32, $booking->legs);
        $this->assertSame(870.0, $booking->fare);
        $this->assertSame(30, $booking->legs->where('vehicle_details', 'Mercedes Vito')->count());
        $this->assertSame(2, $booking->legs->where('vehicle_details', 'Mercedes S-Class')->count());
        $this->assertSame([60.0, 60.0], $booking->legs->where('vehicle_details', 'Mercedes S-Class')->pluck('net_amount')->values()->all());
    }

    public function test_lines_for_one_car_are_copied_as_before(): void
    {
        $quote = $this->quoteFrom($this->form('1'));
        $this->assertFalse($quote->hasLinesForSeveralCars());

        $booking = $this->bookingFrom($quote);

        $this->assertCount(1, $booking->legs);
        $this->assertSame(25.0, $booking->fare);
    }

    public function test_pressing_create_trip_twice_makes_the_trips_once(): void
    {
        $quote = $this->quoteFrom($this->form('30'));
        $invoice = $quote->convertToInvoice();

        $first = $invoice->createTrip();
        $again = $invoice->fresh()?->createTrip();
        // Even straight from the quotation, as a second press arriving late would.
        $late = LimoQuotation::query()->findOrFail($quote->id)->convertToBooking();

        $this->assertSame($first?->id, $again?->id);
        $this->assertSame($first?->id, $late->id);
        $this->assertSame(1, LimoBooking::query()->count());
        $this->assertSame(30, LimoLeg::query()->where('legable_type', (new LimoBooking())->getMorphClass())->count());
    }

    /** Make the saving of a booking's trip fail as if its number had just been taken by someone else. */
    private function failTripNumber(int $onTrip, bool $everyTime): void
    {
        $bookingTrips = (new LimoBooking())->getMorphClass();
        $seen = 0;
        $failed = false;
        LimoLeg::created(static function (LimoLeg $trip) use ($bookingTrips, $onTrip, $everyTime, &$seen, &$failed): void {
            if ($trip->legable_type !== $bookingTrips || ($failed && ! $everyTime)) {
                return;
            }
            if (++$seen % $onTrip === 0) {
                $failed = true;
                throw new UniqueConstraintViolationException('sqlite', 'update limo_legs set reference = ?', ['90001'], new \RuntimeException('UNIQUE constraint failed: limo_legs.reference'));
            }
        });
    }

    public function test_a_failure_part_way_leaves_no_booking_and_no_trips(): void
    {
        $quote = $this->quoteFrom($this->form('30'));
        $invoice = $quote->convertToInvoice();
        // Every try fails on its seventeenth trip.
        $this->failTripNumber(17, everyTime: true);

        try {
            $invoice->createTrip();
            $this->fail('Making the trips should have failed.');
        } catch (UniqueConstraintViolationException) {
            // The office sees an error and can press again.
        }

        $this->assertSame(0, LimoBooking::query()->count());
        $this->assertSame(0, LimoLeg::query()->where('legable_type', (new LimoBooking())->getMorphClass())->count());
        $kept = LimoQuotation::query()->findOrFail($quote->id);
        $this->assertNull($kept->booking_id);
        $this->assertSame(LimoQuotation::STATUS_ACCEPTED, $kept->status);
        $this->assertNull(LimoInvoice::query()->sole()->booking_id);
        $this->assertSame(750.0, LimoInvoice::query()->sole()->total);
    }

    public function test_a_trip_number_taken_by_someone_else_is_tried_again(): void
    {
        $quote = $this->quoteFrom($this->form('30'));
        $invoice = $quote->convertToInvoice();
        // The first try fails on its fifth trip; the next one goes through.
        $this->failTripNumber(5, everyTime: false);

        $booking = $invoice->createTrip();

        $this->assertNotNull($booking);
        $this->assertSame(1, LimoBooking::query()->count());
        $trips = LimoLeg::query()->where('legable_type', (new LimoBooking())->getMorphClass())->get();
        $this->assertCount(30, $trips);
        $this->assertSame($booking->id, (int) $trips->pluck('legable_id')->unique()->sole());
        $this->assertCount(30, $trips->pluck('reference')->filter()->unique());
        $this->assertSame(750.0, round((float) $trips->sum('net_amount'), 3));
        $this->assertSame(750.0, $booking->refresh()->fare);
        $this->assertSame($booking->id, LimoQuotation::query()->findOrFail($quote->id)->booking_id);
    }

    /**
     * @return array<string, array{string, string, string, string, string}>
     */
    public static function awkwardPrices(): array
    {
        return [
            // rate, hours, cars, discount, VAT
            'one car rounds up: 30 x 30.313 is 15 fils more than the line' => ['12.125', '2.5', '30', '0', '0'],
            'one car rounds down: 30 x 12.501 is fils short of the line' => ['10.001', '1.25', '30', '0', '0'],
            'rounds down, with a discount smaller than the gap' => ['10.001', '1.25', '30', '0.003', '0'],
            'rounds down, with VAT that does not divide' => ['10.001', '1.25', '7', '0', '1'],
            'a discount bigger than the cars cost' => ['10', '1', '4', '55', '2'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('awkwardPrices')]
    public function test_the_trips_add_up_to_the_line_whatever_the_rounding(string $rate, string $hours, string $cars, string $discount, string $vat): void
    {
        $quote = $this->quoteFrom(
            $this->form($cars, $rate)
                ->set('legs.0.rate_basis', 'hour')
                ->set('legs.0.hours', $hours)
                ->set('legs.0.discount', $discount)
                ->set('legs.0.vat', $vat),
        );
        $line = (float) $quote->fare;

        $booking = $this->bookingFrom($quote);

        $this->assertCount((int) $cars, $booking->legs);
        $this->assertSame(round($line, 3), round((float) $booking->legs->sum('net_amount'), 3));
        $this->assertSame(round($line, 3), $booking->fare);
        $booking->legs->each(fn (LimoLeg $trip) => $this->assertTripAddsUp($trip));

        // And it stays there once the office saves the booking.
        $this->saveBooking($booking);

        $this->assertSame(round($line, 3), $booking->refresh()->fare);
    }

    public function test_a_trip_quoted_in_another_currency_keeps_a_raised_rate(): void
    {
        // The rare case where the first trip's rate is raised by a few fils:
        // quoted in another currency it would be priced again from that
        // currency on every save, so that one trip is kept in BHD.
        $line = new LimoLeg([
            'service_type' => LimoLeg::TYPE_TRANSFER, 'rate_basis' => LimoLeg::BASIS_HOUR,
            'rate' => 10.001, 'hours' => 1.25, 'days' => 1, 'units' => 30,
            'currency' => 'SAR', 'quote_rate' => 99.711, 'exchange_rate' => 0.1003,
            'discount' => 0, 'vat' => 0, 'extras_total' => 0,
            'net_amount' => LimoLeg::grossFor(LimoLeg::BASIS_HOUR, 10.001, 1.25, 1, 30),
        ]);

        $trips = QuoteLineCars::trips($line);

        $this->assertCount(30, $trips);
        $this->assertSame(round((float) $line->net_amount, 3), round(array_sum(array_column($trips, 'net_amount')), 3));
        $this->assertSame('BHD', $trips[0]['currency'] ?? null);
        $this->assertNull($trips[0]['quote_rate']);
        $this->assertGreaterThan(10.001, $trips[0]['rate']);
        // The others are untouched: still quoted in the customer's currency.
        $this->assertArrayNotHasKey('currency', $trips[1]);
        $this->assertSame(10.001, $trips[1]['rate']);
    }

    public function test_the_invoice_screen_says_how_many_trips_before_and_after(): void
    {
        $invoice = $this->quoteFrom($this->form('30'))->convertToInvoice();

        Livewire::test(InvoiceForm::class, ['id' => $invoice->id])
            ->assertViewHas('tripsToMake', 30)
            ->assertSeeHtml('so 30 trips will be made')
            ->call('createTrip')
            ->assertRedirect('/app/limousine/booking/' . LimoBooking::query()->sole()->id);

        $this->assertStringContainsString('30 trips were made', (string) session('toast'));
    }

    public function test_the_invoices_list_says_how_many_trips_before_the_press(): void
    {
        $this->quoteFrom($this->form('30'))->convertToInvoice();

        Livewire::test(Invoices::class)
            ->assertViewHas('tripsToMake', fn (array $counts): bool => array_values($counts) === [30])
            ->assertSeeHtml('so 30 trips will be made');
    }

    public function test_a_quotation_of_single_cars_is_not_asked_about(): void
    {
        $invoice = $this->quoteFrom($this->form('1'))->convertToInvoice();

        Livewire::test(InvoiceForm::class, ['id' => $invoice->id])
            ->assertViewHas('tripsToMake', 0)
            ->assertDontSeeHtml('trips will be made')
            ->call('createTrip');

        $this->assertSame((string) __('Trip created from this invoice.'), (string) session('toast'));
    }
}
