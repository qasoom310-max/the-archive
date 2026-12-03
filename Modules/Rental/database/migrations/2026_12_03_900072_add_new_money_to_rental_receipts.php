<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How much NEW money a receipt brought in: the part its order still owed,
 * which the receipt also adds to the order's Received. A receipt for money the
 * order already shows received is the paper only and brings 0, so the same
 * payment is never counted twice. Old receipts stay null and count as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rental_receipts') || Schema::hasColumn('rental_receipts', 'new_money')) {
            return;
        }

        Schema::table('rental_receipts', function (Blueprint $table): void {
            $table->decimal('new_money', 12, 3)->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('rental_receipts', 'new_money')) {
            Schema::table('rental_receipts', function (Blueprint $table): void {
                $table->dropColumn('new_money');
            });
        }
    }
};
