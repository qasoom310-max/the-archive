<?php

declare(strict_types=1);

use App\Erp\Activity\ActivityLogger;
use App\Erp\Backup\DatabaseBackup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Support\CustomerCheck;

/**
 * Work for Turbo Engineering that ended up under Fursan (the owner, 2026-12-09).
 *
 * Trip 26239 and others were booked through Fursan but are Turbo Engineering's.
 * The 2026-12-08 repair (950091) took the booking's customer to be right and
 * moved their invoices, and the receipts with them, from Turbo Engineering to
 * Fursan. This puts them back, and the booking with them, so the whole job
 * (booking, invoices, receipts) is under Turbo Engineering.
 *
 * Which bookings: trip 26239, and every booking whose invoice 950091 moved from
 * Turbo Engineering to a Fursan customer (read from its activity-log line).
 * Only what is under Fursan moves. A booking with an invoice in a bulk invoice
 * that is not Turbo Engineering's is left whole and logged: that bulk invoice
 * has to be cancelled first (Invoices → Check them). Nothing happens unless
 * exactly one customer is named Turbo Engineering.
 */
return new class extends Migration
{
    private const TRIP = '26239';

    public function up(): void
    {
        if (! Schema::hasTable('limo_invoices') || ! Schema::hasTable('limo_bookings') || ! Schema::hasTable('limo_receipts')) {
            return;
        }

        $customers = (new LimoCustomer())->getTable();
        if (! Schema::hasTable($customers)) {
            return;
        }

        $turbo = DB::table($customers)->whereRaw('LOWER(name) LIKE ?', ['%turbo%engineering%'])->pluck('id');
        $fursan = DB::table($customers)->whereRaw('LOWER(name) LIKE ?', ['%fursan%'])->pluck('id')
            ->map(static fn ($id): int => (int) $id)->all();
        if ($turbo->count() !== 1 || $fursan === []) {
            if ($turbo->count() > 1) {
                Log::warning('Turbo Engineering fix skipped: more than one customer is named Turbo Engineering.', ['ids' => $turbo->all()]);
            }

            return;
        }
        $turboId = (int) $turbo->first();

        $bookingIds = array_values(array_unique([...$this->bookingsOfTrip(), ...$this->movedFromTurbo($turboId, $fursan)]));
        if ($bookingIds === []) {
            return;
        }

        $hasBulk = Schema::hasColumn('limo_invoices', 'bulk_invoice_id') && Schema::hasTable('limo_bulk_invoices');
        $plans = [];
        $blocked = [];
        foreach ($bookingIds as $bookingId) {
            $plan = $this->plan($bookingId, $turboId, $fursan, $hasBulk);
            if ($plan === null) {
                continue;
            }
            if ($plan['blocked'] !== []) {
                $blocked[] = $plan['booking'] . ' (' . implode(', ', $plan['blocked']) . ')';

                continue;
            }
            $plans[] = $plan;
        }

        if ($blocked !== []) {
            Log::warning('Turbo Engineering fix: left alone, an invoice is in another customer\'s bulk invoice', ['bookings' => $blocked]);
        }
        if ($plans === []) {
            return;
        }

        app(DatabaseBackup::class)->snapshot();

        DB::transaction(function () use ($plans, $turboId): void {
            foreach ($plans as $plan) {
                if ($plan['booking_moves']) {
                    DB::table('limo_bookings')->where('id', $plan['booking_id'])->update(['customer_id' => $turboId]);
                }
                DB::table('limo_invoices')->whereIn('id', $plan['invoice_ids'])->update(['customer_id' => $turboId]);
                DB::table('limo_receipts')->whereIn('id', $plan['receipt_ids'])->update(['customer_id' => $turboId]);
            }
        });

        $lines = array_map(static fn (array $p): string => $p['booking'] . ': ' . $p['describe'], $plans);
        Log::info('Moved back from Fursan to Turbo Engineering', ['bookings' => $lines]);
        app(ActivityLogger::class)->log(
            'updated',
            'Limousine invoices',
            count($plans) . ' booking(s) put back under Turbo Engineering from Fursan: ' . implode(' | ', $lines)
                . ($blocked === [] ? '' : '. Left alone (in a bulk invoice): ' . implode(', ', $blocked)),
        );

        // They are settled: keep them off the "Check invoice customers" page.
        app(CustomerCheck::class)->markChecked(array_column($plans, 'booking_id'));
    }

    public function down(): void
    {
        // A correction of which customer a job belongs to is not undone by a rollback.
    }

    /** @return list<int> */
    private function bookingsOfTrip(): array
    {
        if (! Schema::hasTable('limo_legs')) {
            return [];
        }

        $hasPrevious = Schema::hasColumn('limo_legs', 'previous_reference');

        return DB::table('limo_legs')
            ->where('legable_type', (new LimoBooking())->getMorphClass())
            ->where(static function ($q) use ($hasPrevious): void {
                $q->where('reference', self::TRIP);
                if ($hasPrevious) {
                    $q->orWhere('previous_reference', self::TRIP);
                }
            })
            ->pluck('legable_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * Bookings whose invoice the 2026-12-08 repair moved from Turbo Engineering
     * to Fursan. Its line reads "INV/01234 (customer 12 → 34)".
     *
     * @param  list<int>  $fursan
     * @return list<int>
     */
    private function movedFromTurbo(int $turboId, array $fursan): array
    {
        if (! Schema::hasTable('activity_logs')) {
            return [];
        }

        $references = [];
        $lines = DB::table('activity_logs')
            ->where('created_at', '>=', '2026-12-08 00:00:00')
            ->where('subject', 'Limousine invoices')
            ->where('description', 'like', "%moved to their booking's customer:%")
            ->pluck('description');
        foreach ($lines as $line) {
            preg_match_all('/(\S+) \(customer (\d+|none) → (\d+)\)/u', (string) $line, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                if ($hit[2] === (string) $turboId && in_array((int) $hit[3], $fursan, true)) {
                    $references[] = $hit[1];
                }
            }
        }
        if ($references === []) {
            return [];
        }

        return DB::table('limo_invoices')->whereIn('reference', array_values(array_unique($references)))
            ->whereNotNull('booking_id')
            ->pluck('booking_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * What would move for one booking: only the parts under Fursan.
     *
     * @param  list<int>  $fursan
     * @return array{booking_id: int, booking: string, booking_moves: bool, invoice_ids: list<int>, receipt_ids: list<int>, blocked: list<string>, describe: string}|null
     */
    private function plan(int $bookingId, int $turboId, array $fursan, bool $hasBulk): ?array
    {
        $booking = DB::table('limo_bookings')->where('id', $bookingId)->first(['id', 'reference', 'customer_id']);
        if ($booking === null) {
            return null;
        }

        $isFursan = static fn ($id): bool => $id !== null && in_array((int) $id, $fursan, true);

        /** @var Collection<int, object> $invoices */
        $invoices = DB::table('limo_invoices')->where('booking_id', $bookingId)
            ->get($hasBulk ? ['id', 'reference', 'customer_id', 'bulk_invoice_id'] : ['id', 'reference', 'customer_id']);
        $invoiceIds = $invoices->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $moveInvoices = [];
        $blocked = [];
        foreach ($invoices as $invoice) {
            if (! $isFursan($invoice->customer_id)) {
                continue;
            }
            $bulkId = $hasBulk ? ($invoice->bulk_invoice_id ?? null) : null;
            if ($bulkId !== null) {
                $bulk = DB::table('limo_bulk_invoices')->where('id', $bulkId)->first(['reference', 'customer_id', 'cancelled_at']);
                if ($bulk !== null && $bulk->cancelled_at === null && (int) $bulk->customer_id !== $turboId) {
                    $blocked[] = $invoice->reference . ' in ' . $bulk->reference;

                    continue;
                }
            }
            $moveInvoices[] = (int) $invoice->id;
        }

        $receipts = DB::table('limo_receipts')
            ->where(static fn ($q) => $q->where('booking_id', $bookingId)->orWhereIn('invoice_id', $invoiceIds === [] ? [0] : $invoiceIds))
            ->get(['id', 'reference', 'customer_id']);
        $moveReceipts = $receipts->filter(static fn ($r): bool => $isFursan($r->customer_id))
            ->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();

        $bookingMoves = $isFursan($booking->customer_id);
        if (! $bookingMoves && $moveInvoices === [] && $moveReceipts === [] && $blocked === []) {
            return null;
        }

        $describe = ($bookingMoves ? 'booking' : 'booking already elsewhere')
            . ($moveInvoices === [] ? '' : ', invoices ' . $invoices->whereIn('id', $moveInvoices)->pluck('reference')->implode(', '))
            . ($moveReceipts === [] ? '' : ', receipts ' . $receipts->whereIn('id', $moveReceipts)->pluck('reference')->implode(', '));

        return [
            'booking_id' => (int) $booking->id,
            'booking' => (string) ($booking->reference ?? ('#' . $booking->id)),
            'booking_moves' => $bookingMoves,
            'invoice_ids' => $moveInvoices,
            'receipt_ids' => $moveReceipts,
            'blocked' => $blocked,
            'describe' => $describe,
        ];
    }
};
