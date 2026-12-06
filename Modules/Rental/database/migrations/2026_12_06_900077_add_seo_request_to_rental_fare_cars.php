<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The office's Marketing Manager writes a car's SEO and GEO text (owner,
 * 2026-12-06): someone who may change Rent Car Fares asks for it, the office
 * posts a DRAFT, and a person approves it into the live fields.
 *
 * seo_status: none | requested | draft | approved. The draft is kept apart
 * (seo_draft) and never overwrites the live text by itself.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('rental_fare_cars') || Schema::hasColumn('rental_fare_cars', 'seo_status')) {
            return;
        }
        Schema::table('rental_fare_cars', function (Blueprint $table): void {
            $table->string('seo_status', 16)->default('none')->index();
            $table->timestamp('seo_requested_at')->nullable();
            $table->unsignedBigInteger('seo_requested_by')->nullable();
            $table->json('seo_draft')->nullable();
            $table->timestamp('seo_draft_at')->nullable();
            $table->timestamp('seo_reviewed_at')->nullable();
            $table->unsignedBigInteger('seo_reviewed_by')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('rental_fare_cars', 'seo_status')) {
            return;
        }
        Schema::table('rental_fare_cars', function (Blueprint $table): void {
            $table->dropIndex(['seo_status']);
            $table->dropColumn(['seo_status', 'seo_requested_at', 'seo_requested_by', 'seo_draft', 'seo_draft_at', 'seo_reviewed_at', 'seo_reviewed_by']);
        });
    }
};
