<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IT Department tasks (owner, 2026-12-20): the team sends what it needs from
 * IT here, with pictures, instead of private messages. Five small tables:
 *
 *  - it_tasks          one row per request, with where it stands
 *  - it_task_messages  the replies and every status change, in order
 *  - it_task_files     the pictures, kept on the private disk
 *  - it_task_handlers  who works as IT in this database (chosen by the owner)
 *  - it_task_reads     who has opened a task since the last thing happened on
 *                      it, so the bell can say "you have an answer"
 *
 * User columns are plain indexed numbers on purpose: a task and its history
 * must stay when an account is removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('it_tasks')) {
            Schema::create('it_tasks', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->text('description');
                $table->string('status', 16)->default('new')->index();
                $table->text('reject_reason')->nullable();
                $table->unsignedBigInteger('handled_by_user_id')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('done_at')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->timestamp('last_activity_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('it_task_messages')) {
            Schema::create('it_task_messages', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('it_task_id')->index();
                $table->unsignedBigInteger('user_id');
                $table->string('kind', 16)->default('reply');
                $table->string('status', 16)->nullable();
                $table->text('body')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('it_task_files')) {
            Schema::create('it_task_files', function (Blueprint $table): void {
                $table->id();
                // Empty until the task or reply it was added to is sent.
                $table->unsignedBigInteger('it_task_id')->nullable()->index();
                $table->unsignedBigInteger('it_task_message_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('path');
                $table->string('mime', 64);
                $table->unsignedInteger('size')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('it_task_handlers')) {
            Schema::create('it_task_handlers', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('it_task_reads')) {
            Schema::create('it_task_reads', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('it_task_id');
                $table->unsignedBigInteger('user_id');
                $table->timestamp('seen_at')->nullable();
                $table->unique(['it_task_id', 'user_id'], 'it_task_reads_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('it_task_reads');
        Schema::dropIfExists('it_task_handlers');
        Schema::dropIfExists('it_task_files');
        Schema::dropIfExists('it_task_messages');
        Schema::dropIfExists('it_tasks');
    }
};
