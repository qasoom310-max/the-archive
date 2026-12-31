<?php

declare(strict_types=1);

use App\Erp\Activity\ActivityLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;

/**
 * Booking BK/16539 back to Active (the owner's request, 2026-12-31), in the
 * Wanaan database only.
 *
 * A booking's status follows its trips ({@see LimoBooking::syncStatusFromLegs()}):
 * it reads Active while one of its trips is active. No screen moves a completed
 * trip back, so this does it once: the booking's LAST completed trip goes back
 * to Active (the fewest trips changed that make the booking Active), then the
 * booking follows. Saved through the model, so the trip's completion time is
 * cleared (it is open to changes again) and its invoice dates stay in step.
 *
 * Done once: when the booking is already not Completed, or has no completed
 * trip, nothing is changed.
 */
return new class extends Migration
{
    private const BOOKING = 'BK/16539';

    private const WANAAN_VAT = '220015215500002';

    public function up(): void
    {
        if (! Schema::hasTable('limo_bookings') || ! Schema::hasTable('limo_legs') || ! $this->isWanaan()) {
            return;
        }

        $booking = LimoBooking::query()->where('reference', self::BOOKING)->first();
        if ($booking === null) {
            Log::info(self::BOOKING . ': not on file; nothing changed.');

            return;
        }
        if ($booking->status !== LimoBooking::STATUS_COMPLETED) {
            Log::info(self::BOOKING . ': status is ' . $booking->status . ', not completed; nothing changed.');

            return;
        }

        $leg = LimoLeg::query()
            ->where('legable_type', $booking->getMorphClass())
            ->where('legable_id', $booking->id)
            ->where('status', LimoLeg::STATUS_COMPLETED)
            ->orderByDesc('sequence')
            ->orderByDesc('start_at')
            ->orderByDesc('id')
            ->first();
        if ($leg === null) {
            Log::info(self::BOOKING . ': no completed trip; nothing changed.');

            return;
        }

        $leg->status = LimoLeg::STATUS_ACTIVE;
        $leg->save();
        $booking->syncStatusFromLegs();

        $line = 'Booking ' . self::BOOKING . ' set back from Completed to ' . ucfirst((string) $booking->fresh()?->status)
            . ' at the owner\'s request: trip ' . $leg->reference . ' reopened as Active.';
        Log::info($line);
        app(ActivityLogger::class)->log('updated', 'Booking ' . self::BOOKING, $line);
    }

    private function isWanaan(): bool
    {
        if (! Schema::hasTable('ir_config_parameter')) {
            return false;
        }

        $values = DB::table('ir_config_parameter')
            ->whereIn('key', ['company.name', 'company.vat_number'])
            ->pluck('value', 'key');

        $name = strtolower((string) ($values['company.name'] ?? ''));
        $vat = preg_replace('/\D/', '', (string) ($values['company.vat_number'] ?? ''));

        return str_contains($name, 'wanaan') || $vat === self::WANAAN_VAT;
    }

    public function down(): void
    {
        // Reopening a booking at the owner's request is not undone by a rollback.
    }
};
