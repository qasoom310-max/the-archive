<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Livewire\TripCrewPanel;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Services\LimoQueueRows;
use Modules\Limousine\Services\TripCrew;
use Modules\Limousine\Support\DriverTripLink;
use Modules\Limousine\Support\TripCopy;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * The trip number copies the trip's message as it stands when it is PRESSED,
 * not as it stood when the page was drawn.
 *
 * Ali and Abbas kept getting the old full message, without the driver's trip
 * and bills links, for trips that had a driver. The message rode in the page,
 * and a page is often older than the trip's driver: a phone keeps the ERP open
 * for days, Back puts the previous screen on from memory without asking the
 * server, and somebody else may have named the driver since. Two fixes had
 * already missed it (2026-12-03, 2026-12-04).
 *
 * Now the message is not in the page at all: every trip-number button asks the
 * server at the press, and says which message it copied. One test per way the
 * old message got out: a list brought back by Back or left open, the Car &
 * driver box, the preview, a changed driver, a driver who is only a typed
 * name, and a trip held back. NoPreDrawnTripMessageTest keeps the message
 * out of pages for good.
 */
final class LimoTripCopyTextTest extends TestCase
{
    use DatabaseMigrations;

    private const ADDRESS = 'Demo Tower, Road 1234, Seef';

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
        // A module's routes load at boot, before this test installed it.
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function signIn(bool $tripDetailsLocked = false): User
    {
        $user = User::factory()->create(['is_admin' => true]);
        $user->forceFill(['trip_details_locked' => $tripDetailsLocked])->save();
        $this->actingAs($user);

        return $user;
    }

    private function trip(string $reference = '20501'): LimoLeg
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Travel', 'phone' => '17000000']);
        $booking = LimoBooking::query()->create([
            'reference' => 'BK/' . $reference,
            'customer_id' => $customer->id,
            'pickup_at' => now()->addDay(),
            'status' => LimoBooking::STATUS_CONFIRMED,
        ]);

        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $booking->id,
            'sequence' => 0,
            'reference' => $reference,
            'status' => LimoLeg::STATUS_CONFIRMED,
            'start_at' => now()->addDay(),
            'from_location' => self::ADDRESS,
            'to_location' => 'Bahrain Airport',
            'rate' => 20, 'net_amount' => 20,
        ]);
        $leg->forceFill(['from_country' => 'BH', 'to_country' => 'BH'])->saveQuietly();

        return $leg->fresh() ?? $leg;
    }

    private function car(): Vehicle
    {
        $car = new Vehicle();
        $car->forceFill(['name' => 'GMC Yukon', 'color' => 'Black', 'plate_no' => '45213', 'status' => 'available'])->save();

        return $car;
    }

    private function driver(string $name = 'Rashid'): LimoDriver
    {
        $driver = new LimoDriver();
        $driver->forceFill(['name' => $name, 'phone' => '+973 3311 2233', 'active' => true])->save();

        return $driver;
    }

    /**
     * The trip-number button of one trip, read off a drawn page: the address
     * the press asks, and the page's version of the trip.
     *
     * @return array{url: string, version: string}
     */
    private function button(string $html, LimoLeg $leg): array
    {
        $found = preg_match(
            '#data-copy-url="([^"]*/trip/' . (int) $leg->id . '/copy-text[^"]*)"\s+data-copy-version="([^"]*)"#',
            $html,
            $m,
        );
        $this->assertSame(1, $found, 'The page has no trip-number button for trip ' . $leg->reference . '.');

        return ['url' => html_entity_decode($m[1], ENT_QUOTES), 'version' => $m[2]];
    }

    /** No part of the trip's message, in either of its two forms, is in the page. */
    private function assertHoldsNoMessage(string $html, LimoLeg $leg): void
    {
        $this->assertStringNotContainsString('data-copy="', $html);
        $this->assertStringNotContainsString('*Ref. # ' . $leg->reference . '*', $html);
        $this->assertStringNotContainsString('Pick up: ', $html);
        $this->assertStringNotContainsString('🚗 Trip: ', $html);
        $this->assertStringNotContainsString('🧾 Bills: ', $html);
        $this->assertStringNotContainsString('/d/', $html);
    }

    private function assertDriverLinkMessage(array $answer, LimoLeg $leg, string $driver): void
    {
        $this->assertSame(LimoQueueRows::COPY_DRIVER, $answer['kind']);
        $this->assertStringContainsString('*Ref. # ' . $leg->reference . '*', $answer['text']);
        $this->assertStringContainsString('Thank you ' . $driver . ' for being part of Wanaan', $answer['text']);
        $this->assertStringContainsString('🚗 Trip: ' . DriverTripLink::short($leg->refresh()), $answer['text']);
        $this->assertMatchesRegularExpression('#🧾 Bills: \S+/b/\S+#u', $answer['text']);
        $this->assertStringNotContainsString('Pick up', $answer['text']);
        $this->assertStringNotContainsString(self::ADDRESS, $answer['text']);
    }

    /**
     * THE BUG, in its two commonest forms: the list brought back by Back, and
     * the list left open while somebody else names the driver. Both are one
     * thing to the server: a Bookings list drawn while the trip had no driver
     * and NOT drawn again. Its trip number must copy the driver's short
     * message with both links, and the page must learn it is behind.
     */
    public function test_a_list_drawn_before_the_driver_was_named_copies_his_link_message(): void
    {
        $this->signIn();
        $leg = $this->trip();

        $page = Livewire::withQueryParams(['tab' => 'all'])->test(Bookings::class)->html();
        $drawn = $this->button($page, $leg);
        $this->assertHoldsNoMessage($page, $leg);

        // Pressed now, nobody drives it yet: the full details, and it says so.
        $before = $this->getJson($drawn['url'])->assertOk()->json();
        $this->assertSame(LimoQueueRows::COPY_FULL, $before['kind']);
        $this->assertStringContainsString('Pick up: ' . self::ADDRESS, $before['text']);
        $this->assertStringNotContainsString('/d/', $before['text']);

        // Named elsewhere, through the one door every screen uses.
        $this->assertSame([], app(TripCrew::class)->assign($leg, $this->car()->id, $this->driver()->id)['errors']);

        // The press, from that same old page.
        $answer = $this->getJson($drawn['url'])->assertOk()->json();
        $this->assertDriverLinkMessage($answer, $leg, 'Rashid');

        // And the page learns it is behind the trip, so it draws itself again.
        $this->assertNotSame($drawn['version'], $answer['version']);
    }

    /** The same on the Car & driver box (booking page, trip record), put back by Back. */
    public function test_a_car_and_driver_box_drawn_before_the_driver_was_named_copies_his_link_message(): void
    {
        $this->signIn();
        $leg = $this->trip();

        $box = Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id])->html();
        $drawn = $this->button($box, $leg);
        $this->assertHoldsNoMessage($box, $leg);

        $this->assertSame([], app(TripCrew::class)->assign($leg, $this->car()->id, $this->driver()->id)['errors']);

        $answer = $this->getJson($drawn['url'])->assertOk()->json();
        $this->assertDriverLinkMessage($answer, $leg, 'Rashid');
        $this->assertNotSame($drawn['version'], $answer['version']);
    }

    /** And on the booking preview, left open while the driver is named. */
    public function test_a_preview_drawn_before_the_driver_was_named_copies_his_link_message(): void
    {
        $this->signIn();
        $leg = $this->trip();

        $list = Livewire::withQueryParams(['tab' => 'all'])->test(Bookings::class)->call('openPreview', (int) $leg->legable_id);
        $html = $list->html();
        $this->assertStringContainsString('Booking preview', $html);
        $this->assertHoldsNoMessage($html, $leg);
        // The trip is on the page twice (its row and the preview), with the same button.
        $this->assertSame(2, substr_count($html, 'data-copy-url="' . e(TripCopy::url($leg)) . '"'));

        $this->assertSame([], app(TripCrew::class)->assign($leg, $this->car()->id, $this->driver()->id)['errors']);

        $this->assertDriverLinkMessage($this->getJson(TripCopy::url($leg))->assertOk()->json(), $leg, 'Rashid');
    }

    /** A page drawn for one driver must not hand his name and links to the next one. */
    public function test_a_page_drawn_for_one_driver_copies_the_message_of_the_driver_on_the_trip_now(): void
    {
        $this->signIn();
        $leg = $this->trip();
        $car = $this->car();
        $first = $this->driver('Rashid');
        $second = $this->driver('Yousif');
        app(TripCrew::class)->assign($leg, $car->id, $first->id);

        $page = Livewire::withQueryParams(['tab' => 'all'])->test(Bookings::class)->html();
        $drawn = $this->button($page, $leg);
        $this->assertHoldsNoMessage($page, $leg);

        app(TripCrew::class)->assign($leg->refresh(), $car->id, $second->id);

        $answer = $this->getJson($drawn['url'])->assertOk()->json();
        $this->assertDriverLinkMessage($answer, $leg, 'Yousif');
        $this->assertStringNotContainsString('Rashid', $answer['text']);
        $this->assertNotSame($drawn['version'], $answer['version']);
    }

    /**
     * The look-alike: a driver's NAME on the trip (typed in, or imported) and
     * no driver from the register. The trip reads as having a driver, and still
     * gets the full message, because there is nobody to make links for. It must
     * not pass unseen: the answer says "full", the log gets a tell-tale (the
     * trip's id only), and the screens mark the name "Not linked" with the way
     * to put it right.
     */
    public function test_a_driver_who_is_only_a_typed_name_is_said_so_and_leaves_a_tell_tale(): void
    {
        $this->signIn();
        $leg = $this->trip();
        $leg->forceFill(['driver' => 'Rashid', 'vehicle' => 'GMC Yukon'])->saveQuietly();

        Log::spy();
        $answer = $this->getJson(TripCopy::url($leg))->assertOk()->json();

        $this->assertSame(LimoQueueRows::COPY_FULL, $answer['kind']);
        $this->assertStringContainsString('Pick up: ' . self::ADDRESS, $answer['text']);
        $this->assertStringNotContainsString('/d/', $answer['text']);
        Log::shouldHaveReceived('warning')->once()->with(TripCopy::NAME_ONLY_NOTE, ['leg' => (int) $leg->id, 'workspace' => 0]);

        $list = Livewire::withQueryParams(['tab' => 'all'])->test(Bookings::class)->html();
        $this->assertStringContainsString('data-driver-not-linked', $list);
        $this->assertStringContainsString('Not linked', $list);
        $this->assertStringContainsString('wire:click="openAssign(' . $leg->id . ')"', $list);

        $box = Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id])->html();
        $this->assertStringContainsString('data-driver-not-linked', $box);
        $this->assertStringContainsString('A typed name only. Assign the driver so he gets his trip link and bills link.', $box);
    }

    /** The mark and the tell-tale are for that one case, not for every trip. */
    public function test_a_linked_driver_no_driver_and_a_finished_trip_are_not_marked(): void
    {
        $this->signIn();

        // Nobody on it at all: the full message by design, nothing to report.
        $open = $this->trip('20502');
        Log::spy();
        $this->assertSame(LimoQueueRows::COPY_FULL, $this->getJson(TripCopy::url($open))->assertOk()->json('kind'));
        Log::shouldNotHaveReceived('warning');

        // A driver from the register.
        $linked = $this->trip('20503');
        app(TripCrew::class)->assign($linked, $this->car()->id, $this->driver()->id);
        $this->assertSame(LimoQueueRows::COPY_DRIVER, $this->getJson(TripCopy::url($linked))->assertOk()->json('kind'));
        Log::shouldNotHaveReceived('warning');

        // A typed name on a trip that is over: a record, not something to chase.
        $done = $this->trip('20504');
        $done->forceFill(['driver' => 'Old Login', 'status' => LimoLeg::STATUS_COMPLETED])->saveQuietly();
        $this->assertTrue($done->refresh()->driverIsNameOnly());
        $this->assertFalse($done->driverNotLinked());

        $list = Livewire::withQueryParams(['tab' => 'all'])->test(Bookings::class)->html();
        $this->assertStringNotContainsString('data-driver-not-linked', $list);
        foreach ([$open, $linked] as $leg) {
            $this->assertStringNotContainsString('data-driver-not-linked', Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id])->html());
        }
    }

    /**
     * With the driver on the trip, the screens that copy its message hold
     * neither his message, nor his links, nor the full details that would go
     * out instead. (The trip record shows his trip link to open, in plain
     * sight; nothing there copies it.)
     */
    public function test_no_copying_screen_holds_the_message_of_a_trip_that_has_its_driver(): void
    {
        $this->signIn();
        $leg = $this->trip();
        $this->assertSame([], app(TripCrew::class)->assign($leg, $this->car()->id, $this->driver()->id)['errors']);
        $link = (string) DriverTripLink::short($leg->refresh());
        $this->assertNotSame('', $link);

        $list = Livewire::withQueryParams(['tab' => 'all'])->test(Bookings::class)->call('openPreview', (int) $leg->legable_id)->html();
        $box = Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id])->html();

        foreach (['the Bookings list and preview' => $list, 'the Car & driver box' => $box] as $screen => $html) {
            $this->assertHoldsNoMessage($html, $leg);
            $this->assertStringNotContainsString($link, $html, 'The driver\'s trip link is written into ' . $screen . '.');
            $this->assertStringNotContainsString('for being part of Wanaan', $html, 'The driver\'s message is written into ' . $screen . '.');
        }
    }

    /**
     * List rows, the booking preview and the Car & driver box: one button. It
     * asks the server, holds no message to fall back on, and has the words for
     * each outcome: which message was copied, or that nothing was (no
     * connection, or a browser that refused the clipboard).
     */
    public function test_every_trip_number_button_asks_the_server_and_can_say_it_did_not_copy(): void
    {
        $this->signIn();
        $leg = $this->trip();
        $asks = 'data-copy-url="' . e(TripCopy::url($leg)) . '"';
        $press = e('$store.limoTrip.press($el, $data, $wire)');

        $list = Livewire::withQueryParams(['tab' => 'all'])->test(Bookings::class);
        $this->assertSame(1, substr_count($list->html(), $asks));

        $list->call('openPreview', (int) $leg->legable_id);
        $this->assertSame(2, substr_count($list->html(), $asks));

        $box = Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id])->html();
        $this->assertSame(1, substr_count($box, $asks));

        foreach ([$list->html(), $box] as $html) {
            $buttons = substr_count($html, 'data-copy-url="');
            $this->assertGreaterThan(0, $buttons);
            $this->assertSame($buttons, substr_count($html, $press));
            $this->assertHoldsNoMessage($html, $leg);

            // Every button can say each of its three outcomes.
            $this->assertSame($buttons, substr_count($html, 'data-copied-driver'));
            $this->assertSame($buttons, substr_count($html, 'data-copied-full'));
            $this->assertSame($buttons, substr_count($html, 'data-copy-failed'));
            $this->assertStringContainsString('Driver link copied', $html);
            $this->assertStringContainsString('Full details copied — no driver linked', $html);
            $this->assertStringContainsString('Not copied — press again', $html);

            // Both screens draw themselves again when someone comes back to them.
            $this->assertStringContainsString('data-redraw-on-return', $html);
        }
    }

    public function test_a_page_just_drawn_is_not_behind_and_the_answer_is_never_stored(): void
    {
        $this->signIn();
        $leg = $this->trip();
        app(TripCrew::class)->assign($leg, $this->car()->id, $this->driver()->id);

        $drawn = $this->button(Livewire::withQueryParams(['tab' => 'all'])->test(Bookings::class)->html(), $leg);
        $response = $this->getJson($drawn['url'])->assertOk();

        // Same trip, nothing changed since: the page has no reason to redraw.
        $this->assertSame($drawn['version'], $response->json('version'));
        $this->assertSame(['text', 'kind', 'version'], array_keys($response->json()));
        // An answer a browser could replay later would bring the old message back.
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_only_someone_who_may_see_bookings_gets_the_message(): void
    {
        $this->signIn();
        $leg = $this->trip();
        $url = TripCopy::url($leg);

        // A trip that is not there (deleted since the page was drawn).
        $this->getJson(TripCopy::url((new LimoLeg())->forceFill(['id' => 999999])))->assertNotFound();

        // A quotation's trip is not a booking's.
        $quoted = LimoLeg::query()->create([
            'legable_type' => LimoQuotation::class, 'legable_id' => 1, 'sequence' => 0, 'reference' => 'Q-1',
            'status' => LimoLeg::STATUS_QUEUE, 'from_location' => self::ADDRESS, 'rate' => 5, 'net_amount' => 5,
        ]);
        $this->getJson(TripCopy::url($quoted))->assertNotFound();

        // Signed in, with no permission on bookings.
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->getJson($url)->assertForbidden();

        // Signed out.
        Auth::logout();
        $this->getJson($url)->assertUnauthorized();
    }

    /** Another business database is active now: its trip of the same number is somebody else's. */
    public function test_a_page_from_another_database_is_not_answered(): void
    {
        $this->signIn();
        $leg = $this->trip();
        $path = '/app/limousine/trip/' . $leg->id . '/copy-text';

        $this->assertSame($path . '?ws=0', TripCopy::url($leg));
        $this->getJson($path . '?ws=0')->assertOk();
        $this->getJson($path . '?ws=7')->assertStatus(409)->assertJsonMissingPath('text');
        $this->getJson($path)->assertStatus(409)->assertJsonMissingPath('text');
    }

    /** Held back from a person who sees trips only once crewed, exactly as on the list. */
    public function test_a_held_back_trip_gives_nothing_until_it_has_its_car_and_driver(): void
    {
        $this->signIn(tripDetailsLocked: true);
        $leg = $this->trip();
        $url = TripCopy::url($leg);

        $held = $this->getJson($url)->assertOk()->json();
        $this->assertSame('', $held['text']);
        $this->assertSame(LimoQueueRows::COPY_NONE, $held['kind']);

        // The list offers nothing to press for it either.
        $list = Livewire::withQueryParams(['tab' => 'all'])->test(Bookings::class)->html();
        $this->assertStringContainsString('data-copy-locked', $list);
        $this->assertStringNotContainsString('data-copy-url="', $list);

        app(TripCrew::class)->assign($leg, $this->car()->id, $this->driver()->id);

        $this->assertDriverLinkMessage($this->getJson($url)->assertOk()->json(), $leg, 'Rashid');
    }
}
