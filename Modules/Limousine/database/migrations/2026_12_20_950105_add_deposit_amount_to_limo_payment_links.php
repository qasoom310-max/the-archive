<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The part of a Rent A Car payment link that is the refundable security
 * deposit. When the link is paid, that part is recorded as the deposit
 * received and the rest goes on the order's advance, so a deposit taken online
 * is never counted as rental income. 0 for every other link.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_payment_links') || Schema::hasColumn('limo_payment_links', 'deposit_amount')) {
            return;
        }

        Schema::table('limo_payment_links', function (Blueprint $table): void {
            $table->decimal('deposit_amount', 10, 3)->default(0)->after('amount');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_payment_links', 'deposit_amount')) {
            Schema::table('limo_payment_links', function (Blueprint $table): void {
                $table->dropColumn('deposit_amount');
            });
        }
    }
};
