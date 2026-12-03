<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The expense a trip's commission was paid through: Accounts' "Mark paid"
 * writes one Commission expense for the trips it pays, and each trip keeps
 * which one, so undoing a trip lowers that expense. A logical reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_legs') || Schema::hasColumn('limo_legs', 'agent_expense_id')) {
            return;
        }

        Schema::table('limo_legs', function (Blueprint $table): void {
            $table->unsignedBigInteger('agent_expense_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_legs', 'agent_expense_id')) {
            Schema::table('limo_legs', function (Blueprint $table): void {
                $table->dropIndex(['agent_expense_id']);
                $table->dropColumn('agent_expense_id');
            });
        }
    }
};
