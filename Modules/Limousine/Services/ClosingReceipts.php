<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Backup\DatabaseBackup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Support\LegacyInvoiceBookings;
use RuntimeException;
use Throwable;

/**
 * Take out the receipts that were typed only to close an old invoice, and let
 * the old system's own receipts pay that invoice instead (the owner, 2026-12-31).
 *
 * The old system's invoices arrived reading Unpaid, whatever had been paid.
 * Before its receipts could be tied to them ({@see LegacyReceiptBookings}),
 * the only way to make such an invoice read Paid was "Receive payment", with a
 * note saying it had been "paid in old system". That wrote a receipt dated the
 * day it was typed: money that never came in that day, counted as received.
 *
 * A closing receipt is one typed in this ERP, on an invoice, whose own note
 * says "old system". It is taken out only when the old receipts of the trips
 * that invoice bills cover what it covered: every such trip is billed by this
 * invoice alone and is not cancelled, the old receipts are the same customer's
 * and still on no invoice, together they put on the invoice at least what the
 * closing receipt did and never more than its total, and afterwards the
 * invoice reads no worse and no trip reads differently. A closing receipt on
 * a trip must be one the system wrote when the money was taken (only then is
 * its amount known to sit in the trip's advance). Then the closing
 * receipt goes, what it had added to its trip's advance comes off again
 * ({@see BookingPayments::receive()} put it there), and the old receipts get
 * the invoice. Anything else is left exactly as it is and listed under its
 * reason, for a person to decide.
 *
 * The list of trips still to be paid must come out the same, no invoice may
 * end up owing more and no customer may be asked for more: if any of that
 * would not hold, everything is undone and nothing is saved.
 *
 * What was taken out is kept in a file beside the backups, so {@see restore()}
 * can put every receipt back as it was. Safe to run again: a closing receipt
 * that is gone is not found a second time.
 */
final class ClosingReceipts
{
    /** The importer's own words for a receipt of the old system. */
    private const OLD_NOTE = '/Booking #(\d+) \(not on file\)/';

    /** How every receipt the import wrote begins: never a closing receipt. */
    private const IMPORTED = 'Imported from previous system';

    /** What the note of a closing receipt says, in any letter case. */
    private const WORDS = 'old system';

    /** Where what was taken out is kept, under the local disk. */
    private const FOLDER = 'limo-closing-receipts';

    /** How many lines of each list the report carries. */
    private const LIST_LINES = 5000;

    public const LEFT_NO_INVOICE = 'no_invoice';

    public const LEFT_SEVERAL = 'several_invoices';

    public const LEFT_NO_OLD = 'no_old_receipt';

    public const LEFT_COVERS_LESS = 'covers_less';

    public const LEFT_OVER_TOTAL = 'over_total';

    public const LEFT_WOULD_CHANGE = 'would_change';

    public const LEFT_NOT_TAKEN_ON_TRIP = 'not_taken_on_trip';

    /** @var array<string, float> */
    private array $totals = [];

    public function __construct(private readonly MoneyControls $controls, private readonly DatabaseBackup $backup) {}

    /**
     * Swap them. With $save false the same path is taken and then every write
     * is thrown away, so the figures returned are exactly what saving does.
     *
     * @return array{
     *     found: array{count: int, amount: float},
     *     removed: array{count: int, amount: float},
     *     linked: array{count: int, amount: float},
     *     invoices: array{swapped: int, paid: int, part: int},
     *     trips: array{count: int, amount: float},
     *     left: array<string, array{count: int, amount: float}>,
     *     presses: list<string>,
     *     lists: array<string, list<string>>,
     *     before: array<string, float|int>,
     *     after: array<string, float|int>,
     *     customers: list<array{name: string, before: float, after: float}>,
     *     kept: string|null
     * }
     *
     * @throws LogicException when a figure that must not move would move
     */
    public function swap(bool $save): array
    {
        $report = [
            'found' => ['count' => 0, 'amount' => 0.0],
            'removed' => ['count' => 0, 'amount' => 0.0],
            'linked' => ['count' => 0, 'amount' => 0.0],
            'invoices' => ['swapped' => 0, 'paid' => 0, 'part' => 0],
            'trips' => ['count' => 0, 'amount' => 0.0],
            'left' => [],
            'presses' => [],
            'lists' => [],
            'before' => [],
            'after' => [],
            'customers' => [],
            'kept' => null,
        ];
        $undo = ['receipts' => [], 'advance' => [], 'linked' => []];

        DB::beginTransaction();

        try {
            $report['before'] = $this->controls->figures();
            $owedBefore = $this->controls->owedByCustomer();

            $this->work($report, $undo);

            $report['after'] = $this->controls->figures();
            $this->hold($report);
            $report['customers'] = $this->moved($owedBefore, $this->controls->owedByCustomer());

            if ($save && $report['removed']['count'] > 0) {
                // Before the commit: a swap must never be saved without the file that undoes it.
                $report['kept'] = $this->keep($undo, $report);
            }
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $save ? DB::commit() : DB::rollBack();

        return $report;
    }

    /**
     * Put back what the last saved swap took out: every closing receipt as it
     * was (same number, same date), its amount on its trip's advance again,
     * and the old receipts off the invoice.
     *
     * @return array{count: int, amount: float, invoices: int, file: string}
     *
     * @throws RuntimeException when there is nothing to put back, or a receipt is already on file again
     */
    public function restore(bool $save): array
    {
        $file = $this->latest();
        if ($file === null) {
            throw new RuntimeException('No saved swap was found to put back.');
        }

        /** @var array{receipts?: list<array<string, mixed>>, advance?: list<array{booking_id: int, amount: float}>, linked?: array<int|string, list<int>>}|null $data */
        $data = json_decode((string) Storage::disk('local')->get($file), true);
        if (! is_array($data) || ! isset($data['receipts'])) {
            throw new RuntimeException('The file of the last swap cannot be read.');
        }

        $done = ['count' => 0, 'amount' => 0.0, 'invoices' => 0, 'file' => basename($file)];
        $columns = array_flip(Schema::getColumnListing('limo_receipts'));

        DB::beginTransaction();

        try {
            $before = $this->controls->figures();
            $invoices = [];

            foreach ($data['receipts'] as $row) {
                $id = (int) ($row['id'] ?? 0);
                $reference = (string) ($row['reference'] ?? '');
                $taken = DB::table('limo_receipts')->where('id', $id)
                    ->when($reference !== '', static fn ($q) => $q->orWhere('reference', $reference))
                    ->exists();
                if ($id <= 0 || $taken) {
                    throw new RuntimeException(sprintf('Receipt %s is on file already, so the swap cannot be put back.', $reference !== '' ? $reference : '#' . $id));
                }
                // Only the columns the table has today.
                DB::table('limo_receipts')->insert(array_intersect_key($row, $columns));
                if (($row['invoice_id'] ?? null) !== null) {
                    $invoices[(int) $row['invoice_id']] = true;
                }
                $done['count']++;
                $done['amount'] = round($done['amount'] + (float) ($row['amount'] ?? 0), 3);
            }

            foreach ($data['linked'] ?? [] as $invoiceId => $ids) {
                DB::table('limo_receipts')->whereIn('id', $ids)->where('invoice_id', (int) $invoiceId)->update(['invoice_id' => null]);
                $invoices[(int) $invoiceId] = true;
            }

            foreach ($data['advance'] ?? [] as $line) {
                $advance = (float) DB::table('limo_bookings')->where('id', $line['booking_id'])->value('advance');
                DB::table('limo_bookings')->where('id', $line['booking_id'])->update(['advance' => round($advance + (float) $line['amount'], 3)]);
            }

            foreach (array_keys($invoices) as $id) {
                LimoInvoice::query()->find($id)?->recomputePaid();
                $done['invoices']++;
            }

            $after = $this->controls->figures();
            foreach (['unpaid_trips', 'unpaid_bookings', 'unpaid_total'] as $fixed) {
                if (abs((float) $after[$fixed] - (float) $before[$fixed]) > 0.0005) {
                    throw new LogicException("Putting the closing receipts back would change {$fixed}: {$before[$fixed]} before, {$after[$fixed]} after.");
                }
            }

            if ($save) {
                // Renamed, so the same swap is never put back twice.
                Storage::disk('local')->move($file, $file . '.undone');
            }
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $save ? DB::commit() : DB::rollBack();

        return $done;
    }

    /**
     * All customers together, before and after: what their bills can take,
     * and what is on bills but not counted. Filled by {@see swap()}.
     *
     * @return array<string, float>
     */
    public function customerTotals(): array
    {
        return $this->totals;
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array{receipts: list<array<mixed>>, advance: list<array{booking_id: int, amount: float}>, linked: array<int, list<int>>}  $undo
     */
    private function work(array &$report, array &$undo): void
    {
        $closing = DB::table('limo_receipts')
            ->whereRaw('lower(notes) like ?', ['%' . self::WORDS . '%'])
            ->where('notes', 'not like', self::IMPORTED . '%')
            ->orderBy('id')
            ->get();
        if ($closing->isEmpty()) {
            return;
        }

        $names = [];
        $presses = [];
        $byInvoice = [];
        foreach ($closing as $row) {
            $this->count($report['found'], (float) $row->amount);

            $press = $row->batch_id !== null && $row->batch_id !== '' ? 'b' . $row->batch_id : 's' . $row->id;
            $presses[$press] ??= ['date' => substr((string) $row->date, 0, 10), 'typed' => substr((string) $row->created_at, 0, 16),
                'method' => (string) $row->method, 'by' => (string) $row->prepared_by, 'customer' => $this->name($names, $row->customer_id),
                'words' => $this->words((string) $row->notes), 'count' => 0, 'amount' => 0.0];
            $presses[$press]['count']++;
            $presses[$press]['amount'] = round($presses[$press]['amount'] + (float) $row->amount, 3);

            if ($row->invoice_id === null) {
                $this->bucket($report['left'], self::LEFT_NO_INVOICE, (float) $row->amount);
                $this->listed($report['lists'], self::LEFT_NO_INVOICE, sprintf('%s %s "%s"', (string) ($row->reference ?? '#' . $row->id),
                    $this->money((float) $row->amount), $this->name($names, $row->customer_id)));

                continue;
            }
            $byInvoice[(int) $row->invoice_id][] = $row;
        }

        usort($presses, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);
        foreach ($presses as $p) {
            $report['presses'][] = sprintf('paid %s | typed %s | %s | by %s | %d receipts | %s | "%s" | note: %s',
                $p['date'], $p['typed'], $p['method'], $p['by'] !== '' ? $p['by'] : '?', $p['count'], $this->money($p['amount']), $p['customer'], $p['words']);
        }

        $billing = $this->invoicesByBooking();

        foreach ($byInvoice as $invoiceId => $rows) {
            $reason = $this->swapOne($invoiceId, $rows, $billing, $report, $undo, $names);
            if ($reason === null) {
                continue;
            }
            foreach ($rows as $row) {
                $this->bucket($report['left'], $reason, (float) $row->amount);
            }
        }

        ksort($report['left']);
    }

    /**
     * One invoice: its closing receipts out, the old receipts of its trips in.
     * Returns null when done, or the reason it was left as it is.
     *
     * @param  list<object>  $closing
     * @param  array<int, list<int>>  $billing
     * @param  array<string, mixed>  $report
     * @param  array{receipts: list<array<mixed>>, advance: list<array{booking_id: int, amount: float}>, linked: array<int, list<int>>}  $undo
     * @param  array<int, string>  $names
     */
    private function swapOne(int $invoiceId, array $closing, array $billing, array &$report, array &$undo, array &$names): ?string
    {
        $invoice = LimoInvoice::query()->find($invoiceId);
        if ($invoice === null) {
            return self::LEFT_NO_INVOICE;
        }

        $closingIds = array_map(static fn (object $r): int => (int) $r->id, $closing);
        $closed = $this->sum($closing);
        $others = round((float) DB::table('limo_receipts')->where('invoice_id', $invoiceId)->whereNotIn('id', $closingIds)->sum('amount'), 3);

        // The trips this invoice bills, and whether it is the only one that bills them.
        $tripIds = $invoice->booking_id !== null ? [(int) $invoice->booking_id] : LegacyInvoiceBookings::ids($invoice->notes);
        $alone = true;
        foreach ($tripIds as $tripId) {
            if (array_values(array_unique($billing[$tripId] ?? [])) !== [$invoiceId]) {
                $alone = false;
            }
        }

        $trips = $tripIds === [] ? collect() : DB::table('limo_bookings')->whereIn('id', $tripIds)->get(['id', 'status'])->keyBy('id');
        $old = [];
        $aside = 0.0;
        $rows = $tripIds === [] ? collect() : DB::table('limo_receipts')
            ->whereIn('booking_id', $tripIds)
            ->whereNull('invoice_id')
            ->where('notes', 'like', '%(not on file)%')
            ->orderBy('id')
            ->get(['id', 'amount', 'notes', 'booking_id', 'customer_id']);
        foreach ($rows as $row) {
            if (preg_match(self::OLD_NOTE, (string) $row->notes, $m) !== 1 || (int) $m[1] !== (int) $row->booking_id) {
                continue;
            }
            $trip = $trips->get((int) $row->booking_id);
            $counts = $trip !== null && $trip->status !== LimoBooking::STATUS_CANCELLED
                && $row->customer_id !== null && $invoice->customer_id !== null
                && (int) $row->customer_id === (int) $invoice->customer_id;
            if (! $counts) {
                // A cancelled trip's receipt, or one under another customer: never given an invoice.
                $aside = round($aside + (float) $row->amount, 3);

                continue;
            }
            $old[] = $row;
        }
        $have = $this->sum($old);

        $label = sprintf('%s "%s" | total %s | closing receipt %s | other receipts on it %s | old receipts of its trips %s%s',
            (string) ($invoice->reference ?? '#' . $invoice->id), $this->name($names, $invoice->customer_id),
            $this->money((float) $invoice->total), $this->money($closed), $this->money($others), $this->money($have),
            $aside > 0.0005 ? ' (and ' . $this->money($aside) . ' on a cancelled trip or under another customer, not counted)' : '');

        // Only money the system itself put on the trip is known to sit in its advance
        // ({@see BookingPayments::receive()}). A receipt typed against the invoice and given
        // its trip later may not, so taking it off the advance could take off too much.
        $certain = true;
        foreach ($closing as $row) {
            if ($row->booking_id !== null && ! (bool) $row->auto) {
                $certain = false;
            }
        }

        $reason = match (true) {
            ! $certain => self::LEFT_NOT_TAKEN_ON_TRIP,
            ! $alone => self::LEFT_SEVERAL,
            $have <= 0.0005 => self::LEFT_NO_OLD,
            $have + 0.0005 < $closed => self::LEFT_COVERS_LESS,
            $others + $have > (float) $invoice->total + 0.0005 => self::LEFT_OVER_TOTAL,
            default => null,
        };
        if ($reason !== null) {
            $this->listed($report['lists'], $reason, $label);

            return $reason;
        }

        $kept = ['receipts' => [], 'advance' => []];
        $oldIds = array_map(static fn (object $r): int => (int) $r->id, $old);

        try {
            DB::transaction(function () use ($invoice, $closing, $oldIds, &$kept): void {
                $touched = array_values(array_unique(array_filter(
                    array_merge([$invoice->booking_id], array_map(static fn (object $r): ?int => $r->booking_id !== null ? (int) $r->booking_id : null, $closing)),
                    static fn (mixed $id): bool => $id !== null,
                )));
                $before = [];
                foreach ($touched as $id) {
                    $trip = LimoBooking::query()->find($id);
                    if ($trip !== null) {
                        $before[(int) $id] = [$trip->paymentState(), $trip->stillOwed()];
                    }
                }
                $statusBefore = $invoice->status;
                $paidBefore = (float) $invoice->amount_paid;

                foreach ($closing as $row) {
                    $kept['receipts'][] = (array) $row;
                    DB::table('limo_receipts')->where('id', $row->id)->delete();

                    if ($row->booking_id === null) {
                        continue;
                    }
                    // Taking the money on the trip had raised its advance by this much.
                    $advance = (float) DB::table('limo_bookings')->where('id', $row->booking_id)->lockForUpdate()->value('advance');
                    $lower = round(max(0.0, $advance - (float) $row->amount), 3);
                    DB::table('limo_bookings')->where('id', $row->booking_id)->update(['advance' => $lower]);
                    $kept['advance'][] = ['booking_id' => (int) $row->booking_id, 'amount' => round($advance - $lower, 3)];
                }

                DB::table('limo_receipts')->whereIn('id', $oldIds)->whereNull('invoice_id')->update(['invoice_id' => $invoice->id]);
                $invoice->refresh();
                $invoice->recomputePaid();

                if (self::rank($invoice->status) < self::rank($statusBefore) || (float) $invoice->amount_paid + 0.0005 < $paidBefore) {
                    throw new TripWouldChange(sprintf('the invoice would go from %s (%s paid) to %s (%s paid)',
                        $statusBefore, $this->money($paidBefore), $invoice->status, $this->money((float) $invoice->amount_paid)));
                }
                foreach ($before as $id => [$state, $owed]) {
                    $trip = LimoBooking::query()->find($id);
                    if ($trip === null || $trip->paymentState() !== $state || abs($trip->stillOwed() - $owed) > 0.0005) {
                        throw new TripWouldChange(sprintf('trip %s would go from %s to %s, still owed %s to %s',
                            (string) ($trip->reference ?? '#' . $id), $state, (string) $trip?->paymentState(),
                            $this->money($owed), $this->money((float) $trip?->stillOwed())));
                    }
                }
            });
        } catch (TripWouldChange $e) {
            $invoice->refresh();
            $this->listed($report['lists'], self::LEFT_WOULD_CHANGE, $label . ' | ' . $e->getMessage());

            return self::LEFT_WOULD_CHANGE;
        }

        $invoice->refresh();
        foreach ($kept['receipts'] as $row) {
            $undo['receipts'][] = $row;
        }
        foreach ($kept['advance'] as $line) {
            $undo['advance'][] = $line;
            $this->count($report['trips'], $line['amount']);
        }
        $undo['linked'][$invoiceId] = $oldIds;

        $report['invoices']['swapped']++;
        $report['invoices'][$invoice->status === LimoInvoice::STATUS_PAID ? 'paid' : 'part']++;
        foreach ($closing as $row) {
            $this->count($report['removed'], (float) $row->amount);
        }
        foreach ($old as $row) {
            $this->count($report['linked'], (float) $row->amount);
        }

        return null;
    }

    /**
     * Whatever a person reads must hold: the Unpaid list as it was, the
     * receipts lower by exactly what was taken out, no invoice owing more.
     *
     * @param  array<string, mixed>  $report
     */
    private function hold(array $report): void
    {
        $before = $report['before'];
        $after = $report['after'];

        foreach (['unpaid_trips', 'unpaid_bookings', 'unpaid_total'] as $fixed) {
            if (abs((float) $after[$fixed] - (float) $before[$fixed]) > 0.0005) {
                throw new LogicException("Taking out the closing receipts would change {$fixed}: {$before[$fixed]} before, {$after[$fixed]} after.");
            }
        }
        if ((int) $after['receipts'] !== (int) $before['receipts'] - $report['removed']['count']
            || abs((float) $before['receipts_total'] - $report['removed']['amount'] - (float) $after['receipts_total']) > 0.0005) {
            throw new LogicException('The receipts on file would not come down by exactly what was taken out.');
        }
        if ((int) $after['invoices_paid'] < (int) $before['invoices_paid'] || (float) $after['invoices_left'] > (float) $before['invoices_left'] + 0.0005) {
            throw new LogicException('An invoice would owe more than it does now.');
        }
    }

    /**
     * The customers whose "can still be taken" figure is not what it was.
     * Nobody may be asked for more than before.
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
            if ($now > $row['owed'] + 0.0005) {
                throw new LogicException('A customer could be asked for more than before.');
            }
            if (abs($now - $row['owed']) > 0.0005) {
                $moved[] = ['name' => $row['name'], 'before' => $row['owed'], 'after' => $now];
            }
        }
        usort($moved, static fn (array $a, array $b): int => ($b['before'] - $b['after']) <=> ($a['before'] - $a['after']));

        return $moved;
    }

    /**
     * Keep what was taken out, so it can be put back exactly.
     *
     * @param  array{receipts: list<array<mixed>>, advance: list<array{booking_id: int, amount: float}>, linked: array<int, list<int>>}  $undo
     * @param  array<string, mixed>  $report
     */
    private function keep(array $undo, array $report): string
    {
        $path = $this->folder() . '/' . Carbon::now()->format('Y-m-d_His') . '_' . Str::lower(Str::random(4)) . '.json';
        $json = json_encode($undo + ['made_at' => Carbon::now()->toDateTimeString(), 'removed' => $report['removed']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || ! Storage::disk('local')->put($path, $json, 'private')) {
            throw new RuntimeException('The file that undoes the swap could not be written.');
        }

        return $path;
    }

    /** The newest swap that has not been put back. */
    private function latest(): ?string
    {
        $files = array_values(array_filter(Storage::disk('local')->files($this->folder()), static fn (string $f): bool => str_ends_with($f, '.json')));
        sort($files);

        return $files === [] ? null : $files[count($files) - 1];
    }

    /** One folder per database, the same key the backups use. */
    private function folder(): string
    {
        return self::FOLDER . '/' . $this->backup->currentKey();
    }

    /**
     * Every invoice that bills each booking: its own (tied to it), and the
     * ones the old system raised for several trips, which name it in their notes.
     *
     * @return array<int, list<int>>
     */
    private function invoicesByBooking(): array
    {
        $billing = [];
        foreach (DB::table('limo_invoices')->whereNotNull('booking_id')->orderBy('id')->get(['id', 'booking_id']) as $i) {
            $billing[(int) $i->booking_id][] = (int) $i->id;
        }
        foreach (DB::table('limo_invoices')->whereNull('booking_id')->where('notes', 'like', '%Bookings:%')->orderBy('id')->get(['id', 'notes']) as $i) {
            foreach (LegacyInvoiceBookings::ids($i->notes) as $bookingId) {
                $billing[$bookingId][] = (int) $i->id;
            }
        }

        return $billing;
    }

    /** Unpaid, part paid, paid: an invoice may only stay or go up. */
    private static function rank(string $status): int
    {
        return match ($status) {
            LimoInvoice::STATUS_PAID => 2,
            LimoInvoice::STATUS_PARTIAL => 1,
            default => 0,
        };
    }

    /** The line of the note that says it. */
    private function words(string $notes): string
    {
        foreach (preg_split('/\R/', $notes) ?: [] as $line) {
            if (stripos($line, self::WORDS) !== false) {
                return mb_substr(trim($line), 0, 80);
            }
        }

        return '';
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

    private function money(float $amount): string
    {
        return number_format($amount, 3, '.', ',');
    }
}
