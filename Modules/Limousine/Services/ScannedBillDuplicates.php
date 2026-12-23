<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoExpense;

/**
 * Has this bill already been entered? The one place that decides it, for
 * every bill scanned into an expense (by the office or sent by a driver).
 *
 * Four ways a saved expense can be the same bill, strongest first:
 *  - PHOTO: the very same photo file was scanned before.
 *  - NUMBER: the same bill number, from the same supplier or for the same
 *    total.
 *  - FIGURES: the same supplier, date and total, and no two different bill
 *    numbers that would tell them apart.
 *
 *  - DRIVER: the same driver already has a bill with this date and total,
 *    whatever the supplier reads. The reader spells one shop two ways (once
 *    in Arabic, once in English), so the supplier cannot be what decides it.
 *
 * PHOTO and NUMBER stop the bill being saved. FIGURES and DRIVER only ask the
 * person to confirm: two real bills can carry the same day and amount (two
 * fills of the same car, the causeway toll there and back), and the reader
 * can misread.
 *
 * A PILE is different: when bills saved for a driver today already repeat
 * older bills of his {@see PILE} times, the pile was entered before, and the
 * next repeat is not saved on a tick ({@see repeatsToday()}).
 */
final class ScannedBillDuplicates
{
    public const PHOTO = 'photo';

    public const NUMBER = 'number';

    public const FIGURES = 'figures';

    public const DRIVER = 'driver';

    /** This many repeats saved for one driver in one day is a pile entered again. */
    public const PILE = 2;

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
    public function find(?string $hash, string $payee, string $billNo, string $date, float $total, ?int $ignoreExpenseId = null, ?int $driverId = null): array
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

        if ($driverId !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && $total > 0.0 && Schema::hasColumn('limo_expenses', 'driver_id')) {
            $candidates = LimoExpense::query()->whereDate('date', $date)
                ->whereBetween('amount', [$total - 0.0005, $total + 0.0005])
                ->where(static fn (Builder $mine) => self::ofDriver($mine, $driverId, 'limo_expenses'))
                ->orderBy('id')->limit(50)->get();
            foreach ($candidates as $expense) {
                if (isset($found[(int) $expense->id]) || $skip($expense)) {
                    continue;
                }
                // Two different bill numbers are two bills, whatever else matches.
                $otherKey = (string) ($expense->getAttribute('bill_no_key') ?? '');
                if ($key !== '' && $otherKey !== '' && $otherKey !== $key) {
                    continue;
                }
                $found[(int) $expense->id] = ['kind' => self::DRIVER, 'expense' => $expense];
            }
        }

        $order = [self::PHOTO => 0, self::NUMBER => 1, self::FIGURES => 2, self::DRIVER => 3];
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
            if (in_array($match['kind'], [self::PHOTO, self::NUMBER], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many bills saved for this driver TODAY repeat an older bill of his
     * (the same date and total, entered on an earlier day). From {@see PILE}
     * on, a pile of his papers is being entered a second time.
     */
    public function repeatsToday(int $driverId): int
    {
        if (! Schema::hasColumn('limo_expenses', 'driver_id')) {
            return 0;
        }
        $today = Carbon::today();

        return DB::table('limo_expenses as n')
            ->where('n.created_at', '>=', $today)
            ->where(static fn (QueryBuilder $mine) => self::ofDriver($mine, $driverId, 'n'))
            ->whereExists(static function (QueryBuilder $older) use ($driverId, $today): void {
                $older->selectRaw('1')->from('limo_expenses as o')
                    ->where('o.created_at', '<', $today)
                    ->whereColumn('o.date', 'n.date')
                    ->whereRaw('abs(o.amount - n.amount) < 0.0005')
                    ->where(static fn (QueryBuilder $his) => self::ofDriver($his, $driverId, 'o'));
            })
            ->count();
    }

    /**
     * Narrows to this driver's bills: marked with him, or counted on cash he
     * was given (a bill can be on his cash without carrying his name).
     *
     * @param Builder<LimoExpense>|QueryBuilder $query
     * @param string $expenses the name the expenses table goes by in this query
     */
    private static function ofDriver(Builder|QueryBuilder $query, int $driverId, string $expenses): void
    {
        $query->where($expenses . '.driver_id', $driverId);
        if (! Schema::hasTable('limo_petty_lines') || ! Schema::hasColumn('limo_petty_lines', 'expense_id')) {
            return;
        }
        $query->orWhereExists(static function (QueryBuilder $onCash) use ($driverId, $expenses): void {
            $onCash->selectRaw('1')->from('limo_petty_lines as pl')
                ->join('limo_petty_advances as pa', 'pa.id', '=', 'pl.advance_id')
                ->whereColumn('pl.expense_id', $expenses . '.id')
                ->where('pa.driver_id', $driverId);
        });
    }

    /**
     * Whether one of these matches is an older bill (entered before today):
     * the bill on screen would then be one more repeat of an earlier day.
     *
     * @param list<array{kind: string, expense: LimoExpense}> $matches
     */
    public static function repeatsAnEarlierDay(array $matches): bool
    {
        $today = Carbon::today();
        foreach ($matches as $match) {
            $created = $match['expense']->getAttribute('created_at');
            if ($created instanceof \DateTimeInterface && $created < $today) {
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
            self::DRIVER => __('This driver already has a bill with the same date and total.'),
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
