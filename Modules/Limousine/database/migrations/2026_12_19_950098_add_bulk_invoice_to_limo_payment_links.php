<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A payment link can now be raised for a whole bulk invoice: one link, the
 * customer pays everything still owed on it. Same portal, same paid-callback,
 * same table, so the row id stays the one idempotency key.
 *
 * `unallocated` is what a paid link could not put on any bill (the customer
 * paid online after the office had already taken the money another way). It
 * is kept so that money is never unaccounted for.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_payment_links')) {
            return;
        }

        if (! Schema::hasColumn('limo_payment_links', 'bulk_invoice_id')) {
            Schema::table('limo_payment_links', function (Blueprint $table): void {
                $table->unsignedBigInteger('bulk_invoice_id')->nullable()->index();
            });
        }

        if (! Schema::hasColumn('limo_payment_links', 'unallocated')) {
            Schema::table('limo_payment_links', function (Blueprint $table): void {
                $table->decimal('unallocated', 12, 3)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_payment_links', 'bulk_invoice_id')) {
            Schema::table('limo_payment_links', function (Blueprint $table): void {
                $table->dropIndex(['bulk_invoice_id']);
            });
            Schema::table('limo_payment_links', function (Blueprint $table): void {
                $table->dropColumn('bulk_invoice_id');
            });
        }

        if (Schema::hasColumn('limo_payment_links', 'unallocated')) {
            Schema::table('limo_payment_links', function (Blueprint $table): void {
                $table->dropColumn('unallocated');
            });
        }
    }
};
