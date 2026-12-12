<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Abdullah on the website, counted per day and kept for ever (owner, 2026-12-12).
 *
 * The chats themselves are wiped after 3 days unless saved (the owner's privacy
 * rule), so the office's scorecard reads these anonymous counts instead. NO
 * names, phones, emails, message text or chat tokens: numbers, the hand-over
 * reasons as Abdullah wrote them (cleaned), and the ids of the bookings the
 * day's chats made, so "confirmed" and "paid" can follow those bookings after
 * the chats are gone. The booking ids are never sent to the office.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('abdullah_web_days')) {
            return;
        }

        Schema::create('abdullah_web_days', function (Blueprint $table): void {
            $table->id();
            $table->date('date')->unique();
            $table->unsignedInteger('chats')->default(0);
            $table->unsignedInteger('customer_messages')->default(0);
            $table->unsignedInteger('handovers')->default(0);
            $table->json('handover_reasons')->nullable();
            $table->unsignedInteger('booking_requests')->default(0);
            $table->unsignedInteger('bookings_confirmed')->default(0);
            $table->unsignedInteger('bookings_paid')->default(0);
            $table->unsignedInteger('discounts_given')->default(0);
            $table->json('booking_ids')->nullable();
            // Counted after some of the day's chats had already been wiped
            // (the first run's backfill of days older than the 3-day window).
            $table->boolean('partial')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('abdullah_web_days');
    }
};
