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
 * - GET  rental/fare-seo-requests      cars a person asked SEO for, with the card's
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
            ->with(['images', 'extraSettings'])->orderBy('seo_requested_at')->orderBy('id')->limit(20)->get();

        return response()->json(['data' => $cars->map(fn (FareCar $car): array => $drafts->factsFor($car))->values()->all()]);
    }

    public function draft(Request $request, FareSeoDrafts $drafts, string $id): JsonResponse
    {
        if (! ctype_digit($id) || ! Schema::hasTable('rental_fare_cars') || ! Schema::hasColumn('rental_fare_cars', 'seo_status')) {
            return response()->json(['error' => 'No such car.'], 404);
        }
        $car = FareCar::query()->find((int) $id);
        if (! $car instanceof FareCar) {
            return response()->json(['error' => 'No such car.'], 404);
        }

        $input = $request->json()->all();
        $problems = $drafts->acceptDraft($car, is_array($input) ? $input : []);
        if ($problems !== []) {
            return response()->json(['error' => implode(' ', $problems)], 422);
        }

        return response()->json(['status' => FareSeoDrafts::DRAFT, 'message' => 'Draft saved. A person reviews and approves it in the ERP.']);
    }
}
