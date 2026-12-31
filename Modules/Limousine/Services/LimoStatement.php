<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Settings\Setting;
use App\Erp\Views\ValueFormat;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Support\UninvoicedBookings;

/**
 * A statement of account: everything charged and everything paid, in order.
 *
 * What a company asks for when it wants to check our figures against its own.
 * A list of unpaid invoices does not answer that — it cannot show that a bill
 * WAS paid, when, or against which receipt, which is exactly what an accounts
 * department is reconciling.
 *
 * ONE LEDGER FOR EVERY SCREEN. The customer page, the PDF and the Excel copy
 * all read {@see build()}, so the figures cannot disagree. Before 2026-12-31
 * the page added up invoices while the PDF added up receipts: a payment linked
 * to no invoice lowered the PDF's balance and was invisible on the page.
 *
 * What goes on it:
 *
 *  - every INVOICE, as a charge;
 *  - every RECEIPT of the customer, as a payment, linked to an invoice or not;
 *  - a CREDIT for the part of a bill the trip behind it has already paid
 *    without a receipt here (old system, coupon, money typed on the booking):
 *    the bookings list reads those trips paid, so the statement must too, and
 *    it says so on its own line rather than shrinking the bill;
 *  - a trip that was never invoiced but owes money or has been paid on, as a
 *    charge of its fare, so its money has something to answer.
 *
 * Nothing is stored. A corrected receipt or invoice changes every balance after
 * it the next time the statement is read.
 *
 * The opening balance carries in everything before the window, so a statement
 * for June alone still starts from what was owed on the 1st.
 */
final class LimoStatement
{
    public const STATUS_PAID = 'paid';

    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_CREDIT = 'credit';

    public const STATUS_OVERDUE = 'overdue';

    /** A difference smaller than this is rounding, not money. */
    private const CENT = 0.0005;

    public function __construct(private readonly AccountPayment $account) {}

    /**
     * @return array<string, mixed>
     */
    public function build(LimoCustomer $customer, string $from = '', string $to = ''): array
    {
        $fromDate = $from !== '' ? Carbon::parse($from)->startOfDay() : null;
        $toDate = $to !== '' ? Carbon::parse($to)->endOfDay() : null;

        $invoices = LimoInvoice::query()
            ->with(['booking', 'booking.legs:id,legable_type,legable_id,reference,status,start_at,sequence'])
            ->where('customer_id', $customer->id)
            ->orderBy('issue_date')
            ->orderBy('id')
            ->get();

        // A payment shows the same company reference as the bill it answers,
        // so a row of receipts can be traced back to the customer's own order
        // number — hence `invoice.booking` as well as the receipt's own booking.
        $receipts = LimoReceipt::query()
            ->with([
                'booking:id,reference,company_reference',
                'booking.legs:id,legable_type,legable_id,reference,status,start_at,sequence',
                'invoice:id,reference,booking_id,issue_date',
                'invoice.booking:id,reference,company_reference',
                'invoice.booking.legs:id,legable_type,legable_id,reference,status,start_at,sequence',
            ])
            ->where('customer_id', $customer->id)
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        $uninvoiced = $this->uninvoicedTrips($customer, $receipts);
        $takeable = $this->takeableByInvoice($invoices);

        $entries = [
            ...$this->invoiceEntries($invoices, $takeable),
            ...$this->tripEntries($uninvoiced, $receipts),
            ...$this->receiptEntries($receipts),
        ];

        usort($entries, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        $opening = 0.0;
        $lines = [];
        foreach ($entries as $entry) {
            if ($this->before($entry['date'], $fromDate)) {
                $opening = round($opening + $entry['charge'] - $entry['payment'] - $entry['credit'], 3);

                continue;
            }
            if ($toDate !== null && $entry['date'] !== null && $entry['date']->gt($toDate)) {
                continue;
            }
            unset($entry['sort']);
            $lines[] = $entry;
        }

        // Running balance, so any line can be checked without adding up the
        // whole page by hand.
        $balance = $opening;
        foreach ($lines as $i => $line) {
            $balance = round($balance + $line['charge'] - $line['payment'] - $line['credit'], 3);
            $lines[$i]['balance'] = $balance;
        }

        $reconciliation = $this->reconciliation($invoices, $takeable, $receipts, $uninvoiced, $toDate);
        $outstanding = round(max(0.0, $balance), 3);
        $credit = round(max(0.0, -$balance), 3);
        $receivedAny = collect($entries)->contains(
            fn (array $e): bool => ($e['payment'] > self::CENT || $e['credit'] > self::CENT)
                && ! ($toDate !== null && $e['date'] !== null && $e['date']->gt($toDate)),
        );
        $status = $this->status($balance, $reconciliation['overdue'], $receivedAny);

        return [
            'customer' => $customer,
            'from' => $fromDate,
            'to' => $toDate,
            'opening' => $opening,
            'lines' => $lines,
            'charged' => round(array_sum(array_column($lines, 'charge')), 3),
            'paid' => round(array_sum(array_column($lines, 'payment')), 3),
            'credited' => round(array_sum(array_column($lines, 'credit')), 3),
            'closing' => $balance,
            'outstanding' => $outstanding,
            'customerCredit' => $credit,
            'status' => $status,
            'statusLabel' => self::statusLabel($status),
            'reconciliation' => $reconciliation,
            // Never "settled" while money sits unmatched: a nil balance made of
            // an unpaid bill and a loose payment is a job for the accountant.
            'needsReconciliation' => $reconciliation['unallocatedTotal'] > self::CENT
                || $reconciliation['overpaidTotal'] > self::CENT,
            'companyName' => (string) Setting::get('company.name', 'OpenERP'),
            'companyPhone' => (string) Setting::get('company.phone', ''),
            'companyEmail' => (string) Setting::get('company.email', ''),
            'logoPath' => $this->logoPath(),
            'logoScale' => $this->logoScale(),
        ];
    }

    /**
     * The headings of the ledger, in the order both the PDF and the Excel copy
     * print them.
     *
     * @return list<string>
     */
    public static function headings(): array
    {
        return [
            __('Invoice no.'),
            __('Trip / Booking'),
            __('Company ref.'),
            __('Invoice date'),
            __('Receipt no.'),
            __('Payment date'),
            __('Description'),
            __('Debit'),
            __('Credit'),
            __('Balance'),
        ];
    }

    /**
     * One ledger line as the cells the PDF and the Excel copy both print, so the
     * two can never show different text. Money stays a number; the PDF formats
     * it, the spreadsheet keeps it summable.
     *
     * @param  array<string, mixed>  $line
     * @return list<string|float|null>
     */
    public static function cells(array $line): array
    {
        $credit = round((float) $line['payment'] + (float) $line['credit'], 3);
        $description = (string) $line['description'];
        if ((string) $line['method'] !== '') {
            $description .= ' · ' . $line['method'];
        }

        return [
            (string) $line['reference'],
            (string) $line['booking'],
            (string) $line['company_reference'],
            self::day($line['invoice_date']),
            (string) $line['receipt'],
            self::day($line['payment_date']),
            $description,
            (float) $line['charge'] > 0 ? (float) $line['charge'] : null,
            $credit > 0 ? $credit : null,
            (float) $line['balance'],
        ];
    }

    public static function day(mixed $date): string
    {
        return $date instanceof Carbon ? $date->isoFormat('DD-MMM-YYYY') : '';
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_PAID => __('Paid'),
            self::STATUS_CREDIT => __('Customer credit'),
            self::STATUS_OVERDUE => __('Overdue'),
            self::STATUS_PARTIAL => __('Partially paid'),
            default => __('Unpaid'),
        };
    }

    /**
     * The account in one word, from the closing balance.
     *
     * Credit first: money held for the customer is the thing to act on. Then
     * paid, then overdue ahead of part-paid, because a late bill matters more
     * than the fact that something was once paid.
     */
    private function status(float $closing, float $overdue, bool $receivedAny): string
    {
        return match (true) {
            $closing < -self::CENT => self::STATUS_CREDIT,
            $closing <= self::CENT => self::STATUS_PAID,
            $overdue > self::CENT => self::STATUS_OVERDUE,
            $receivedAny => self::STATUS_PARTIAL,
            default => self::STATUS_UNPAID,
        };
    }

    /**
     * What each bill can still take, the same reading Receive payment uses: no
     * more than its trip still owes, and nothing once the trip reads paid.
     *
     * @param  Collection<int, LimoInvoice>  $invoices
     * @return array<int, float>
     */
    private function takeableByInvoice(Collection $invoices): array
    {
        $out = [];
        foreach ($this->account->takeable($invoices) as $row) {
            $out[(int) $row['invoice']->id] = $row['amount'];
        }

        return $out;
    }

    /**
     * @param  Collection<int, LimoInvoice>  $invoices
     * @param  array<int, float>  $takeable
     * @return list<array<string, mixed>>
     */
    private function invoiceEntries(Collection $invoices, array $takeable): array
    {
        $entries = [];
        /** @var array<int, float> $onReceipts */
        $onReceipts = [];
        foreach (LimoReceipt::query()->whereIn('invoice_id', $invoices->pluck('id')->all())->get(['invoice_id', 'amount']) as $r) {
            $onReceipts[(int) $r->invoice_id] = ($onReceipts[(int) $r->invoice_id] ?? 0.0) + (float) $r->amount;
        }

        foreach ($invoices as $invoice) {
            $date = $invoice->issue_date ?? $invoice->created_at;
            $booking = $invoice->booking;
            $base = [
                'reference' => (string) ($invoice->reference ?? ''),
                'booking' => $this->tripLabel($booking),
                // The customer's own order number for the trip, so their
                // accounts department can match the line to their paperwork.
                'company_reference' => (string) ($booking->company_reference ?? ''),
                'invoice_date' => $date,
                'receipt' => '',
                'payment_date' => null,
                'method' => '',
                'payment' => 0.0,
            ];

            $entries[] = $base + [
                'kind' => 'invoice',
                'date' => $date,
                'sort' => [$date->timestamp ?? 0, 0, (int) $invoice->id, 0],
                'description' => $this->describe($invoice),
                'charge' => round((float) $invoice->total, 3),
                'credit' => 0.0,
            ];

            // Paid on the BILL with no receipt here: a bill brought over from
            // the old system arrives with what was paid on it there.
            $unreceipted = round((float) $invoice->amount_paid - (float) ($onReceipts[(int) $invoice->id] ?? 0.0), 3);
            if ($unreceipted > self::CENT) {
                $entries[] = $base + [
                    'kind' => 'credit',
                    'date' => $date,
                    'sort' => [$date->timestamp ?? 0, 0, (int) $invoice->id, 1],
                    'description' => __('Paid on this invoice, no receipt here (old system)'),
                    'charge' => 0.0,
                    'credit' => $unreceipted,
                ];
            }

            // Paid on the trip without a receipt here. A bill waiting for its
            // trip to be created is still owed in full, so it gets none.
            $balance = $invoice->balance();
            if ($invoice->isAwaitingTrip() || $balance <= self::CENT) {
                continue;
            }
            $settled = round($balance - ($takeable[(int) $invoice->id] ?? 0.0), 3);
            if ($settled > self::CENT) {
                $entries[] = $base + [
                    'kind' => 'credit',
                    'date' => $date,
                    'sort' => [$date->timestamp ?? 0, 0, (int) $invoice->id, 2],
                    'description' => __('Already paid on the trip, no receipt here (old system, coupon or advance)'),
                    'charge' => 0.0,
                    'credit' => $settled,
                ];
            }
        }

        return $entries;
    }

    /**
     * Trips with no invoice that still belong on the account: owed money, or
     * paid on. Without a charge for them their receipts would read as money
     * the customer has on credit.
     *
     * @param  Collection<int, LimoReceipt>  $receipts
     * @return Collection<int, LimoBooking>
     */
    private function uninvoicedTrips(LimoCustomer $customer, Collection $receipts): Collection
    {
        $owing = UninvoicedBookings::forCustomer((int) $customer->id);

        $paidOn = $receipts
            ->filter(static fn (LimoReceipt $r): bool => $r->invoice_id === null && $r->booking_id !== null)
            ->pluck('booking_id')
            ->unique()
            ->diff($owing->modelKeys())
            ->values()
            ->all();

        $more = $paidOn === [] ? collect() : LimoBooking::withInvoicesPaidOn(LimoBooking::query())
            ->whereKey($paidOn)
            ->doesntHave('invoices')
            ->with(['legs' => static fn ($q) => $q->orderBy('sequence')->orderBy('id')])
            ->get();

        return $owing->concat($more)->keyBy('id');
    }

    /**
     * @param  Collection<int, LimoBooking>  $trips
     * @param  Collection<int, LimoReceipt>  $receipts
     * @return list<array<string, mixed>>
     */
    private function tripEntries(Collection $trips, Collection $receipts): array
    {
        $entries = [];

        foreach ($trips as $booking) {
            $live = $booking->legs->where('status', '!=', LimoLeg::STATUS_CANCELLED);
            $date = $live->first()->start_at ?? $booking->legs->first()->start_at ?? $booking->created_at;
            $base = [
                'reference' => '',
                'booking' => $this->tripLabel($booking),
                'company_reference' => (string) ($booking->company_reference ?? ''),
                'invoice_date' => null,
                'receipt' => '',
                'payment_date' => null,
                'method' => '',
                'payment' => 0.0,
            ];

            $fare = $booking->netAmount();
            $entries[] = $base + [
                'kind' => 'trip',
                'date' => $date,
                'sort' => [$date->timestamp ?? 0, 0, 0, (int) $booking->id],
                'description' => __('Trip :reference (not invoiced yet)', ['reference' => (string) $booking->reference]),
                'charge' => round($fare, 3),
                'credit' => 0.0,
            ];

            // Money on the booking that no receipt shows: the same reading as
            // the bookings list, so the line nets to what that list says owed.
            $onReceipts = (float) $receipts->where('booking_id', $booking->id)->whereNull('invoice_id')->sum('amount');
            $settled = round($fare - $booking->stillOwed() - $onReceipts, 3);
            if ($settled > self::CENT) {
                $entries[] = $base + [
                    'kind' => 'credit',
                    'date' => $date,
                    'sort' => [$date->timestamp ?? 0, 0, 0, (int) $booking->id + 0.5],
                    'description' => __('Already paid on the trip, no receipt here (old system, coupon or advance)'),
                    'charge' => 0.0,
                    'credit' => $settled,
                ];
            }
        }

        return $entries;
    }

    /**
     * @param  Collection<int, LimoReceipt>  $receipts
     * @return list<array<string, mixed>>
     */
    private function receiptEntries(Collection $receipts): array
    {
        $entries = [];

        foreach ($receipts as $receipt) {
            $date = $receipt->date ?? $receipt->created_at;
            $booking = $receipt->invoice->booking ?? $receipt->booking;

            $entries[] = [
                'kind' => 'receipt',
                'date' => $date,
                // Payments sort after charges on the same day: money answers a
                // bill, so a statement that pays before it charges reads wrong.
                'sort' => [$date->timestamp ?? 0, 1, (int) $receipt->id, 0],
                'reference' => (string) ($receipt->invoice->reference ?? ''),
                'booking' => $this->tripLabel($booking),
                'company_reference' => (string) ($booking->company_reference ?? ''),
                'invoice_date' => $receipt->invoice?->issue_date,
                // The number the customer quotes back at us when they query it.
                'receipt' => (string) ($receipt->reference ?? ''),
                'payment_date' => $date,
                'description' => $receipt->invoice_id === null && $receipt->booking_id === null
                    ? __('Payment on account (not matched to an invoice)')
                    : __('Payment received'),
                'method' => ValueFormat::paymentMethod($receipt->method),
                'charge' => 0.0,
                'payment' => round((float) $receipt->amount, 3),
                'credit' => 0.0,
            ];
        }

        return $entries;
    }

    /**
     * Everything that does not match up yet, for the accountant:
     *
     *  - openInvoices: bills with money still to take, oldest first;
     *  - unallocated:  payments that answer no invoice and no trip;
     *  - overpaid:     bills paid more than they charge;
     *  - uninvoiced:   trips owed with no invoice at all.
     *
     * @param  Collection<int, LimoInvoice>  $invoices
     * @param  array<int, float>  $takeable
     * @param  Collection<int, LimoReceipt>  $receipts
     * @param  Collection<int, LimoBooking>  $uninvoiced
     * @return array<string, mixed>
     */
    private function reconciliation(Collection $invoices, array $takeable, Collection $receipts, Collection $uninvoiced, ?Carbon $to): array
    {
        $today = Carbon::today();
        $open = [];
        $overdue = 0.0;

        foreach ($invoices as $invoice) {
            $issued = $invoice->issue_date ?? $invoice->created_at;
            if ($to !== null && $issued !== null && $issued->gt($to)) {
                continue;
            }
            $owed = $invoice->isAwaitingTrip()
                ? round(max(0.0, $invoice->balance()), 3)
                : ($takeable[(int) $invoice->id] ?? 0.0);
            if ($owed <= self::CENT) {
                continue;
            }
            $due = $invoice->due_date ?? $issued;
            $late = $due !== null && $due->lt($today);
            if ($late) {
                $overdue = round($overdue + $owed, 3);
            }
            $open[] = [
                'invoice' => $invoice,
                'reference' => (string) $invoice->reference,
                'booking' => $this->tripLabel($invoice->booking),
                'issued' => $issued,
                'due' => $due,
                'total' => round((float) $invoice->total, 3),
                'paid' => round((float) $invoice->amount_paid, 3),
                'owed' => $owed,
                'overdue' => $late,
                'days' => $late ? (int) $due->diffInDays($today) : 0,
            ];
        }

        // A receipt on a booking that HAS an invoice should have been written
        // against it; one on a trip with no invoice answers that trip's charge.
        $unallocated = $receipts
            ->filter(fn (LimoReceipt $r): bool => $r->invoice_id === null
                && ($r->booking_id === null || ! $uninvoiced->has((int) $r->booking_id)))
            ->filter(fn (LimoReceipt $r): bool => $to === null || $r->date === null || $r->date->lte($to))
            ->values();

        $overpaid = $invoices
            ->filter(static fn (LimoInvoice $i): bool => $i->balance() < -self::CENT)
            ->map(static fn (LimoInvoice $i): array => [
                'invoice' => $i,
                'reference' => (string) $i->reference,
                'total' => round((float) $i->total, 3),
                'paid' => round((float) $i->amount_paid, 3),
                'excess' => round(-$i->balance(), 3),
            ])
            ->values()
            ->all();

        $trips = $uninvoiced
            ->map(fn (LimoBooking $b): array => [
                'booking' => $b,
                'label' => $this->tripLabel($b),
                'owed' => round($b->stillOwed(), 3),
            ])
            ->filter(static fn (array $row): bool => $row['owed'] > self::CENT)
            ->values()
            ->all();

        return [
            'openInvoices' => $open,
            'overdue' => $overdue,
            'unallocated' => $unallocated,
            'unallocatedTotal' => round((float) $unallocated->sum('amount'), 3),
            'overpaid' => $overpaid,
            'overpaidTotal' => round(array_sum(array_column($overpaid, 'excess')), 3),
            'uninvoiced' => $trips,
        ];
    }

    /** "BK/00339 · 10253, 10254": the booking and the trip numbers on it. */
    private function tripLabel(?LimoBooking $booking): string
    {
        if ($booking === null) {
            return '';
        }

        $trips = $booking->relationLoaded('legs')
            ? $booking->legs->where('status', '!=', LimoLeg::STATUS_CANCELLED)->pluck('reference')->filter()->take(4)->implode(', ')
            : '';

        return trim((string) $booking->reference . ($trips !== '' ? ' · ' . $trips : ''));
    }

    /** What the line says the charge was for. */
    private function describe(LimoInvoice $invoice): string
    {
        if ($invoice->isCharge()) {
            return (string) $invoice->charge_label;
        }

        $trip = $invoice->booking->reference ?? '';

        return $trip !== '' ? __('Trip :reference', ['reference' => $trip]) : __('Limousine services');
    }

    private function before(?Carbon $date, ?Carbon $from): bool
    {
        return $from !== null && $date !== null && $date->lt($from);
    }

    /** @param array<string, mixed> $data */
    public function render(array $data): string
    {
        return Pdf::loadView('limousine::statement-pdf', $data)->setPaper('a4', 'landscape')->output();
    }

    public function filename(LimoCustomer $customer, string $extension = 'pdf'): string
    {
        return 'statement-' . str_replace([' ', '/', '\\'], '-', $customer->name) . '.' . $extension;
    }

    private function logoScale(): int
    {
        $raw = (int) Setting::get('company.logo_scale', 100);

        return max(50, min(400, $raw > 0 ? $raw : 100));
    }

    private function logoPath(): ?string
    {
        $rel = Setting::get('company.logo');
        if (! is_string($rel) || $rel === '') {
            return null;
        }

        $disk = Storage::disk('public');

        return $disk->exists($rel) ? $disk->path($rel) : null;
    }
}
