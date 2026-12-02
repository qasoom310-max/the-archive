<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's team page: who does which duty, and what the ERP saw left undone.
 *
 * - team_members: one row per person on the team, with their lead (drivers →
 *   the operations manager) and the time their day closes.
 * - team_duties: which checkable duty each person owns.
 * - team_duty_items: every undone piece of work the checks found, from when it
 *   was first seen to when it was done (or dropped, when the duty was taken
 *   away), and who was told when (person → lead → owner). An item that comes
 *   back after being done is a new row.
 * - team_duty_days: one line per person per day, for the Sunday score.
 *
 * Per database, like everything else: user ids are never shared between them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('team_members')) {
            Schema::create('team_members', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();
                $table->unsignedBigInteger('lead_user_id')->nullable()->index();
                $table->unsignedBigInteger('driver_id')->nullable();
                $table->char('closing_time', 5)->default('18:00');
                $table->boolean('active')->default(true);
                $table->json('meta')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('team_duties')) {
            Schema::create('team_duties', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('duty_key', 40);
                $table->json('options')->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'duty_key'], 'team_duties_user_duty_unique');
            });
        }

        if (! Schema::hasTable('team_duty_items')) {
            Schema::create('team_duty_items', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('duty_key', 40);
                $table->string('item_key', 80);
                $table->string('ref', 80)->nullable();
                $table->string('url', 300);
                $table->dateTime('first_seen_at');
                $table->dateTime('due_at');
                $table->dateTime('resolved_at')->nullable();
                // Gone because the duty was taken away or can no longer be seen,
                // not because the work was done: never counted in the score.
                $table->boolean('dropped')->default(false);
                $table->dateTime('reminded_at')->nullable();
                $table->dateTime('lead_told_at')->nullable();
                $table->dateTime('owner_told_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'resolved_at'], 'team_items_user_open_index');
                $table->index(['user_id', 'duty_key', 'item_key'], 'team_items_lookup_index');
            });
        }

        if (! Schema::hasTable('team_duty_days')) {
            Schema::create('team_duty_days', function (Blueprint $table): void {
                $table->id();
                // The company day as Y-m-d text, so ranges compare exactly.
                $table->string('date', 10);
                $table->unsignedBigInteger('user_id');
                $table->unsignedInteger('done_on_time')->default(0);
                $table->unsignedInteger('done_late')->default(0);
                $table->unsignedInteger('open_at_close')->default(0);
                $table->unsignedInteger('escalated')->default(0);
                $table->timestamps();
                $table->unique(['date', 'user_id'], 'team_days_date_user_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('team_duty_days');
        Schema::dropIfExists('team_duty_items');
        Schema::dropIfExists('team_duties');
        Schema::dropIfExists('team_members');
    }
};
