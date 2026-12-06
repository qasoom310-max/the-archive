<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The website car catalogue's connection (Rent Car Fares step 3, 2026-12-06):
 * the shared secret the new WordPress plugin signs with, the switch that opens
 * the API, the site address the ERP pings when something changed, and the
 * catalogue version the ping carries.
 *
 * Its OWN secret, not the web-booking or limousine portal one: three plugins,
 * three keys, so a leak of one never signs for another. `enabled` defaults
 * false — the API stays shut until someone turns it on.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('rental_catalogue_configuration')) {
            return;
        }
        Schema::create('rental_catalogue_configuration', function (Blueprint $table): void {
            $table->id();
            $table->text('shared_secret')->nullable();
            $table->boolean('enabled')->default(false);
            $table->string('site_url', 255)->nullable();
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_catalogue_configuration');
    }
};
