<?php

declare(strict_types=1);

namespace Modules\Rental\Http\Controllers;

use App\Erp\Tenancy\WorkspaceManager;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Modules\Limousine\Support\PortalSignature;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\RentalCatalogueConfiguration;
use Modules\Rental\Services\FareAvailability;
use Modules\Rental\Services\FareCatalogue;
use Modules\Rental\Services\FarePriceCalculator;
use Modules\Rental\Services\FarePriceException;
use Throwable;

/**
 * The website car catalogue API (Rent Car Fares step 3, 2026-12-06), read by
 * the new WordPress plugin server-to-server. The contract is written out in
 * CLAUDE.md ("Rent Car Fares — website API").
 *
 * The same shape as {@see \App\Http\Controllers\PricingApiController}:
 *  - outside session auth; the ONLY credential is the path-bound HMAC
 *    ({@see PortalSignature::verifyRequest()}) over METHOD, PATH (+ the query
 *    string, which is part of the question for availability), timestamp and
 *    body, checked against THIS workspace's catalogue secret;
 *  - the workspace is resolved before entering it, so a signature for one
 *    database can never read another's;
 *  - every refusal is the same 401 — never a hint which part failed;
 *  - shut until the catalogue is switched on in its settings.
 *
 * It exposes only {@see FareCatalogue}'s payload, quotes and availability —
 * never sources, suppliers, their prices, profit, plates or fleet ids.
 */
final class FareCatalogueApiController
{
    public function __construct(
        private readonly WorkspaceManager $workspaces,
        private readonly FareCatalogue $catalogue,
        private readonly FarePriceCalculator $calculator,
        private readonly FareAvailability $availability,
    ) {}

    /** GET …/rent-cars — every active car, plus delivery places. ETag / 304. */
    public function index(Request $request, string $ws): Response|JsonResponse
    {
        return $this->guarded($request, $ws, function () use ($request): Response|JsonResponse {
            $etag = $this->catalogue->etag();
            if (trim((string) $request->header('If-None-Match', '')) === $etag) {
                return response('', 304)->header('ETag', $etag);
            }

            return $this->json($this->catalogue->catalogue())->header('ETag', $etag);
        });
    }

    /** GET …/rent-cars/{slug} — one active car (404 when inactive or unknown). */
    public function show(Request $request, string $ws, string $slug): Response|JsonResponse
    {
        return $this->guarded($request, $ws, function () use ($slug): JsonResponse {
            $car = $this->activeCar($slug);
            if ($car === null) {
                return response()->json(['error' => 'not found'], 404);
            }

            return $this->json(['car' => $this->catalogue->car($car), 'delivery_places' => $this->catalogue->deliveryPlaces()]);
        });
    }

    /** GET …/rent-cars/{slug}/availability?pickup=…&return=… (query signed). */
    public function availability(Request $request, string $ws, string $slug): Response|JsonResponse
    {
        return $this->guarded($request, $ws, function () use ($request, $slug): JsonResponse {
            $car = $this->activeCar($slug);
            if ($car === null) {
                return response()->json(['error' => 'not found'], 404);
            }
            [$pickup, $return, $error] = $this->dates($request->query('pickup'), $request->query('return'));
            if ($error !== null) {
                return response()->json(['error' => $error], 422);
            }

            return $this->json(['availability' => $this->availability->check($car, $pickup, $return)]);
        });
    }

    /** POST …/rent-cars/{slug}/quote — the price (with VAT) and availability. */
    public function quote(Request $request, string $ws, string $slug): Response|JsonResponse
    {
        return $this->guarded($request, $ws, function () use ($request, $slug): JsonResponse {
            $car = $this->activeCar($slug);
            if ($car === null) {
                return response()->json(['error' => 'not found'], 404);
            }

            $data = json_decode($request->getContent(), true);
            if (! is_array($data)) {
                return response()->json(['error' => 'bad request'], 400);
            }
            $validator = Validator::make($data, [
                'pickup' => ['required', 'string', 'max:40'],
                'return' => ['required', 'string', 'max:40'],
                'drop_off_place_id' => ['nullable', 'integer', 'min:1'],
                'collection_place_id' => ['nullable', 'integer', 'min:1'],
                'extras' => ['nullable', 'array', 'max:20'],
                'extras.*.id' => ['required', 'integer', 'min:1'],
                'extras.*.qty' => ['nullable', 'integer', 'min:1', 'max:' . FarePriceCalculator::MAX_EXTRA_QTY],
            ]);
            if ($validator->fails()) {
                return response()->json(['error' => 'invalid', 'fields' => array_keys($validator->errors()->toArray())], 422);
            }
            [$pickup, $return, $error] = $this->dates($data['pickup'], $data['return']);
            if ($error !== null) {
                return response()->json(['error' => $error], 422);
            }

            $extras = [];
            foreach ($data['extras'] ?? [] as $extra) {
                $id = (int) $extra['id'];
                if (isset($extras[$id])) {
                    return response()->json(['error' => 'an extra is listed twice'], 422);
                }
                $extras[$id] = (int) ($extra['qty'] ?? 1);
            }

            try {
                $quote = $this->calculator->quoteByIds(
                    $car, $pickup, $return,
                    isset($data['drop_off_place_id']) ? (int) $data['drop_off_place_id'] : null,
                    isset($data['collection_place_id']) ? (int) $data['collection_place_id'] : null,
                    $extras,
                    requireActive: true,
                );
            } catch (FarePriceException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }

            return $this->json([
                'quote' => $quote->toArray(),
                'availability' => $this->availability->check($car, $pickup, $return),
            ]);
        });
    }

    // ── Shared ──

    /**
     * Resolve the workspace, enter it, verify the signature against its
     * catalogue secret, then run the endpoint.
     *
     * @param  Closure(): (Response|JsonResponse)  $endpoint
     */
    private function guarded(Request $request, string $ws, Closure $endpoint): Response|JsonResponse
    {
        if (! ctype_digit($ws)) {
            return $this->unauthorized();
        }
        // Resolved BEFORE runFor(), which falls through to the current database
        // for an id it cannot find — right for a job, wrong for a signed read.
        if (Schema::hasTable('workspaces')) {
            $workspace = $this->workspaces->find((int) $ws);
            if ($workspace === null) {
                return $this->unauthorized();
            }
            // runFor() also serves the CURRENT database when a tenant's file is
            // missing; here that would answer with another business's cars.
            if (! $workspace->is_main) {
                $path = $workspace->databasePath();
                if ($path === null || ! is_file($path)) {
                    return $this->unauthorized();
                }
            }
        }

        $previousLocale = App::getLocale();

        try {
            /** @var Response|JsonResponse $response */
            $response = $this->workspaces->runFor((int) $ws, function () use ($request, $endpoint): Response|JsonResponse {
                if (! Schema::hasTable('rental_catalogue_configuration') || ! Schema::hasTable('rental_fare_cars')) {
                    return $this->unauthorized();
                }
                $config = RentalCatalogueConfiguration::current();
                if (! $config->isConfigured()) {
                    return $this->unauthorized();
                }
                $query = (string) $request->server('QUERY_STRING', '');
                $verified = PortalSignature::verifyRequest(
                    $request->getMethod(),
                    '/' . ltrim($request->getPathInfo(), '/') . ($query !== '' ? '?' . $query : ''),
                    $request->getContent(),
                    (string) $request->header(PortalSignature::TIMESTAMP_HEADER, ''),
                    (string) $request->header(PortalSignature::SIGNATURE_HEADER, ''),
                    (string) $config->shared_secret,
                );
                if (! $verified) {
                    return $this->unauthorized();
                }

                // The plugin parses error messages: always English, whatever
                // language this database or its users are set to.
                App::setLocale('en');

                return $endpoint();
            });

            return $response;
        } catch (Throwable $e) {
            // Logged (no request data), answered as the one rejection shape.
            \Illuminate\Support\Facades\Log::warning('Rent Car Fares API failed', ['error' => $e->getMessage()]);

            return $this->unauthorized();
        } finally {
            App::setLocale($previousLocale);
        }
    }

    private function activeCar(string $slug): ?FareCar
    {
        if (preg_match('/^[a-z0-9-]{1,120}$/', $slug) !== 1) {
            return null;
        }

        return FareCar::query()->active()->with(['images', 'extraSettings'])->where('slug', $slug)->first();
    }

    /**
     * Two ISO-8601 date-times (Bahrain time when no offset is given), the
     * return after the pick-up, the pick-up not in the past by more than a day
     * and within two years.
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null, 2: string|null}
     */
    private function dates(mixed $pickup, mixed $return): array
    {
        if (! is_string($pickup) || ! is_string($return) || strlen($pickup) > 40 || strlen($return) > 40) {
            return [null, null, 'pickup and return are required'];
        }
        try {
            $from = CarbonImmutable::parse($pickup, FarePriceCalculator::TIMEZONE);
            $to = CarbonImmutable::parse($return, FarePriceCalculator::TIMEZONE);
        } catch (Throwable) {
            return [null, null, 'pickup and return must be dates'];
        }
        if ($to->lessThanOrEqualTo($from)) {
            return [null, null, 'return must be after pickup'];
        }
        $now = CarbonImmutable::now(FarePriceCalculator::TIMEZONE);
        if ($from->lessThan($now->subDay()) || $from->greaterThan($now->addYears(2)) || $from->diffInDays($to) > 366) {
            return [null, null, 'dates out of range'];
        }

        return [$from, $to, null];
    }

    /** @param  array<string, mixed>  $data */
    private function json(array $data): JsonResponse
    {
        return response()
            ->json($data, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)
            ->header('Cache-Control', 'no-cache, private');
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json(['error' => 'unauthorized'], 401);
    }
}
