<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The office's check of each trip's dashboard photos, KM and fuel.
 *
 * review_state: null = waiting for the check, approved, corrected (KM / fuel
 * changed by the checker; the driver's own values kept in review_original),
 * rejected (wrong car or a fake photo), before_review (ended before this
 * check existed — never chased). Who checked, when, and why are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_trip_runs') || Schema::hasColumn('limo_trip_runs', 'review_state')) {
            return;
        }

        Schema::table('limo_trip_runs', function (Blueprint $table): void {
            $table->string('review_state', 20)->nullable()->index();
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->string('reviewed_by', 120)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->json('review_original')->nullable();
            $table->string('start_photo_source', 10)->nullable();
            $table->string('end_photo_source', 10)->nullable();
        });

        // Trips that ended before the check existed are not queued for it.
        DB::table('limo_trip_runs')->whereNotNull('ended_at')->update(['review_state' => 'before_review']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_trip_runs', 'review_state')) {
            Schema::table('limo_trip_runs', function (Blueprint $table): void {
                $table->dropIndex(['review_state']);
                $table->dropColumn([
                    'review_state', 'reviewed_by_user_id', 'reviewed_by', 'reviewed_at',
                    'review_note', 'review_original', 'start_photo_source', 'end_photo_source',
                ]);
            });
        }
    }
};
