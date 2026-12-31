<?php

declare(strict_types=1);

use App\Erp\Activity\ActivityLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bills deleted in Expenses before the rule "deleted in Expenses = off the
 * driver's cash too" (the owner's rule, 2026-12-31) are taken off the cash
 * they were left on.
 *
 * Until that day a bill deleted in Expenses stayed on the driver's cash
 * without its number: still counted against him, no longer findable in
 * Expenses, and written back as a new expense at his next closing. Such a
 * bill is told apart from one typed by hand by its description, which the
 * system ended with the expense number when it put the bill on his cash.
 *
 * Only a bill that is still open (not inside a closing) and whose expense
 * number is no longer in Expenses is removed. Each one is written to the
 * activity log. A bill typed by hand is never touched.
 *
 * Safe to run again: once removed there is nothing left to find.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['limo_petty_lines', 'limo_petty_advances', 'limo_expenses'] as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }
        if (! Schema::hasColumn('limo_petty_lines', 'expense_id') || ! Schema::hasColumn('limo_petty_lines', 'locked_at')) {
            return;
        }

        // Every form an expense number has had here. Written out, so this
        // one-time step does not change if the numbering ever does.
        $prefixes = ['RF/L/EXP', 'Rf/Exp', 'EXP/'];
        $drivers = Schema::hasTable('rental_drivers') ? 'rental_drivers' : (Schema::hasTable('limo_drivers') ? 'limo_drivers' : null);

        $lines = DB::table('limo_petty_lines')->whereNull('expense_id')->whereNull('locked_at')
            ->whereNotNull('description')->orderBy('id')->get();

        foreach ($lines as $line) {
            $reference = self::expenseNumber((string) $line->description, $prefixes);
            if ($reference === null || DB::table('limo_expenses')->where('reference', $reference)->exists()) {
                continue;
            }

            $advance = DB::table('limo_petty_advances')->where('id', $line->advance_id)->first();
            $driver = $advance !== null && $drivers !== null
                ? (string) (DB::table($drivers)->where('id', $advance->driver_id)->value('name') ?? '—')
                : '—';
            $what = sprintf('%s · %s · %s · %s · %s', (string) ($advance->reference ?? '—'), $driver,
                substr((string) $line->date, 0, 10), trim((string) $line->category . ' ' . (string) $line->description),
                number_format((float) $line->amount, 3, '.', ''));

            DB::table('limo_petty_lines')->where('id', $line->id)->delete();
            app(ActivityLogger::class)->log('petty_bill_removed', $what, 'Deleted in Expenses: taken off his cash too');
        }
    }

    public function down(): void
    {
        // The expenses were deleted by a person; there is nothing to put back.
    }

    /**
     * The expense number a bill's description ends with ("shop · NUMBER"),
     * or null when it does not end with one: a bill typed by hand.
     *
     * @param  list<string>  $prefixes
     */
    private static function expenseNumber(string $description, array $prefixes): ?string
    {
        $parts = explode(' · ', $description);
        $last = trim((string) end($parts));
        foreach ($prefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($last, $prefix) && ctype_digit(substr($last, strlen($prefix)))) {
                return $last;
            }
        }

        return null;
    }
};
