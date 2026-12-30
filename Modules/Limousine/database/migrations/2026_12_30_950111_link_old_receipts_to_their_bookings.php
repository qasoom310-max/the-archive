<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Services\LegacyReceiptLinks;

/**
 * Old receipts written on the Receipts screen went on their invoice only. Link
 * each one whose invoice belongs to a booking to that booking, once, in every
 * database (the owner, 2026-12-30). What each booking shows as received does
 * not change; see {@see LegacyReceiptLinks}.
 *
 * Nothing to undo: down() leaves the links, which are correct.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['limo_receipts', 'limo_invoices', 'limo_bookings'] as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }

        $done = app(LegacyReceiptLinks::class)->link();

        Log::info('Linked old limousine receipts to their bookings', $done);
    }

    public function down(): void
    {
        // The links are right either way; nothing to take back.
    }
};
