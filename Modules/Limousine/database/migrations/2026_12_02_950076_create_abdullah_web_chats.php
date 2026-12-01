<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Abdullah on wanaan-bh.com: the customer chats, their messages, and the
 * approval mark on a booking he registers.
 *
 * A booking Abdullah registers waits for the team: `abdullah_state` is
 * pending → approved | rejected. Null on every other booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('abdullah_web_chats')) {
            Schema::create('abdullah_web_chats', function (Blueprint $table): void {
                $table->id();
                $table->string('token', 64)->unique();
                $table->string('language', 5)->default('en');
                $table->string('status', 20)->default('open');
                $table->string('customer_name')->nullable();
                $table->string('customer_phone', 40)->nullable();
                $table->string('customer_email')->nullable();
                $table->unsignedInteger('customer_messages')->default(0);
                $table->boolean('first_trip_given')->default(false);
                $table->boolean('extra_given')->default(false);
                $table->unsignedBigInteger('booking_id')->nullable()->index();
                $table->text('summary')->nullable();
                $table->string('handover_reason')->nullable();
                $table->boolean('saved')->default(false);
                $table->string('visitor_hash', 64)->nullable()->index();
                $table->timestamp('last_customer_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamp('link_sent_at')->nullable();
                $table->timestamp('link_emailed_at')->nullable();
                $table->timestamp('team_chased_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('abdullah_web_messages')) {
            Schema::create('abdullah_web_messages', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('chat_id')->index();
                $table->string('role', 12);
                $table->text('body');
                $table->string('link', 500)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        // Questions Abdullah could not answer a customer; the owner's answer
        // becomes something he knows from then on (active answers only).
        if (! Schema::hasTable('abdullah_web_questions')) {
            Schema::create('abdullah_web_questions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('chat_id')->nullable();
                $table->text('question');
                $table->text('answer')->nullable();
                $table->unsignedBigInteger('answered_by')->nullable();
                $table->timestamp('answered_at')->nullable();
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('limo_bookings') && ! Schema::hasColumn('limo_bookings', 'abdullah_state')) {
            Schema::table('limo_bookings', function (Blueprint $table): void {
                $table->string('abdullah_state', 12)->nullable()->index();
                $table->unsignedBigInteger('abdullah_chat_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('abdullah_web_questions');
        Schema::dropIfExists('abdullah_web_messages');
        Schema::dropIfExists('abdullah_web_chats');
        if (Schema::hasColumn('limo_bookings', 'abdullah_state')) {
            Schema::table('limo_bookings', function (Blueprint $table): void {
                $table->dropIndex(['abdullah_state']);
                $table->dropColumn(['abdullah_state', 'abdullah_chat_id']);
            });
        }
    }
};
