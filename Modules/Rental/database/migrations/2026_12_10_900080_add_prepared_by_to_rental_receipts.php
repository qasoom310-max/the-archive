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
 * order, the order's payment log wrote "Receipt <reference>" with the name
 * of whoever was signed in: that name is copied over. Every other older
 * receipt stays blank rather than guessed.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('rental_receipts') || Schema::hasColumn('rental_receipts', 'prepared_by')) {
            return;
        }

        Schema::table('rental_receipts', function (Blueprint $table): void {
            $table->string('prepared_by')->nullable()->after('notes');
            $table->index('prepared_by');
        });

        if (! Schema::hasTable('rental_order_payments')) {
            return;
        }

        $names = DB::table('rental_order_payments')
            ->where('kind', 'receipt')
            ->where('amount', '>', 0)
            ->whereNotNull('taken_by')
            ->where('taken_by', '!=', '')
            ->where('notes', 'like', 'Receipt %')
            ->orderBy('id')
            ->get(['notes', 'taken_by']);

        // The first entry per receipt is the one made when it was written;
        // later ones are edits.
        $byReference = [];
        foreach ($names as $row) {
            $reference = trim(substr((string) $row->notes, strlen('Receipt ')));
            if ($reference !== '' && ! isset($byReference[$reference])) {
                $byReference[$reference] = (string) $row->taken_by;
            }
        }

        foreach ($byReference as $reference => $name) {
            DB::table('rental_receipts')
                ->where('reference', $reference)
                ->whereNull('prepared_by')
                ->update(['prepared_by' => $name]);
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
