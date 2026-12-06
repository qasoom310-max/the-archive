<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use App\Erp\Tenancy\WorkspaceManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Support\PortalSignature;
use Modules\Rental\Models\DeliveryPlace;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\RentalCatalogueConfiguration;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Support\SafeWebsiteUrl;
use Throwable;

/**
 * The website car catalogue as the WordPress plugin reads it (Rent Car Fares
 * step 3, 2026-12-06): what goes out, its ETag, and telling the site that
 * something changed.
 *
 * What goes out is built ONLY from {@see FareCar::publicPayload()} plus the
 * active delivery places — never sources, suppliers, their prices, profit,
 * plates or fleet ids. Every price a customer sees is given with 10% VAT in
 * (Bahrain: consumer prices include VAT); the net figures travel alongside so
 * the site can show a breakdown.
 *
 * Change tracking: any save or delete of a card, picture, extra or delivery
 * place calls {@see changed()}, which bumps the catalogue version ONCE per
 * request after the transaction commits and pings the site (debounced, 3 s
 * timeout, never breaks a save). The ETag also folds in the newest updated_at
 * of every catalogue table, so a write that skipped the model events (a query
 * builder update) still changes it.
 */
final class FareCatalogue
{
    /** Seconds to wait on the website before giving up. */
    private const PING_TIMEOUT = 3;

    /** A burst of saves sends one ping, not ten. */
    private const PING_DEBOUNCE_SECONDS = 5;

    private static bool $pending = false;

    public function __construct(private readonly WorkspaceManager $workspaces) {}

    /**
     * Every active car, ordered as the team sorted them, plus the delivery places.
     *
     * @return array<string, mixed>
     */
    public function catalogue(): array
    {
        $cars = FareCar::query()->active()->with(['images', 'extraSettings'])->orderBy('sort')->orderBy('id')->get();

        return [
            'version' => (int) RentalCatalogueConfiguration::current()->version,
            'currency' => 'BHD',
            'vat_rate' => RentalOrder::DEFAULT_VAT_RATE,
            'cars' => $cars->map(fn (FareCar $car): array => $this->car($car))->values()->all(),
            'delivery_places' => $this->deliveryPlaces(),
        ];
    }

    /**
     * One car for the website (it must be active).
     *
     * @return array<string, mixed>
     */
    public function car(FareCar $car): array
    {
        $payload = $car->publicPayload();

        foreach ($payload['prices']['tiers'] as $i => $tier) {
            $payload['prices']['tiers'][$i]['per_day_incl_vat'] = self::withVat((float) $tier['per_day']);
        }
        foreach ($payload['extras'] as $i => $extra) {
            $payload['extras'][$i]['price_incl_vat'] = self::withVat((float) $extra['price']);
        }
        $alt = ['en' => $car->image_alt_en, 'ar' => $car->image_alt_ar];
        $payload['images'] = array_map(fn (array $image): array => [
            'main' => (bool) $image['main'],
            'large' => self::absolute($image['large']),
            'medium' => self::absolute($image['medium']),
            'small' => self::absolute($image['small']),
            'alt' => $alt,
        ], $payload['images']);

        return $payload;
    }

    /** @return list<array<string, mixed>> */
    public function deliveryPlaces(): array
    {
        return DeliveryPlace::query()->where('active', true)->orderBy('sort')->orderBy('id')->get()
            ->map(fn (DeliveryPlace $p): array => [
                'id' => $p->id,
                'name' => ['en' => $p->name_en, 'ar' => $p->name_ar],
                'fee' => (float) $p->fee,
                'fee_incl_vat' => self::withVat((float) $p->fee),
            ])->values()->all();
    }

    /**
     * The ETag for the whole catalogue: the version, plus the newest change and
     * row count of every table the payload reads.
     */
    public function etag(): string
    {
        $parts = [(string) RentalCatalogueConfiguration::current()->version];
        foreach (['rental_fare_cars', 'rental_fare_car_images', 'rental_extras', 'rental_fare_car_extra', 'rental_delivery_places'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $hasUpdated = Schema::hasColumn($table, 'updated_at');
            $row = DB::table($table)->selectRaw('count(*) as n' . ($hasUpdated ? ', max(updated_at) as m' : ''))->first();
            $parts[] = $table . ':' . (int) ($row->n ?? 0) . ':' . (string) ($row->m ?? '');
        }

        return '"' . substr(sha1(implode('|', $parts)), 0, 32) . '"';
    }

    /** A net price with 10% VAT, rounded exactly as a quote rounds it. */
    public static function withVat(float $net): float
    {
        return round($net + round($net * RentalOrder::DEFAULT_VAT_RATE / 100, 3), 3);
    }

    private static function absolute(string $url): string
    {
        return str_starts_with($url, 'http://') || str_starts_with($url, 'https://') ? $url : url($url);
    }

    /**
     * Something in the catalogue changed: bump the version and ping the site
     * once this request's transaction commits (once per request, however many
     * rows were touched).
     */
    public static function changed(): void
    {
        if (self::$pending) {
            return;
        }
        self::$pending = true;
        DB::afterCommit(static function (): void {
            self::$pending = false;
            try {
                $version = RentalCatalogueConfiguration::bumpVersion();
                app(self::class)->ping($version);
            } catch (Throwable $e) {
                Log::warning('Rent Car Fares: catalogue version or ping failed', ['error' => $e->getMessage()]);
            }
        });
    }

    /**
     * Tell the website a new version exists. Carries no prices: the site comes
     * and fetches them itself. Never throws, never breaks a save.
     *
     * @return array{sent: bool, status: int|null, message: string}
     */
    public function ping(int $version, bool $force = false): array
    {
        $config = RentalCatalogueConfiguration::current();
        $url = rtrim((string) $config->site_url, '/');
        $secret = (string) $config->shared_secret;

        if (! $config->enabled || $url === '' || $secret === '') {
            return ['sent' => false, 'status' => null, 'message' => 'The website address or shared secret is not set, or the catalogue is off.'];
        }
        if (! $force && ! Cache::add('rental.catalogue.ping.lock', 1, self::PING_DEBOUNCE_SECONDS)) {
            return ['sent' => false, 'status' => null, 'message' => 'Skipped — another update was just sent.'];
        }

        // The ERP makes this request from inside the server: only a public
        // website, checked now and pinned to the address that was checked.
        $safe = SafeWebsiteUrl::check($url);
        if ($safe['problem'] !== null) {
            Log::warning('Rent Car Fares: refresh ping refused', ['reason' => $safe['problem']]);

            return ['sent' => false, 'status' => null, 'message' => $safe['problem']];
        }

        $endpoint = $url . '/wp-json/wanaan/v1/rent-cars/refresh';
        $path = (string) parse_url($endpoint, PHP_URL_PATH);
        $body = (string) json_encode(['version' => $version, 'ws' => $this->workspaceId()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) time();

        try {
            $response = Http::connectTimeout(self::PING_TIMEOUT)->timeout(self::PING_TIMEOUT)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => [$safe['host'] . ':443:' . (str_contains((string) $safe['ip'], ':') ? '[' . $safe['ip'] . ']' : $safe['ip'])]],
                ])
                ->withHeaders([
                    PortalSignature::TIMESTAMP_HEADER => $timestamp,
                    PortalSignature::SIGNATURE_HEADER => PortalSignature::signRequest('POST', $path, $body, $timestamp, $secret),
                    'Accept' => 'application/json',
                ])
                ->withBody($body, 'application/json')
                ->post($endpoint);
        } catch (Throwable $e) {
            Log::warning('Rent Car Fares: refresh ping failed', ['error' => $e->getMessage()]);

            return ['sent' => false, 'status' => null, 'message' => 'The website could not be reached.'];
        }

        if (! $response->successful()) {
            Log::warning('Rent Car Fares: refresh ping rejected', ['status' => $response->status()]);

            return ['sent' => false, 'status' => $response->status(), 'message' => 'The website answered ' . $response->status() . '.'];
        }

        return ['sent' => true, 'status' => $response->status(), 'message' => 'The website was told about v' . $version . '.'];
    }

    /** Which database this catalogue belongs to (null = Main), as the ping carries it. */
    public function workspaceId(): ?int
    {
        try {
            $workspace = $this->workspaces->current();

            return $workspace->is_main ? null : (int) $workspace->getKey();
        } catch (Throwable) {
            return null;
        }
    }

    /** Test seam: forget a pending bump (a test that rolled back). */
    public static function resetPending(): void
    {
        self::$pending = false;
    }
}
