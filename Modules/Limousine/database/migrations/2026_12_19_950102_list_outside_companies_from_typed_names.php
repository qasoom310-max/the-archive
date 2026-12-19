<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoOutsideCompany;

/**
 * Starts the list of other companies from the names already typed on trips.
 *
 * One entry per distinct name once capitals, spaces and dots are ignored (the
 * way the money-out check groups them), under the spelling used on the most
 * trips (the latest one when two are used equally). Names are not merged any
 * further than that.
 *
 * The trips themselves are NOT touched: their typed name, their amounts and
 * their (empty) answers stay exactly as they are. A trip is linked to the
 * list the next time it is saved in the Assign box.
 *
 * Safe to run again: a name already on the list is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_legs')
            || ! Schema::hasTable('limo_outside_companies')
            || ! Schema::hasColumn('limo_legs', 'outside_company')) {
            return;
        }

        // key => [spelling => [times used, last trip it was seen on]]
        $spellings = [];
        $typed = DB::table('limo_legs')
            ->whereNotNull('outside_company')
            ->where('outside_company', '!=', '')
            ->orderBy('id')
            ->get(['id', 'outside_company']);

        foreach ($typed as $row) {
            $name = mb_substr(trim((string) $row->outside_company), 0, LimoOutsideCompany::NAME_MAX);
            $key = LimoOutsideCompany::keyFor($name);
            if ($key === '') {
                continue;
            }
            $seen = $spellings[$key][$name] ?? [0, 0];
            $spellings[$key][$name] = [$seen[0] + 1, (int) $row->id];
        }

        if ($spellings === []) {
            return;
        }

        $onList = DB::table('limo_outside_companies')->pluck('name_key')
            ->map(static fn (mixed $key): string => (string) $key)->all();
        $now = Carbon::now();

        foreach ($spellings as $key => $names) {
            $key = (string) $key;
            if (in_array($key, $onList, true)) {
                continue;
            }

            // The spelling on the most trips; the most recent one on a tie.
            uasort($names, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

            DB::table('limo_outside_companies')->insertOrIgnore([
                'name' => (string) array_key_first($names),
                'name_key' => $key,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // The list is dropped with its table (the migration before this one).
    }
};
