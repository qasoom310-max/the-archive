<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A coupon may carry more than one trip number (the owner's request for Via,
 * 2026-12-31). The first stays in `leg_reference`, where every cancellation,
 * gift and story already reads it; the others are a list of trip numbers here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_coupons') || Schema::hasColumn('limo_coupons', 'more_trip_references')) {
            return;
        }

        Schema::table('limo_coupons', function (Blueprint $table): void {
            $table->json('more_trip_references')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_coupons', 'more_trip_references')) {
            Schema::table('limo_coupons', function (Blueprint $table): void {
                $table->dropColumn('more_trip_references');
            });
        }
    }
};
