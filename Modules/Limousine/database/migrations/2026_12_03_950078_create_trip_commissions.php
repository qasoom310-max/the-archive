<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commission for whoever brought a job (a hotel desk, a travel agent, a
 * friend of the business). The people live in `limo_agents`, so one person's
 * trips add up under one name; each trip keeps its own figure, because what
 * was agreed for one job is not what was agreed for the next.
 *
 * `agent_paid_at` / `agent_paid_by` mark a trip's commission as handed over,
 * so "still owed" is the unpaid trips. Our cost only: none of these touch the
 * customer's price.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_agents')) {
            Schema::create('limo_agents', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 120);
                $table->string('phone', 40)->nullable();
                $table->text('notes')->nullable();
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('limo_legs', 'agent_id')) {
            Schema::table('limo_legs', function (Blueprint $table): void {
                // A logical reference, like driver_id: no foreign key.
                $table->unsignedBigInteger('agent_id')->nullable()->index();
                $table->decimal('agent_commission', 10, 3)->nullable();
                $table->timestamp('agent_paid_at')->nullable();
                $table->string('agent_paid_by', 120)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_legs', 'agent_id')) {
            // SQLite: an indexed column needs its index dropped first, in its own call.
            Schema::table('limo_legs', function (Blueprint $table): void {
                $table->dropIndex(['agent_id']);
            });
            Schema::table('limo_legs', function (Blueprint $table): void {
                $table->dropColumn(['agent_id', 'agent_commission', 'agent_paid_at', 'agent_paid_by']);
            });
        }

        Schema::dropIfExists('limo_agents');
    }
};
