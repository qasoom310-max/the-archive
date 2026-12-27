<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When and where the customer is to hand the car back. Both optional: the
 * orders already on file have neither, and nothing is guessed for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rental_orders')) {
            return;
        }

        Schema::table('rental_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('rental_orders', 'return_time')) {
                $table->string('return_time', 10)->nullable();
            }
            if (! Schema::hasColumn('rental_orders', 'return_location')) {
                $table->string('return_location', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('rental_orders')) {
            return;
        }

        foreach (['return_time', 'return_location'] as $column) {
            if (Schema::hasColumn('rental_orders', $column)) {
                Schema::table('rental_orders', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
