<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When each dashboard photo was taken, and the photos a retake replaced.
 * The photo is saved before the driver presses Start / End, so without its
 * own time an old photo could stand for the end of the trip unseen.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_trip_runs') || Schema::hasColumn('limo_trip_runs', 'end_photo_at')) {
            return;
        }

        Schema::table('limo_trip_runs', function (Blueprint $table): void {
            $table->timestamp('start_photo_at')->nullable();
            $table->timestamp('end_photo_at')->nullable();
            $table->json('photo_history')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_trip_runs', 'end_photo_at')) {
            Schema::table('limo_trip_runs', function (Blueprint $table): void {
                $table->dropColumn(['start_photo_at', 'end_photo_at', 'photo_history']);
            });
        }
    }
};
