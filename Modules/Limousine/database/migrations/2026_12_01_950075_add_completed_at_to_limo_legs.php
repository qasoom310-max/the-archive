<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a trip was marked completed. A completed trip stays open to changes
 * for a day after that (TripLock::GRACE_HOURS). Trips completed before this
 * column existed stay null and are locked as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_legs') || Schema::hasColumn('limo_legs', 'completed_at')) {
            return;
        }

        Schema::table('limo_legs', function (Blueprint $table): void {
            $table->timestamp('completed_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_legs', 'completed_at')) {
            Schema::table('limo_legs', function (Blueprint $table): void {
                $table->dropColumn('completed_at');
            });
        }
    }
};
