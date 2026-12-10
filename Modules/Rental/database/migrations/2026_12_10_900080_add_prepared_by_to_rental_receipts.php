<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who entered each rental receipt (Accounts, 2026-12-10: "who added this
 * payment"). A NAME snapshot, as on limousine receipts, so a renamed or
 * removed account still reads as it did.
 *
 * Older receipts never recorded it. Where a receipt moved money onto its
 * order as it was saved, the order's payment log wrote "Receipt <reference>"
 * with the name of whoever was signed in, within moments of the receipt:
 * that name is copied over. Every other older
 * receipt stays blank rather than guessed.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('rental_receipts')) {
            return;
        }

        // The column on its own, so a backfill that fails part-way is simply
        // run again next time (it only ever fills blanks).
        if (! Schema::hasColumn('rental_receipts', 'prepared_by')) {
            Schema::table('rental_receipts', function (Blueprint $table): void {
                $table->string('prepared_by')->nullable()->after('notes');
                $table->index('prepared_by');
            });
        }

        if (! Schema::hasTable('rental_order_payments')) {
            return;
        }

        $logged = DB::table('rental_order_payments')
            ->where('kind', 'receipt')
            ->where('amount', '>', 0)
            ->whereNotNull('taken_by')
            ->where('taken_by', '!=', '')
            ->where('notes', 'like', 'Receipt %')
            ->orderBy('id')
            ->get(['notes', 'taken_by', 'created_at']);

        /** @var array<string, list<array{name: string, at: int}>> $byReference */
        $byReference = [];
        foreach ($logged as $row) {
            $reference = trim(substr((string) $row->notes, strlen('Receipt ')));
            $at = strtotime((string) $row->created_at);
            if ($reference !== '' && $at !== false) {
                $byReference[$reference][] = ['name' => (string) $row->taken_by, 'at' => $at];
            }
        }
        if ($byReference === []) {
            return;
        }

        $receipts = DB::table('rental_receipts')
            ->whereNull('prepared_by')
            ->whereIn('reference', array_map('strval', array_keys($byReference)))
            ->get(['id', 'reference', 'created_at']);

        foreach ($receipts as $receipt) {
            $made = strtotime((string) $receipt->created_at);
            if ($made === false) {
                continue;
            }

            // Only an entry written as the receipt was saved names who made it.
            // A receipt that moved no money when it was written logged nothing
            // then; a later entry is whoever EDITED it, so it stays blank.
            foreach ($byReference[(string) $receipt->reference] as $entry) {
                if (abs($entry['at'] - $made) <= 120) {
                    DB::table('rental_receipts')->where('id', $receipt->id)->update(['prepared_by' => $entry['name']]);
                    break;
                }
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('rental_receipts', 'prepared_by')) {
            return;
        }

        Schema::table('rental_receipts', function (Blueprint $table): void {
            $table->dropIndex(['prepared_by']);
            $table->dropColumn('prepared_by');
        });
    }
};
