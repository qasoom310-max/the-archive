<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoExpense;

/**
 * Has this bill already been entered? The one place that decides it, for
 * every bill scanned into an expense (by the office or sent by a driver).
 *
 * Three ways a saved expense can be the same bill, strongest first:
 *  - PHOTO: the very same photo file was scanned before.
 *  - NUMBER: the same bill number, from the same supplier or for the same
 *    total.
 *  - FIGURES: the same supplier, date and total, and no two different bill
 *    numbers that would tell them apart.
 *
 * PHOTO and NUMBER stop the bill being saved. FIGURES only asks the person to
 * confirm: two real bills can carry the same supplier, day and amount (two
 * fills of the same car at the same station), and the reader can misread.
 */
final class ScannedBillDuplicates
{
    public const PHOTO = 'photo';

    public const NUMBER = 'number';

    public const FIGURES = 'figures';

    /** The columns are there (the migration has run in this database). */
    public static function ready(): bool
    {
        return Schema::hasColumn('limo_expenses', 'bill_hash');
    }

    public static function hash(string $bytes): string
    {
        return hash('sha256', $bytes);
    }

    /** A bill number as lower-case letters and digits only; under 3 characters is no number. */
    public static function numberKey(string $number): string
    {
        $clean = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim($number)));

        return mb_strlen($clean) >= 3 ? mb_substr($clean, 0, 60) : '';
    }

    /** A supplier name with case, spaces and punctuation taken out: "Bapco - Riffa" is "bapcoriffa". */
    public static function shopKey(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim($name)));
    }

    /** The same supplier, allowing one name to be a longer reading of the other ("bapco" / "bapcoriffa"). */
    public static function sameShop(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        [$short, $long] = mb_strlen($a) <= mb_strlen($b) ? [$a, $b] : [$b, $a];

        return mb_strlen($short) >= 4 && str_contains($long, $short);
    }

    /**
     * Saved expenses this bill would be a second copy of, strongest match first.
     *
     * @param float $total the bill's total in BHD, VAT included, as it would be saved
     *
     * @return list<array{kind: string, expense: LimoExpense}>
     */
    public function find(?string $hash, string $payee, string $billNo, string $date, float $total, ?int $ignoreExpenseId = null): array
    {
        if (! self::ready()) {
            return [];
        }

        /** @var array<int, array{kind: string, expense: LimoExpense}> $found */
        $found = [];
        $shop = self::shopKey($payee);
        $key = self::numberKey($billNo);
        $sameTotal = static fn (LimoExpense $e): bool => $total > 0.0 && abs((float) $e->amount - $total) < 0.0005;
        $skip = static fn (LimoExpense $e): bool => $ignoreExpenseId !== null && (int) $e->id === $ignoreExpenseId;

        if ($hash !== null && $hash !== '') {
            foreach (LimoExpense::query()->where('bill_hash', $hash)->orderBy('id')->limit(10)->get() as $expense) {
                if (! $skip($expense)) {
                    $found[(int) $expense->id] = ['kind' => self::PHOTO, 'expense' => $expense];
                }
            }
        }

        if ($key !== '') {
            foreach (LimoExpense::query()->where('bill_no_key', $key)->orderBy('id')->limit(50)->get() as $expense) {
                if (isset($found[(int) $expense->id]) || $skip($expense)) {
                    continue;
                }
                // A number alone could belong to another supplier's bill; with the
                // same supplier, or the same total (a name read once in Arabic and
                // once in English), it is the same bill.
                if (self::sameShop($shop, self::shopKey((string) $expense->payee)) || $sameTotal($expense)) {
                    $found[(int) $expense->id] = ['kind' => self::NUMBER, 'expense' => $expense];
                }
            }
        }

        if ($shop !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && $total > 0.0) {
            $candidates = LimoExpense::query()->whereDate('date', $date)
                ->whereBetween('amount', [$total - 0.0005, $total + 0.0005])
                ->orderBy('id')->limit(50)->get();
            foreach ($candidates as $expense) {
                if (isset($found[(int) $expense->id]) || $skip($expense) || ! self::sameShop($shop, self::shopKey((string) $expense->payee))) {
                    continue;
                }
                // Two different bill numbers are two bills, whatever else matches.
                $otherKey = (string) ($expense->getAttribute('bill_no_key') ?? '');
                if ($key !== '' && $otherKey !== '' && $otherKey !== $key) {
                    continue;
                }
                $found[(int) $expense->id] = ['kind' => self::FIGURES, 'expense' => $expense];
            }
        }

        $order = [self::PHOTO => 0, self::NUMBER => 1, self::FIGURES => 2];
        $out = array_values($found);
        usort($out, static fn (array $a, array $b): int => [$order[$a['kind']], (int) $a['expense']->id] <=> [$order[$b['kind']], (int) $b['expense']->id]);

        return $out;
    }

    /**
     * Whether these matches stop the bill being saved (a confirmation cannot pass them).
     *
     * @param list<array{kind: string, expense: LimoExpense}> $matches
     */
    public static function blocks(array $matches): bool
    {
        foreach ($matches as $match) {
            if ($match['kind'] !== self::FIGURES) {
                return true;
            }
        }

        return false;
    }

    /** Why a match counts, in the words the office reads. */
    public static function reason(string $kind): string
    {
        return match ($kind) {
            self::PHOTO => __('The very same photo was scanned before.'),
            self::NUMBER => __('The same bill number is already saved.'),
            default => __('Same supplier, date and total.'),
        };
    }

    /**
     * Write what identifies the bill onto an expense about to be saved.
     */
    public static function stamp(LimoExpense $expense, ?string $hash, string $billNo): void
    {
        if (! self::ready()) {
            return;
        }
        $number = mb_substr(trim($billNo), 0, 60);
        $key = self::numberKey($number);
        $expense->setAttribute('bill_no', $number !== '' ? $number : null);
        $expense->setAttribute('bill_no_key', $key !== '' ? $key : null);
        $expense->setAttribute('bill_hash', $hash !== null && $hash !== '' ? $hash : null);
    }
}
