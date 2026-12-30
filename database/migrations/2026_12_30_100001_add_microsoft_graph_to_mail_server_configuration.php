<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mail_server_configuration')
            || Schema::hasColumn('mail_server_configuration', 'provider')) {
            return;
        }

        // Send through Microsoft 365's own mail API (an approved app) instead
        // of signing in to SMTP with a password, which Microsoft refuses.
        Schema::table('mail_server_configuration', function (Blueprint $table): void {
            $table->string('provider', 16)->default('smtp');
            $table->string('ms_tenant_id')->nullable();
            $table->string('ms_client_id')->nullable();
            $table->text('ms_client_secret')->nullable(); // encrypted
            $table->date('ms_secret_expires_on')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('mail_server_configuration', 'provider')) {
            return;
        }

        Schema::table('mail_server_configuration', function (Blueprint $table): void {
            $table->dropColumn(['provider', 'ms_tenant_id', 'ms_client_id', 'ms_client_secret', 'ms_secret_expires_on']);
        });
    }
};
