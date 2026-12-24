<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_email_tracks')) {
            return;
        }

        // One row per email sent to a customer about a record (a quotation, an
        // invoice, a receipt, a booking): when it went, and whether the
        // customer's mail program later asked for its hidden picture ("opened")
        // or the customer pressed its button ("link pressed").
        Schema::create('customer_email_tracks', function (Blueprint $table): void {
            $table->id();
            $table->string('token', 64)->unique();
            $table->string('record_type', 191);
            $table->unsignedBigInteger('record_id');
            $table->string('label', 191)->nullable();
            $table->string('subject', 255)->nullable();
            $table->string('to_address', 191);
            // Where the button really goes. The email carries our own address,
            // which counts the press and then sends the customer on to this.
            $table->text('link_url')->nullable();
            // Null until the mail server has taken the email.
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('first_opened_at')->nullable();
            $table->timestamp('last_opened_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestamp('first_pressed_at')->nullable();
            $table->timestamp('last_pressed_at')->nullable();
            $table->unsignedInteger('press_count')->default(0);
            $table->timestamps();

            $table->index(['record_type', 'record_id'], 'cet_record_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_email_tracks');
    }
};
