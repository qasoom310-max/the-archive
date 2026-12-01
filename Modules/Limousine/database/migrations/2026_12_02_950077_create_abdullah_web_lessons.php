<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lessons for Abdullah on the website: a reviewer's comment on one of his
 * chats ("offer the sedan first for two people"), followed in every chat from
 * then on while active. Only the reviewers (owner, Mac, Via) can write them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('abdullah_web_lessons')) {
            return;
        }

        Schema::create('abdullah_web_lessons', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('chat_id')->nullable();
            $table->text('lesson');
            $table->unsignedBigInteger('author_id')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('abdullah_web_lessons');
    }
};
