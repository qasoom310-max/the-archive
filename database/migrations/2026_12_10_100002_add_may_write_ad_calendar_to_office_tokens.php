<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The second thing an office key may be allowed to WRITE (owner, 2026-12-10):
 * add selling windows to the ad calendar, and edit the ones the office added.
 * Off for every key, including the live one, until switched on with
 * `php artisan office:key ad-calendar <key>`. It never deletes, never touches
 * the owner's own events, and everything else stays read-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('office_tokens') || Schema::hasColumn('office_tokens', 'may_write_ad_calendar')) {
            return;
        }

        Schema::table('office_tokens', function (Blueprint $table): void {
            $table->boolean('may_write_ad_calendar')->default(false)->after('workspace_ids');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('office_tokens') && Schema::hasColumn('office_tokens', 'may_write_ad_calendar')) {
            Schema::table('office_tokens', function (Blueprint $table): void {
                $table->dropColumn('may_write_ad_calendar');
            });
        }
    }
};
