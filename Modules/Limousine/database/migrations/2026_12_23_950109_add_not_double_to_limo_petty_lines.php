<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a person decided on a bill the driver's page listed as entered twice.
 *
 * not_double_at / not_double_by: "they are two different bills", so it is not
 * listed again as a second entry of an older one.
 *
 * double_removed_on: on the bill that STAYED, the day its deleted second entry
 * had been entered. A pile entered again is known by how much of that day
 * repeated older bills; without this the proof would shrink with every delete
 * and the rest of the pile would stop being recognised half way through.
 *
 * All three are empty on every other bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_petty_lines') || Schema::hasColumn('limo_petty_lines', 'not_double_at')) {
            return;
        }

        Schema::table('limo_petty_lines', function (Blueprint $table): void {
            $table->timestamp('not_double_at')->nullable();
            $table->string('not_double_by')->nullable();
            $table->date('double_removed_on')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_petty_lines', 'not_double_at')) {
            Schema::table('limo_petty_lines', function (Blueprint $table): void {
                $table->dropColumn(['not_double_at', 'not_double_by', 'double_removed_on']);
            });
        }
    }
};
