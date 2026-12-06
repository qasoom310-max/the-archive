<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The one thing an office key may ever WRITE (owner, 2026-12-06): an SEO draft
 * for a Rent Car Fares card that a person asked the office's Marketing Manager
 * to write. Off for every key, including the live one, until switched on with
 * `php artisan office:key fare-seo <key>`. Everything else stays read-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('office_tokens') || Schema::hasColumn('office_tokens', 'may_write_fare_seo')) {
            return;
        }

        Schema::table('office_tokens', function (Blueprint $table): void {
            $table->boolean('may_write_fare_seo')->default(false)->after('workspace_ids');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('office_tokens') && Schema::hasColumn('office_tokens', 'may_write_fare_seo')) {
            Schema::table('office_tokens', function (Blueprint $table): void {
                $table->dropColumn('may_write_fare_seo');
            });
        }
    }
};
