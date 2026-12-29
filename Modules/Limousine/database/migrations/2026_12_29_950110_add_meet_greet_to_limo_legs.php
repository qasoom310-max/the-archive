<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Meet & greet belongs to a TRIP, not to the booking (the owner, 2026-12-29):
 * the welcome paper is printed for the pick-up where someone is met, and the
 * driver page shows it only for that trip.
 *
 * The booking's own three columns stay: the booking form keeps them as the
 * total of its trips (ticked = any trip ticked, price = the trips' prices
 * added up), so every bill and receipt reads them as before.
 *
 * Each booking that already had meet & greet passes it to its first trip still
 * to be charged (else its first trip), so nothing is lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_legs') || Schema::hasColumn('limo_legs', 'meet_greet')) {
            return;
        }

        Schema::table('limo_legs', function (Blueprint $table): void {
            $table->boolean('meet_greet')->default(false);
            $table->string('meet_greet_name')->nullable();
            $table->decimal('meet_greet_price', 10, 3)->nullable();
        });

        if (! Schema::hasTable('limo_bookings') || ! Schema::hasColumn('limo_bookings', 'meet_greet')) {
            return;
        }

        $type = (new \Modules\Limousine\Models\LimoBooking())->getMorphClass();

        DB::table('limo_bookings')->where('meet_greet', true)->orderBy('id')
            ->select(['id', 'meet_greet_name', 'meet_greet_price'])
            ->chunkById(500, function ($bookings) use ($type): void {
                foreach ($bookings as $booking) {
                    $legs = DB::table('limo_legs')->where('legable_type', $type)->where('legable_id', $booking->id)
                        ->orderBy('sequence')->orderBy('id')->get(['id', 'status']);
                    $leg = $legs->first(static fn (object $l): bool => $l->status !== 'cancelled') ?? $legs->first();
                    if ($leg === null) {
                        continue;
                    }
                    DB::table('limo_legs')->where('id', $leg->id)->update([
                        'meet_greet' => true,
                        'meet_greet_name' => $booking->meet_greet_name,
                        'meet_greet_price' => $booking->meet_greet_price,
                    ]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('limo_legs', 'meet_greet')) {
            Schema::table('limo_legs', function (Blueprint $table): void {
                $table->dropColumn(['meet_greet', 'meet_greet_name', 'meet_greet_price']);
            });
        }
    }
};
