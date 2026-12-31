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
 * 68 trips of Al Anood (January and February 2026, brought over from the
 * old system) marked paid (the owner, 2026-12-31), in the Wanaan Car Rental
 * database only. The customer paid them in the old system and the receipts
 * were written there, so NO receipt is made here.
 *
 * The Unpaid tab looks at the money, not the paid mark alone: a trip with part
 * of its fare taken stays in it whatever the mark says. So the booking's
 * advance is raised to its fare (what the customer paid, outside this ERP),
 * the way linking old receipts raises it, and the booking is marked paid.
 * Written straight to the table: no invoice receipt, no hook, no new number.
 *
 *  - Only a trip whose booking is Al Anood's. Any other customer's trip
 *    with one of these numbers is left alone.
 *  - A booking holding another live trip that is NOT on the list is left
 *    alone: marking it paid would mark that trip paid too.
 *  - A snapshot is taken first; each booking changed is written to the
 *    activity log, and numbers not found or skipped to the app log.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TRIPS = [
        '10135', '10136', '10137', '10138', '10139', '10140', '10141', '10142', '10143', '10144',
        '10145', '10146', '10147', '10148', '10149', '10150', '10151', '10152', '10153', '10154',
        '10155', '10156', '10157', '10158', '10159', '10160', '10161', '10162', '10163', '10164',
        '10165', '10166', '10167', '10168', '10169', '10171', '10174', '10175', '10176', '10177',
        '10178', '10179', '10180', '10181', '10182', '10183', '10184', '10185', '10186', '10187',
        '10188', '10189', '10190', '10191', '10192', '10193', '10194', '10195', '10196', '10197',
        '10198', '10199', '10202', '10203', '10204', '10205', '10207', '10208',
    ];

    private const CUSTOMER = 'alanood';

    private const WANAAN_VAT = '220015215500002';

    public function up(): void
    {
        if (! Schema::hasTable('limo_legs') || ! Schema::hasTable('limo_bookings') || ! $this->isWanaanCarRental()) {
            return;
        }

        $morph = (new LimoBooking())->getMorphClass();
        $legs = LimoLeg::query()
            ->whereIn('reference', self::TRIPS)
            ->where('legable_type', $morph)
            ->where('status', '!=', LimoLeg::STATUS_CANCELLED)
            ->get(['id', 'reference', 'legable_id']);

        $bookings = LimoBooking::query()->whereIn('id', $legs->pluck('legable_id')->unique())->get()->keyBy('id');

        $listed = array_flip(self::TRIPS);
        $toPay = [];       // booking id => list of trip numbers
        $otherCustomer = [];
        $sharedBooking = [];
        foreach ($legs as $leg) {
            $booking = $bookings->get($leg->legable_id);
            $customer = $booking instanceof LimoBooking ? $booking->customer()->first() : null;
            if (! $booking instanceof LimoBooking || $customer === null || ! $this->isCustomer((string) $customer->name)) {
                $otherCustomer[] = (string) $leg->reference;

                continue;
            }
            $toPay[$booking->id][] = (string) $leg->reference;
        }

        foreach (array_keys($toPay) as $bookingId) {
            $others = LimoLeg::query()
                ->where('legable_type', $morph)->where('legable_id', $bookingId)
                ->where('status', '!=', LimoLeg::STATUS_CANCELLED)
                ->pluck('reference')
                ->filter(static fn (mixed $ref): bool => ! isset($listed[(string) $ref]));
            if ($others->isNotEmpty()) {
                $sharedBooking[] = implode(', ', $toPay[$bookingId]) . ' (booking also holds ' . $others->implode(', ') . ')';
                unset($toPay[$bookingId]);
            }
        }

        $found = $legs->pluck('reference')->map(static fn (mixed $r): string => (string) $r)->all();
        $missing = array_values(array_diff(self::TRIPS, $found));
        if ($missing !== [] || $otherCustomer !== [] || $sharedBooking !== []) {
            Log::warning('Al Anood old-system trips: some not marked paid', [
                'not_found' => $missing, 'other_customer' => $otherCustomer, 'booking_has_other_trips' => $sharedBooking,
            ]);
        }
        if ($toPay === []) {
            Log::info('Al Anood old-system trips: nothing to mark paid.');

            return;
        }

        app(DatabaseBackup::class)->snapshot();

        $changed = [];
        DB::transaction(function () use ($toPay, &$changed): void {
            foreach ($toPay as $bookingId => $trips) {
                $booking = LimoBooking::query()->lockForUpdate()->find($bookingId);
                if ($booking === null || $booking->netAmount() <= 0) {
                    continue;
                }
                $fare = $booking->netAmount();
                $before = (float) $booking->advance;
                $update = ['payment_status' => LimoBooking::PAYMENT_PAID];
                if ($before + 0.0005 < $fare) {
                    $update['advance'] = $fare;
                }
                DB::table('limo_bookings')->where('id', $bookingId)->update($update);
                $changed[] = [
                    'reference' => (string) $booking->reference,
                    'trips' => $trips,
                    'fare' => $fare,
                    'before' => $before,
                ];
            }
        });

        foreach ($changed as $row) {
            app(ActivityLogger::class)->log(
                'updated',
                'Booking ' . $row['reference'],
                'Marked paid at the owner\'s request: trip ' . implode(', ', $row['trips'])
                    . ' of Al Anood was paid in the old system (receipt written there, none made here). '
                    . 'Received ' . ValueFormat::money($row['before']) . ' → ' . ValueFormat::money($row['fare']) . '.',
            );
        }
        Log::info('Al Anood old-system trips marked paid', ['bookings' => count($changed), 'rows' => $changed]);
    }

    private function isCustomer(string $name): bool
    {
        return str_contains((string) preg_replace('/[^a-z]/', '', strtolower($name)), self::CUSTOMER);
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
        // Not undone by a rollback (the snapshot taken first has the old values).
    }
};
