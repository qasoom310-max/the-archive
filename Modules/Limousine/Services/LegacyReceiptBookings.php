<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Support\LegacyInvoiceBookings;
use Throwable;

/**
 * Give the old system's receipts the trip they name (the owner, 2026-12-30).
 *
 * The receipts register of the old system was brought over before its
 * bookings were, so every one of those receipts was saved alone: no trip, no
 * invoice, only the words "Booking #N (not on file)" in its notes
 * ({@see \Modules\Limousine\Support\LegacyReceiptImporter}). The bookings are
 * on file now, under the same numbers. This finishes what the import would
 * have done had they come first.
 *
 * The trip link is given whenever the receipt and the trip agree: the trip is
 * on file, it came from the old system and it belongs to the same customer.
 *
 * The invoice link is given only when it is certain and changes nothing but
 * the invoice: the trip is not cancelled, exactly one invoice bills it (its
 * own, or one the old system raised for several trips), that invoice is the
 * same customer's, the invoice would not hold more than its total, and no
 * trip reads differently afterwards. Anything else keeps the trip link alone
 * and is counted under its reason, for a person to decide.
 *
 * No amount, date or customer of any receipt is touched, so money by day
 * stays as it was. The list of trips still to be paid must come out exactly
 * the same: if it would not, everything is undone and nothing is saved.
 *
 * Safe to run again: only receipts with no trip and no invoice are looked at.
 */
final class LegacyReceiptBookings
{
    /** The importer's own words for a receipt whose booking was not on file yet. */
    private const NOTE = '/Booking #(\d+) \(not on file\)/';

    /** How many lines of each list the report carries. */
    private const LIST_LINES = 5000;

    public const LEFT_NO_BOOKING = 'no_booking';

    public const LEFT_NOT_IMPORTED = 'not_imported';

    public const LEFT_OTHER_CUSTOMER = 'other_customer';

    public const TRIP_ONLY_NO_INVOICE = 'no_invoice';

    public const TRIP_ONLY_CANCELLED = 'cancelled';

    public const TRIP_ONLY_SEVERAL = 'several_invoices';

    public const TRIP_ONLY_INVOICE_CUSTOMER = 'invoice_other_customer';

    public const TRIP_ONLY_OVER_TOTAL = 'over_total';

    public const TRIP_ONLY_TRIP_CHANGES = 'trip_would_change';

    public function __construct(private readonly AccountPayment $accounts, private readonly LimoQueueRows $queue) {}

    /**
     * Tie them. With $save false the same path is taken and then every write
     * is thrown away, so the figures returned are exactly what saving does.
     *
     * @return array{
     *     found: array{count: int, amount: float},
     *     tied: array{count: int, amount: float},
     *     to_invoice: array{count: int, amount: float},
     *     invoices: array{touched: int, paid: int, part: int},
     *     trip_only: array<string, array{count: int, amount: float}>,
     *     left: array<string, array{count: int, amount: float}>,
     *     lists: array<string, list<string>>,
     *     before: array<string, float|int>,
     *     after: array<string, float|int>,
     *     customers: list<array{name: string, before: float, after: float}>
     * }
     *
     * @throws LogicException when the list of trips still to be paid would change
     */
    public function tie(bool $save): array
    {
        $report = [
            'found' => ['count' => 0, 'amount' => 0.0],
            'tied' => ['count' => 0, 'amount' => 0.0],
            'to_invoice' => ['count' => 0, 'amount' => 0.0],
            'invoices' => ['touched' => 0, 'paid' => 0, 'part' => 0],
            'trip_only' => [],
            'left' => [],
            'lists' => [],
            'before' => [],
            'after' => [],
            'customers' => [],
        ];

        DB::beginTransaction();

        try {
            $report['before'] = $this->controls();
            $owedBefore = $this->owedByCustomer();

            $this->work($report);

            $report['after'] = $this->controls();
            foreach (['unpaid_trips', 'unpaid_bookings', 'unpaid_total', 'receipts', 'receipts_total'] as $fixed) {
                if (abs((float) $report['after'][$fixed] - (float) $report['before'][$fixed]) > 0.0005) {
                    throw new LogicException("Tying the old receipts would change {$fixed}: {$report['before'][$fixed]} before, {$report['after'][$fixed]} after.");
                }
            }
            $report['customers'] = $this->moved($owedBefore, $this->owedByCustomer());
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $save ? DB::commit() : DB::rollBack();

        return $report;
    }

    /**
     * Take the links off again: every receipt whose notes still say its
     * booking was "not on file" and that now sits on that very booking. Its
     * invoice is worked out again from the receipts it keeps.
     *
     * @return array{count: int, amount: float, invoices: int}
     */
    public function untie(bool $save): array
    {
        $done = ['count' => 0, 'amount' => 0.0, 'invoices' => 0];

        DB::beginTransaction();

        try {
            $invoices = [];
            $rows = DB::table('limo_receipts')
                ->whereNotNull('booking_id')
                ->where('notes', 'like', '%(not on file)%')
                ->orderBy('id')
                ->get(['id', 'amount', 'notes', 'booking_id', 'invoice_id']);

            foreach ($rows as $row) {
                if (preg_match(self::NOTE, (string) $row->notes, $m) !== 1 || (int) $m[1] !== (int) $row->booking_id) {
                    continue;
                }
                DB::table('limo_receipts')->where('id', $row->id)->update(['booking_id' => null, 'invoice_id' => null]);
                if ($row->invoice_id !== null) {
                    $invoices[(int) $row->invoice_id] = true;
                }
                $done['count']++;
                $done['amount'] = round($done['amount'] + (float) $row->amount, 3);
            }

            foreach (array_keys($invoices) as $id) {
                LimoInvoice::query()->find($id)?->recomputePaid();
                $done['invoices']++;
            }
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $save ? DB::commit() : DB::rollBack();

        return $done;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function work(array &$report): void
    {
        // Each receipt under the booking number its notes name.
        $byBooking = [];
        $rows = DB::table('limo_receipts')
            ->whereNull('booking_id')
            ->whereNull('invoice_id')
            ->where('notes', 'like', '%(not on file)%')
            ->orderBy('id')
            ->get(['id', 'reference', 'amount', 'notes', 'customer_id']);
        foreach ($rows as $row) {
            if (preg_match(self::NOTE, (string) $row->notes, $m) !== 1) {
                continue;
            }
            $byBooking[(int) $m[1]][] = $row;
            $this->count($report['found'], (float) $row->amount);
        }
        if ($byBooking === []) {
            return;
        }

        $bookings = [];
        foreach (array_chunk(array_keys($byBooking), 500) as $ids) {
            foreach (DB::table('limo_bookings')->whereIn('id', $ids)->get(['id', 'reference', 'customer_id', 'imported_at', 'status']) as $b) {
                $bookings[(int) $b->id] = $b;
            }
        }

        [$own, $shared] = $this->invoicesByBooking();
        $names = [];

        // Which receipts get the trip, and which invoice (if any) they are meant for.
        $tripOnly = [];   // reason => list of [booking id, receipts]
        $planned = [];    // invoice id => list of [booking id, receipts]
        foreach ($byBooking as $bookingId => $receipts) {
            $booking = $bookings[$bookingId] ?? null;
            if ($booking === null || $booking->imported_at === null) {
                $reason = $booking === null ? self::LEFT_NO_BOOKING : self::LEFT_NOT_IMPORTED;
                foreach ($receipts as $r) {
                    $this->bucket($report['left'], $reason, (float) $r->amount);
                }

                continue;
            }

            $same = [];
            foreach ($receipts as $r) {
                if ($r->customer_id !== null && $booking->customer_id !== null && (int) $r->customer_id === (int) $booking->customer_id) {
                    $same[] = $r;

                    continue;
                }
                $this->bucket($report['left'], self::LEFT_OTHER_CUSTOMER, (float) $r->amount);
                $this->listed($report['lists'], self::LEFT_OTHER_CUSTOMER, sprintf('%s %s | receipt under "%s" | trip %s under "%s"',
                    (string) $r->reference, $this->money((float) $r->amount),
                    $this->name($names, $r->customer_id), $this->bookingLabel($booking), $this->name($names, $booking->customer_id)));
            }
            if ($same === []) {
                continue;
            }

            $candidates = array_merge($own[$bookingId] ?? [], $shared[$bookingId] ?? []);
            $reason = match (true) {
                $booking->status === LimoBooking::STATUS_CANCELLED => self::TRIP_ONLY_CANCELLED,
                $candidates === [] => self::TRIP_ONLY_NO_INVOICE,
                count($candidates) > 1 => self::TRIP_ONLY_SEVERAL,
                (int) $candidates[0]->customer_id !== (int) $booking->customer_id => self::TRIP_ONLY_INVOICE_CUSTOMER,
                default => null,
            };

            if ($reason !== null) {
                $tripOnly[$reason][] = [$bookingId, $same];
                if ($reason === self::TRIP_ONLY_SEVERAL) {
                    $this->listed($report['lists'], $reason, sprintf('trip %s "%s" | old receipts %s | invoices: %s',
                        $this->bookingLabel($booking), $this->name($names, $booking->customer_id), $this->money($this->sum($same)),
                        implode(', ', array_map(static fn (object $i): string => (string) ($i->reference ?? '#' . $i->id), $candidates))));
                }

                continue;
            }

            $planned[(int) $candidates[0]->id][] = [$bookingId, $same];
        }

        foreach ($planned as $invoiceId => $groups) {
            $reason = $this->tieToInvoice($invoiceId, $groups, $report, $names);
            if ($reason !== null) {
                foreach ($groups as $group) {
                    $tripOnly[$reason][] = $group;
                }
            }
        }

        foreach ($tripOnly as $reason => $groups) {
            foreach ($groups as [$bookingId, $receipts]) {
                DB::table('limo_receipts')->whereIn('id', array_map(static fn (object $r): int => (int) $r->id, $receipts))
                    ->whereNull('booking_id')
                    ->update(['booking_id' => $bookingId]);
                foreach ($receipts as $r) {
                    $this->bucket($report['trip_only'], $reason, (float) $r->amount);
                    $this->count($report['tied'], (float) $r->amount);
                }
            }
        }

        ksort($report['trip_only']);
        ksort($report['left']);
    }

    /**
     * Put these receipts on their trips AND on the invoice that bills them.
     * Returns null when done, or the reason the invoice link was not given
     * (the caller then gives the trip link alone).
     *
     * @param  list<array{0: int, 1: list<object>}>  $groups
     * @param  array<string, mixed>  $report
     * @param  array<int, string>  $names
     */
    private function tieToInvoice(int $invoiceId, array $groups, array &$report, array &$names): ?string
    {
        $invoice = LimoInvoice::query()->find($invoiceId);
        if ($invoice === null) {
            return self::TRIP_ONLY_NO_INVOICE;
        }

        $amount = 0.0;
        foreach ($groups as [, $receipts]) {
            $amount += $this->sum($receipts);
        }
        $amount = round($amount, 3);
        $already = round((float) DB::table('limo_receipts')->where('invoice_id', $invoiceId)->sum('amount'), 3);
        $label = sprintf('%s "%s" | total %s | already paid on it %s | old receipts %s',
            (string) ($invoice->reference ?? '#' . $invoice->id), $this->name($names, $invoice->customer_id),
            $this->money((float) $invoice->total), $this->money($already), $this->money($amount));

        if ($already + $amount > (float) $invoice->total + 0.0005) {
            $this->listed($report['lists'], self::TRIP_ONLY_OVER_TOTAL, $label);

            return self::TRIP_ONLY_OVER_TOTAL;
        }

        try {
            DB::transaction(function () use ($invoice, $groups): void {
                // Only the trip the invoice is tied to reads its paid figure.
                $trip = $invoice->booking_id !== null ? LimoBooking::query()->find($invoice->booking_id) : null;
                $before = $trip !== null ? [$trip->paymentState(), $trip->stillOwed()] : null;

                foreach ($groups as [$bookingId, $receipts]) {
                    DB::table('limo_receipts')->whereIn('id', array_map(static fn (object $r): int => (int) $r->id, $receipts))
                        ->whereNull('booking_id')->whereNull('invoice_id')
                        ->update(['booking_id' => $bookingId, 'invoice_id' => $invoice->id]);
                }
                $invoice->recomputePaid();

                $trip = $trip?->fresh();
                if ($trip !== null && $before !== null
                    && ($trip->paymentState() !== $before[0] || abs($trip->stillOwed() - $before[1]) > 0.0005)) {
                    throw new TripWouldChange(sprintf('%s to %s, still owed %s to %s',
                        $before[0], $trip->paymentState(), $this->money($before[1]), $this->money($trip->stillOwed())));
                }
            });
        } catch (TripWouldChange $e) {
            $invoice->refresh();
            $this->listed($report['lists'], self::TRIP_ONLY_TRIP_CHANGES, $label . ' | trip would go from ' . $e->getMessage());

            return self::TRIP_ONLY_TRIP_CHANGES;
        }

        $invoice->refresh();
        $report['invoices']['touched']++;
        $report['invoices'][$invoice->status === LimoInvoice::STATUS_PAID ? 'paid' : 'part']++;
        foreach ($groups as [, $receipts]) {
            foreach ($receipts as $r) {
                $this->count($report['to_invoice'], (float) $r->amount);
                $this->count($report['tied'], (float) $r->amount);
            }
        }

        return null;
    }

    /**
     * The invoices that bill each booking: its own (tied to it), and the ones
     * the old system raised for several trips, which only name it in their
     * notes.
     *
     * @return array{0: array<int, list<object>>, 1: array<int, list<object>>}
     */
    private function invoicesByBooking(): array
    {
        $own = [];
        foreach (DB::table('limo_invoices')->whereNotNull('booking_id')->get(['id', 'reference', 'booking_id', 'customer_id']) as $i) {
            $own[(int) $i->booking_id][] = $i;
        }

        $shared = [];
        $rows = DB::table('limo_invoices')->whereNull('booking_id')->where('notes', 'like', '%Bookings:%')
            ->get(['id', 'reference', 'notes', 'customer_id']);
        foreach ($rows as $i) {
            foreach (LegacyInvoiceBookings::ids($i->notes) as $bookingId) {
                $shared[$bookingId][] = $i;
            }
        }

        return [$own, $shared];
    }

    /**
     * The figures that tell whether anything moved.
     *
     * @return array<string, float|int>
     */
    private function controls(): array
    {
        $owing = LimoBooking::query()->owing()->withInvoicesPaid()->where('status', '!=', LimoBooking::STATUS_CANCELLED)->get();
        $left = DB::table('limo_invoices')->whereRaw('total - amount_paid > 0.0005');

        return [
            'receipts' => (int) DB::table('limo_receipts')->count(),
            'receipts_total' => round((float) DB::table('limo_receipts')->sum('amount'), 3),
            'unpaid_trips' => $this->queue->unpaidCount(),
            'unpaid_bookings' => $owing->count(),
            'unpaid_total' => round((float) $owing->sum(static fn (LimoBooking $b): float => $b->amountOwed()), 3),
            'invoices_open' => (int) (clone $left)->count(),
            'invoices_left' => round((float) (clone $left)->sum(DB::raw('total - amount_paid')), 3),
            'invoices_paid' => (int) DB::table('limo_invoices')->where('status', LimoInvoice::STATUS_PAID)->count(),
        ];
    }

    /**
     * What each customer's bills can still take, and what sits on them but is
     * not counted because the trip is already paid.
     *
     * @return array<int, array{name: string, owed: float, elsewhere: float}>
     */
    private function owedByCustomer(): array
    {
        $out = [];
        $customers = LimoCustomer::query()->whereIn('id', DB::table('limo_invoices')->whereNotNull('customer_id')->select('customer_id'))->get();
        foreach ($customers as $customer) {
            $position = $this->accounts->position($customer);
            $out[(int) $customer->id] = ['name' => (string) $customer->name, 'owed' => $position['owed'], 'elsewhere' => $position['paidElsewhere']];
        }

        return $out;
    }

    /**
     * The customers whose "can still be taken" figure is not what it was.
     *
     * @param  array<int, array{name: string, owed: float, elsewhere: float}>  $before
     * @param  array<int, array{name: string, owed: float, elsewhere: float}>  $after
     * @return list<array{name: string, before: float, after: float}>
     */
    private function moved(array $before, array $after): array
    {
        $this->totals = [
            'owed_before' => round(array_sum(array_column($before, 'owed')), 3),
            'owed_after' => round(array_sum(array_column($after, 'owed')), 3),
            'elsewhere_before' => round(array_sum(array_column($before, 'elsewhere')), 3),
            'elsewhere_after' => round(array_sum(array_column($after, 'elsewhere')), 3),
        ];

        $moved = [];
        foreach ($before as $id => $row) {
            $now = $after[$id]['owed'] ?? 0.0;
            if (abs($now - $row['owed']) > 0.0005) {
                $moved[] = ['name' => $row['name'], 'before' => $row['owed'], 'after' => $now];
            }
        }
        usort($moved, static fn (array $a, array $b): int => ($b['before'] - $b['after']) <=> ($a['before'] - $a['after']));

        return $moved;
    }

    /** @var array<string, float> */
    private array $totals = [];

    /**
     * All customers together, before and after: what their bills can take,
     * and what is on bills but not counted. Filled by {@see tie()}.
     *
     * @return array<string, float>
     */
    public function customerTotals(): array
    {
        return $this->totals;
    }

    /**
     * @param  array{count: int, amount: float}  $into
     */
    private function count(array &$into, float $amount): void
    {
        $into['count']++;
        $into['amount'] = round($into['amount'] + $amount, 3);
    }

    /**
     * @param  array<string, array{count: int, amount: float}>  $buckets
     */
    private function bucket(array &$buckets, string $reason, float $amount): void
    {
        $buckets[$reason] ??= ['count' => 0, 'amount' => 0.0];
        $this->count($buckets[$reason], $amount);
    }

    /**
     * @param  array<string, list<string>>  $lists
     */
    private function listed(array &$lists, string $reason, string $line): void
    {
        $lists[$reason] ??= [];
        if (count($lists[$reason]) < self::LIST_LINES) {
            $lists[$reason][] = $line;
        }
    }

    /**
     * @param  list<object>  $receipts
     */
    private function sum(array $receipts): float
    {
        return round(array_sum(array_map(static fn (object $r): float => (float) $r->amount, $receipts)), 3);
    }

    /**
     * @param  array<int, string>  $names
     */
    private function name(array &$names, mixed $customerId): string
    {
        if ($customerId === null) {
            return '(no customer)';
        }
        $id = (int) $customerId;

        return $names[$id] ??= trim((string) (LimoCustomer::query()->whereKey($id)->value('name') ?? '#' . $id));
    }

    private function bookingLabel(object $booking): string
    {
        return (string) ($booking->reference ?? 'BK/' . $booking->id);
    }

    private function money(float $amount): string
    {
        return number_format($amount, 3, '.', ',');
    }
}
