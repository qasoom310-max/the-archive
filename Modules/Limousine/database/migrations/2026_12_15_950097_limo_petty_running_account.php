<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Petty cash becomes one running account per driver (the owner, 2026-12-15):
 * what he holds is all the cash given to him, less his bills, less cash he
 * handed back, less what the owner decided not to collect.
 *
 * Nothing already recorded is changed or removed. Added only:
 *  - cash returned and "not collected" (limo_petty_moves),
 *  - a closing per driver: the dated figure both sides agreed (limo_petty_closings),
 *  - how much each driver may hold (limo_petty_limits),
 *  - a lock on each bill (locked_at) and which closing it fell in,
 *  - "not from his cash" remembered on the expense.
 * A petty cash imported as already cleared has a receipts total but no bills
 * listed: one bill for that total is written, so his account adds up from the
 * bills alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_petty_moves')) {
            Schema::create('limo_petty_moves', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('driver_id')->index();
                // returned (cash back in the office) · written_off (not collected, the owner)
                $table->string('kind', 20);
                $table->date('date');
                $table->decimal('amount', 12, 3);
                $table->string('by')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('closing_id')->nullable()->index();
                $table->timestamp('voided_at')->nullable();
                $table->string('voided_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('limo_petty_closings')) {
            Schema::create('limo_petty_closings', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('driver_id')->index();
                $table->timestamp('closed_at');
                $table->string('closed_by')->nullable();
                // What the driver held before this period, the period's
                // movements, and what he carries into the next one (below
                // zero: we owe him).
                $table->decimal('opening', 12, 3)->default(0);
                $table->decimal('given', 12, 3)->default(0);
                $table->decimal('bills', 12, 3)->default(0);
                $table->decimal('returned', 12, 3)->default(0);
                $table->decimal('written_off', 12, 3)->default(0);
                $table->decimal('carried', 12, 3)->default(0);
                $table->text('notes')->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reversed_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('limo_petty_limits')) {
            Schema::create('limo_petty_limits', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('driver_id')->unique();
                $table->decimal('amount', 12, 3);
                $table->string('set_by')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('limo_petty_lines') && ! Schema::hasColumn('limo_petty_lines', 'locked_at')) {
            Schema::table('limo_petty_lines', function (Blueprint $table): void {
                $table->timestamp('locked_at')->nullable();
                $table->unsignedBigInteger('closing_id')->nullable()->index();
            });

            // Bills on a petty cash already cleared were locked by clearing it.
            DB::table('limo_petty_lines')
                ->whereIn('advance_id', DB::table('limo_petty_advances')->where('status', 'cleared')->select('id'))
                ->update(['locked_at' => now()]);
        }

        if (Schema::hasTable('limo_petty_advances') && ! Schema::hasColumn('limo_petty_advances', 'closing_id')) {
            Schema::table('limo_petty_advances', function (Blueprint $table): void {
                $table->unsignedBigInteger('closing_id')->nullable()->index();
            });
        }

        if (Schema::hasTable('limo_expenses') && ! Schema::hasColumn('limo_expenses', 'petty_excluded_at')) {
            Schema::table('limo_expenses', function (Blueprint $table): void {
                $table->timestamp('petty_excluded_at')->nullable();
                $table->string('petty_excluded_by')->nullable();
            });
        }

        // Cleared with a receipts total but fewer bills listed (imported):
        // one bill for the difference. Running it twice adds nothing, because
        // the bills then add up to the total.
        if (Schema::hasTable('limo_petty_advances') && Schema::hasColumn('limo_petty_lines', 'locked_at')) {
            $cleared = DB::table('limo_petty_advances')->where('status', 'cleared')->where('receipts_total', '>', 0)
                ->get(['id', 'date', 'settled_at', 'receipts_total']);
            foreach ($cleared as $advance) {
                $listed = (float) DB::table('limo_petty_lines')->where('advance_id', $advance->id)->sum('amount');
                $gap = round((float) $advance->receipts_total - $listed, 3);
                if ($gap > 0.0005) {
                    DB::table('limo_petty_lines')->insert([
                        'advance_id' => $advance->id,
                        'date' => substr((string) ($advance->settled_at ?? $advance->date), 0, 10),
                        'category' => 'Other',
                        'description' => 'Receipts total from before (bills not listed)',
                        'amount' => $gap,
                        'locked_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Additive only; the tables hold money records and are kept.
    }
};
