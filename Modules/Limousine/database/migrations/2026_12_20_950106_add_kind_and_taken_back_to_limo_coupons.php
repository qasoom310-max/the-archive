<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A coupon the owner gives, beside the ones a cancelled trip makes.
 *
 * `kind`: 'refund' (from a cancelled trip: every coupon until now) or 'gift'
 * (given by the owner to a customer of his choice). `voided_at` / `voided_by`:
 * a given coupon that was taken back. The row stays, so its code is never
 * handed to another coupon and what happened can still be read.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_coupons')) {
            return;
        }

        Schema::table('limo_coupons', function (Blueprint $table): void {
            if (! Schema::hasColumn('limo_coupons', 'kind')) {
                $table->string('kind', 20)->default('refund');
            }
            if (! Schema::hasColumn('limo_coupons', 'voided_at')) {
                $table->dateTime('voided_at')->nullable();
            }
            if (! Schema::hasColumn('limo_coupons', 'voided_by')) {
                $table->unsignedBigInteger('voided_by')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('limo_coupons')) {
            return;
        }

        // One at a time: SQLite drops a single column per statement.
        foreach (['voided_by', 'voided_at', 'kind'] as $column) {
            if (Schema::hasColumn('limo_coupons', $column)) {
                Schema::table('limo_coupons', static function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
