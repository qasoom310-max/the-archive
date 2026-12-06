<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery / pick-up charges carry 10% VAT again (owner, 2026-12-06, after the
 * NBR rules: delivery of the hired car is ancillary to the rental, a single
 * standard-rated supply — Executive Regulations Art 6 / 25(A), VAT General
 * Guide §6.7.2).
 *
 * Each order remembers the rule it was priced under. Every order already in the
 * database keeps delivery untaxed (default false), so recording a payment or a
 * return on an old order — both re-run recalcTotals() — never changes the VAT
 * on an invoice already issued. New orders are created with it on (model
 * default).
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('rental_orders') || Schema::hasColumn('rental_orders', 'delivery_taxed')) {
            return;
        }
        Schema::table('rental_orders', function (Blueprint $table): void {
            $table->boolean('delivery_taxed')->default(false)->after('delivery_charges');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('rental_orders', 'delivery_taxed')) {
            Schema::table('rental_orders', function (Blueprint $table): void {
                $table->dropColumn('delivery_taxed');
            });
        }
    }
};
