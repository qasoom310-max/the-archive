<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Route;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Limousine\Support\PortalSignature;
use Modules\Rental\Http\Controllers\FareCatalogueApiController;
use Modules\Rental\Livewire\FareCatalogueSettings;
use Modules\Rental\Models\DeliveryPlace;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\FareCarImage;
use Modules\Rental\Models\FareCarSource;
use Modules\Rental\Models\RentalCatalogueConfiguration;
use Modules\Rental\Models\RentalExtra;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalSupplier;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\FareAvailability;
use Modules\Rental\Services\FareCatalogue;
use Modules\Rental\Support\SafeWebsiteUrl;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Rent Car Fares step 3 — the signed website API the WordPress plugin reads:
 * the catalogue, one car, availability and quotes. Nothing internal leaves it.
 *
 * The controller is invoked directly: a module's routes register only on the
 * boot AFTER it is installed (the engine gap the web-booking tests work around).
 */
final class RentalFareWebsiteApiTest extends TestCase
{
    use DatabaseMigrations;

    private const SECRET = 'catalogue-secret-for-the-website-0123456789abcdef';

    private int $ws;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
        $this->ws = (int) app(WorkspaceManager::class)->ensureMain()->getKey();
        Http::fake();
        // No real DNS in tests: evil.test is inside a private network, every other name is public.
        SafeWebsiteUrl::$resolver = static fn (string $host): array => $host === 'evil.test' ? ['10.0.0.5'] : ['93.184.216.34'];
        RentalCatalogueConfiguration::query()->create(['shared_secret' => self::SECRET, 'enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-12-08 09:00', 'Asia/Bahrain'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        FareCatalogue::resetPending();
        SafeWebsiteUrl::$resolver = null;
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $overrides */
    private function car(array $overrides = []): FareCar
    {
        return FareCar::query()->create($overrides + [
            'name_en' => 'Toyota Crown', 'name_ar' => 'تويوتا كراون', 'slug' => 'toyota-crown', 'active' => true,
            'rate_1d' => 20, 'rate_1d_enabled' => true, 'rate_3d' => 18, 'rate_3d_enabled' => true,
            'rate_7d' => 15, 'rate_7d_enabled' => true, 'monthly_amount' => 300, 'monthly_amount_enabled' => true,
            'deposit' => 50, 'image_alt_en' => 'Toyota Crown in Bahrain',
        ]);
    }

    private function vehicle(string $plate = 'PLATE-999', bool $outside = false): Vehicle
    {
        return Vehicle::query()->create([
            'name' => 'TOYOTA CROWN', 'plate_no' => $plate, 'daily_rate' => 20, 'is_outside' => $outside, 'active' => true,
            'registration_expiry' => '2027-12-31', 'insurance_expiry' => '2027-12-31',
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $query
     * @param  array<string, string>  $extraHeaders
     */
    private function api(string $method, string $action, string $path, ?array $body = null, array $query = [], ?string $secret = self::SECRET, array $extraHeaders = [], string ...$args): Response
    {
        $raw = $body === null ? '' : (string) json_encode($body);
        $qs = http_build_query($query);
        $ts = (string) time();
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($secret !== null) {
            $headers['HTTP_X_WANAAN_TIMESTAMP'] = $ts;
            $headers['HTTP_X_WANAAN_SIGNATURE'] = PortalSignature::signRequest($method, $path . ($qs !== '' ? '?' . $qs : ''), $raw, $ts, $secret);
        }
        foreach ($extraHeaders as $name => $value) {
            $headers['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create($path . ($qs !== '' ? '?' . $qs : ''), $method, [], [], [], $headers, $raw);

        return app(FareCatalogueApiController::class)->{$action}($request, (string) $this->ws, ...$args);
    }

    private function base(): string
    {
        return '/api/v1/workspaces/' . $this->ws . '/rent-cars';
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    public function test_it_is_shut_unless_signed_with_this_workspaces_secret_and_switched_on(): void
    {
        $this->car();
        $this->assertSame(401, $this->api('GET', 'index', $this->base(), secret: null)->getStatusCode());
        $this->assertSame(401, $this->api('GET', 'index', $this->base(), secret: 'not-the-secret')->getStatusCode());
        $this->assertSame(200, $this->api('GET', 'index', $this->base())->getStatusCode());

        // Another workspace id in the path does not verify against this one.
        $request = Request::create('/api/v1/workspaces/999999/rent-cars', 'GET');
        $this->assertSame(401, app(FareCatalogueApiController::class)->index($request, '999999')->getStatusCode());

        RentalCatalogueConfiguration::query()->update(['enabled' => false]);
        $this->assertSame(401, $this->api('GET', 'index', $this->base())->getStatusCode());
    }

    public function test_the_catalogue_lists_active_cars_with_vat_inclusive_prices_and_absolute_pictures(): void
    {
        $car = $this->car();
        $this->car(['slug' => 'hidden-car', 'name_en' => 'Hidden', 'active' => false]);
        FareCarImage::query()->create(['fare_car_id' => $car->id, 'path' => 'rental_fare_cars/abc.jpg', 'is_main' => true, 'sort' => 0]);
        RentalExtra::query()->create(['name_en' => 'Child seat', 'price' => 2, 'per' => 'day']);
        DeliveryPlace::query()->create(['name_en' => 'Airport', 'fee' => 5]);
        DeliveryPlace::query()->create(['name_en' => 'Closed place', 'fee' => 5, 'active' => false]);

        $data = $this->decode($this->api('GET', 'index', $this->base()));

        $this->assertSame(['toyota-crown'], array_column($data['cars'], 'slug'));
        $crown = $data['cars'][0];
        $this->assertSame(22.0, $crown['prices']['tiers'][0]['per_day_incl_vat']);          // 20 + 10%
        $this->assertSame(16.5, $crown['prices']['from_per_day_incl_vat']);                  // cheapest per-day tier 15 + 10%
        $this->assertSame(330.0, $crown['prices']['monthly_incl_vat']);
        $this->assertSame(2.2, $crown['extras'][0]['price_incl_vat']);
        $this->assertStringStartsWith('http', $crown['images'][0]['large']);
        $this->assertSame('Toyota Crown in Bahrain', $crown['images'][0]['alt']['en']);
        $this->assertSame(['Airport'], array_column(array_column($data['delivery_places'], 'name'), 'en'));
        $this->assertSame(5.5, $data['delivery_places'][0]['fee_incl_vat']);
        $this->assertSame('BHD', $data['currency']);
    }

    public function test_an_unchanged_catalogue_answers_304_and_a_change_alters_the_etag(): void
    {
        $car = $this->car();
        $first = $this->api('GET', 'index', $this->base());
        $etag = (string) $first->headers->get('ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->api('GET', 'index', $this->base(), extraHeaders: ['If-None-Match' => $etag])->getStatusCode());

        $this->travel(2)->seconds();
        $car->update(['rate_1d' => 25]);
        $this->assertSame(200, $this->api('GET', 'index', $this->base(), extraHeaders: ['If-None-Match' => $etag])->getStatusCode());
    }

    public function test_one_car_by_its_slug_and_404_for_an_inactive_or_unknown_one(): void
    {
        $this->car();
        $this->car(['slug' => 'switched-off', 'active' => false]);

        $this->assertSame('toyota-crown', $this->decode($this->api('GET', 'show', $this->base() . '/toyota-crown', null, [], self::SECRET, [], 'toyota-crown'))['car']['slug']);
        $this->assertSame(404, $this->api('GET', 'show', $this->base() . '/switched-off', null, [], self::SECRET, [], 'switched-off')->getStatusCode());
        $this->assertSame(404, $this->api('GET', 'show', $this->base() . '/nope', null, [], self::SECRET, [], 'nope')->getStatusCode());
    }

    public function test_a_quote_prices_with_vat_and_says_whether_the_car_is_free(): void
    {
        $car = $this->car();
        $car->vehicles()->attach($this->vehicle()->id);
        $airport = DeliveryPlace::query()->create(['name_en' => 'Airport', 'fee' => 5]);
        $seat = RentalExtra::query()->create(['name_en' => 'Child seat', 'price' => 2, 'per' => 'day']);

        $path = $this->base() . '/toyota-crown/quote';
        $response = $this->api('POST', 'quote', $path, [
            'pickup' => '2026-12-10T10:00', 'return' => '2026-12-14T10:00',
            'drop_off_place_id' => $airport->id, 'extras' => [['id' => $seat->id, 'qty' => 1]],
        ], [], self::SECRET, [], 'toyota-crown');
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->decode($response);

        // 4 days × 18 = 72, airport 5, child seat 4 × 2 = 8 → 85 + VAT 8.5 = 93.5; deposit 50.
        $this->assertSame(85.0, $data['quote']['subtotal']);
        $this->assertSame(8.5, $data['quote']['vat_amount']);
        $this->assertSame(93.5, $data['quote']['total']);
        $this->assertSame(50.0, $data['quote']['deposit']);
        $this->assertSame(FareAvailability::AVAILABLE, $data['availability']['status']);
    }

    public function test_bad_quote_requests_are_refused_without_a_price(): void
    {
        $this->car();
        $path = $this->base() . '/toyota-crown/quote';
        $q = fn (array $body) => $this->api('POST', 'quote', $path, $body, [], self::SECRET, [], 'toyota-crown')->getStatusCode();

        $this->assertSame(422, $q(['pickup' => '2026-12-10T10:00', 'return' => '2026-12-09T10:00']));          // return before pickup
        $this->assertSame(422, $q(['pickup' => '2025-01-01T10:00', 'return' => '2025-01-02T10:00']));          // in the past
        $this->assertSame(422, $q(['pickup' => '2026-12-10T10:00', 'return' => '2026-12-12T10:00', 'drop_off_place_id' => 99999]));
        $this->assertSame(422, $q(['pickup' => '2026-12-10T10:00', 'return' => '2026-12-12T10:00', 'extras' => [['id' => 99999, 'qty' => 1]]]));
        $this->assertSame(422, $q(['pickup' => '2026-12-10T10:00', 'return' => '2026-12-12T10:00', 'extras' => [['id' => 1, 'qty' => 500]]]));
        $this->assertSame(422, $q(['pickup' => 'soon', 'return' => 'later']));
    }

    public function test_an_owned_car_held_by_an_open_order_is_unavailable_with_the_next_free_start(): void
    {
        $car = $this->car();
        $vehicle = $this->vehicle();
        $car->vehicles()->attach($vehicle->id);
        // An outside car linked by mistake never makes the model "available".
        $car->vehicles()->attach($this->vehicle('OUT-1', true)->id);
        (new RentalOrder())->forceFill(['vehicle_id' => $vehicle->id, 'start_date' => '2026-12-09', 'end_date' => '2026-12-12', 'state' => RentalOrder::STATE_DRAFT])->saveQuietly();

        $result = app(FareAvailability::class)->check($car, Carbon::parse('2026-12-10 10:00', 'Asia/Bahrain'), Carbon::parse('2026-12-11 10:00', 'Asia/Bahrain'));
        $this->assertSame(FareAvailability::UNAVAILABLE, $result['status']);
        $this->assertStringStartsWith('2026-12-13', (string) $result['next_available_pickup']);

        // A cancelled order frees it.
        RentalOrder::query()->update(['state' => RentalOrder::STATE_CANCELLED]);
        $this->assertSame(FareAvailability::AVAILABLE, app(FareAvailability::class)->check($car, Carbon::parse('2026-12-10 10:00', 'Asia/Bahrain'), Carbon::parse('2026-12-11 10:00', 'Asia/Bahrain'))['status']);

        // Papers lapsing before the return day: not offered.
        $vehicle->update(['insurance_expiry' => '2026-12-10']);
        $this->assertSame(FareAvailability::UNAVAILABLE, app(FareAvailability::class)->check($car, Carbon::parse('2026-12-10 10:00', 'Asia/Bahrain'), Carbon::parse('2026-12-11 10:00', 'Asia/Bahrain'))['status']);
    }

    public function test_an_on_request_car_is_always_on_request_and_the_availability_endpoint_signs_its_query(): void
    {
        $this->car(['sourcing' => FareCar::SOURCING_ON_REQUEST]);
        $path = $this->base() . '/toyota-crown/availability';
        $query = ['pickup' => '2026-12-10T10:00', 'return' => '2026-12-12T10:00'];

        $data = $this->decode($this->api('GET', 'availability', $path, null, $query, self::SECRET, [], 'toyota-crown'));
        $this->assertSame(FareAvailability::ON_REQUEST, $data['availability']['status']);

        // The query string is part of what is signed: a changed query fails.
        $ts = (string) time();
        $sig = PortalSignature::signRequest('GET', $path . '?' . http_build_query($query), '', $ts, self::SECRET);
        $tampered = Request::create($path . '?' . http_build_query(['pickup' => '2026-12-20T10:00', 'return' => '2026-12-22T10:00']), 'GET', [], [], [], ['HTTP_X_WANAAN_TIMESTAMP' => $ts, 'HTTP_X_WANAAN_SIGNATURE' => $sig]);
        $this->assertSame(401, app(FareCatalogueApiController::class)->availability($tampered, (string) $this->ws, 'toyota-crown')->getStatusCode());
    }

    public function test_nothing_internal_ever_leaves_the_api(): void
    {
        $car = $this->car();
        $car->vehicles()->attach($this->vehicle('PLATE-424242')->id);
        $supplier = RentalSupplier::query()->create(['company' => 'Secret Supplier Rent', 'phone' => '39990000', 'whatsapp' => '39990000']);
        FareCarSource::query()->create(['fare_car_id' => $car->id, 'supplier_id' => $supplier->id, 'their_price_per_day' => 11.777, 'notes' => 'internal note']);

        $bodies = [
            $this->api('GET', 'index', $this->base())->getContent(),
            $this->api('GET', 'show', $this->base() . '/toyota-crown', null, [], self::SECRET, [], 'toyota-crown')->getContent(),
            $this->api('GET', 'availability', $this->base() . '/toyota-crown/availability', null, ['pickup' => '2026-12-10T10:00', 'return' => '2026-12-12T10:00'], self::SECRET, [], 'toyota-crown')->getContent(),
            $this->api('POST', 'quote', $this->base() . '/toyota-crown/quote', ['pickup' => '2026-12-10T10:00', 'return' => '2026-12-12T10:00'], [], self::SECRET, [], 'toyota-crown')->getContent(),
        ];
        foreach ($bodies as $body) {
            foreach (['Secret Supplier Rent', '39990000', '11.777', 'internal note', 'PLATE-424242', '"plate', '"source', '"supplier', '"profit', '"vehicle_id', '"vehicles"'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, (string) $body, "leaked: {$forbidden}");
            }
        }
    }

    public function test_a_change_bumps_the_version_once_and_pings_the_website_signed(): void
    {
        RentalCatalogueConfiguration::query()->update(['site_url' => 'https://www.site.test']);
        $before = (int) RentalCatalogueConfiguration::current()->version;

        $this->car();

        $this->assertSame($before + 1, (int) RentalCatalogueConfiguration::current()->version);
        Http::assertSent(function (HttpRequest $request): bool {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return $request->url() === 'https://www.site.test/wp-json/wanaan/v1/rent-cars/refresh'
                && PortalSignature::verifyRequest('POST', $path, $request->body(), $request->header(PortalSignature::TIMESTAMP_HEADER)[0], $request->header(PortalSignature::SIGNATURE_HEADER)[0], self::SECRET)
                && ! str_contains($request->body(), 'rate');
        });
    }

    public function test_the_website_settings_are_for_people_who_may_change_rent_car_fares(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares']]));
        Livewire::test(FareCatalogueSettings::class)->assertForbidden();

        $this->actingAs(User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares_edit']]));
        Livewire::test(FareCatalogueSettings::class)
            ->set('siteUrl', 'http://insecure.test')->call('save')->assertHasErrors('siteUrl')
            ->set('siteUrl', 'https://www.site.test')->call('generateSecret')->call('save')->assertHasNoErrors();
        $config = RentalCatalogueConfiguration::current();
        $this->assertSame('https://www.site.test', $config->site_url);
        $this->assertSame(64, strlen((string) $config->shared_secret));
    }
    public function test_a_quote_can_be_built_from_the_catalogue_output_alone(): void
    {
        $this->car();
        RentalExtra::query()->create(['name_en' => 'Child seat', 'price' => 2, 'per' => 'day']);
        DeliveryPlace::query()->create(['name_en' => 'Airport', 'fee' => 5]);

        $catalogue = $this->decode($this->api('GET', 'index', $this->base()));
        $car = $catalogue['cars'][0];
        $body = [
            'pickup' => '2026-12-10T10:00', 'return' => '2026-12-12T10:00',
            'drop_off_place_id' => $catalogue['delivery_places'][0]['id'],
            'extras' => [['id' => $car['extras'][0]['id'], 'qty' => 1]],
        ];
        $response = $this->api('POST', 'quote', $this->base() . '/' . $car['slug'] . '/quote', $body, [], self::SECRET, [], $car['slug']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        // 2 days × 20 = 40, airport 5, child seat 2 × 2 = 4 → 49 + VAT 4.9.
        $this->assertSame(53.9, $this->decode($response)['quote']['total']);
    }

    public function test_errors_are_english_whatever_the_language(): void
    {
        $this->car();
        App::setLocale('ar');
        $response = $this->api('POST', 'quote', $this->base() . '/toyota-crown/quote', ['pickup' => '2026-12-10T10:00', 'return' => '2026-12-12T10:00', 'drop_off_place_id' => 99999], [], self::SECRET, [], 'toyota-crown');

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('That delivery place is not offered.', $this->decode($response)['error']);
        $this->assertSame('ar', App::getLocale(), 'The request locale is put back afterwards.');
    }

    public function test_a_workspace_whose_database_is_missing_is_refused_not_served_from_main(): void
    {
        $this->car();
        $ghost = Workspace::query()->create(['name' => 'Ghost', 'slug' => 'ghost', 'database' => 'ghost-' . uniqid() . '.sqlite', 'is_main' => false]);
        $path = '/api/v1/workspaces/' . $ghost->id . '/rent-cars';
        $ts = (string) time();
        $request = Request::create($path, 'GET', [], [], [], [
            'HTTP_X_WANAAN_TIMESTAMP' => $ts,
            'HTTP_X_WANAAN_SIGNATURE' => PortalSignature::signRequest('GET', $path, '', $ts, self::SECRET),
        ]);

        $this->assertSame(401, app(FareCatalogueApiController::class)->index($request, (string) $ghost->id)->getStatusCode());
    }

    public function test_the_website_address_must_be_a_public_website_at_save_and_at_ping(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares_edit']]));
        foreach (['https://127.0.0.1', 'https://10.1.2.3', 'https://169.254.169.254', 'https://[::1]', 'https://user:pass@www.site.test', 'https://www.site.test:8443', 'https://evil.test', 'https://localhost'] as $bad) {
            Livewire::test(FareCatalogueSettings::class)->set('siteUrl', $bad)->call('save')->assertHasErrors('siteUrl');
        }
        $this->assertNull(RentalCatalogueConfiguration::current()->site_url);

        // Saved before (or the name now resolves inside): the ping refuses too, and sends nothing.
        RentalCatalogueConfiguration::query()->update(['site_url' => 'https://evil.test']);
        $result = app(FareCatalogue::class)->ping(5, force: true);
        $this->assertFalse($result['sent']);
        Http::assertNothingSent();
    }

    public function test_through_the_real_routes_signature_over_raw_query_csrf_free_and_throttled(): void
    {
        // A module's routes register on the boot after it is installed; load them for this test.
        Route::middleware('web')->group(base_path('Modules/Rental/routes/web.php'));
        app('router')->getRoutes()->refreshNameLookups();
        $this->car();

        foreach (['api.rent_cars.index', 'api.rent_cars.show', 'api.rent_cars.availability', 'api.rent_cars.quote'] as $name) {
            $middleware = app('router')->getRoutes()->getByName($name)?->gatherMiddleware() ?? [];
            $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')), "{$name} is throttled");
        }

        // The signature covers the exact raw query bytes the site sends.
        $rawQuery = 'pickup=2026-12-10T10%3A00&return=2026-12-12T10%3A00';
        $path = $this->base() . '/toyota-crown/availability';
        $ts = (string) time();
        $headers = ['X-Wanaan-Timestamp' => $ts, 'X-Wanaan-Signature' => PortalSignature::signRequest('GET', $path . '?' . $rawQuery, '', $ts, self::SECRET)];
        $this->withHeaders($headers)->get($path . '?' . $rawQuery)->assertOk()->assertJsonPath('availability.status', FareAvailability::UNAVAILABLE);

        // A POST with no CSRF token goes through (api/v1/* is excepted); only the signature counts.
        $body = (string) json_encode(['pickup' => '2026-12-10T10:00', 'return' => '2026-12-12T10:00']);
        $qpath = $this->base() . '/toyota-crown/quote';
        $sig = PortalSignature::signRequest('POST', $qpath, $body, $ts, self::SECRET);
        $this->call('POST', $qpath, [], [], [], ['HTTP_X_WANAAN_TIMESTAMP' => $ts, 'HTTP_X_WANAAN_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'], $body)
            ->assertOk()->assertJsonPath('quote.total', 44.0);
    }
}
