<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rent Car Fares (owner, 2026-12-06): the cars the website sells, run from the
 * ERP only. One card per model as sold ("Toyota Camry or similar"), linked to
 * the company's own fleet cars when it has them, or sourced on request from a
 * supplier when it does not.
 *
 *  - rental_fare_cars: the card — specs, per-day prices for 1/3/7/14 days and a
 *    monthly amount (each switchable), km, insurance, rules, SEO and GEO text.
 *  - rental_fare_car_vehicle: the owned fleet cars behind a card.
 *  - rental_fare_car_images: 4:3 pictures (one main, up to 8 more).
 *  - rental_fare_extras: per-car extras (child seat, extra driver, cleaning…).
 *  - rental_fare_car_sources: INTERNAL — which supplier has this model and at
 *    what price. Never sent to the website.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('rental_fare_cars')) {
            Schema::create('rental_fare_cars', function (Blueprint $table): void {
                $table->id();
                $table->string('name_en');
                $table->string('name_ar')->nullable();
                $table->string('category', 20)->default('sedan');
                $table->unsignedSmallInteger('year')->nullable();
                $table->boolean('or_similar')->default(true);
                $table->unsignedTinyInteger('seats')->nullable();
                $table->unsignedTinyInteger('doors')->nullable();
                $table->unsignedTinyInteger('bags')->nullable();
                $table->string('transmission', 20)->default('automatic');
                $table->string('fuel', 20)->default('petrol');
                $table->string('sourcing', 20)->default('owned');
                $table->boolean('active')->default(false);
                $table->unsignedInteger('sort')->default(0);

                // Prices: per day for 1/3/7/14 days, one amount for a month.
                foreach (['rate_1d', 'rate_3d', 'rate_7d', 'rate_14d', 'monthly_amount'] as $rate) {
                    $table->decimal($rate, 10, 3)->nullable();
                    $table->boolean($rate . '_enabled')->default(false);
                }
                $table->decimal('deposit', 10, 3)->nullable();

                $table->unsignedInteger('km_per_day')->nullable(); // null = unlimited
                $table->decimal('extra_km_fee', 10, 3)->nullable();
                $table->text('insurance_included_en')->nullable();
                $table->text('insurance_included_ar')->nullable();
                $table->decimal('excess_amount', 10, 3)->nullable();
                $table->boolean('saudi_allowed')->default(false);
                $table->unsignedTinyInteger('min_driver_age')->nullable();

                // SEO.
                $table->string('slug', 120)->unique();
                $table->string('replaces_old_url', 500)->nullable();
                $table->string('seo_title_en')->nullable();
                $table->string('seo_title_ar')->nullable();
                $table->string('seo_description_en', 500)->nullable();
                $table->string('seo_description_ar', 500)->nullable();
                $table->string('focus_keyword')->nullable();
                $table->text('long_description_en')->nullable();
                $table->text('long_description_ar')->nullable();
                $table->string('image_alt_en')->nullable();
                $table->string('image_alt_ar')->nullable();

                // GEO (answers AI search tools can quote).
                $table->text('summary_en')->nullable();
                $table->text('summary_ar')->nullable();
                $table->json('faq')->nullable();
                $table->json('areas_served')->nullable();

                $table->timestamp('published_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rental_fare_car_vehicle')) {
            Schema::create('rental_fare_car_vehicle', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('fare_car_id')->constrained('rental_fare_cars')->cascadeOnDelete();
                $table->foreignId('vehicle_id')->constrained('rental_vehicles')->cascadeOnDelete();
                $table->unique(['fare_car_id', 'vehicle_id']);
            });
        }

        if (! Schema::hasTable('rental_fare_car_images')) {
            Schema::create('rental_fare_car_images', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('fare_car_id')->constrained('rental_fare_cars')->cascadeOnDelete();
                $table->string('path', 300);
                $table->boolean('is_main')->default(false);
                $table->unsignedInteger('sort')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rental_fare_extras')) {
            Schema::create('rental_fare_extras', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('fare_car_id')->constrained('rental_fare_cars')->cascadeOnDelete();
                $table->string('name_en');
                $table->string('name_ar')->nullable();
                $table->decimal('price', 10, 3)->default(0);
                $table->string('per', 10)->default('booking'); // day | booking
                $table->boolean('enabled')->default(true);
                $table->unsignedInteger('sort')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rental_fare_car_sources')) {
            Schema::create('rental_fare_car_sources', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('fare_car_id')->constrained('rental_fare_cars')->cascadeOnDelete();
                $table->foreignId('supplier_id')->constrained('rental_suppliers')->cascadeOnDelete();
                $table->decimal('their_price_per_day', 10, 3)->nullable();
                $table->date('last_used_on')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_fare_car_sources');
        Schema::dropIfExists('rental_fare_extras');
        Schema::dropIfExists('rental_fare_car_images');
        Schema::dropIfExists('rental_fare_car_vehicle');
        Schema::dropIfExists('rental_fare_cars');
    }
};
