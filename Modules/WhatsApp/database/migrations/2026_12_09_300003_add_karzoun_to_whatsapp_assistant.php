<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The staff assistant can talk through Karzoun (a WhatsApp provider) instead
 * of Meta directly. Karzoun takes the same message format; only the address,
 * the key and the webhook signature differ.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('whatsapp_assistant_configuration') || Schema::hasColumn('whatsapp_assistant_configuration', 'provider')) {
            return;
        }

        Schema::table('whatsapp_assistant_configuration', function (Blueprint $table): void {
            $table->string('provider', 16)->default('meta');
            $table->text('karzoun_api_key')->nullable();        // encrypted
            $table->text('karzoun_webhook_secret')->nullable(); // encrypted
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('whatsapp_assistant_configuration', 'provider')) {
            return;
        }

        Schema::table('whatsapp_assistant_configuration', function (Blueprint $table): void {
            $table->dropColumn(['provider', 'karzoun_api_key', 'karzoun_webhook_secret']);
        });
    }
};
