<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Office;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\AbdullahWeb\WebDayStats;
use Modules\Limousine\Models\AbdullahWebDay;

/**
 * Abdullah's website chat as the office's daily scorecard reads it (owner,
 * 2026-12-12): anonymous counts per day, never a chat, a name, a phone, an
 * e-mail or a booking.
 *
 * GET abdullah/web-stats?from=YYYY-MM-DD&to=YYYY-MM-DD
 *   default the last 30 days up to today; at most 92 days.
 *   `data`  one row per day the ERP counted, oldest first. A day with no
 *           chats is a row of zeros; a day that is MISSING was not counted
 *           (before counting began, or a gap), so it is unknown, not zero.
 *           Days are written once they are over, so today is never in `data`.
 *   `today` today so far, counted live from the chats.
 */
final class OfficeAbdullahController
{
    public const DEFAULT_DAYS = 30;

    public const MAX_DAYS = 92;

    public function webStats(Request $request, WebDayStats $stats): JsonResponse
    {
        if (! Schema::hasTable('abdullah_web_days') || ! Schema::hasTable('abdullah_web_chats')) {
            return response()->json(['error' => "Abdullah's website chat is not set up in this workspace."], 404);
        }

        $now = CarbonImmutable::now();
        $range = [];
        foreach (['from', 'to'] as $key) {
            $value = $request->query($key);
            if ($value === null) {
                continue;
            }
            if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
                return self::invalid($key . ' must be a date written YYYY-MM-DD.');
            }
            $range[$key] = CarbonImmutable::parse($value)->startOfDay();
        }

        $to = $range['to'] ?? $now->startOfDay();
        $from = $range['from'] ?? $to->subDays(self::DEFAULT_DAYS - 1);
        if ($from->gt($to)) {
            return self::invalid('from must not be after to.');
        }
        if ((int) round($from->diffInDays($to)) + 1 > self::MAX_DAYS) {
            return self::invalid('Ask for at most ' . self::MAX_DAYS . ' days at a time.');
        }

        $days = AbdullahWebDay::query()
            ->where('date', '>=', $from->toDateString())
            ->where('date', '<=', $to->toDateString())
            ->where('date', '<', $now->toDateString())
            ->orderBy('date')
            ->get()
            ->map(static fn (AbdullahWebDay $day): array => WebDayStats::present($day))
            ->values()
            ->all();

        $today = $stats->today($now);
        $today['handover_reasons'] = (object) $today['handover_reasons'];

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'data' => $days,
            'today' => $today,
            'as_of' => $now->toIso8601String(),
        ]);
    }

    private static function invalid(string $message): JsonResponse
    {
        return response()->json(['error' => $message], 422);
    }
}
