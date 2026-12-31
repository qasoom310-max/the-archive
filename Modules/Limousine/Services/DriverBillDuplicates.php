<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoDriverBill;
use Modules\Limousine\Models\LimoExpense;

/**
 * The guard against one bill being claimed twice.
 *
 * Two layers. The very same photo is refused when the driver sends it (its
 * fingerprint is kept). A NEW photo of a bill already sent cannot be refused
 * safely, because the reader can misread and two real bills can look alike
 * (the same fuel amount twice in a day), so those are shown to the office as
 * "looks like the same bill as…" and a person decides.
 *
 * Two bills look alike when they have the same bill number from the same
 * shop, or the same shop, date and total.
 */
final class DriverBillDuplicates
{
    public static function hashes(): bool
    {
        return Schema::hasColumn('limo_driver_bills', 'photo_hash');
    }

    public static function hash(string $bytes): string
    {
        return hash('sha256', $bytes);
    }

    /** A bill already here with this exact photo; a rejected one does not count (he may send it again). */
    public function samePhoto(string $hash): ?LimoDriverBill
    {
        if (! self::hashes()) {
            return null;
        }

        return LimoDriverBill::query()->where('photo_hash', $hash)
            ->where('status', '!=', LimoDriverBill::STATUS_REJECTED)->first();
    }

    /**
     * What this bill looks like a second copy of, as lines for the office.
     *
     * @return list<string>
     */
    public function lookalikes(LimoDriverBill $bill): array
    {
        // A date nobody read (the day the photo was sent, on older drafts) is no date.
        $draft = BillScanner::withoutGuessedDate(is_array($bill->draft) ? $bill->draft : []);
        $shop = self::shop((string) ($draft['payee'] ?? ''));
        $total = $bill->readTotal();
        $date = (string) ($draft['date'] ?? '');
        $number = self::number((string) ($draft['bill_no'] ?? ''));
        if ($shop === '' || $total === null || $total <= 0.0) {
            return [];
        }

        $out = [];
        $others = LimoDriverBill::query()->with(['driver:id,name', 'leg:id,reference', 'expense:id,reference'])
            ->whereKeyNot($bill->id)
            ->where('status', '!=', LimoDriverBill::STATUS_REJECTED)
            ->where(static function ($q) use ($date, $number, $draft): void {
                // A date that was not read is unknown, not "the same day" as
                // another unread one: such a bill is matched by its number only.
                $q->whereRaw('1 = 0');
                if ($date !== '') {
                    $q->orWhere('draft->date', $date);
                }
                if ($number !== '') {
                    $q->orWhere('draft->bill_no', (string) $draft['bill_no']);
                }
            })
            ->orderByDesc('id')->limit(200)->get();

        $expenseIds = [];
        foreach ($others as $other) {
            $d = BillScanner::withoutGuessedDate(is_array($other->draft) ? $other->draft : []);
            if (self::shop((string) ($d['payee'] ?? '')) !== $shop) {
                continue;
            }
            $sameNumber = $number !== '' && self::number((string) ($d['bill_no'] ?? '')) === $number;
            $sameFigures = $date !== '' && (string) ($d['date'] ?? '') === $date && $other->readTotal() !== null
                && abs((float) $other->readTotal() - $total) < 0.0005
                && (string) ($d['currency'] ?? 'BHD') === (string) ($draft['currency'] ?? 'BHD');
            // Two different bill numbers are two bills, whatever else matches.
            $differentNumbers = $number !== '' && self::number((string) ($d['bill_no'] ?? '')) !== '' && ! $sameNumber;
            if (! $sameNumber && (! $sameFigures || $differentNumbers)) {
                continue;
            }

            if ($other->expense_id !== null) {
                $expenseIds[] = (int) $other->expense_id;
            }
            $out[] = (string) __(':driver, trip :trip, sent :when:state', [
                'driver' => (string) ($other->driver->name ?? '—'),
                'trip' => (string) ($other->leg->reference ?? '—'),
                'when' => (string) $other->created_at?->format('j-M-y'),
                'state' => $other->expense !== null ? ' — ' . __('saved as :ref', ['ref' => (string) $other->expense->reference]) : '',
            ]);
        }

        // Expenses the office entered itself (or from another bill): same
        // shop, day and amount. Only for a bill in dinars; an expense is kept
        // in dinars and a converted amount would never match to the fils.
        if ($date !== '' && (string) ($draft['currency'] ?? 'BHD') === 'BHD') {
            $expenses = LimoExpense::query()->whereDate('date', $date)
                ->whereBetween('amount', [$total - 0.0005, $total + 0.0005])
                ->when($bill->expense_id !== null, static fn ($q) => $q->whereKeyNot($bill->expense_id))
                ->whereNotIn('id', $expenseIds)->limit(50)->get();
            foreach ($expenses as $expense) {
                if (self::shop((string) ($expense->payee ?? '')) === $shop) {
                    $out[] = (string) __('expense :ref of :date', ['ref' => (string) $expense->reference, 'date' => (string) $expense->date?->format('j-M-y')]);
                }
            }
        }

        return $out;
    }

    /** A shop name with case, spaces and punctuation taken out, so "Bapco - Riffa" is "BAPCO RIFFA". */
    private static function shop(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name));
    }

    /** A bill number as letters and digits only; too short to mean anything is no number. */
    private static function number(string $number): string
    {
        $clean = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($number));

        return mb_strlen($clean) >= 3 ? $clean : '';
    }
}
