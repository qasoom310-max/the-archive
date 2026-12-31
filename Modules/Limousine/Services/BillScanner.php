<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Support\BillReader;
use Modules\Limousine\Support\PrintedBillDate;
use Modules\WhatsApp\Models\AssistantConfiguration;

/**
 * Turns a photo of a bill into a draft expense for a person to check.
 *
 * The reader reports what is printed; this class decides what that means for
 * an expense here: which of our three VAT rates the bill carries, what the
 * amount before VAT is when the bill prints only a total, which currency
 * the bill is in, and whether the
 * date and category are ones the form accepts. It never saves anything. The
 * result is a suggestion that somebody confirms on screen.
 */
final class BillScanner
{
    /** Claude takes images up to 5 MB; a phone photo is shrunk well under it. */
    private const MAX_BYTES = 3_500_000;

    private const MAX_EDGE = 2000;

    public const DISK = 'local';

    public const FOLDER = 'limo_expense_bills';

    /**
     * What a draft said until 2026-12-31, when an unread date was filled with
     * the day of the scan (in the language of whoever scanned it). A draft
     * still waiting with this note carries a date nobody read.
     */
    private const OLD_TODAY_NOTES = [
        'The date could not be read, so today is entered.',
        'تعذّرت قراءة التاريخ، فأُدخل تاريخ اليوم.',
    ];

    /** The key the WhatsApp assistant already uses, or '' when none is saved. */
    public static function apiKey(): string
    {
        if (! class_exists(AssistantConfiguration::class) || ! Schema::hasTable('whatsapp_assistant_configuration')) {
            return '';
        }

        return trim((string) AssistantConfiguration::current()->ai_api_key);
    }

    public static function isAvailable(): bool
    {
        return self::apiKey() !== '';
    }

    /**
     * @return array{
     *     readable: bool, date: string, payee: string, category: string, currency: string, net_amount: float,
     *     vat_rate: int, vat_amount: float, total: float, notes: string, check: list<string>, bill_no: string
     * } `check` lists what the reader of the screen should look at twice
     */
    public function scan(string $image, string $mime): array
    {
        [$image, $mime] = self::shrinkImage($image, $mime);

        $reader = app()->bound(BillReader::class) ? app(BillReader::class) : new ClaudeBillReader();
        $read = $reader->read(self::apiKey(), AssistantConfiguration::current()->model(), $image, $mime);

        return $this->draft($read);
    }

    /**
     * @param array{readable: bool, date: string, date_printed: string, date_certain: bool, payee: string, category: string, net_amount: float, vat_amount: float, total: float, currency: string, description: string, bill_no?: string} $read
     *
     * @return array{readable: bool, date: string, payee: string, category: string, currency: string, net_amount: float, vat_rate: int, vat_amount: float, total: float, notes: string, check: list<string>, bill_no: string} `date` is '' when it was not read for sure
     */
    public function draft(array $read): array
    {
        $check = [];
        $net = round(max(0.0, $read['net_amount']), 3);
        $vat = round(max(0.0, $read['vat_amount']), 3);
        $total = round(max(0.0, $read['total']), 3);

        // Fill in whichever of the three the bill did not print.
        if ($net <= 0.0 && $total > 0.0) {
            $net = round($total - $vat, 3);
        }
        if ($vat <= 0.0 && $total > $net && $net > 0.0) {
            $vat = round($total - $net, 3);
        }

        // Which of OUR rates is this? The nearest of none / 10% / 15%, when
        // the bill's own figures land within half a point of one.
        $rate = 0;
        if ($net > 0.0 && $vat > 0.0) {
            $percent = $vat / $net * 100;
            $nearest = 0;
            foreach (LimoExpense::VAT_RATES as $candidate) {
                if (abs($percent - $candidate) < abs($percent - $nearest)) {
                    $nearest = $candidate;
                }
            }
            if (abs($percent - $nearest) <= 0.5) {
                $rate = $nearest;
            } else {
                // A rate we do not offer: keep the money right by entering
                // the full amount paid with no VAT, and say so.
                $check[] = __('The VAT on this bill is not 10% or 15%. The full amount is entered with no VAT; change it if needed.');
                $net = $total > 0.0 ? $total : round($net + $vat, 3);
                $vat = 0.0;
            }
        }

        // Never a guess, and never today's date in its place: staff accept
        // whatever a box already says. An unread date leaves the box empty,
        // and the bill cannot be saved until a person types it from the paper.
        $date = self::certainDate($read);
        if ($date === '') {
            $check[] = self::dateNotRead();
        }

        $categories = array_column(LimoExpense::categoryOptions(), 'value');
        $category = in_array($read['category'], $categories, true) ? $read['category'] : 'other';

        if ($net <= 0.0) {
            $check[] = __('The amount could not be read. Type it in.');
        }

        // The amounts stay in the bill's own currency here; the screen
        // converts them to BHD at a rate the person can see and correct.
        $currency = strtoupper(trim($read['currency']));
        if (! array_key_exists($currency, LimoExpense::BILL_CURRENCIES)) {
            $currency = 'BHD';
            $check[] = __('The currency could not be read, so BHD is chosen. Change it if the bill is in another currency.');
        } elseif ($currency !== 'BHD') {
            $check[] = __('This bill is in :currency. Check the currency and the rate before saving.', ['currency' => $currency]);
        }

        return [
            'readable' => $read['readable'],
            'date' => $date,
            'payee' => mb_substr(trim($read['payee']), 0, 190),
            'category' => $category,
            'currency' => $currency,
            'net_amount' => $net,
            'vat_rate' => $rate,
            'vat_amount' => round($net * $rate / 100, 3),
            'total' => round($net + $net * $rate / 100, 3),
            'notes' => mb_substr(trim($read['description']), 0, 500),
            'check' => $check,
            // The number printed on the bill: what tells two bills apart.
            'bill_no' => mb_substr(trim((string) ($read['bill_no'] ?? '')), 0, 60),
        ];
    }

    /** Said on the scan screen when the date box is left empty. */
    public static function dateNotRead(?string $locale = null): string
    {
        return (string) __('The date could not be read for sure, so the date box is left empty. Type it from the paper.', [], $locale);
    }

    /**
     * Is this line that note? In either language: a driver's photo is read in
     * one language and may be checked by someone who works in the other.
     */
    public static function isDateNote(string $line): bool
    {
        return in_array($line, [self::dateNotRead('en'), self::dateNotRead('ar')], true);
    }

    /**
     * The date for the date box: the reader's date only when every check
     * agrees, otherwise '' (never today, never a filled-in year).
     *
     * Kept only when the reader says it is sure of every digit, AND the
     * characters it copied from the paper say the same date when read here by
     * fixed rules ({@see PrintedBillDate}), AND the date is a real day no more
     * than two years back and not after today. A reader that made the date up
     * has no printed characters that agree with it.
     *
     * @param array{date: string, date_printed: string, date_certain: bool, ...} $read
     */
    private static function certainDate(array $read): string
    {
        $date = trim($read['date']);
        if (! $read['date_certain'] || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return '';
        }

        if (PrintedBillDate::parse($read['date_printed']) !== $date) {
            return '';
        }

        try {
            $parsed = Carbon::createFromFormat('!Y-m-d', $date);
        } catch (\Throwable) {
            return '';
        }

        // A date far from today is more likely misread than real.
        return $parsed !== null && $parsed->format('Y-m-d') === $date
            && $parsed->between(Carbon::today()->subYears(2), Carbon::today()->addDay()) ? $date : '';
    }

    /**
     * A draft made before the date rule above, still waiting to be checked
     * (a driver's photo, a scan parked minutes ago): when it says its date
     * was not read, the date it carries is the day it was scanned. That date
     * is taken out and the note replaced, as if it had been read today.
     *
     * @param array<string, mixed> $draft
     *
     * @return array<string, mixed>
     */
    public static function withoutGuessedDate(array $draft): array
    {
        $check = is_array($draft['check'] ?? null) ? array_values(array_filter($draft['check'], 'is_string')) : [];
        $kept = array_values(array_filter($check, static fn (string $line): bool => ! in_array($line, self::OLD_TODAY_NOTES, true)));
        if (count($kept) === count($check)) {
            return $draft;
        }

        $kept[] = self::dateNotRead();

        return ['date' => '', 'check' => $kept] + $draft;
    }

    /**
     * A phone photo is several megabytes and far larger than a receipt needs.
     * Shrink it (longest edge 2000 px, JPEG) so it is quick to send and under
     * the size the reader accepts. Left as it is when it is already small or
     * the image library is not there.
     *
     * @return array{0: string, 1: string}
     */
    public static function shrinkImage(string $image, string $mime): array
    {
        if (! function_exists('imagecreatefromstring')) {
            return [$image, $mime];
        }

        $source = @imagecreatefromstring($image);
        if ($source === false) {
            return [$image, $mime];
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1.0, self::MAX_EDGE / max(1, max($width, $height)));

        if ($scale >= 1.0 && strlen($image) <= self::MAX_BYTES) {
            imagedestroy($source);

            return [$image, $mime];
        }

        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($w, $h);
        if ($target === false) {
            imagedestroy($source);

            return [$image, $mime];
        }

        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $w, $h, $width, $height);

        ob_start();
        imagejpeg($target, null, 85);
        $out = (string) ob_get_clean();

        imagedestroy($source);
        imagedestroy($target);

        return $out !== '' ? [$out, 'image/jpeg'] : [$image, $mime];
    }
}
