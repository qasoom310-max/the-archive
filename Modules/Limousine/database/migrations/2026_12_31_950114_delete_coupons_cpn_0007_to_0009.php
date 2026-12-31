<?php

declare(strict_types=1);

use App\Erp\Activity\ActivityLogger;
use App\Erp\Backup\DatabaseBackup;
use App\Erp\Views\ValueFormat;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;

/**
 * Coupons CPN-0007, CPN-0008 and CPN-0009 deleted (the owner, 2026-12-31), in
 * the Wanaan Car Rental database only. Other databases have coupons with the
 * same numbers; they are left alone, Wanaan KSA included.
 *
 *  - A coupon something was already paid with is NOT deleted: the booking it
 *    paid would lose that payment. It is named in the log instead.
 *  - A coupon a cancelled trip made: the trip becomes a plain cancellation
 *    (nothing handed back) and its booking's bill is worked out again, as the
 *    CPN-0004 removal did (2026_11_14_950056).
 *  - A snapshot of the database is taken first, and each deleted coupon is
 *    written to the activity log (code, customer, amount, trip) and in full to
 *    the app log.
 */
return new class extends Migration
{
    private const CODES = ['CPN-0007', 'CPN-0008', 'CPN-0009'];

    private const WANAAN_VAT = '220015215500002';

    public function up(): void
    {
        if (! Schema::hasTable('limo_coupons') || ! $this->isWanaanCarRental()) {
            return;
        }

        $coupons = DB::table('limo_coupons')->whereIn('code', self::CODES)->orderBy('code')->get();
        if ($coupons->isEmpty()) {
            Log::info('Coupons ' . implode(', ', self::CODES) . ': none on file; nothing deleted.');

            return;
        }

        $hasRedemptions = Schema::hasTable('limo_coupon_redemptions');
        $delete = [];
        $kept = [];
        foreach ($coupons as $coupon) {
            if ($hasRedemptions && DB::table('limo_coupon_redemptions')->where('limo_coupon_id', $coupon->id)->exists()) {
                $kept[] = (string) $coupon->code;

                continue;
            }
            $delete[] = $coupon;
        }

        if ($kept !== []) {
            Log::warning('Coupons left alone: already used to pay a booking', ['codes' => $kept]);
            app(ActivityLogger::class)->log('updated', 'Coupons', 'Not deleted, because they were already used to pay a booking: ' . implode(', ', $kept));
        }
        if ($delete === []) {
            return;
        }

        app(DatabaseBackup::class)->snapshot();

        $customers = Schema::hasTable('rental_customers')
            ? DB::table('rental_customers')->whereIn('id', array_filter(array_map(static fn ($c) => $c->customer_id, $delete)))->pluck('name', 'id')
            : collect();

        DB::transaction(function () use ($delete): void {
            foreach ($delete as $coupon) {
                DB::table('limo_coupons')->where('id', $coupon->id)->delete();

                $leg = $coupon->limo_leg_id !== null ? LimoLeg::query()->find($coupon->limo_leg_id) : null;
                if ($leg === null || $leg->status !== LimoLeg::STATUS_CANCELLED || $leg->refund_outcome !== LimoLeg::REFUND_COUPON) {
                    continue;
                }
                $leg->refund_outcome = LimoLeg::REFUND_NONE;
                $leg->refund_amount = 0.0;
                $leg->saveQuietly();

                $booking = $leg->legable;
                if ($booking instanceof LimoBooking) {
                    $booking->recalcTotal();
                    $booking->save();
                    $booking->syncPaymentFromAdvance();
                    $booking->syncInvoice();
                }
            }
        });

        foreach ($delete as $coupon) {
            Log::info('Deleted coupon ' . $coupon->code . ' at the owner\'s request', ['coupon' => (array) $coupon]);
            app(ActivityLogger::class)->log(
                'deleted',
                'Coupon ' . $coupon->code,
                'Deleted at the owner\'s request: ' . ValueFormat::money((float) $coupon->amount)
                    . ', ' . ($customers[$coupon->customer_id] ?? 'no customer')
                    . ($coupon->leg_reference ? ', trip ' . $coupon->leg_reference : '')
                    . ($coupon->limo_leg_id !== null ? ' (from its cancellation: the trip is now a plain cancellation)' : '') . '.',
            );
        }
    }

    /** The Wanaan Car Rental database, and not Wanaan KSA. */
    private function isWanaanCarRental(): bool
    {
        if (! Schema::hasTable('ir_config_parameter')) {
            return false;
        }

        $values = DB::table('ir_config_parameter')
            ->whereIn('key', ['company.name', 'company.vat_number'])
            ->pluck('value', 'key');

        $name = strtolower((string) ($values['company.name'] ?? ''));
        $vat = preg_replace('/\D/', '', (string) ($values['company.vat_number'] ?? ''));
        if (str_contains($name, 'ksa') || str_contains($name, 'saudi')) {
            return false;
        }

        return str_contains($name, 'wanaan car rental') || $vat === self::WANAAN_VAT;
    }

    public function down(): void
    {
        // Deleted coupons are not put back by a rollback (the snapshot taken first has them).
    }
};
