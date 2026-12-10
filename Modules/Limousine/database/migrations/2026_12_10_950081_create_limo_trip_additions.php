<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the customer took after a trip had ended (a new leg, extra time, an
 * extra, anything else), added by operations once the trip was closed. The
 * charge itself lands on the trip (its extras) or as a new completed trip;
 * this row is the record of who added it, and of customer service having
 * seen it (for their knowledge: it does not hold the charge back).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('limo_trip_additions')) {
            return;
        }

        Schema::create('limo_trip_additions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('booking_id')->index();
            $table->unsignedBigInteger('leg_id')->index();
            $table->string('kind', 16); // extra | time | other | leg
            $table->string('description', 200);
            $table->decimal('quantity', 10, 2)->default(1);
            $table->decimal('amount', 12, 3)->default(0);
            $table->decimal('driver_extra', 12, 3)->nullable();
            $table->unsignedBigInteger('new_leg_id')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('added_by_id')->nullable();
            $table->string('added_by')->nullable();
            $table->unsignedBigInteger('seen_by_id')->nullable();
            $table->string('seen_by')->nullable();
            $table->timestamp('seen_at')->nullable()->index();
            $table->timestamp('invoice_sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('limo_trip_additions');
    }
};
