<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

/**
 * Reads a date from the characters a bill prints, by fixed rules.
 *
 * The bill reader gives a date twice: worked out (2026-10-24) and as the
 * characters printed on the paper ("24/10/26"). This class reads the second
 * one without any judgement, so the two can be compared: a date the reader
 * made up (a missing year filled in, today's date) has no printed characters
 * that say the same thing, and is then left out of the date box.
 *
 * Bills here print the day first. Anything that is not a full day, month and
 * year gives null: a person types the date from the paper instead.
 */
final class PrintedBillDate
{
    private const MONTHS = [
        'jan' => 1, 'january' => 1, 'feb' => 2, 'february' => 2, 'mar' => 3, 'march' => 3,
        'apr' => 4, 'april' => 4, 'may' => 5, 'jun' => 6, 'june' => 6, 'jul' => 7, 'july' => 7,
        'aug' => 8, 'august' => 8, 'sep' => 9, 'sept' => 9, 'september' => 9, 'oct' => 10, 'october' => 10,
        'nov' => 11, 'november' => 11, 'dec' => 12, 'december' => 12,
        'يناير' => 1, 'فبراير' => 2, 'مارس' => 3, 'ابريل' => 4, 'مايو' => 5, 'يونيو' => 6, 'يونيه' => 6,
        'يوليو' => 7, 'يوليه' => 7, 'اغسطس' => 8, 'سبتمبر' => 9, 'اكتوبر' => 10, 'نوفمبر' => 11, 'ديسمبر' => 12,
    ];

    /** The date these printed characters say, as Y-m-d, or null when they do not say a full date. */
    public static function parse(string $printed): ?string
    {
        $text = self::plain($printed);
        if ($text === '') {
            return null;
        }

        // In every pattern the last number may not run on into more digits or
        // into a time ("24 Oct 14:35" has no year: 14 is the hour).

        // Year first: 2026-10-24, 2026/10/24.
        if (preg_match('/(?<!\d)(\d{4})\s*[-\/.]\s*(\d{1,2})\s*[-\/.]\s*(\d{1,2})(?![\d:])/u', $text, $m) === 1) {
            return self::date((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        // Day first, in numbers: 24/10/2026, 24-10-26, 24.10.2026.
        if (preg_match('/(?<!\d)(\d{1,2})\s*[-\/.]\s*(\d{1,2})\s*[-\/.]\s*(\d{4}|\d{2})(?![\d:])/u', $text, $m) === 1) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            // A till that prints the month first shows itself only when the
            // second number cannot be a month (10/24/2026).
            if ($month > 12 && $day <= 12) {
                [$day, $month] = [$month, $day];
            }

            return self::date(self::year($m[3]), $month, $day);
        }

        // Day, month by name, year: 24 Oct 2026, 24-Oct-26, 24 أكتوبر 2026.
        if (preg_match_all('/(?<!\d)(\d{1,2})(?:st|nd|rd|th)?\s*[-\/., ]*\s*(?:of\s+)?(\p{L}+)\.?\s*[-\/., ]*\s*(\d{4}|\d{2})(?![\d:])/u', $text, $all, PREG_SET_ORDER) > 0) {
            foreach ($all as $m) {
                $month = self::MONTHS[$m[2]] ?? null;
                if ($month !== null) {
                    return self::date(self::year($m[3]), $month, (int) $m[1]);
                }
            }
        }

        // Month by name, day, year: Oct 24, 2026. The day and the year must
        // stand apart, or "October 2026" would be read as the 20th of '26.
        if (preg_match_all('/(\p{L}+)\.?\s*[-\/. ]*\s*(\d{1,2})(?!\d)(?:st|nd|rd|th)?\s*[-\/., ]+\s*(\d{4}|\d{2})(?![\d:])/u', $text, $all, PREG_SET_ORDER) > 0) {
            foreach ($all as $m) {
                $month = self::MONTHS[$m[1]] ?? null;
                if ($month !== null) {
                    return self::date(self::year($m[3]), $month, (int) $m[2]);
                }
            }
        }

        return null;
    }

    /** Lower case, Western digits, and Arabic letters in one spelling (أ إ آ as ا). */
    private static function plain(string $printed): string
    {
        $text = strtr(mb_strtolower(trim($printed)), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', '،' => ',', '／' => '/',
        ]);

        return mb_substr($text, 0, 80);
    }

    /** A year printed with two digits is in this century: 26 is 2026. */
    private static function year(string $digits): int
    {
        return strlen($digits) === 2 ? 2000 + (int) $digits : (int) $digits;
    }

    private static function date(int $year, int $month, int $day): ?string
    {
        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }
}
