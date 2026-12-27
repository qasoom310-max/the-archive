<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Notifications\NotificationCenter;
use App\Erp\Settings\Setting;
use App\Erp\Tenancy\WorkspaceManager;
use App\Mail\CustomerDocumentMail;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Limousine\Http\Controllers\PaymentCallbackController;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Support\PortalSignature;
use Modules\Rental\Http\Controllers\FareCatalogueApiController;
use Modules\Rental\Livewire\FareCatalogueSettings;
use Modules\Rental\Livewire\OrderForm;
use Modules\Rental\Models\DeliveryPlace;
use Modules\Rental\Models\FareBookingRequest;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\RentalCatalogueConfiguration;
use Modules\Rental\Models\RentalExtra;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\FareBookingRequests;
use Modules\Rental\Services\FareCatalogue;
use Modules\Rental\Support\SafeWebsiteUrl;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Rent Car Fares step 4 — booking requests from the website (REQUEST mode):
 * signed and re-priced on arrival, a draft order for the desk, the office
 * emailed and alerted, then confirm (Tap link) or decline, paid → confirmed.
 */
final class RentalFareBookingRequestTest extends TestCase
{
    use DatabaseMigrations;

    private const SECRET = 'catalogue-secret-for-the-website-0123456789abcdef';

    private const PORTAL_SECRET = 'portal-secret-for-tap-links';

    private int $ws;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('rental');
        // A module's provider boots only on the request AFTER it is installed;
        // boot it here so its bell alerts and the paid-link listener are live.
        (new \Modules\Rental\Providers\RentalServiceProvider(app()))->boot();
        $this->ws = (int) app(WorkspaceManager::class)->ensureMain()->getKey();
        $this->withoutDefer();
        Mail::fake();
        Http::fake(['*/wp-json/wanaan/v1/booking' => Http::response(['url' => 'https://wanaan-bh.com/service-order/tok1', 'token' => 'tok1'], 200), '*' => Http::response([], 200)]);
        SafeWebsiteUrl::$resolver = static fn (string $host): array => ['93.184.216.34'];
        RentalCatalogueConfiguration::query()->create(['shared_secret' => self::SECRET, 'enabled' => true]);
        Setting::set('mail.customer_documents', true);
        Carbon::setTestNow(Carbon::parse('2026-12-08 09:00', 'Asia/Bahrain'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        FareCatalogue::resetPending();
        SafeWebsiteUrl::$resolver = null;
        parent::tearDown();
    }

    private function car(string $sourcing = FareCar::SOURCING_OWNED): FareCar
    {
        return FareCar::query()->create([
            'name_en' => 'Toyota Crown', 'name_ar' => 'تويوتا كراون', 'slug' => 'toyota-crown', 'active' => true, 'sourcing' => $sourcing,
            'rate_1d' => 20, 'rate_1d_enabled' => true, 'rate_3d' => 18, 'rate_3d_enabled' => true,
            'rate_7d' => 15, 'rate_7d_enabled' => true, 'deposit' => 50,
        ]);
    }

    private function vehicle(FareCar $car): Vehicle
    {
        $vehicle = Vehicle::query()->create([
            'name' => 'TOYOTA CROWN', 'plate_no' => 'PLATE-1', 'daily_rate' => 20, 'is_outside' => false, 'active' => true,
            'registration_expiry' => '2027-12-31', 'insurance_expiry' => '2027-12-31',
        ]);
        $car->vehicles()->attach($vehicle->id);

        return $vehicle;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return $overrides + [
            'request_key' => 'key-0123456789abcdef',
            'pickup' => '2026-12-10T10:00',
            'return' => '2026-12-13T10:00',
            'customer' => ['name' => 'Sara Ahmed', 'phone' => '3900 1234', 'email' => 'sara@example.com', 'notes' => 'Flight GF 12'],
            'language' => 'en',
        ];
    }

    /** @param  array<string, mixed>|null  $body */
    private function ask(?array $body, string $slug = 'toyota-crown', ?string $secret = self::SECRET): Response
    {
        $path = '/api/v1/workspaces/' . $this->ws . '/rent-cars/' . $slug . '/booking-request';
        $raw = (string) json_encode($body);
        $ts = (string) time();
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($secret !== null) {
            $headers['HTTP_X_WANAAN_TIMESTAMP'] = $ts;
            $headers['HTTP_X_WANAAN_SIGNATURE'] = PortalSignature::signRequest('POST', $path, $raw, $ts, $secret);
        }

        return app(FareCatalogueApiController::class)->bookingRequest(Request::create($path, 'POST', [], [], [], $headers, $raw), (string) $this->ws, $slug);
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    private function mailText(CustomerDocumentMail $mail): string
    {
        $d = $mail->document;

        return $d->subject . ' ' . implode(' ', $d->paragraphs) . ' ' . implode(' ', array_map(static fn (array $f): string => $f[0] . ': ' . $f[1], $d->facts));
    }

    public function test_a_request_is_repriced_raises_a_draft_order_with_the_quote_total_and_is_idempotent(): void
    {
        $car = $this->car();
        $this->vehicle($car);
        $place = DeliveryPlace::query()->create(['name_en' => 'Airport', 'name_ar' => 'المطار', 'fee' => 5, 'active' => true]);
        $seat = RentalExtra::query()->create(['name_en' => 'Child seat', 'name_ar' => 'مقعد طفل', 'price' => 2, 'per' => 'day', 'active' => true]);

        $this->assertSame(401, $this->ask($this->body(), secret: null)->getStatusCode());

        // The website's own "total" is ignored: the ERP prices it.
        $response = $this->ask($this->body(['drop_off_place_id' => $place->id, 'extras' => [['id' => $seat->id, 'qty' => 1]], 'total' => 1]));
        $this->assertSame(201, $response->getStatusCode());
        $json = $this->decode($response);
        $this->assertSame('WR/00001', $json['request']['reference']);
        $this->assertTrue($json['request']['created']);

        // 3 days × 18 = 54, airport 5, seat 3 × 2 = 6 → 65, VAT 6.5 → 71.5.
        $request = FareBookingRequest::query()->sole();
        $this->assertEqualsWithDelta(71.5, $request->total, 0.0005);
        $this->assertSame('+97339001234', $request->phone);
        $this->assertSame('Airport', $request->drop_off_place);

        $order = RentalOrder::query()->findOrFail($request->rental_order_id);
        $this->assertSame(RentalOrder::STATE_DRAFT, $order->state);
        $this->assertNull($order->vehicle_id, 'The team picks the car.');
        $this->assertTrue($order->delivery_taxed);
        $this->assertEqualsWithDelta(71.5, $order->total, 0.0005, 'The order gives exactly the quote total.');
        $this->assertEqualsWithDelta(6.5, $order->vat_amount, 0.0005);
        $this->assertEqualsWithDelta(50.0, $order->deposit, 0.0005);
        $this->assertStringContainsString('WR/00001', (string) $order->notes);

        // The same delivery again (a retry): the first request, no second order.
        $again = $this->ask($this->body(['drop_off_place_id' => $place->id, 'extras' => [['id' => $seat->id, 'qty' => 1]], 'total' => 1]));
        $this->assertSame(200, $again->getStatusCode());
        $this->assertFalse($this->decode($again)['request']['created']);
        $this->assertSame(1, RentalOrder::query()->count());

        // The same key with a different booking is refused.
        $this->assertSame(409, $this->ask($this->body(['return' => '2026-12-15T10:00']))->getStatusCode());
    }

    public function test_bad_input_an_unavailable_car_and_floods_are_refused(): void
    {
        $car = $this->car();
        $this->vehicle($car);

        $this->assertSame(422, $this->ask($this->body(['customer' => ['name' => 'Sara', 'phone' => '12']]))->getStatusCode());
        $this->assertSame(422, $this->ask($this->body(['request_key' => 'short']))->getStatusCode());
        $this->assertSame(422, $this->ask($this->body(['customer' => ['name' => 'Sara', 'phone' => '+44 7700 900123']]))->getStatusCode(), 'Outside the GCC.');
        $this->assertSame(400, (function () {
            $path = '/api/v1/workspaces/' . $this->ws . '/rent-cars/toyota-crown/booking-request';
            $ts = (string) time();

            return app(FareCatalogueApiController::class)->bookingRequest(Request::create($path, 'POST', [], [], [], [
                'HTTP_X_WANAAN_TIMESTAMP' => $ts,
                'HTTP_X_WANAAN_SIGNATURE' => PortalSignature::signRequest('POST', $path, 'not json', $ts, self::SECRET),
            ], 'not json'), (string) $this->ws, 'toyota-crown');
        })()->getStatusCode());

        // A phone number may ask five times an hour.
        for ($i = 0; $i < FareBookingRequests::MAX_PER_CONTACT_PER_HOUR; $i++) {
            $this->assertSame(201, $this->ask($this->body(['request_key' => 'flood-key-000000' . $i, 'pickup' => '2026-12-' . (10 + $i * 3) . 'T10:00', 'return' => '2026-12-' . (11 + $i * 3) . 'T10:00']))->getStatusCode());
        }
        $this->assertSame(429, $this->ask($this->body(['request_key' => 'flood-key-0000099', 'pickup' => '2027-01-20T10:00', 'return' => '2027-01-21T10:00']))->getStatusCode());

        // Our only car is out on those dates.
        $other = FareCar::query()->create(['name_en' => 'Ford Taurus', 'slug' => 'ford-taurus', 'active' => true, 'rate_1d' => 30, 'rate_1d_enabled' => true]);
        $vehicle = Vehicle::query()->create(['name' => 'FORD TAURUS', 'plate_no' => 'PLATE-2', 'daily_rate' => 30, 'active' => true, 'registration_expiry' => '2027-12-31', 'insurance_expiry' => '2027-12-31']);
        $other->vehicles()->attach($vehicle->id);
        RentalOrder::query()->create(['vehicle_id' => $vehicle->id, 'start_date' => '2026-12-09', 'end_date' => '2026-12-20', 'rate_type' => 'daily', 'rate' => 30, 'state' => RentalOrder::STATE_ACTIVE]);
        $busy = $this->ask($this->body(['request_key' => 'busy-key-0123456789', 'customer' => ['name' => 'Ali', 'phone' => '36000000']]), 'ford-taurus');
        $this->assertSame(409, $busy->getStatusCode());
        $this->assertSame('not available', $this->decode($busy)['error']);

        // Instant mode is not built: the API says so rather than taking money.
        RentalCatalogueConfiguration::query()->update(['booking_mode' => RentalCatalogueConfiguration::MODE_INSTANT]);
        $this->assertSame(422, $this->ask($this->body(['request_key' => 'instant-key-0123456']))->getStatusCode());
    }

    public function test_the_office_is_emailed_and_alerted_and_the_customer_told_it_was_received(): void
    {
        $car = $this->car(FareCar::SOURCING_ON_REQUEST);
        $this->ask($this->body(['customer' => ['name' => 'Sara <b>Ahmed</b>', 'phone' => '+973 3900 1234', 'email' => 'sara@example.com', 'notes' => '**Bold** request']]));

        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo(FareBookingRequests::DEFAULT_NOTIFY_EMAIL)
            && str_contains($this->mailText($m), 'Toyota Crown (on request)')
            && str_contains($this->mailText($m), '+97339001234'));
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('sara@example.com')
            && str_contains($m->document->subject, 'We received your booking request WR/00001'));
        // Markdown stars from the customer never reach the email as bold.
        $this->assertStringNotContainsString('*', (string) FareBookingRequest::query()->sole()->notes);

        // Staff who handle orders see it on the bell (and so on their phones).
        $staff = User::factory()->create(['is_admin' => true]);
        $items = app(NotificationCenter::class)->forUser($staff);
        $this->assertTrue(collect($items)->contains(fn ($i): bool => $i->title === 'Website booking requests waiting'));

        // A configured office list replaces the default.
        RentalCatalogueConfiguration::query()->update(['notify_emails' => 'desk@wanaan.test, boss@wanaan.test']);
        Mail::fake();
        $this->ask($this->body(['request_key' => 'second-key-01234567', 'pickup' => '2026-12-20T10:00', 'return' => '2026-12-21T10:00']));
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('desk@wanaan.test'));
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('boss@wanaan.test'));
        Mail::assertNotSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo(FareBookingRequests::DEFAULT_NOTIFY_EMAIL));
        $this->assertSame(FareCar::SOURCING_ON_REQUEST, $car->refresh()->sourcing);
    }

    public function test_a_request_left_over_an_hour_reminds_the_managers_once(): void
    {
        $this->vehicle($this->car());
        RentalCatalogueConfiguration::query()->update(['manager_emails' => 'manager@wanaan.test']);
        $this->ask($this->body());
        Mail::fake();

        Carbon::setTestNow(Carbon::now()->addMinutes(30));
        $this->assertSame(0, app(FareBookingRequests::class)->remindOverdue());

        Carbon::setTestNow(Carbon::now()->addMinutes(31));
        $this->assertSame(1, app(FareBookingRequests::class)->remindOverdue());
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('manager@wanaan.test') && str_contains($this->mailText($m), 'WR/00001'));

        $this->assertSame(0, app(FareBookingRequests::class)->remindOverdue(), 'Once only.');
    }

    public function test_confirm_needs_a_car_then_sends_a_tap_link_and_payment_confirms_with_the_invoice(): void
    {
        $car = $this->car();
        $vehicle = $this->vehicle($car);
        $this->ask($this->body());
        $request = FareBookingRequest::query()->sole();
        $order = RentalOrder::query()->findOrFail($request->rental_order_id);
        LimoPortalConfiguration::query()->create(['portal_url' => 'https://wanaan-bh.com', 'shared_secret' => self::PORTAL_SECRET, 'enabled' => true]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Mail::fake();

        // No car on the order yet: refused, still waiting.
        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->assertSee('Website request')
            ->call('confirmWebsiteRequest')
            ->assertSet('websiteError', 'Choose the car on the order first (one of ours, or the outside car from the supplier), save, then confirm.');
        $this->assertSame(FareBookingRequest::STATUS_RECEIVED, $request->refresh()->status);

        $order->vehicle_id = $vehicle->id;
        $order->save();
        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->call('confirmWebsiteRequest')
            ->assertSet('websiteError', '')
            ->assertSet('websiteLink', 'https://wanaan-bh.com/service-order/tok1');

        $request->refresh();
        $this->assertSame(FareBookingRequest::STATUS_PAYMENT_SENT, $request->status);
        $link = LimoPaymentLink::query()->findOrFail($request->payment_link_id);
        $this->assertEqualsWithDelta((float) $order->refresh()->balance, (float) $link->amount, 0.0005);
        $this->assertEqualsWithDelta(59.4, (float) $link->amount, 0.0005, '3 × 18 + VAT, deposit not online.');
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('sara@example.com')
            && ($m->document->button['url'] ?? '') === 'https://wanaan-bh.com/service-order/tok1');

        // A second confirm can't raise a second link.
        Livewire::test(OrderForm::class, ['id' => $order->id])->call('confirmWebsiteRequest')
            ->assertSet('websiteError', 'This request is no longer waiting for confirmation.');
        $this->assertSame(1, LimoPaymentLink::query()->count());

        // Tap pays → the portal callback credits the order → confirmed + invoice.
        Mail::fake();
        $payload = (string) json_encode(['erp_payment_id' => $link->id, 'amount' => '59.400', 'transaction_ref' => 'chg_1']);
        $ts = (string) time();
        (new PaymentCallbackController())(Request::create('/limousine/payment-callback', 'POST', [], [], [], [
            'HTTP_X_WANAAN_TIMESTAMP' => $ts,
            'HTTP_X_WANAAN_SIGNATURE' => PortalSignature::sign($payload, $ts, self::PORTAL_SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $payload));

        $this->assertSame(FareBookingRequest::STATUS_PAID, $request->refresh()->status);
        $this->assertSame(RentalOrder::PAYMENT_PAID, $order->refresh()->payment_status);
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('sara@example.com')
            && str_contains($m->document->subject, 'Your booking is confirmed')
            && count($m->attachmentFiles) >= 1);
    }

    public function test_decline_cancels_the_draft_and_tells_the_customer_in_their_language(): void
    {
        $this->vehicle($this->car());
        $this->ask($this->body(['language' => 'ar']));
        $request = FareBookingRequest::query()->sole();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Mail::fake();

        Livewire::test(OrderForm::class, ['id' => $request->rental_order_id])
            ->call('declineWebsiteRequest')->assertHasErrors('websiteDeclineReason')
            ->set('websiteDeclineReason', 'No car free on those dates')
            ->call('declineWebsiteRequest');

        $this->assertSame(FareBookingRequest::STATUS_DECLINED, $request->refresh()->status);
        $this->assertSame(RentalOrder::STATE_CANCELLED, RentalOrder::query()->findOrFail($request->rental_order_id)->state);
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('sara@example.com')
            && str_contains($m->document->subject, 'بخصوص طلب الحجز')
            && str_contains($this->mailText($m), 'No car free on those dates'));
    }

    public function test_a_view_only_user_cannot_confirm_or_decline(): void
    {
        $this->vehicle($this->car());
        $this->ask($this->body());
        $request = FareBookingRequest::query()->sole();
        $this->actingAs(User::factory()->create());
        $this->grantEveryone('rental.order');
        \Illuminate\Support\Facades\DB::table('ir_model_access')->where('model', 'rental.order')->update(['perm_write' => false]);

        Livewire::test(OrderForm::class, ['id' => $request->rental_order_id])->call('confirmWebsiteRequest')->assertForbidden();
        $this->assertSame(FareBookingRequest::STATUS_RECEIVED, $request->refresh()->status);
    }

    public function test_settings_keep_request_mode_and_validate_the_email_lists(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(FareCatalogueSettings::class)
            ->assertSet('notifyEmails', FareBookingRequests::DEFAULT_NOTIFY_EMAIL)
            ->set('bookingMode', 'instant')->call('save')->assertHasErrors('bookingMode')
            ->set('bookingMode', 'request')->set('notifyEmails', 'not an email')->call('save')->assertHasErrors('notifyEmails')
            ->set('notifyEmails', "desk@wanaan.test\nboss@wanaan.test")->set('managerEmails', 'manager@wanaan.test')->call('save')->assertHasNoErrors();

        $config = RentalCatalogueConfiguration::current();
        $this->assertSame('request', $config->booking_mode);
        $this->assertSame('desk@wanaan.test, boss@wanaan.test', $config->notify_emails);
        $this->assertSame('manager@wanaan.test', $config->manager_emails);
    }

    public function test_phone_numbers_take_bahrain_and_gcc_forms_only(): void
    {
        $this->assertSame('+97339001234', FareCatalogueApiController::phone('3900 1234'));
        $this->assertSame('+97339001234', FareCatalogueApiController::phone('00973 3900-1234'));
        $this->assertSame('+966512345678', FareCatalogueApiController::phone('+966 51 234 5678'));
        $this->assertSame('+971501234567', FareCatalogueApiController::phone('+971 50 123 4567'));
        $this->assertNull(FareCatalogueApiController::phone('+44 7700 900123'));
        $this->assertNull(FareCatalogueApiController::phone('39001234; DROP'));
        $this->assertNull(FareCatalogueApiController::phone('123'));
    }

    // ── After the independent review ──

    /** Confirm with a car on the order, through the screen; returns the link. */
    private function confirmWithCar(FareBookingRequest $request, Vehicle $vehicle, bool $told = false): LimoPaymentLink
    {
        RentalOrder::query()->whereKey($request->rental_order_id)->update(['vehicle_id' => $vehicle->id]);
        if (LimoPortalConfiguration::query()->doesntExist()) {
            LimoPortalConfiguration::query()->create(['portal_url' => 'https://wanaan-bh.com', 'shared_secret' => self::PORTAL_SECRET, 'enabled' => true]);
        }
        Livewire::test(OrderForm::class, ['id' => $request->rental_order_id])->set('websitePriceChanged', $told)->call('confirmWebsiteRequest');

        return LimoPaymentLink::query()->latest('id')->firstOrFail();
    }

    private function payCallback(LimoPaymentLink $link): void
    {
        $payload = (string) json_encode(['erp_payment_id' => $link->id, 'amount' => number_format((float) $link->amount, 3, '.', ''), 'transaction_ref' => 'chg_' . $link->id]);
        $ts = (string) time();
        (new PaymentCallbackController())(Request::create('/limousine/payment-callback', 'POST', [], [], [], [
            'HTTP_X_WANAAN_TIMESTAMP' => $ts,
            'HTTP_X_WANAAN_SIGNATURE' => PortalSignature::sign($payload, $ts, self::PORTAL_SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $payload));
    }

    public function test_choosing_the_car_keeps_the_quoted_price_and_a_changed_total_needs_the_tick(): void
    {
        $car = $this->car();
        $vehicle = $this->vehicle($car);
        Vehicle::query()->whereKey($vehicle->id)->update(['daily_rate' => 99, 'deposit' => 500]);
        $this->ask($this->body());
        $request = FareBookingRequest::query()->sole();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        // Picking the car on the screen does not swap in the car's own rate or deposit.
        Livewire::test(OrderForm::class, ['id' => $request->rental_order_id])
            ->set('vehicle_id', $vehicle->id)
            ->assertSet('rate', '18')
            ->assertSet('deposit', '50');

        // Someone edits the price on the order: confirm refuses without the tick.
        RentalOrder::query()->whereKey($request->rental_order_id)->update(['vehicle_id' => $vehicle->id, 'rate' => 20]);
        $order = RentalOrder::query()->findOrFail($request->rental_order_id);
        $order->recalcTotals();
        $order->save();
        LimoPortalConfiguration::query()->create(['portal_url' => 'https://wanaan-bh.com', 'shared_secret' => self::PORTAL_SECRET, 'enabled' => true]);
        Mail::fake();
        Livewire::test(OrderForm::class, ['id' => $order->id])->call('confirmWebsiteRequest')
            ->assertSet('websiteLink', '');
        $this->assertSame(FareBookingRequest::STATUS_RECEIVED, $request->refresh()->status);
        $this->assertSame(0, LimoPaymentLink::query()->count());

        // With the tick: the link is the new amount and the email says so plainly.
        Livewire::test(OrderForm::class, ['id' => $order->id])->set('websitePriceChanged', true)->call('confirmWebsiteRequest')
            ->assertSet('websiteError', '');
        $link = LimoPaymentLink::query()->sole();
        $this->assertEqualsWithDelta(66.0, (float) $link->amount, 0.0005);
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('sara@example.com')
            && str_contains($this->mailText($m), 'The price has changed'));
    }

    public function test_times_stay_bahrain_time_whatever_zone_php_runs_in(): void
    {
        $car = $this->car();
        $this->vehicle($car);
        $previous = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $this->ask($this->body());
        } finally {
            date_default_timezone_set($previous);
        }
        $request = FareBookingRequest::query()->sole();
        $this->assertSame('2026-12-10 10:00', $request->pickupLocal()->format('Y-m-d H:i'));
        $this->assertSame('2026-12-10', RentalOrder::query()->findOrFail($request->rental_order_id)->start_date?->toDateString());
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('sara@example.com')
            && str_contains($this->mailText($m), '2026-12-10 10:00') && str_contains($this->mailText($m), '2026-12-13 10:00'));

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(OrderForm::class, ['id' => $request->rental_order_id])->assertSee('2026-12-10 10:00')->assertSee('2026-12-13 10:00');
    }

    public function test_a_cancelled_order_voids_its_link_and_a_late_payment_is_flagged_for_refund(): void
    {
        $car = $this->car();
        $vehicle = $this->vehicle($car);
        $this->ask($this->body());
        $request = FareBookingRequest::query()->sole();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $link = $this->confirmWithCar($request, $vehicle);

        // Cancelled by hand: the request and the unpaid link go with it.
        RentalOrder::query()->findOrFail($request->rental_order_id)->cancelOrder();
        $this->assertSame(FareBookingRequest::STATUS_CANCELLED, $request->refresh()->status);
        $this->assertSame(LimoPaymentLink::STATUS_CANCELLED, $link->refresh()->status);

        // The customer pays the old link anyway: no confirmation, the office is told.
        Mail::fake();
        $this->payCallback($link);
        $this->assertSame(FareBookingRequest::STATUS_REFUND_DUE, $request->refresh()->status);
        Mail::assertNotSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('sara@example.com'));
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo(FareBookingRequests::DEFAULT_NOTIFY_EMAIL)
            && str_contains($m->document->subject, 'refund or confirm by hand'));
        $items = app(NotificationCenter::class)->forUser(User::factory()->create(['is_admin' => true]));
        $this->assertTrue(collect($items)->contains(fn ($i): bool => str_contains($i->title, 'Website payment to refund or confirm')));
    }

    public function test_an_unpaid_link_expires_and_a_payment_after_expiry_is_flagged(): void
    {
        $car = $this->car();
        $vehicle = $this->vehicle($car);
        $this->ask($this->body());
        $request = FareBookingRequest::query()->sole();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $link = $this->confirmWithCar($request, $vehicle);

        // The Orders list makes no second link: it opens the one waiting, to update it.
        $this->assertTrue(FareBookingRequests::hasOpenLink((int) $request->rental_order_id));
        Livewire::test(\Modules\Rental\Livewire\Orders::class)->call('openPaymentLink', $request->rental_order_id)
            ->assertSet('paymentOrderId', $request->rental_order_id)
            ->assertSet('paymentExistingUrl', (string) $link->url);
        $this->assertSame(1, LimoPaymentLink::query()->where('rental_order_id', $request->rental_order_id)->count());

        Carbon::setTestNow(Carbon::now()->addHours(47));
        $this->assertSame(0, app(FareBookingRequests::class)->sweep()['expired_links']);
        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->assertSame(1, app(FareBookingRequests::class)->sweep()['expired_links']);
        $this->assertSame(LimoPaymentLink::STATUS_CANCELLED, $link->refresh()->status);
        $this->assertSame(FareBookingRequest::STATUS_RECEIVED, $request->refresh()->status, 'Back with the team for a fresh link or a decline.');

        Mail::fake();
        $this->payCallback($link);
        $this->assertSame(FareBookingRequest::STATUS_REFUND_DUE, $request->refresh()->status);
        Mail::assertNotSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $m): bool => $m->hasTo('sara@example.com'));
    }

    public function test_crashed_claims_return_and_week_old_drafts_are_cancelled_not_deleted(): void
    {
        $car = $this->car();
        $this->vehicle($car);
        $this->ask($this->body());
        $this->ask($this->body(['request_key' => 'second-key-01234567', 'pickup' => '2026-12-20T10:00', 'return' => '2026-12-21T10:00']));
        [$stuck, $old] = FareBookingRequest::query()->orderBy('id')->get()->all();
        FareBookingRequest::query()->whereKey($stuck->id)->update(['status' => FareBookingRequest::STATUS_CONFIRMING]);

        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->assertSame(1, app(FareBookingRequests::class)->sweep()['claims']);
        $this->assertSame(FareBookingRequest::STATUS_RECEIVED, $stuck->refresh()->status);

        Carbon::setTestNow(Carbon::now()->addDays(8));
        $result = app(FareBookingRequests::class)->sweep();
        $this->assertSame(2, $result['abandoned']);
        $this->assertSame(FareBookingRequest::STATUS_CANCELLED, $old->refresh()->status);
        $this->assertSame(RentalOrder::STATE_CANCELLED, RentalOrder::query()->findOrFail($old->rental_order_id)->state);
        $this->assertSame(2, FareBookingRequest::query()->count(), 'Nothing is deleted.');
        $this->assertSame(2, RentalOrder::query()->count());
    }

    public function test_the_database_wide_hourly_cap_and_email_aliases_are_limited(): void
    {
        $car = $this->car();
        $this->vehicle($car);
        RentalCatalogueConfiguration::query()->update(['hourly_request_cap' => 2]);
        $this->assertSame(201, $this->ask($this->body(['request_key' => 'cap-key-00000000001', 'customer' => ['name' => 'A1', 'phone' => '36000001']]))->getStatusCode());
        $this->assertSame(201, $this->ask($this->body(['request_key' => 'cap-key-00000000002', 'pickup' => '2026-12-20T10:00', 'return' => '2026-12-21T10:00', 'customer' => ['name' => 'A2', 'phone' => '36000002']]))->getStatusCode());
        $this->assertSame(429, $this->ask($this->body(['request_key' => 'cap-key-00000000003', 'pickup' => '2026-12-25T10:00', 'return' => '2026-12-26T10:00', 'customer' => ['name' => 'A3', 'phone' => '36000003']]))->getStatusCode());

        $this->assertSame('sara@gmail.com', FareBookingRequests::emailKey('S.a.r.a+promo@GoogleMail.com'));
        $this->assertSame('ali@wanaan.test', FareBookingRequests::emailKey(' Ali+x@Wanaan.test '));
        $this->assertNull(FareBookingRequests::emailKey(''));
    }

    public function test_names_lose_line_breaks_and_hidden_direction_characters(): void
    {
        $this->assertSame('Sara Ahmed', FareCatalogueApiController::text("Sara\r\nAhmed", 120, singleLine: true));
        $this->assertSame('SaraAhmed', FareCatalogueApiController::text("Sara\u{202E}\u{200B}Ahmed", 120, singleLine: true));
        $this->assertSame("line one\nline two", FareCatalogueApiController::text("line one\r\nline two\u{2066}", 1000));

        $car = $this->car();
        $this->vehicle($car);
        $this->assertSame(422, $this->ask($this->body(['customer' => ['name' => "\u{200B}\u{200B}\u{202E}", 'phone' => '36000001']]))->getStatusCode());
    }
}
