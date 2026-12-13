<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A driver's Wanaan authorization letter, one row per period. The driver
 * downloads it once from his trip link; the office can issue a new one, which
 * is a new row, so the history of who had which letter stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('limo_driver_authorizations')) {
            return;
        }

        Schema::create('limo_driver_authorizations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('driver_id')->index();
            $table->date('valid_from');
            $table->date('valid_until');
            $table->timestamp('downloaded_at')->nullable();
            $table->string('issued_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('limo_driver_authorizations');
    }
};
