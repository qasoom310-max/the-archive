<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Who does this trip?" (the owner, 2026-12-19).
 *
 * The Assign box used to keep one cost in two optional boxes, and the other
 * company as free text. Now:
 *
 *   - `limo_outside_companies` is the ONE list the other company (or person)
 *     is picked from. `name_key` is the name with capitals, spaces and dots
 *     ignored, so one company cannot be on the list under two spellings.
 *   - `limo_legs.outside_company_id` links a trip to that list. The typed
 *     name stays in `outside_company`, which every older reader uses.
 *   - `outside_cost_answer` and `driver_pay_answer` say which of the three
 *     answers was given for "what we pay": `amount`, `not_agreed` (somebody
 *     is owed an amount not known yet) or `nothing` (zero, nobody is owed).
 *     NULL = never asked: a trip saved before this change. Old trips are not
 *     filled in.
 *   - `their_driver`: in another company's car, whether THEIR driver drives
 *     it (true), one of ours does (false), or nobody has said (NULL).
 *
 * The amounts themselves stay in `outside_cost` and `driver_payment`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_outside_companies')) {
            Schema::create('limo_outside_companies', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 150);
                $table->string('name_key', 150)->unique('limo_outside_co_key_unique');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('limo_legs')) {
            return;
        }

        Schema::table('limo_legs', function (Blueprint $table): void {
            if (! Schema::hasColumn('limo_legs', 'outside_company_id')) {
                // A logical reference, like driver_id and agent_id: no foreign key.
                $table->unsignedBigInteger('outside_company_id')->nullable()->index('limo_legs_outside_company_idx');
            }
            if (! Schema::hasColumn('limo_legs', 'outside_cost_answer')) {
                $table->string('outside_cost_answer', 12)->nullable();
            }
            if (! Schema::hasColumn('limo_legs', 'driver_pay_answer')) {
                $table->string('driver_pay_answer', 12)->nullable();
            }
            if (! Schema::hasColumn('limo_legs', 'their_driver')) {
                $table->boolean('their_driver')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('limo_legs')) {
            if (Schema::hasColumn('limo_legs', 'outside_company_id')) {
                // SQLite: an indexed column needs its index dropped first, in its own call.
                Schema::table('limo_legs', function (Blueprint $table): void {
                    $table->dropIndex('limo_legs_outside_company_idx');
                });
                Schema::table('limo_legs', function (Blueprint $table): void {
                    $table->dropColumn('outside_company_id');
                });
            }
            foreach (['outside_cost_answer', 'driver_pay_answer', 'their_driver'] as $column) {
                if (Schema::hasColumn('limo_legs', $column)) {
                    Schema::table('limo_legs', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        Schema::dropIfExists('limo_outside_companies');
    }
};
