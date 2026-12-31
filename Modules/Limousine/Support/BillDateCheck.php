<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use Illuminate\Support\Carbon;

/**
 * Is the date on a bill being saved believable?
 *
 * A bill reaches the office within weeks. A date a year back is nearly always
 * the YEAR read wrongly, or the day and the month swapped, and a wrong date
 * does real harm: the bill lands in the wrong VAT period, and a driver's petty
 * cash page (which reads his bills from the month before his first cash) no
 * longer lists it. Found 2026-12-31: 21 scanned bills saved under 2025.
 *
 * So a date older than {@see OLD_DAYS} is asked about before it is saved, and
 * a date after today is never saved. Nothing is changed by itself: the person
 * looks at the paper. {@see fixes()} only offers the dates the paper most
 * likely says, one press each.
 */
final class BillDateCheck
{
    /** Older than this many days: ask before saving. */
    public const OLD_DAYS = 90;

    public const OLD = 'old';

    public const FUTURE = 'future';

    /** What is wrong with this date (Y-m-d), or null when it is believable. */
    public static function problem(string $date, ?Carbon $today = null): ?string
    {
        $day = self::parse($date);
        if ($day === null) {
            return null;
        }

        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        // One day of slack: the office and the server do not share a midnight.
        if ($day->greaterThan($today->copy()->addDay())) {
            return self::FUTURE;
        }

        return $day->lessThan($today->copy()->subDays(self::OLD_DAYS)) ? self::OLD : null;
    }

    /**
     * The dates the paper most likely says, for a date with a {@see problem()}:
     * the same day and month in this year or last year, then the day and the
     * month swapped, keeping only those inside the last {@see OLD_DAYS} days.
     * Two at most; empty when the date is believable or nothing fits.
     *
     * @return list<string>
     */
    public static function fixes(string $date, ?Carbon $today = null): array
    {
        $day = self::parse($date);
        if ($day === null || self::problem($date, $today) === null) {
            return [];
        }

        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $earliest = $today->copy()->subDays(self::OLD_DAYS);
        $pairs = [[$day->day, $day->month]];
        if ($day->day !== $day->month) {
            $pairs[] = [$day->month, $day->day];
        }

        $fixes = [];
        foreach ($pairs as [$d, $m]) {
            foreach ([$today->year, $today->year - 1] as $year) {
                if (! checkdate($m, $d, $year)) {
                    continue;
                }
                $candidate = Carbon::create($year, $m, $d)?->startOfDay();
                if ($candidate === null || $candidate->greaterThan($today) || $candidate->lessThan($earliest)) {
                    continue;
                }
                $fixes[$candidate->toDateString()] = true;
            }
        }
        unset($fixes[$day->toDateString()]);

        return array_slice(array_keys($fixes), 0, 2);
    }

    private static function parse(string $date): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        try {
            $day = Carbon::createFromFormat('!Y-m-d', $date);
        } catch (\Throwable) {
            return null;
        }

        return $day !== null && $day->format('Y-m-d') === $date ? $day : null;
    }
}
