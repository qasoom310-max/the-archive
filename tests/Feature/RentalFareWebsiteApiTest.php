<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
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
        RentalCatalogueConfiguration::query()->create(['shared_secret' => self::SECRET, 'enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-12-08 09:00', 'Asia/Bahrain'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        FareCatalogue::resetPending();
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
}
