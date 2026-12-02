<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each person's chosen look: classic, glass or modern. Empty = the default look
 * (config erp.ui_default, Modern). Only the user table changes — no business table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'ui_theme')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->string('ui_theme', 10)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'ui_theme')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('ui_theme');
            });
        }
    }
};
