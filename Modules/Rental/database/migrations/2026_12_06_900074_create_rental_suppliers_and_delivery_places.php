<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rent Car Fares (2026-12-06), shared lists:
 *
 *  - rental_suppliers: the companies Wanaan rents cars IN from when a website
 *    request is for a model it does not own. Staff only — never sent to the
 *    website.
 *  - rental_delivery_places: where a hired car can be delivered or collected
 *    (airport, Juffair, home/hotel…) and the fee for each. Shown on the website.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('rental_suppliers')) {
            Schema::create('rental_suppliers', function (Blueprint $table): void {
                $table->id();
                $table->string('company');
                $table->string('contact_person')->nullable();
                $table->string('phone', 40)->nullable();
                $table->string('whatsapp', 40)->nullable();
                $table->text('notes')->nullable();
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rental_delivery_places')) {
            Schema::create('rental_delivery_places', function (Blueprint $table): void {
                $table->id();
                $table->string('name_en');
                $table->string('name_ar')->nullable();
                $table->decimal('fee', 10, 3)->default(0);
                $table->boolean('active')->default(true);
                $table->unsignedInteger('sort')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_delivery_places');
        Schema::dropIfExists('rental_suppliers');
    }
};
