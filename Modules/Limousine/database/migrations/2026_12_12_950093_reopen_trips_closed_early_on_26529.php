<?php

declare(strict_types=1);

use App\Erp\Activity\ActivityLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;

/**
 * Booking of trip 26529 (the owner, 2026-12-12).
 *
 * The "Complete trip" button at the top of a booking page used to complete
 * every open trip of the booking, so ending the first trip closed the trips
 * still to run. The button now completes one trip at a time; this reopens the
 * trips of that booking that were closed by it.
 *
 * Which trips: those marked completed BEFORE their own pick-up time, with no
 * record of a driver starting them. A trip cannot finish before it starts, so
 * these were closed by the button, not driven. Each goes back to Active when it
 * has a car and a driver (as assigning them does), otherwise to the queue.
 */
return new class extends Migration
{
    private const TRIP = '26529';

    public function up(): void
    {
        if (! Schema::hasTable('limo_legs') || ! Schema::hasColumn('limo_legs', 'completed_at')) {
            return;
        }

        $morph = (new LimoBooking())->getMorphClass();
        $hasPrevious = Schema::hasColumn('limo_legs', 'previous_reference');
        $bookingIds = DB::table('limo_legs')
            ->where('legable_type', $morph)
            ->where(static function ($q) use ($hasPrevious): void {
                $q->where('reference', self::TRIP);
                if ($hasPrevious) {
                    $q->orWhere('previous_reference', self::TRIP);
                }
            })
            ->pluck('legable_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        if ($bookingIds === []) {
            return;
        }

        $started = Schema::hasTable('limo_trip_runs')
            ? DB::table('limo_trip_runs')->whereNotNull('started_at')->pluck('leg_id')->map(static fn ($id): int => (int) $id)->all()
            : [];

        $legs = DB::table('limo_legs')
            ->where('legable_type', $morph)
            ->whereIn('legable_id', $bookingIds)
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->whereNotNull('start_at')
            ->whereColumn('completed_at', '<', 'start_at')
            ->get(['id', 'reference', 'legable_id', 'driver_id', 'car_id', 'outside_company']);

        $reopened = [];
        foreach ($legs as $leg) {
            if (in_array((int) $leg->id, $started, true)) {
                continue;
            }
            $crewed = $leg->driver_id !== null
                && ($leg->car_id !== null || trim((string) ($leg->outside_company ?? '')) !== '');
            $status = $crewed ? 'active' : 'queue';
            DB::table('limo_legs')->where('id', $leg->id)->update(['status' => $status, 'completed_at' => null]);
            $reopened[(int) $leg->legable_id][] = $leg->reference . ' → ' . $status;
        }

        if ($reopened === []) {
            Log::info('Trip 26529: no trip of its booking was closed before its pick-up time; nothing reopened.');

            return;
        }

        foreach (array_keys($reopened) as $bookingId) {
            LimoBooking::query()->find($bookingId)?->syncStatusFromLegs();
        }

        $lines = array_merge(...array_values($reopened));
        Log::info('Trip 26529: reopened trips closed before their pick-up time', ['trips' => $lines]);
        app(ActivityLogger::class)->log(
            'updated',
            'Limousine bookings',
            'Trips closed early by the booking page\'s Complete button reopened: ' . implode(', ', $lines),
        );
    }

    public function down(): void
    {
        // Reopening a trip that was closed by mistake is not undone by a rollback.
    }
};
