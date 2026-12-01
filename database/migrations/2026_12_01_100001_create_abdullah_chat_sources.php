<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chat history files the owner gives Abdullah to learn how Wanaan answers
 * customers (WhatsApp exports). The files sit on the PRIVATE disk; this table
 * only remembers which ones exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('abdullah_chat_sources')) {
            return;
        }

        Schema::create('abdullah_chat_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('original_name');
            $table->string('path');
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('abdullah_chat_sources');
    }
};
