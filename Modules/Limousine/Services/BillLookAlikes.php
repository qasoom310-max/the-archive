<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Illuminate\Support\Carbon;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoPettyCategory;
use Modules\Limousine\Models\LimoPettyLine;

/**
 * Bills already entered that a TYPED bill may be a second copy of. A scanned
 * bill is checked by {@see ScannedBillDuplicates}; this is the same question
 * for the two places a bill is typed by hand: on a cash given, and in Expenses.
 *
 * It only ever asks or hints: two real bills can share a driver, a day and an
 * amount, so a person decides with the two papers in hand. The purpose of each
 * bill is said beside it, because that is what tells two real bills apart.
 *
 * @phpstan-type LookAlike array{key: string, reference: string, url: string, date: string, purpose: string, same_purpose: bool, details: string, amount: float, cash: string, reason: string}
 */
final class BillLookAlikes
{
    public function __construct(private readonly ScannedBillDuplicates $duplicates)
    {
    }

    /**
     * This driver's bills with the same date and amount, on any cash he was
     * given or in Expenses. A bill on his cash and the expense behind it are
     * one bill, listed once.
     *
     * @param string $date     as yyyy-mm-dd
     * @param string $category the name in the owner's petty cash list
     *
     * @return list<LookAlike>
     */
    public function forDriver(int $driverId, string $date, float $amount, string $category): array
    {
        if ($amount <= 0.0) {
            return [];
        }

        $lines = LimoPettyLine::query()
            ->whereHas('advance', static fn ($cash) => $cash->where('driver_id', $driverId))
            ->whereDate('date', $date)
            ->whereBetween('amount', [$amount - 0.0005, $amount + 0.0005])
            ->with(['advance', 'expense'])
            ->orderBy('id')->get();

        $found = [];
        $listed = [];
        foreach ($lines as $line) {
            $found[] = self::row($line->expense, $line, $category);
            if ($line->expense_id !== null) {
                $listed[$line->expense_id] = true;
            }
        }

        foreach ($this->duplicates->find(null, '', '', $date, $amount, null, $driverId) as $match) {
            $expense = $match['expense'];
            if (isset($listed[$expense->id])) {
                continue;
            }
            // On his cash under figures of its own (a closing locked them): still say which cash.
            $line = LimoPettyLine::query()->where('expense_id', $expense->id)->with('advance')->first();
            $found[] = self::row($expense, $line, $category);
        }

        return $found;
    }

    /**
     * Other expenses this saved one may be a second entry of, strongest first.
     *
     * A pair somebody already answered "they are two different bills" for is
     * not raised again. Commission is left out: paying one person the same
     * amount twice in a day is ordinary, and those expenses belong to the
     * Commissions page, never deleted as a repeat.
     *
     * @return list<LookAlike>
     */
    public function forExpense(LimoExpense $expense): array
    {
        if ($expense->date === null || $expense->category === LimoExpense::CATEGORY_COMMISSION) {
            return [];
        }

        $matches = $this->duplicates->find(
            null,
            (string) ($expense->payee ?? ''),
            (string) ($expense->getAttribute('bill_no') ?? ''),
            $expense->date->toDateString(),
            (float) $expense->amount,
            (int) $expense->id,
            $expense->driver_id,
        );
        if ($matches === []) {
            return [];
        }

        $different = [];
        if (PettyDoubleBills::marks()) {
            $ids = [(int) $expense->id, ...array_map(static fn (array $m): int => (int) $m['expense']->id, $matches)];
            foreach (LimoPettyLine::query()->whereIn('expense_id', $ids)->whereNotNull('not_double_at')->pluck('expense_id') as $id) {
                $different[(int) $id] = true;
            }
        }
        if (isset($different[(int) $expense->id])) {
            return [];
        }

        $found = [];
        foreach ($matches as $match) {
            $other = $match['expense'];
            if (isset($different[(int) $other->id]) || $other->category === LimoExpense::CATEGORY_COMMISSION) {
                continue;
            }
            $found[] = [
                'same_purpose' => $other->category === $expense->category,
                'cash' => '',
                'reason' => match ($match['kind']) {
                    ScannedBillDuplicates::NUMBER => __('Same bill number'),
                    ScannedBillDuplicates::DRIVER => __('Same driver, date and amount'),
                    default => __('Same supplier, date and amount'),
                },
            ] + self::row($other, null, '');
        }

        return $found;
    }

    /** What an expense was for, in the words of the Expenses list. */
    public static function purpose(LimoExpense $expense): string
    {
        $labels = self::slotLabels();

        return __($labels[$expense->category] ?? 'Other');
    }

    /**
     * @return LookAlike
     */
    private static function row(?LimoExpense $expense, ?LimoPettyLine $line, string $category): array
    {
        // Expenses keeps a fixed list of purposes and the cash keeps the owner's
        // own names. "Other" says nothing, so then the name on the cash is used.
        $byName = $line !== null && ($expense === null || $expense->category === 'other');
        if ($byName) {
            $slot = self::slot($line->category);
            $same = $line->category === $category || ($slot !== 'other' && $slot === self::slot($category));
            $purpose = in_array($line->category, self::slotLabels(), true) ? __($line->category) : $line->category;
        } else {
            $same = $expense !== null && $expense->category === self::slot($category);
            $purpose = $expense !== null ? self::purpose($expense) : '';
        }

        $date = $line->date ?? $expense?->date;

        return [
            'key' => $expense !== null ? 'e' . $expense->id : 'l' . (string) $line?->id,
            'reference' => (string) ($expense->reference ?? ''),
            'url' => $expense !== null ? url('/app/limousine/expense/' . $expense->id) : '',
            'date' => $date instanceof Carbon ? $date->format('j-M-Y') : '',
            'purpose' => $purpose,
            'same_purpose' => $same,
            'details' => (string) ($expense->payee ?? $line->description ?? ''),
            'amount' => (float) ($line->amount ?? $expense->amount ?? 0),
            'cash' => $line !== null ? (string) ($line->advance->reference ?? '') : __('Not on a cash yet'),
            'reason' => '',
        ];
    }

    /** The purpose in Expenses that a name in the petty cash list stands for. */
    private static function slot(string $name): string
    {
        $slot = LimoPettyCategory::expenseSlotFor($name);
        if ($slot !== 'other') {
            return $slot;
        }

        // A purpose with no row in the owner's list is filed under its label.
        $byLabel = array_search($name, self::slotLabels(), true);

        return is_string($byLabel) ? $byLabel : 'other';
    }

    /**
     * @return array<string, string>
     */
    private static function slotLabels(): array
    {
        return array_column(LimoExpense::categoryOptions(), 'label', 'value');
    }
}
