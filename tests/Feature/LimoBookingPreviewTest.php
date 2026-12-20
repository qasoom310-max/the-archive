<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\Auth\ModelAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Tests\TestCase;

/**
 * Quick-preview dialog on the bookings list: a glance at the whole job —
 * customer, every trip, money — from the reference cell, without leaving the
 * list or committing to the full booking page.
 */
final class LimoBookingPreviewTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        // The sample trips are dated September 2026 and are read on the Queue
        // tab, which lists only trips still to come: stand before them.
        \Illuminate\Support\Carbon::setTestNow('2026-09-01 08:00:00');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    private function booking(): LimoBooking
    {
        $customer = LimoCustomer::query()->create(['name' => 'Helen Friberg', 'phone' => '33112233']);

        $booking = LimoBooking::query()->create([
            'reference' => 'LIMO/14602',
            'customer_id' => $customer->id,
            'status' => LimoBooking::STATUS_QUEUE,
            'fare' => 45.0,
            'amount' => 45.0,
            'advance' => 20.0,
            'notes' => 'Meet at arrivals hall',
        ]);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => LimoLeg::TYPE_TRANSFER,
            'from_location' => 'Airport', 'to_location' => 'Hotel',
            'start_at' => '2026-09-05 09:00:00', 'days' => 1,
            'rate' => 45.0, 'rate_basis' => 'trip', 'net_amount' => 45.0,
            'status' => LimoLeg::STATUS_QUEUE,
        ]);

        return $booking;
    }

    public function test_opening_the_preview_loads_the_booking_with_its_legs(): void
    {
        $booking = $this->booking();

        Livewire::test(Bookings::class)
            ->call('openPreview', $booking->id)
            ->assertSet('previewingId', $booking->id)
            ->assertSee('LIMO/14602')
            ->assertSee('Helen Friberg')
            ->assertSee('Airport')
            ->assertSee('Hotel')
            ->assertSee('Meet at arrivals hall');
    }

    public function test_closing_the_preview_clears_it(): void
    {
        $booking = $this->booking();

        Livewire::test(Bookings::class)
            ->call('openPreview', $booking->id)
            ->call('closePreview')
            ->assertSet('previewingId', null);
    }

    /**
     * Read-only: anyone who may see the queue may open the preview, unlike
     * Edit/Assign/Collect which all require Write.
     */
    public function test_read_access_alone_can_open_the_preview(): void
    {
        $booking = $this->booking();

        $this->grantEveryone('limousine.booking');
        $this->readOnly('limousine.booking');
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        Livewire::test(Bookings::class)
            ->call('openPreview', $booking->id)
            ->assertSet('previewingId', $booking->id);
    }

    /**
     * The reference in the queue copies the trip to the clipboard on click —
     * reverted 2026-09-16 after the office asked for the old behaviour back.
     * It briefly opened the preview instead; the preview itself is still
     * reachable from the just-saved banner's "View" link.
     */
    public function test_the_reference_in_the_queue_copies_the_trip_instead_of_opening_the_preview(): void
    {
        $booking = $this->booking();
        $leg = $booking->legs()->firstOrFail();

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringNotContainsString("wire:click=\"openPreview({$booking->id})\"", $html);
        $this->assertStringContainsString('store.limoTrip.press', $html);
        $this->assertStringContainsString('Copy trip details for WhatsApp', $html);
        $this->assertStringContainsString($leg->reference, $html);
    }

    /**
     * Six columns do not fit a phone. The wrapper used to be `overflow-hidden`
     * (for the rounded corners), which CUT the vehicle, the status and every
     * amount off with no way to reach them — the preview was unusable on the
     * phone the drivers' desk actually runs it on.
     */
    public function test_the_preview_table_scrolls_sideways_on_a_phone(): void
    {
        $booking = $this->booking();

        $html = Livewire::test(Bookings::class)->call('openPreview', $booking->id)->html();

        $table = strstr($html, '<th class="whitespace-nowrap px-3 py-2 text-start">', true);
        $this->assertIsString($table, 'The preview trip table has been rewritten — re-point this guard.');

        // The wrapper immediately around it lets the overflow be reached.
        $at = strrpos($table, '<div ');
        $this->assertNotFalse($at);
        $wrapper = substr($table, $at);
        $this->assertStringContainsString('overflow-x-auto', $wrapper);
        $this->assertStringNotContainsString('overflow-hidden', $wrapper);

        // …and the columns keep a readable width instead of each one wrapping
        // into a stack of single words to fit the screen.
        $this->assertStringContainsString('min-w-[38rem]', $html);
    }

    /** Closed, the copy action is nowhere on the page; open, it is — per leg. */
    public function test_the_preview_offers_a_copy_button_per_leg(): void
    {
        $booking = $this->booking();

        Livewire::test(Bookings::class)
            ->call('openPreview', $booking->id)
            ->assertSee('Copy trip details for WhatsApp');
    }

    /**
     * The yellow banner shown right after booking/editing carries the id of
     * the booking that was just saved, and its "View" button opens that
     * booking's preview directly.
     */
    public function test_the_success_banner_offers_a_view_button_that_opens_that_booking(): void
    {
        $booking = $this->booking();
        session()->flash('booking_status', 'Booking done successfully. Ref. # 10021');
        session()->flash('booking_status_id', $booking->id);

        // The owner's call (2026-11-24): the banner opens the FULL booking, not the preview.
        $html = Livewire::test(Bookings::class)->html();
        $this->assertStringContainsString('data-banner-open-booking', $html);
        $this->assertStringContainsString('/app/limousine/booking/' . $booking->id . '"', $html);
    }

    /**
     * The banner's 3-dot menu holds just View and ONE payment link, for the
     * whole booking (it pays every trip). No View button outside it.
     */
    public function test_the_success_banner_menu_offers_view_and_one_payment_link_for_all_trips(): void
    {
        $config = \Modules\Limousine\Models\LimoPortalConfiguration::current();
        $config->portal_url = 'https://wanaan-bh.com';
        $config->shared_secret = 'secret';
        $config->enabled = true;
        $config->save();

        $booking = $this->booking();
        $return = $booking->legs()->create([
            'sequence' => 1, 'service_type' => LimoLeg::TYPE_TRANSFER,
            'from_location' => 'Hotel', 'to_location' => 'Airport',
            'start_at' => '2026-09-08 18:00:00', 'days' => 1,
            'rate' => 45.0, 'rate_basis' => 'trip', 'net_amount' => 45.0,
            'status' => LimoLeg::STATUS_QUEUE,
        ]);
        $first = $booking->legs()->orderBy('sequence')->firstOrFail();
        session()->flash('booking_status', 'Booking done successfully.');
        session()->flash('booking_status_id', $booking->id);

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringContainsString('data-saved-booking-actions', $html);
        $this->assertSame(1, substr_count($html, 'data-banner-open-booking'), 'Open full booking lives only in the menu.');
        $this->assertSame(1, substr_count($html, 'data-banner-payment-link'), 'One link for the whole booking.');
        $this->assertStringContainsString(e(__('Create payment link — all trips')), $html);
        $this->assertStringNotContainsString(e(__('Create payment link — trip :ref', ['ref' => $return->reference])), $html);
        $this->assertStringContainsString("wire:click=\"openPaymentLink({$first->id})\"", $html);
    }

    /** The banner shows the trip's details under the reference, and copies them with it. */
    public function test_the_success_banner_shows_the_trip_details(): void
    {
        $booking = $this->booking();
        $booking->update(['pax_name' => 'Mr Lars']);
        $booking->legs()->update(['vehicle_details' => 'GMC Yukon']);
        session()->flash('booking_status', 'Booking done successfully. Ref. # 10021');
        session()->flash('booking_status_id', $booking->id);

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringContainsString('data-saved-trip', $html);
        foreach (['05-Sep-26 · 09:00', 'Pick up: Airport', 'Drop off: Hotel', 'Car type: GMC Yukon', 'PAX: Mr Lars'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        // Copied together with the message.
        $this->assertStringContainsString('Ref. # 10021\n\nDate: 05-Sep-26', $html);
    }

    /** Two trips: each "done" line sits above its own details, notes come last. */
    public function test_each_trips_done_line_sits_above_its_own_details(): void
    {
        $booking = $this->booking();
        $booking->legs()->create([
            'sequence' => 1, 'service_type' => LimoLeg::TYPE_TRANSFER,
            'from_location' => 'Hotel', 'to_location' => 'Stadium',
            'start_at' => '2026-09-07 10:00:00', 'days' => 1,
            'rate' => 45.0, 'rate_basis' => 'trip', 'net_amount' => 45.0,
            'status' => LimoLeg::STATUS_QUEUE,
        ]);
        [$first, $second] = $booking->legs()->orderBy('sequence')->pluck('reference')->map(static fn ($r): string => (string) $r)->all();
        session()->flash('booking_status', "Booking done successfully. Ref. # {$first}\nBooking done successfully. Ref. # {$second}\nReceipt RCP/00001 issued.");
        session()->flash('booking_status_id', $booking->id);

        $html = Livewire::test(Bookings::class)->html();

        // On screen: line 1, trip 1, line 2, trip 2, then the note.
        $order = array_map(static fn (string $n): int|false => strpos($html, $n), [
            "Booking done successfully. Ref. # {$first}", 'Drop off: Hotel',
            "Booking done successfully. Ref. # {$second}", 'Drop off: Stadium',
            'Receipt RCP/00001 issued.',
        ]);
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);

        // And copied the same way.
        $this->assertStringContainsString(
            "Booking done successfully. Ref. # {$first}\\n\\nRef. # {$first}\\nDate: 05-Sep-26",
            $html,
        );
        $this->assertStringContainsString(
            "Drop off: Hotel",
            (string) strstr((string) strstr($html, "Booking done successfully. Ref. # {$first}\\n\\n"), "Booking done successfully. Ref. # {$second}\\n\\nRef. # {$second}", true),
        );
    }

    /** No flashed id (a plain status message, or none at all) — no View button. */
    public function test_no_view_button_without_a_flashed_booking_id(): void
    {
        session()->flash('booking_status', 'Trip cancelled.');

        $html = Livewire::test(Bookings::class)->html();

        $this->assertStringNotContainsString('wire:click="openPreview(', $html);
    }

    /** Creating a booking flashes its id, so the very next page can offer View. */
    public function test_saving_a_new_booking_flashes_its_id_for_the_banners_view_button(): void
    {
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);

        Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Sara')
            ->set('payment_method', 'cash')
            ->set('legs.0.service_type', 'transfer')
            ->set('legs.0.from_location', 'Airport')
            ->set('legs.0.to_location', 'City Centre')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', '2026-07-01T14:30')
            ->set('legs.0.rate', 18.5)
            ->set('legs.0.car_details', 'Sedan')
            ->set('legs.0.rate_basis', 'trip')
            ->call('save')
            ->assertHasNoErrors();

        $booking = LimoBooking::query()->sole();
        $this->assertSame($booking->id, session('booking_status_id'));
    }

    /** Downgrade a global grant to read-only. */
    private function readOnly(string $model): void
    {
        ModelAccess::query()
            ->where('model', $model)
            ->whereNull('group_id')
            ->update(['perm_write' => false, 'perm_create' => false, 'perm_unlink' => false]);
    }
}
