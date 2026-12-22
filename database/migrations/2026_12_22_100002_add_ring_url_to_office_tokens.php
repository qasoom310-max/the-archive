<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where the Rent Car Fares page rings a key's office the moment someone asks for
 * a car's SEO (owner, 2026-12-22), so the office looks at once and not at the
 * next beat of its timer. An address per key, set from the command line only
 * (`php artisan office:key ring <key> --url=...`), never over the API.
 *
 * The office that is connected today gets its address here, once: the live key
 * the office's own connect workflow names, and only if it may send SEO drafts.
 * Every other key stays without one, so nothing rings for it.
 */
return new class extends Migration
{
    private const OFFICE_KEY = 'AI office (office.wanaan-bh.com)';

    private const OFFICE_RING = 'https://office.wanaan-bh.com/ring/fare-seo';

    public function up(): void
    {
        if (! Schema::hasTable('office_tokens')) {
            return;
        }

        if (! Schema::hasColumn('office_tokens', 'ring_url')) {
            Schema::table('office_tokens', function (Blueprint $table): void {
                $table->string('ring_url', 255)->nullable()->after('workspace_ids');
            });
        }

        if (! Schema::hasColumn('office_tokens', 'may_write_fare_seo')) {
            return;
        }

        DB::table('office_tokens')
            ->where('name', self::OFFICE_KEY)
            ->whereNull('revoked_at')
            ->where('may_write_fare_seo', true)
            ->whereNull('ring_url')
            ->update(['ring_url' => self::OFFICE_RING]);
    }

    public function down(): void
    {
        if (Schema::hasTable('office_tokens') && Schema::hasColumn('office_tokens', 'ring_url')) {
            Schema::table('office_tokens', function (Blueprint $table): void {
                $table->dropColumn('ring_url');
            });
        }
    }
};
