<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Office;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Pos\Enums\OrderState;

/**
 * Shop / café sales (the POS) as the AI office reads them: per day, how many orders,
 * how much, and what was sold — by category and by item. Optionally only between two
 * times of day (`from_time`/`to_time`, HH:MM, e.g. 12:00 to 18:00), so "what did we
 * sell between noon and six" has a straight answer.
 *
 * Only finished (done) orders count. Days are calendar days in the company timezone
 * (the time each sale was rung up), not the business day the Daily Summary uses —
 * with a time-of-day window that is what the question means. Totals only: never a
 * customer, a cashier or a payment detail.
 *
 * Light on the database: one query for the orders' id/time/total, then the lines of
 * the orders that fall in the window, in chunks.
 */
final class OfficePosController
{
    /** At most this many days per question. */
    private const MAX_DAYS = 62;

    public function sales(Request $request): JsonResponse
    {
        if (! Schema::hasTable('pos_orders') || ! Schema::hasTable('pos_order_lines')) {
            return response()->json(['error' => 'Point of Sale is not installed in this workspace.'], 404);
        }

        $from = $request->query('from');
        $to = $request->query('to');
        foreach (['from' => $from, 'to' => $to] as $key => $value) {
            if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
                return self::invalid($key.' is required, written YYYY-MM-DD.');
            }
        }
        /** @var string $from */
        /** @var string $to */
        $days = Carbon::parse($from)->diffInDays(Carbon::parse($to), false);
        if ($days < 0 || $days > self::MAX_DAYS) {
            return self::invalid('to must be on or after from, at most '.self::MAX_DAYS.' days later.');
        }

        $fromTime = $request->query('from_time', '00:00');
        $toTime = $request->query('to_time', '24:00');
        foreach (['from_time' => $fromTime, 'to_time' => $toTime] as $key => $value) {
            if (! is_string($value) || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$|^24:00$/', $value) !== 1) {
                return self::invalid($key.' must be a time written HH:MM (24-hour), e.g. 12:00.');
            }
        }
        /** @var string $fromTime */
        /** @var string $toTime */
        if ($fromTime >= $toTime) {
            // A window over midnight (20:00 → 02:00) would put one evening's sales on two
            // dates; ask for the two halves instead of guessing.
            return self::invalid('from_time must be before to_time on the same day (ask for a window over midnight as two windows).');
        }

        // Sales from `from` 00:00 up to the day after `to`, then the time-of-day window
        // in PHP: plain string compares, so it reads the same on MySQL and SQLite.
        $start = $from.' 00:00:00';
        $end = Carbon::parse($to)->addDay()->format('Y-m-d').' 00:00:00';
        $orders = DB::table('pos_orders')
            ->where('state', OrderState::Done->value)
            ->where('ordered_at', '>=', $start)
            ->where('ordered_at', '<', $end)
            ->orderBy('ordered_at')
            ->get(['id', 'ordered_at', 'total']);

        /** @var array<int, string> $dayOf order id → Y-m-d */
        $dayOf = [];
        /** @var array<string, array{date: string, orders: int, total: float, items_total: float, categories: array<string, array{category: string, qty: float, total: float}>, items: array<string, array{item: string, category: string, qty: float, total: float}>}> $byDay */
        $byDay = [];
        foreach ($orders as $order) {
            $at = (string) $order->ordered_at;
            $hm = substr($at, 11, 5);
            if ($hm < $fromTime || $hm >= $toTime) {
                continue;
            }
            $date = substr($at, 0, 10);
            $dayOf[(int) $order->id] = $date;
            $byDay[$date] ??= ['date' => $date, 'orders' => 0, 'total' => 0.0, 'items_total' => 0.0, 'categories' => [], 'items' => []];
            $byDay[$date]['orders']++;
            $byDay[$date]['total'] += (float) $order->total;
        }

        foreach (array_chunk(array_keys($dayOf), 1000) as $ids) {
            $lines = DB::table('pos_order_lines as l')
                ->leftJoin('pos_products as p', 'p.id', '=', 'l.pos_product_id')
                ->leftJoin('pos_categories as c', 'c.id', '=', 'p.pos_category_id')
                ->whereIn('l.pos_order_id', $ids)
                ->get(['l.pos_order_id', 'l.name', 'l.qty', 'l.total', 'c.name as category']);

            foreach ($lines as $line) {
                $date = $dayOf[(int) $line->pos_order_id];
                $category = self::label($line->category) ?? 'No category';
                $item = self::label($line->name) ?? 'Unnamed item';
                $qty = (float) $line->qty;
                $total = (float) $line->total;

                $byDay[$date]['items_total'] += $total;
                $byDay[$date]['categories'][$category] ??= ['category' => $category, 'qty' => 0.0, 'total' => 0.0];
                $byDay[$date]['categories'][$category]['qty'] += $qty;
                $byDay[$date]['categories'][$category]['total'] += $total;
                $byDay[$date]['items'][$item] ??= ['item' => $item, 'category' => $category, 'qty' => 0.0, 'total' => 0.0];
                $byDay[$date]['items'][$item]['qty'] += $qty;
                $byDay[$date]['items'][$item]['total'] += $total;
            }
        }

        ksort($byDay);
        $sorted = static function (array $rows): array {
            $rows = array_values(array_map(static fn (array $row): array => ['qty' => round((float) $row['qty'], 3), 'total' => round((float) $row['total'], 3)] + $row, $rows));
            usort($rows, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

            return $rows;
        };
        $data = [];
        foreach ($byDay as $day) {
            $data[] = [
                'date' => $day['date'],
                'orders' => $day['orders'],
                'total' => round($day['total'], 3),
                // What the order totals hold beyond the items (delivery fees, rounding).
                'not_in_items' => round($day['total'] - $day['items_total'], 3),
                'categories' => $sorted($day['categories']),
                'items' => $sorted($day['items']),
            ];
        }

        return response()->json([
            'from' => $from,
            'to' => $to,
            'from_time' => $fromTime,
            'to_time' => $toTime,
            'orders' => array_sum(array_column($data, 'orders')),
            'total' => round(array_sum(array_column($data, 'total')), 3),
            'note' => 'Done orders only. A day with no sales has no row. Times are the company timezone.',
            'data' => $data,
        ]);
    }

    /** A translatable name (`{"en": "...", "ar": "..."}`) or a plain one, as one label. */
    private static function label(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        if (str_starts_with($raw, '{')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach (['en', 'ar'] as $locale) {
                    if (isset($decoded[$locale]) && is_string($decoded[$locale]) && trim($decoded[$locale]) !== '') {
                        return trim($decoded[$locale]);
                    }
                }
                foreach ($decoded as $value) {
                    if (is_string($value) && trim($value) !== '') {
                        return trim($value);
                    }
                }

                return null;
            }
        }

        return trim($raw);
    }

    private static function invalid(string $message): JsonResponse
    {
        return response()->json(['error' => $message], 422);
    }
}
