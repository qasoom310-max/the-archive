<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Activity\ActivityLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoPettyLine;
use RuntimeException;

/**
 * Bills counted twice on a driver's cash: the same paper entered in two
 * sittings (a whole pile scanned again weeks later). The one place that
 * decides it, for the driver's page and for the correction command.
 *
 * SURE: the same amount and bill date as an older bill of his, entered on
 * another day, AND that day was a sitting that mostly repeated older bills
 * (two or more, and at least half of what was entered for him that day).
 * Two real bills can share an amount and a date; a pile entered again cannot
 * be told from its first entry any other way, so the sitting is the proof.
 * The very same photo saved twice for the same amount is sure on its own.
 *
 * LOOK: a person must look. The same amount and date outside such a sitting;
 * the same bill number, or the same date with a few fils more or less (one
 * bill read twice); and, only inside such a sitting, the same amount under
 * another date, or a bill whose older copy is in Expenses but not on his
 * cash. Those last two show only while the sitting still holds its repeats:
 * decide them together with the sure ones.
 *
 * The older copy is kept, the newer one is the extra. An older bill answers
 * for ONE newer bill only: of three copies the third shows after the second
 * is gone, and a real second bill is never swept away with a repeat.
 *
 * Only bills saved as an expense are compared (a bill typed on the petty cash
 * page has no entry day of its own to tell a second sitting by).
 *
 * A bill a person answered "they are two different bills" for is never
 * listed again as the second entry of an older one.
 *
 * Deleting a second entry through here writes its entry day on the bill that
 * stayed, and that still counts as a repeat of that day: so the rest of a
 * pile stays recognised while it is being cleared, one bill at a time.
 *
 * @phpstan-type Bill array{line_id: int|null, expense_id: int, reference: string, date: string, amount: float, entered: string, day: string, payee: string, category: string, cash: string, number: string, hash: string, locked: bool, cleared: bool, removed_day: string}
 * @phpstan-type Pair array{kind: string, why: string, keep: Bill, extra: Bill, blocked: string|null}
 */
final class PettyDoubleBills
{
    public const SURE = 'sure';

    public const LOOK = 'look';

    public const WHY_PHOTO = 'photo';

    public const WHY_FIGURES = 'figures';

    public const WHY_NUMBER = 'number';

    public const WHY_AMOUNT = 'amount';

    public const WHY_DATE = 'date';

    public const WHY_OFF_CASH = 'off_cash';

    public const BLOCKED_LOCKED = 'locked';

    public const BLOCKED_COMMISSION = 'commission';

    /** A day's entries are "entered again" from this many repeats, when they are also half of that day or more. */
    private const SITTING_MIN = 2;

    /** How far two readings of one amount may be apart. */
    private const NEAR_AMOUNT = 0.2;

    /** The tables this reads are there (the migrations have run in this database). */
    public static function ready(): bool
    {
        return Schema::hasTable('limo_petty_lines') && Schema::hasColumn('limo_petty_lines', 'expense_id')
            && Schema::hasColumn('limo_petty_lines', 'locked_at') && Schema::hasTable('limo_expenses');
    }

    /**
     * Every driver with two or more saved bills on his cash, by id.
     *
     * @return list<int>
     */
    public function drivers(): array
    {
        if (! self::ready()) {
            return [];
        }

        $ids = DB::table('limo_petty_lines as l')
            ->join('limo_petty_advances as a', 'a.id', '=', 'l.advance_id')
            ->whereNotNull('l.expense_id')
            ->groupBy('a.driver_id')
            ->havingRaw('count(*) > 1')
            ->orderBy('a.driver_id')
            ->pluck('a.driver_id');

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $ids->all()));
    }

    /**
     * The pairs for one driver: sure ones first, each group in the order the
     * extra copies were entered.
     *
     * @return list<Pair>
     */
    public function forDriver(int $driverId): array
    {
        if (! self::ready()) {
            return [];
        }

        $bills = $this->onHisCash($driverId);
        $count = count($bills);
        if ($count < 2) {
            return [];
        }

        /** @var array<int, true> $used positions in $bills already in a pair */
        $used = [];
        /** @var list<array{0: int, 1: int, 2: string}> $same older position, newer position, why */
        $same = [];
        for ($j = 1; $j < $count; $j++) {
            if ($bills[$j]['cleared']) {
                continue;
            }
            for ($i = 0; $i < $j; $i++) {
                if (isset($used[$i])) {
                    continue;
                }
                $why = self::sameBill($bills[$i], $bills[$j]);
                if ($why !== null) {
                    $used[$i] = $used[$j] = true;
                    $same[] = [$i, $j, $why];

                    break;
                }
            }
        }

        // Which days were a pile entered again.
        /** @var array<string, int> $perDay */
        $perDay = [];
        /** @var array<string, int> $repeats */
        $repeats = [];
        foreach ($bills as $bill) {
            $perDay[$bill['day']] = ($perDay[$bill['day']] ?? 0) + 1;
            // A second entry of this bill was deleted: it was a repeat of the day it had been entered.
            if ($bill['removed_day'] !== '') {
                $perDay[$bill['removed_day']] = ($perDay[$bill['removed_day']] ?? 0) + 1;
                $repeats[$bill['removed_day']] = ($repeats[$bill['removed_day']] ?? 0) + 1;
            }
        }
        foreach ($same as [, $j]) {
            $repeats[$bills[$j]['day']] = ($repeats[$bills[$j]['day']] ?? 0) + 1;
        }
        $again = static fn (string $day): bool => ($repeats[$day] ?? 0) >= self::SITTING_MIN
            && ($repeats[$day] ?? 0) * 2 >= ($perDay[$day] ?? 0);

        $commission = $this->commissionExpenses(array_map(static fn (array $b): int => $b['expense_id'], $bills));
        $pair = static function (string $kind, string $why, array $keep, array $extra) use ($commission): array {
            $blocked = $extra['locked'] ? self::BLOCKED_LOCKED : (isset($commission[$extra['expense_id']]) ? self::BLOCKED_COMMISSION : null);

            return ['kind' => $kind, 'why' => $why, 'keep' => $keep, 'extra' => $extra, 'blocked' => $blocked];
        };

        /** @var list<Pair> $sure */
        $sure = [];
        /** @var list<Pair> $look */
        $look = [];
        foreach ($same as [$i, $j, $why]) {
            if ($why === self::WHY_PHOTO || $again($bills[$j]['day'])) {
                $sure[] = $pair(self::SURE, $why, $bills[$i], $bills[$j]);
            } else {
                $look[] = $pair(self::LOOK, $why, $bills[$i], $bills[$j]);
            }
        }

        // Read a little differently (the same bill number, or the same date with a few
        // fils more): listed wherever it happens. The same amount under another date is
        // every second fuel bill, so that only counts inside a sitting entered again.
        for ($j = 1; $j < $count; $j++) {
            if (isset($used[$j]) || $bills[$j]['cleared']) {
                continue;
            }
            $best = null;
            $bestWhy = null;
            $bestRank = 99;
            for ($i = 0; $i < $j; $i++) {
                if (isset($used[$i]) || $bills[$i]['day'] === $bills[$j]['day']) {
                    continue;
                }
                $why = self::nearlySame($bills[$i], $bills[$j]);
                $rank = match ($why) {
                    self::WHY_NUMBER => 0,
                    self::WHY_AMOUNT => 1,
                    self::WHY_DATE => $again($bills[$j]['day']) ? 2 : 99,
                    default => 99,
                };
                if ($rank < $bestRank) {
                    [$best, $bestWhy, $bestRank] = [$i, $why, $rank];
                }
            }
            if ($best !== null && $bestWhy !== null) {
                $used[$best] = $used[$j] = true;
                $look[] = $pair(self::LOOK, $bestWhy, $bills[$best], $bills[$j]);
            }
        }

        // Still left in such a sitting: the older copy may be in Expenses without being on his cash.
        $left = [];
        for ($j = 0; $j < $count; $j++) {
            if (! isset($used[$j]) && ! $bills[$j]['cleared'] && $again($bills[$j]['day'])) {
                $left[] = $j;
            }
        }
        if ($left !== []) {
            $off = $this->notOnHisCash($driverId);
            /** @var array<int, true> $taken */
            $taken = [];
            foreach ($left as $j) {
                foreach ($off as $k => $older) {
                    if (isset($taken[$k]) || $older['day'] >= $bills[$j]['day']) {
                        continue;
                    }
                    if (self::sameAmount($older, $bills[$j]) && $older['date'] !== '' && $older['date'] === $bills[$j]['date']) {
                        $taken[$k] = true;
                        $look[] = $pair(self::LOOK, self::WHY_OFF_CASH, $older, $bills[$j]);

                        break;
                    }
                }
            }
        }

        return [...$sure, ...$look];
    }

    /**
     * Delete the extra copy of one pair, from his cash and from Expenses,
     * through the same call as the page's "Delete the bill". The pair is
     * looked up again here, so a line that is no longer an extra copy (or
     * never was one) is refused.
     *
     * @return string|null null when it is deleted; otherwise why not
     */
    public function removeExtra(int $driverId, int $extraLineId, string $byName): ?string
    {
        foreach ($this->forDriver($driverId) as $pair) {
            if ($pair['extra']['line_id'] !== $extraLineId) {
                continue;
            }
            if ($pair['why'] === self::WHY_OFF_CASH) {
                return __('Its older copy is not on his cash: decide on the two bills themselves.');
            }
            if ($pair['blocked'] !== null) {
                return self::blockedReason($pair['blocked']);
            }
            return $this->deletePair($pair, $byName) ? null : __('This bill could not be deleted.');
        }

        return __('This bill is no longer listed as entered twice.');
    }

    /**
     * Delete the second entry of every sure pair of one driver, all of them
     * or none. A bill a closing locked is left out.
     *
     * @return int how many were deleted
     */
    public function removeSure(int $driverId, string $byName): int
    {
        $pairs = array_values(array_filter($this->forDriver($driverId),
            static fn (array $p): bool => $p['kind'] === self::SURE && $p['blocked'] === null && $p['extra']['line_id'] !== null));
        if ($pairs === []) {
            return 0;
        }

        return (int) DB::transaction(function () use ($pairs, $byName): int {
            foreach ($pairs as $pair) {
                if (! $this->deletePair($pair, $byName)) {
                    // Half a correction is a second mistake: undo all of it.
                    throw new RuntimeException('Bill ' . $pair['extra']['reference'] . ' could not be deleted.');
                }
            }

            return count($pairs);
        });
    }

    /**
     * Delete the second entry of this pair from his cash and from Expenses
     * (the page's own "Delete the bill"), and write on the bill that stays
     * which day the deleted one had been entered. The caller has checked the
     * pair may be deleted.
     *
     * @param  Pair  $pair
     */
    public function deletePair(array $pair, string $byName): bool
    {
        $line = $pair['extra']['line_id'] !== null ? LimoPettyLine::query()->find($pair['extra']['line_id']) : null;
        if (! $line instanceof LimoPettyLine || (int) $line->expense_id !== $pair['extra']['expense_id']
            || ! app(PettyCash::class)->removeBill($line, $byName, true)) {
            return false;
        }
        if ($pair['keep']['line_id'] !== null && $pair['extra']['day'] !== '' && self::marks()) {
            LimoPettyLine::query()->whereKey($pair['keep']['line_id'])->update(['double_removed_on' => $pair['extra']['day']]);
        }

        return true;
    }

    /**
     * A person says the two are different bills: the newer one is not listed
     * again as a second entry.
     *
     * @return string|null null when it is recorded; otherwise why not
     */
    public function notDouble(int $driverId, int $extraLineId, string $byName): ?string
    {
        if (! self::marks()) {
            return __('This cannot be recorded yet. Try again in a few minutes.');
        }
        foreach ($this->forDriver($driverId) as $pair) {
            if ($pair['extra']['line_id'] !== $extraLineId) {
                continue;
            }
            LimoPettyLine::query()->whereKey($extraLineId)->update(['not_double_at' => Carbon::now(), 'not_double_by' => mb_substr($byName, 0, 190)]);
            app(ActivityLogger::class)->log('petty_bill_not_double', $pair['extra']['reference'],
                sprintf('Listed as a second entry of %s: answered "they are two different bills".', $pair['keep']['reference']));

            return null;
        }

        return __('This bill is no longer listed as entered twice.');
    }

    /** The "two different bills" answer can be kept (the migration has run in this database). */
    public static function marks(): bool
    {
        return Schema::hasColumn('limo_petty_lines', 'not_double_at');
    }

    /** Why two bills are listed together, in the words the office reads. */
    public static function reason(string $why): string
    {
        return match ($why) {
            self::WHY_PHOTO => __('The very same photo, saved twice.'),
            self::WHY_FIGURES => __('Same amount and bill date, entered on two different days.'),
            self::WHY_NUMBER => __('Same bill number.'),
            self::WHY_AMOUNT => __('Same bill date, the amount read a little differently.'),
            self::WHY_DATE => __('Same amount, the date read differently.'),
            default => __('The older copy is in Expenses but not on his cash.'),
        };
    }

    /** Why an extra copy cannot be deleted from here. */
    public static function blockedReason(string $blocked): string
    {
        return $blocked === self::BLOCKED_LOCKED
            ? __('A closing has locked this bill.')
            : __('A commission was paid through this expense.');
    }

    /**
     * @param  Bill  $a
     * @param  Bill  $b
     */
    private static function sameAmount(array $a, array $b): bool
    {
        return abs($a['amount'] - $b['amount']) < 0.0005;
    }

    /**
     * The same bill beyond doubt in its figures: null when it is not.
     *
     * @param  Bill  $older
     * @param  Bill  $newer
     */
    private static function sameBill(array $older, array $newer): ?string
    {
        if (! self::sameAmount($older, $newer)) {
            return null;
        }
        if ($older['hash'] !== '' && $older['hash'] === $newer['hash']) {
            return self::WHY_PHOTO;
        }

        return $older['date'] !== '' && $older['date'] === $newer['date'] && $older['day'] !== $newer['day']
            ? self::WHY_FIGURES
            : null;
    }

    /**
     * Two entries that may be one bill read twice: null when nothing says so.
     *
     * @param  Bill  $older
     * @param  Bill  $newer
     */
    private static function nearlySame(array $older, array $newer): ?string
    {
        if ($older['number'] !== '' && $older['number'] === $newer['number']) {
            return self::WHY_NUMBER;
        }
        $sameDate = $older['date'] !== '' && $older['date'] === $newer['date'];
        if ($sameDate && $older['category'] === $newer['category'] && abs($older['amount'] - $newer['amount']) <= self::NEAR_AMOUNT) {
            return self::WHY_AMOUNT;
        }

        // A small round amount on another date is every second fuel bill: not a sign.
        return ! $sameDate && $older['amount'] >= 1.0 && self::sameAmount($older, $newer) ? self::WHY_DATE : null;
    }

    /**
     * His saved bills that count on his cash, in the order they were entered.
     *
     * @return list<Bill>
     */
    private function onHisCash(int $driverId): array
    {
        $rows = DB::table('limo_petty_lines as l')
            ->join('limo_petty_advances as a', 'a.id', '=', 'l.advance_id')
            ->join('limo_expenses as e', 'e.id', '=', 'l.expense_id')
            ->where('a.driver_id', $driverId)
            ->orderBy('e.created_at')->orderBy('l.id')
            // On his cash the line's own date, amount and category count: they are what his account adds up.
            ->get(['l.id as line_id', 'l.date as bill_date', 'l.amount as bill_amount', 'l.category as bill_category', 'l.locked_at as line_locked',
                'a.reference as cash', ...(self::marks() ? ['l.not_double_at as line_cleared', 'l.double_removed_on as line_removed_day'] : []),
                ...self::expenseColumns()]);

        $bills = [];
        foreach ($rows as $row) {
            $bills[] = self::bill((array) $row, true);
        }

        return $bills;
    }

    /**
     * His saved bills that are in Expenses without being on anybody's cash, oldest entry first.
     *
     * @return list<Bill>
     */
    private function notOnHisCash(int $driverId): array
    {
        if (! Schema::hasColumn('limo_expenses', 'driver_id')) {
            return [];
        }

        $rows = DB::table('limo_expenses as e')
            ->where('e.driver_id', $driverId)
            ->whereNotIn('e.id', DB::table('limo_petty_lines')->whereNotNull('expense_id')->select('expense_id'))
            ->orderBy('e.created_at')->orderBy('e.id')
            ->get(['e.date as bill_date', 'e.amount as bill_amount', 'e.category as bill_category', ...self::expenseColumns()]);

        $bills = [];
        foreach ($rows as $row) {
            $bills[] = self::bill((array) $row, false);
        }

        return $bills;
    }

    /**
     * What is read from the expense itself. The bill number and the photo's
     * fingerprint came later than the table: an older database has neither.
     *
     * @return list<string>
     */
    private static function expenseColumns(): array
    {
        $columns = ['e.id as expense_id', 'e.reference as expense_reference', 'e.payee as expense_payee', 'e.created_at as entered_at'];
        if (ScannedBillDuplicates::ready()) {
            $columns[] = 'e.bill_no_key as bill_number';
            $columns[] = 'e.bill_hash as photo_hash';
        }

        return $columns;
    }

    /**
     * One row as the figures compared.
     *
     * @param  array<string, mixed>  $row
     * @return Bill
     */
    private static function bill(array $row, bool $onCash): array
    {
        $text = static fn (string $key): string => is_scalar($row[$key] ?? null) ? trim((string) $row[$key]) : '';
        $entered = $text('entered_at');

        return [
            'line_id' => $onCash ? (int) $text('line_id') : null,
            'expense_id' => (int) $text('expense_id'),
            'reference' => $text('expense_reference'),
            'date' => substr($text('bill_date'), 0, 10),
            'amount' => round((float) $text('bill_amount'), 3),
            'entered' => substr($entered, 0, 16),
            'day' => substr($entered, 0, 10),
            'payee' => $text('expense_payee'),
            'category' => $text('bill_category'),
            'cash' => $onCash ? $text('cash') : '',
            'number' => $text('bill_number'),
            'hash' => $text('photo_hash'),
            'locked' => $onCash && $text('line_locked') !== '',
            'cleared' => $onCash && $text('line_cleared') !== '',
            'removed_day' => $onCash ? substr($text('line_removed_day'), 0, 10) : '',
        ];
    }

    /**
     * Which of these expenses a commission was paid through: never a driver's
     * paper bill, so never deleted as a repeat.
     *
     * @param  list<int>  $expenseIds
     * @return array<int, true>
     */
    private function commissionExpenses(array $expenseIds): array
    {
        $found = [];
        foreach ([['limo_payouts', 'expense_id'], ['limo_legs', 'agent_expense_id']] as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            foreach (array_chunk($expenseIds, 400) as $chunk) {
                foreach (DB::table($table)->whereIn($column, $chunk)->pluck($column) as $id) {
                    $found[(int) $id] = true;
                }
            }
        }

        return $found;
    }
}
