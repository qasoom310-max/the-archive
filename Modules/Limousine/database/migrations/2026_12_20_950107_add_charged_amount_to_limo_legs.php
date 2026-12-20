<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a cancelled trip is still charged, when that is less than its price.
 *
 * A trip cancelled on a booking paid only in part stays on the bill for the
 * part that was paid (the customer has it back as a coupon, or it is kept),
 * and the unpaid rest comes off. Empty on every other trip, and on every trip
 * cancelled before this column existed: those are charged their price or
 * nothing, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_legs') || Schema::hasColumn('limo_legs', 'charged_amount')) {
            return;
        }

        Schema::table('limo_legs', function (Blueprint $table): void {
            $table->decimal('charged_amount', 12, 3)->nullable()->after('refund_amount');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_legs', 'charged_amount')) {
            Schema::table('limo_legs', function (Blueprint $table): void {
                $table->dropColumn('charged_amount');
            });
        }
    }
};
