<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The fingerprint of a driver's bill photo, so the very same photo cannot be
 * sent twice (by him or by another driver).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_driver_bills') || Schema::hasColumn('limo_driver_bills', 'photo_hash')) {
            return;
        }

        Schema::table('limo_driver_bills', function (Blueprint $table): void {
            $table->string('photo_hash', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('limo_driver_bills') && Schema::hasColumn('limo_driver_bills', 'photo_hash')) {
            Schema::table('limo_driver_bills', function (Blueprint $table): void {
                $table->dropIndex(['photo_hash']);
                $table->dropColumn('photo_hash');
            });
        }
    }
};
