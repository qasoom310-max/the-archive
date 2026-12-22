<?php

declare(strict_types=1);

namespace App\Erp\Branding;

use App\Erp\Settings\Setting;
use Throwable;

/**
 * The colours a database prints its customer documents in (invoice,
 * quotation, receipt, service order, statement, coupon).
 *
 * Rent A Car and Limousine are shared by every business on the system, so a
 * colour written into a view prints on every company's paper. Each database
 * sets its own in three settings; with none set, the documents look exactly
 * as they always did (yellow band, navy letterhead, gold accents).
 *
 *  - `documents.band`   the band across the top of an invoice / quotation / receipt
 *  - `documents.accent` the accent: a stripe under that band, and the gold of
 *                       the letterhead family (service order, statement, coupon)
 *  - `documents.dark`   the dark of the letterhead family
 *
 * Every value is checked to be a plain `#rrggbb` before it reaches a
 * stylesheet, so a setting can never write anything else into one.
 */
final class DocumentBrand
{
    public const BAND_KEY = 'documents.band';

    public const ACCENT_KEY = 'documents.accent';

    public const DARK_KEY = 'documents.dark';

    private const DEFAULT_BAND = '#FFC837';

    private const DEFAULT_ACCENT = '#eab308';

    private const DEFAULT_DARK = '#0b1220';

    /** The band across the top of an invoice, quotation or receipt. */
    public static function band(): string
    {
        return self::colour(self::BAND_KEY) ?? self::DEFAULT_BAND;
    }

    /** A stripe under that band, only for a database that chose an accent. */
    public static function stripe(): ?string
    {
        return self::colour(self::ACCENT_KEY);
    }

    /** The accent of the letterhead documents. */
    public static function accent(): string
    {
        return self::colour(self::ACCENT_KEY) ?? self::DEFAULT_ACCENT;
    }

    /** The dark of the letterhead documents. */
    public static function dark(): string
    {
        return self::colour(self::DARK_KEY) ?? self::DEFAULT_DARK;
    }

    /** The colour that marks a part-paid document: the accent, else the band. */
    public static function highlight(): string
    {
        return self::stripe() ?? self::band();
    }

    /** Text that stays readable on $hex: dark on a light colour, white on a dark one. */
    public static function inkOn(string $hex): string
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6 || ! ctype_xdigit($hex)) {
            return '#111827';
        }

        $r = (int) hexdec(substr($hex, 0, 2));
        $g = (int) hexdec(substr($hex, 2, 2));
        $b = (int) hexdec(substr($hex, 4, 2));

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) >= 140 ? '#111827' : '#ffffff';
    }

    /** The CSS for the top band, the stripe included when there is one. */
    public static function bandCss(): string
    {
        $stripe = self::stripe();

        return 'background: ' . self::band() . ';'
            . ($stripe !== null ? ' border-bottom: 6px solid ' . $stripe . ';' : '');
    }

    private static function colour(string $key): ?string
    {
        try {
            $value = Setting::get($key);
        } catch (Throwable) {
            return null;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? $value : null;
    }
}
