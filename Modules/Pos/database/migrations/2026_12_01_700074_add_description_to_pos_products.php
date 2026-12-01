<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The text a customer reads about the product on the website. Pushed to the
 * WooCommerce product's description; the register never shows it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_products') || Schema::hasColumn('pos_products', 'description')) {
            return;
        }

        Schema::table('pos_products', function (Blueprint $table): void {
            $table->text('description')->nullable()->after('publish_online');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('pos_products', 'description')) {
            Schema::table('pos_products', function (Blueprint $table): void {
                $table->dropColumn('description');
            });
        }
    }
};
