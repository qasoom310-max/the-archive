<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\LimoCombinedInvoicePdf;
use Modules\Limousine\Services\LimoInvoicePdf;
use Modules\Limousine\Services\LimoQueueRows;
use Modules\Limousine\Services\LimoReceiptPdf;
use Modules\Limousine\Services\TripCancellation;
use Tests\TestCase;

/**
 * Meet & greet on a booking's TRIP: a tick box that opens a name and a price
 * (5 BHD to start). The price is added to the booking total, once per trip
 * ticked; the booking keeps the total so every bill reads it as before.
 */
final class LimoMeetGreetTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'name' => 'Qassim']));
        app(ModuleManager::class)->install('limousine');
    }

    private function form(): \Livewire\Features\SupportTesting\Testable
    {
        $customer = LimoCustomer::query()->create(['name' => 'Helen Friberg', 'phone' => '39000000']);

        return Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('pax_name', 'Helen Friberg')
            ->set('requested_by', 'Office')
            ->set('legs.0.from_location', 'Airport')
            ->set('legs.0.to_location', 'Hotel')
            ->set('legs.0.estimated_hours', '1')
            ->set('legs.0.start_at', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('legs.0.car_details', 'Sedan')
            ->set('legs.0.rate', '20');
    }

    public function test_ticking_it_opens_the_name_and_a_5_bhd_price(): void
    {
        $this->form()
            ->assertDontSeeHtml('data-meet-greet-fields')
            ->set('legs.0.meet_greet', true)
            ->assertSeeHtml('data-meet-greet-fields')
            ->assertSet('legs.0.meet_greet_price', '5')
            ->assertSet('legs.0.meet_greet_name', 'Helen Friberg');
    }

    public function test_the_price_is_added_to_the_total_and_can_be_changed(): void
    {
        $page = $this->form()->set('legs.0.meet_greet', true)->set('legs.0.meet_greet_name', 'Mr Helen')->set('legs.0.meet_greet_price', '7.5');
        $this->assertSame(27.5, $page->instance()->grandTotal());

        $page->call('save')->assertHasNoErrors();

        $booking = LimoBooking::query()->sole();
        $this->assertTrue($booking->meet_greet);
        $this->assertSame('Mr Helen', $booking->meet_greet_name);
        $this->assertSame(7.5, $booking->meet_greet_price);
        $this->assertSame(27.5, $booking->fare);
        $this->assertSame(27.5, (float) LimoInvoice::query()->sole()->total);

        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->assertSet('legs.0.meet_greet', '1')
            ->assertSet('legs.0.meet_greet_name', 'Mr Helen')
            ->assertSet('legs.0.meet_greet_price', '7.5');
    }

    public function test_unticked_it_costs_nothing_and_keeps_nothing(): void
    {
        $this->form()->set('legs.0.meet_greet', true)->set('legs.0.meet_greet', false)->call('save')->assertHasNoErrors();

        $booking = LimoBooking::query()->sole();
        $this->assertFalse($booking->meet_greet);
        $this->assertNull($booking->meet_greet_price);
        $this->assertSame(20.0, $booking->fare);
    }

    public function test_a_name_and_price_are_needed_when_ticked(): void
    {
        $this->form()->set('legs.0.meet_greet', true)->set('legs.0.meet_greet_name', '')->set('legs.0.meet_greet_price', '')
            ->call('save')->assertHasErrors(['legs.0.meet_greet_name', 'legs.0.meet_greet_price']);
    }

    public function test_the_invoices_print_it_as_its_own_line(): void
    {
        $this->form()->set('legs.0.meet_greet', true)->set('legs.0.meet_greet_name', 'Mr Helen')->call('save')->assertHasNoErrors();
        $invoice = LimoInvoice::query()->sole();

        $lines = app(LimoInvoicePdf::class)->viewData($invoice)['lines'];
        $this->assertCount(2, $lines);
        $this->assertSame(20.0, $lines[0]['amount']);
        $this->assertSame('Meet & greet', $lines[1]['service']);
        $this->assertSame('Mr Helen', $lines[1]['from']);
        $this->assertSame(5.0, $lines[1]['amount']);

        // The combined invoice adds up without an "Adjustment" line.
        $rows = app(LimoCombinedInvoicePdf::class)->rows(LimoInvoice::query()->get());
        $this->assertSame(['20', '5'], array_map(static fn (array $r): string => (string) $r['total'], $rows));
        $this->assertSame('Meet & greet', $rows[1]['service']);
    }

    public function test_the_receipt_lists_it_under_the_trips(): void
    {
        $this->form()->set('legs.0.meet_greet', true)->set('legs.0.meet_greet_name', 'Mr Helen')->call('save')->assertHasNoErrors();
        $booking = LimoBooking::query()->sole();
        $receipt = LimoReceipt::query()->create([
            'customer_id' => $booking->customer_id, 'booking_id' => $booking->id,
            'date' => now(), 'amount' => 25, 'method' => 'cash',
        ]);

        $trips = app(LimoReceiptPdf::class)->viewData($receipt)['trips'];
        $this->assertCount(2, $trips);
        $this->assertSame('Meet & greet: Mr Helen', $trips[1]['route']);
        $this->assertStringContainsString('%PDF', app(LimoReceiptPdf::class)->render($receipt));

        // Unticked, the receipt lists the trip alone.
        $booking->forceFill(['meet_greet' => false])->save();
        $this->assertCount(1, app(LimoReceiptPdf::class)->viewData($receipt->refresh())['trips']);
    }

    public function test_the_driver_copy_says_meet_and_greet(): void
    {
        $this->form()->set('legs.0.meet_greet', true)->set('legs.0.meet_greet_name', 'Mr Helen')->call('save')->assertHasNoErrors();

        $text = app(LimoQueueRows::class)->whatsappText(LimoLeg::query()->sole());
        $this->assertStringContainsString('Meet & greet: Mr Helen', $text);
    }

    public function test_a_booking_with_every_trip_cancelled_is_not_charged_for_it(): void
    {
        $this->form()->set('legs.0.meet_greet', true)->call('save')->assertHasNoErrors();
        $leg = LimoLeg::query()->sole();

        app(TripCancellation::class)->cancel($leg, 'Customer changed plans');

        $this->assertSame(0.0, LimoBooking::query()->sole()->fare);
    }
    public function test_it_is_on_the_trip_not_in_the_customer_details(): void
    {
        $html = $this->form()->html();
        // One box, inside the trip card, bound to the trip.
        $this->assertSame(1, substr_count($html, 'data-meet-greet>'));
        $this->assertStringContainsString('wire:model.live="legs.0.meet_greet"', $html);
        $this->assertStringNotContainsString('wire:model.live="meet_greet"', $html);
    }

    public function test_each_trip_has_its_own_and_the_booking_adds_them_up(): void
    {
        $page = $this->form()->call('addLeg')
            ->set('legs.1.from_location', 'Hotel')
            ->set('legs.1.to_location', 'Airport')
            ->set('legs.1.estimated_hours', '1')
            ->set('legs.1.start_at', now()->addDays(3)->format('Y-m-d\TH:i'))
            ->set('legs.1.car_details', 'Sedan')
            ->set('legs.1.rate', '20')
            ->set('legs.1.meet_greet', true)
            ->set('legs.1.meet_greet_name', 'Mr Helen');
        $this->assertSame(45.0, $page->instance()->grandTotal());
        $page->call('save')->assertHasNoErrors();

        $legs = LimoLeg::query()->orderBy('sequence')->get();
        $this->assertFalse($legs[0]->meet_greet);
        $this->assertTrue($legs[1]->meet_greet);
        $this->assertSame('Mr Helen', $legs[1]->meet_greet_name);
        $this->assertNull($legs[0]->meetGreetName());
        $this->assertSame('Mr Helen', $legs[1]->meetGreetName());

        $booking = LimoBooking::query()->sole();
        $this->assertTrue($booking->meet_greet);
        $this->assertSame(5.0, $booking->meet_greet_price);
        $this->assertSame(45.0, $booking->fare);

        // The copied trip text says it only on the trip that has it.
        $rows = app(LimoQueueRows::class);
        $this->assertStringNotContainsString('Meet & greet', $rows->whatsappText($legs[0]));
        $this->assertStringContainsString('Meet & greet: Mr Helen', $rows->whatsappText($legs[1]));
    }

    public function test_a_quotation_has_no_meet_and_greet_box(): void
    {
        Livewire::test(\Modules\Limousine\Livewire\QuotationForm::class)->assertDontSeeHtml('data-meet-greet');
    }
    public function test_the_migration_moves_an_old_booking_tick_to_its_first_trip_still_charged(): void
    {
        $customer = LimoCustomer::query()->create(['name' => 'Old Booking']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'status' => 'queue', 'payment_status' => 'unpaid'])
            ->forceFill(['meet_greet' => true, 'meet_greet_name' => 'Mr Old', 'meet_greet_price' => 6]);
        $booking->save();
        $cancelled = $booking->legs()->create(['sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_CANCELLED, 'rate' => 10, 'net_amount' => 10]);
        $open = $booking->legs()->create(['sequence' => 1, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_QUEUE, 'rate' => 10, 'net_amount' => 10]);

        $migration = require base_path('Modules/Limousine/database/migrations/2026_12_29_950110_add_meet_greet_to_limo_legs.php');
        $migration->down();
        $migration->up();

        $this->assertFalse((bool) LimoLeg::query()->find($cancelled->id)->meet_greet);
        $moved = LimoLeg::query()->find($open->id);
        $this->assertTrue($moved->meet_greet);
        $this->assertSame('Mr Old', $moved->meet_greet_name);
        $this->assertSame(6.0, $moved->meet_greet_price);
    }
    public function test_cancelling_the_trip_that_has_it_stops_charging_it(): void
    {
        $this->form()->call('addLeg')
            ->set('legs.1.from_location', 'Hotel')
            ->set('legs.1.to_location', 'Airport')
            ->set('legs.1.estimated_hours', '1')
            ->set('legs.1.start_at', now()->addDays(3)->format('Y-m-d\TH:i'))
            ->set('legs.1.car_details', 'Sedan')
            ->set('legs.1.rate', '20')
            ->set('legs.1.meet_greet', true)
            ->call('save')->assertHasNoErrors();
        $this->assertSame(45.0, LimoBooking::query()->sole()->fare);

        app(TripCancellation::class)->cancel(LimoLeg::query()->orderBy('sequence')->get()[1], 'Not needed');

        // The other trip stays, without the meet & greet that was on the cancelled one.
        $this->assertSame(20.0, LimoBooking::query()->sole()->fare);
    }
}
