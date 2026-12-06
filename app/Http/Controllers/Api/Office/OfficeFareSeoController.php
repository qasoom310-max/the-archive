<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Office;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Services\FareSeoDrafts;

/**
 * Rent Car Fares SEO for the office's Marketing Manager (owner, 2026-12-06).
 *
 * - GET  rental/fare-seo-requests      the 20 newest requests (a re-ask moves a car up), with the card's
 *                                      facts and current text — never suppliers,
 *                                      their prices, profit or fleet plates
 * - POST rental/fare-cars/{id}/seo-draft  the draft for one of them. The ONLY write
 *                                      an office key can do, and only a key switched
 *                                      on for it (OfficeApi:fare_seo). It lands as a
 *                                      draft; a person approves it in the ERP.
 */
final class OfficeFareSeoController
{
    public function requests(FareSeoDrafts $drafts): JsonResponse
    {
        if (! Schema::hasTable('rental_fare_cars') || ! Schema::hasColumn('rental_fare_cars', 'seo_status')) {
            return response()->json(['data' => []]);
        }

        $cars = FareCar::query()->where('seo_status', FareSeoDrafts::REQUESTED)
            ->with(['images', 'extraSettings'])->orderByDesc('seo_requested_at')->orderByDesc('id')->limit(20)->get();

        return response()->json(['data' => $cars->map(fn (FareCar $car): array => $drafts->factsFor($car))->values()->all()]);
    }

    public function draft(Request $request, FareSeoDrafts $drafts, string $id): JsonResponse
    {
        // A missing car and one nobody asked about get the same answer: a key
        // cannot use this route to find out which car numbers exist.
        $car = ctype_digit($id) && Schema::hasTable('rental_fare_cars') && Schema::hasColumn('rental_fare_cars', 'seo_status')
            ? FareCar::query()->find((int) $id)
            : null;
        if (! $car instanceof FareCar) {
            return response()->json(['error' => FareSeoDrafts::NOT_WAITING], 422);
        }

        $input = $request->json()->all();
        $problems = $drafts->acceptDraft($car, is_array($input) ? $input : []);
        if ($problems !== []) {
            return response()->json(['error' => implode(' ', $problems)], 422);
        }

        return response()->json(['status' => FareSeoDrafts::DRAFT, 'message' => 'Draft saved. A person reviews and approves it in the ERP.']);
    }
}
