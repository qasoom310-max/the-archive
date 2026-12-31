<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A bill on a driver's cash shows the date of its expense (the owner's
 * report, 2026-12-31): a bill read as 2025 was corrected to 2026 in Expenses
 * and still stood under 2025 on the driver's statement.
 *
 * The bill on his cash kept its own copy of the date, taken when it was first
 * counted, and correcting the expense only carried the AMOUNT over. From this
 * change on the date follows too ({@see \Modules\Limousine\Models\LimoExpense}).
 * This puts right the ones corrected before it: every bill on a driver's cash
 * whose date differs from its expense takes the expense's date. No amount
 * changes, so nobody holds more or less; only the day a bill is listed under.
 *
 * Safe to run again: a bill already in step is not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_petty_lines') || ! Schema::hasTable('limo_expenses')
            || ! Schema::hasColumn('limo_petty_lines', 'expense_id')) {
            return;
        }

        DB::table('limo_petty_lines')->whereNotNull('expense_id')->orderBy('id')
            ->chunkById(500, static function ($lines): void {
                $dates = DB::table('limo_expenses')->whereIn('id', $lines->pluck('expense_id')->all())->pluck('date', 'id');
                foreach ($lines as $line) {
                    $stored = (string) ($dates[$line->expense_id] ?? '');
                    // Compared by the day; written as the expense stores it, so
                    // both columns keep the same form on every database.
                    if ($stored !== '' && substr($stored, 0, 10) !== substr((string) $line->date, 0, 10)) {
                        DB::table('limo_petty_lines')->where('id', $line->id)->update(['date' => $stored]);
                    }
                }
            });
    }

    public function down(): void
    {
        // The earlier dates were wrong copies; there is nothing to put back.
    }
};
