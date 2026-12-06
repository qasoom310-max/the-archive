<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rent Car Fares step 4 (2026-12-06): booking requests from the website, in
 * REQUEST mode — the customer asks, the team confirms and sends a Tap link.
 *
 * Its own table rather than rental_web_bookings: those rows are WooCommerce
 * orders (a product, money already taken on the store); these carry a car
 * card, a quote the ERP priced itself, frozen as it was at request time, and
 * their own life (received → payment sent → paid / declined).
 *
 * The website's one-time key is UNIQUE: the same request delivered twice
 * (a retry, a double click) answers with the first one, never a second order.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('rental_fare_booking_requests')) {
            Schema::create('rental_fare_booking_requests', function (Blueprint $table): void {
                $table->id();
                $table->string('reference', 30)->nullable()->unique();
                $table->string('request_key', 64)->unique();
                // sha256 of the request body, so a reused key with a different
                // booking is refused rather than silently answered with the old one.
                $table->string('body_hash', 64);
                $table->unsignedBigInteger('fare_car_id')->nullable()->index();
                $table->string('car_name', 200);
                $table->string('sourcing', 20)->default('owned');

                $table->string('customer_name', 120);
                $table->string('phone', 40)->index();
                $table->string('email', 190)->nullable();
                // The email normalised for the per-person limit (lower case, no +tag, Gmail dots removed).
                $table->string('email_key', 190)->nullable()->index();
                $table->text('notes')->nullable();
                $table->string('language', 2)->default('en');

                // Bahrain wall-clock time, as the customer typed it (read back in Asia/Bahrain).
                $table->dateTime('pickup_at');
                $table->dateTime('return_at');
                $table->string('drop_off_place', 200)->nullable();
                $table->string('collection_place', 200)->nullable();

                // The ERP's own quote at request time (never the website's figures).
                $table->json('quote');
                $table->decimal('total', 12, 3)->default(0);
                $table->decimal('deposit', 12, 3)->default(0);
                $table->string('availability', 20)->nullable();

                // received → payment_sent → paid | declined
                $table->string('status', 20)->default('received')->index();
                $table->unsignedBigInteger('rental_order_id')->nullable()->index();
                $table->unsignedBigInteger('payment_link_id')->nullable()->index();
                $table->string('decline_reason', 500)->nullable();
                $table->unsignedBigInteger('handled_by_user_id')->nullable();
                $table->timestamp('handled_at')->nullable();
                $table->timestamp('reminded_at')->nullable();
                $table->timestamp('paid_at')->nullable();

                $table->timestamps();
            });
        }

        if (Schema::hasTable('rental_catalogue_configuration')) {
            Schema::table('rental_catalogue_configuration', function (Blueprint $table): void {
                if (! Schema::hasColumn('rental_catalogue_configuration', 'booking_mode')) {
                    $table->string('booking_mode', 20)->default('request');
                }
                if (! Schema::hasColumn('rental_catalogue_configuration', 'notify_emails')) {
                    $table->text('notify_emails')->nullable();
                }
                if (! Schema::hasColumn('rental_catalogue_configuration', 'manager_emails')) {
                    $table->text('manager_emails')->nullable();
                }
                // Hours a website payment link stays good; after that it is voided on our side.
                if (! Schema::hasColumn('rental_catalogue_configuration', 'link_expiry_hours')) {
                    $table->unsignedSmallInteger('link_expiry_hours')->default(48);
                }
                // Website booking requests this database accepts in one hour, all customers together.
                if (! Schema::hasColumn('rental_catalogue_configuration', 'hourly_request_cap')) {
                    $table->unsignedSmallInteger('hourly_request_cap')->default(20);
                }
            });
        }
    }

    public function down(): void
    {
        // Never lose customers' requests on a rollback.
        if (Schema::hasTable('rental_fare_booking_requests')
            && \Illuminate\Support\Facades\DB::table('rental_fare_booking_requests')->exists()) {
            throw new \RuntimeException('rental_fare_booking_requests holds website booking requests; not dropping it.');
        }
        Schema::dropIfExists('rental_fare_booking_requests');

        if (Schema::hasTable('rental_catalogue_configuration')) {
            foreach (['booking_mode', 'notify_emails', 'manager_emails', 'link_expiry_hours', 'hourly_request_cap'] as $column) {
                if (Schema::hasColumn('rental_catalogue_configuration', $column)) {
                    Schema::table('rental_catalogue_configuration', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }
    }
};
