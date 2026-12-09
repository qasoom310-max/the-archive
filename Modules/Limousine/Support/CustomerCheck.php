<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Settings\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoBulkInvoice;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoReceipt;

/**
 * Bookings whose invoice or receipts may be under the wrong customer, for the
 * owner or accountant to settle one by one.
 *
 * Two sources:
 *  - invoices the 2026-12-08 repair moved onto their booking's customer. That
 *    repair took the BOOKING to be right; where the booking was the one in
 *    error (trip 26239: booked under Fursan, billed to Turbo Engineering) it
 *    moved a correct invoice, and its receipts, to the wrong customer. Its
 *    activity-log line says what each was moved from.
 *  - bookings entered here whose invoice or receipts name a different
 *    customer from the booking now.
 *
 * Nothing is decided here: the person picks which customer is right, and the
 * booking, its invoices and their receipts all go under that one. "Correct as
 * it is" records the state as checked; it comes back only if it changes.
 */
final class CustomerCheck
{
    /** Bookings checked, as booking id => the state that was confirmed. */
    public const DONE_KEY = 'limousine.customer_check.done';

    private const MAX_CASES = 100;

    /**
     * @return list<array{
     *     booking_id: int, booking: string, trips: string, customer_id: int|null,
     *     invoices: list<array{id: int, reference: string, customer_id: int|null, bulk: string|null, bulk_customer_id: int|null, moved_from: int|null}>,
     *     receipts: list<array{id: int, reference: string, customer_id: int|null, amount: float}>,
     *     customers: array<int, string>
     * }>
     */
    public function cases(): array
    {
        if (! Schema::hasTable('limo_invoices') || ! Schema::hasTable('limo_bookings')) {
            return [];
        }

        $movedFrom = $this->movedOnDecember8();
        $ids = array_values(array_unique([...$this->bookingsOf(array_keys($movedFrom)), ...$this->mismatchedBookings()]));
        if ($ids === []) {
            return [];
        }

        $bookings = LimoBooking::query()->with(['legs:id,legable_id,legable_type,reference'])->whereIn('id', $ids)->get()->keyBy('id');
        $invoices = LimoInvoice::query()->whereIn('booking_id', $ids)->get(['id', 'reference', 'booking_id', 'customer_id', 'bulk_invoice_id']);
        $receipts = LimoReceipt::query()
            ->where(fn ($q) => $q->whereIn('booking_id', $ids)->orWhereIn('invoice_id', $invoices->pluck('id')))
            ->get(['id', 'reference', 'booking_id', 'invoice_id', 'customer_id', 'amount']);
        $invoiceBooking = $invoices->pluck('booking_id', 'id');
        $bulks = LimoBulkInvoice::query()->whereIn('id', $invoices->pluck('bulk_invoice_id')->filter())->get(['id', 'reference', 'customer_id'])->keyBy('id');

        $done = $this->done();
        $cases = [];
        foreach ($ids as $id) {
            $booking = $bookings->get($id);
            if ($booking === null) {
                continue;
            }

            $case = [
                'booking_id' => (int) $booking->id,
                'booking' => (string) $booking->reference,
                'trips' => $booking->legs->pluck('reference')->filter()->implode(', '),
                'customer_id' => $booking->customer_id === null ? null : (int) $booking->customer_id,
                'invoices' => $invoices->where('booking_id', $id)->map(fn (LimoInvoice $i): array => [
                    'id' => (int) $i->id,
                    'reference' => (string) $i->reference,
                    'customer_id' => $i->customer_id === null ? null : (int) $i->customer_id,
                    'bulk' => $i->bulk_invoice_id === null ? null : (string) ($bulks->get($i->bulk_invoice_id)->reference ?? ''),
                    'bulk_customer_id' => $i->bulk_invoice_id === null ? null : (int) ($bulks->get($i->bulk_invoice_id)->customer_id ?? 0),
                    'moved_from' => $movedFrom[(string) $i->reference] ?? null,
                ])->values()->all(),
                'receipts' => $receipts
                    ->filter(fn (LimoReceipt $r): bool => (int) $r->booking_id === $id || (int) ($invoiceBooking[$r->invoice_id] ?? 0) === $id)
                    ->map(fn (LimoReceipt $r): array => [
                        'id' => (int) $r->id,
                        'reference' => (string) $r->reference,
                        'customer_id' => $r->customer_id === null ? null : (int) $r->customer_id,
                        'amount' => round((float) $r->amount, 3),
                    ])->values()->all(),
                'customers' => [],
            ];

            if (($done[(string) $id] ?? null) === $this->state($case)) {
                continue;
            }

            $cases[] = $case;
            if (count($cases) >= self::MAX_CASES) {
                break;
            }
        }

        return $this->withCustomerNames($cases);
    }

    /**
     * Put the booking, its invoices and their receipts under one customer.
     *
     * @throws ValidationException when an invoice sits in another customer's bulk invoice
     */
    public function putUnder(int $bookingId, int $customerId): void
    {
        $case = collect($this->cases())->firstWhere('booking_id', $bookingId);
        if ($case === null || ! array_key_exists($customerId, $case['customers'])) {
            throw ValidationException::withMessages(['check' => __('Pick one of the customers shown for this booking.')]);
        }

        foreach ($case['invoices'] as $invoice) {
            if ($invoice['bulk'] !== null && $invoice['bulk_customer_id'] !== $customerId) {
                throw ValidationException::withMessages(['check' => __(':invoice is in bulk invoice :bulk, which is for another customer. Cancel that bulk invoice first, then try again.', [
                    'invoice' => $invoice['reference'], 'bulk' => $invoice['bulk'],
                ])]);
            }
        }

        $name = $case['customers'][$customerId];
        $before = $this->describe($case);

        DB::transaction(function () use ($case, $customerId): void {
            // Quietly: each part is moved here, by the person's choice, not by
            // the "follow the old customer" rule of the model hooks.
            $booking = LimoBooking::query()->findOrFail($case['booking_id']);
            $booking->customer_id = $customerId;
            $booking->saveQuietly();

            $invoiceIds = array_column($case['invoices'], 'id');
            LimoInvoice::query()->whereIn('id', $invoiceIds)->update(['customer_id' => $customerId]);
            LimoReceipt::query()->whereIn('id', array_column($case['receipts'], 'id'))->update(['customer_id' => $customerId]);
        });

        app(ActivityLogger::class)->log(
            'updated',
            'Limousine invoices',
            'Booking ' . $case['booking'] . ' (trips ' . $case['trips'] . ') put under ' . $name . '. Before: ' . $before,
        );

        $fresh = collect($this->cases())->firstWhere('booking_id', $bookingId);
        if ($fresh !== null) {
            $this->markDone($fresh);
        }
    }

    /** "Correct as it is": hide this booking until any of its customers change. */
    public function confirm(int $bookingId): void
    {
        $case = collect($this->cases())->firstWhere('booking_id', $bookingId);
        if ($case === null) {
            return;
        }

        $this->markDone($case);
        app(ActivityLogger::class)->log(
            'updated',
            'Limousine invoices',
            'Booking ' . $case['booking'] . ' (trips ' . $case['trips'] . ') checked and kept: ' . $this->describe($case),
        );
    }

    /**
     * Record these bookings as checked, as they stand now, without a log line
     * each: for a correction the caller has already logged.
     *
     * @param  list<int>  $bookingIds
     */
    public function markChecked(array $bookingIds): void
    {
        foreach ($this->cases() as $case) {
            if (in_array($case['booking_id'], $bookingIds, true)) {
                $this->markDone($case);
            }
        }
    }

    /**
     * What the 2026-12-08 repair moved, from its activity-log line:
     * "INV/01234 (customer 12 → 34)".
     *
     * @return array<string, int|null> invoice reference => customer it was moved from
     */
    private function movedOnDecember8(): array
    {
        if (! Schema::hasTable('activity_logs')) {
            return [];
        }

        $out = [];
        // The repair ran with the deploy of 8 December; bounding by date and
        // subject keeps this off the rest of a large log.
        $lines = DB::table('activity_logs')
            ->where('created_at', '>=', '2026-12-08 00:00:00')
            ->where('subject', 'Limousine invoices')
            ->where('description', 'like', "%moved to their booking's customer:%")
            ->pluck('description');
        foreach ($lines as $line) {
            preg_match_all('/(\S+) \(customer (\d+|none) → (\d+)\)/u', (string) $line, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                $out[$hit[1]] = $hit[2] === 'none' ? null : (int) $hit[2];
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $references
     * @return list<int>
     */
    private function bookingsOf(array $references): array
    {
        if ($references === []) {
            return [];
        }

        return LimoInvoice::query()->whereIn('reference', $references)->whereNotNull('booking_id')
            ->pluck('booking_id')->map(static fn ($id): int => (int) $id)->all();
    }

    /**
     * Bookings entered here whose invoice or receipts name another customer.
     *
     * @return list<int>
     */
    private function mismatchedBookings(): array
    {
        $byInvoice = DB::table('limo_invoices as i')
            ->join('limo_bookings as b', 'b.id', '=', 'i.booking_id')
            ->whereNull('b.imported_at')
            ->whereNotNull('b.customer_id')
            ->whereRaw('(i.customer_id IS NULL OR i.customer_id <> b.customer_id)')
            ->orderByDesc('b.id')->limit(self::MAX_CASES * 2)
            ->pluck('b.id');

        $byReceipt = DB::table('limo_receipts as r')
            ->join('limo_bookings as b', 'b.id', '=', 'r.booking_id')
            ->whereNull('b.imported_at')
            ->whereNotNull('b.customer_id')
            ->whereNotNull('r.customer_id')
            ->whereColumn('r.customer_id', '<>', 'b.customer_id')
            ->orderByDesc('b.id')->limit(self::MAX_CASES * 2)
            ->pluck('b.id');

        return $byInvoice->merge($byReceipt)->map(static fn ($id): int => (int) $id)->unique()->sortDesc()->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     * @return list<array<string, mixed>>
     */
    private function withCustomerNames(array $cases): array
    {
        $ids = [];
        foreach ($cases as $case) {
            $ids[] = $case['customer_id'];
            foreach ($case['invoices'] as $i) {
                $ids[] = $i['customer_id'];
                $ids[] = $i['moved_from'];
            }
            foreach ($case['receipts'] as $r) {
                $ids[] = $r['customer_id'];
            }
        }
        $names = LimoCustomer::query()->whereIn('id', array_filter(array_unique($ids)))->pluck('name', 'id');

        foreach ($cases as $k => $case) {
            $mine = [$case['customer_id'], ...array_column($case['invoices'], 'customer_id'), ...array_column($case['invoices'], 'moved_from'), ...array_column($case['receipts'], 'customer_id')];
            $customers = [];
            foreach ($mine as $id) {
                if ($id !== null && isset($names[$id])) {
                    $customers[(int) $id] = (string) $names[$id];
                }
            }
            $cases[$k]['customers'] = $customers;
        }

        return $cases;
    }

    /** @param  array<string, mixed>  $case */
    private function state(array $case): string
    {
        $parts = ['b' . ($case['customer_id'] ?? '-')];
        foreach ($case['invoices'] as $i) {
            $parts[] = 'i' . $i['id'] . ':' . ($i['customer_id'] ?? '-');
        }
        foreach ($case['receipts'] as $r) {
            $parts[] = 'r' . $r['id'] . ':' . ($r['customer_id'] ?? '-');
        }

        return implode(',', $parts);
    }

    /** @param  array<string, mixed>  $case */
    private function describe(array $case): string
    {
        $name = fn (?int $id): string => $id === null ? '—' : ($case['customers'][$id] ?? ('#' . $id));
        $parts = ['booking ' . $name($case['customer_id'])];
        foreach ($case['invoices'] as $i) {
            $parts[] = $i['reference'] . ' ' . $name($i['customer_id']);
        }
        foreach ($case['receipts'] as $r) {
            $parts[] = $r['reference'] . ' ' . $name($r['customer_id']);
        }

        return implode('; ', $parts);
    }

    /** @return array<string, string> */
    private function done(): array
    {
        $raw = Setting::get(self::DONE_KEY, '{}');
        $data = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($data) ? array_map('strval', $data) : [];
    }

    /** @param  array<string, mixed>  $case */
    private function markDone(array $case): void
    {
        $done = $this->done();
        $done[(string) $case['booking_id']] = $this->state($case);
        Setting::set(self::DONE_KEY, (string) json_encode($done));
    }
}
