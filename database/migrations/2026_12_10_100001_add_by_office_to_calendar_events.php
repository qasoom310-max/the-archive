<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks an ad-calendar event the AI office's Marketing Manager added (owner,
 * 2026-12-10). The office may edit only the events carrying this mark; every
 * event that exists today, and every one made on the /calendar page, stays the
 * owner's (false) and is out of the office's reach.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('calendar_events') || Schema::hasColumn('calendar_events', 'by_office')) {
            return;
        }

        Schema::table('calendar_events', function (Blueprint $table): void {
            $table->boolean('by_office')->default(false)->after('notes');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('calendar_events') && Schema::hasColumn('calendar_events', 'by_office')) {
            Schema::table('calendar_events', function (Blueprint $table): void {
                $table->dropColumn('by_office');
            });
        }
    }
};
