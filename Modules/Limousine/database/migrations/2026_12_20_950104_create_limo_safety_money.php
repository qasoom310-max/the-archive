<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safety money on the owner's "Your money" page: the amount the owner decided
 * never to count as free to spend.
 *
 * Typed by the owner. A new amount is a new row, so every amount stays with
 * who set it and when; the newest row is the one in force.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('limo_safety_money')) {
            return;
        }

        Schema::create('limo_safety_money', function (Blueprint $table): void {
            $table->id();
            $table->decimal('amount', 14, 3);
            $table->unsignedBigInteger('set_by_user_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('limo_safety_money');
    }
};
