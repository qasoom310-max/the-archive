<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who read and agreed to which version of the company rules, and when.
 *
 * This is the company's proof in a warning or a dispute, so rows are only ever
 * added: one per person per rules version, never updated or deleted by the app.
 * Per database, like everything else: user ids are never shared between them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rule_acceptances')) {
            return;
        }

        Schema::create('rule_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('version', 20);
            $table->timestamp('accepted_at');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->unique(['user_id', 'version']);
            $table->index('version');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rule_acceptances');
    }
};
