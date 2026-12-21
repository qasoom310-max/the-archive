<?php

declare(strict_types=1);

namespace App\Erp\Vat;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Support\ExpenseVatReport;
use Modules\Pos\Enums\OrderState;
use Modules\Pos\Models\PosOrder;
use Modules\Rental\Models\RentalOrder;

/**
 * The company's figures for one VAT period, set out on the lines of the
 * Bahrain NBR VAT return (owner, 2026-12-06), for the accountant to file.
 *
 * What it reads — each sale is counted once, from the record that carries its
 * VAT, never again from its invoice or its receipts:
 *  - Rent A Car: every order that is not cancelled and is active, closed or
 *    invoiced. VAT is the order's own `vat_amount`; the taxable amount is what
 *    that VAT was charged on (rental net of discount + extra charge, + the
 *    delivery charge when `delivery_taxed`).
 *  - Limousine: every billable trip leg (not cancelled, or cancelled with the
 *    money kept). A leg's `net_amount` includes its typed VAT, so the amount
 *    before VAT is net − VAT.
 *  - POS: paid / done orders, VAT = `tax_total`.
 *  - Input VAT: the limousine expenses (ExpenseVatReport) — Bahrain 10% VAT is
 *    claimed on "Standard rated domestic purchases"; foreign VAT is a cost and
 *    never claimed; expenses without VAT go on the non-registered / zero /
 *    exempt purchases line.
 *
 * The tax date (which period a sale falls in) is the NBR rule, the earliest of
 * supply, invoice and payment: the day the supply began (rental start / trip
 * start), the first invoice, and the first money received (a payment or
 * receipt on the rental order; a receipt on the limousine booking). The whole
 * order or trip is placed on that date — an advance does not split it across
 * periods. For a limousine trip, an invoice or receipt dated before the trip
 * was added to its booking is not its tax point (the booking's invoice is
 * raised when the booking is made and follows later changes). Orders and trips
 * are read as they are now; one edited after its period ended is listed.
 *
 * Classification (NBR Transportation Guide / Executive Regulations Art 78):
 *  - VAT charged at 10% → "Standard rated sales at 10%".
 *  - A limousine trip inside Bahrain with no VAT → "Zero rated domestic sales".
 *  - A limousine trip from Bahrain to another country with no VAT is ALSO put
 *    on the zero-rated line as charged, but listed under "needs attention":
 *    the NBR guide makes international transport in a car with fewer than ten
 *    seats standard-rated, and the owner is confirming with NBR. The exposure
 *    is shown; no charged VAT is changed here.
 *  - A trip that starts outside Bahrain is outside the scope of Bahrain VAT and
 *    is left off the return (listed for information).
 *
 * Corrections: a limousine leg cancelled with a refund after it was invoiced
 * in an earlier period stays in that period and comes off as a negative
 * Adjustment in the period it was cancelled (the credit-note rule: reported in
 * the period it is issued). Rent A Car has no credit notes in the ERP; a
 * cancelled order that already had an invoice is listed under attention.
 *
 * The return lines are matched by their NBR labels; the numbers follow the
 * current portal form (1(a)…19), which NBR's older guides still number 1…17.
 */
final class VatReturn
{
    public const RATE = 10.0;

    public const S_STANDARD = 'sales_standard';      // 1(a)

    public const S_GCC = 'sales_gcc';                // 2 (display only)

    public const S_REVERSE = 'sales_reverse_charge'; // 3

    public const S_ZERO = 'sales_zero';              // 4

    public const S_EXPORTS = 'sales_exports';        // 5

    public const S_EXEMPT = 'sales_exempt';          // 6

    public const P_STANDARD = 'purchases_standard';  // 8(a)

    public const P_IMPORTS_CUSTOMS = 'imports_customs';   // 9(a)

    public const P_IMPORTS_DEFERRED = 'imports_deferred'; // 10

    public const P_IMPORTS_REVERSE = 'imports_reverse';   // 11(a)

    public const P_REVERSE = 'purchases_reverse_charge';  // 12

    public const P_OTHER = 'purchases_other';             // 13

    /** Return lines in form order: key => [number, English label]. */
    public const LINES = [
        self::S_STANDARD => ['1(a)', 'Standard rated sales at 10%'],
        self::S_GCC => ['2', 'Sales to registered VAT payers in other GCC States'],
        self::S_REVERSE => ['3', 'Sales subject to domestic reverse charge mechanism'],
        self::S_ZERO => ['4', 'Zero rated domestic sales'],
        self::S_EXPORTS => ['5', 'Exports'],
        self::S_EXEMPT => ['6', 'Exempt sales'],
        self::P_STANDARD => ['8(a)', 'Standard rated domestic purchases at 10%'],
        self::P_IMPORTS_CUSTOMS => ['9(a)', 'Imports subject to VAT paid at customs at 10%'],
        self::P_IMPORTS_DEFERRED => ['10', 'Imports subject to deferral at customs'],
        self::P_IMPORTS_REVERSE => ['11(a)', 'Imports subject to VAT accounted for through reverse charge mechanism at 10%'],
        self::P_REVERSE => ['12', 'Purchases subject to domestic reverse charge mechanism'],
        self::P_OTHER => ['13', 'Purchases from non-registered suppliers, zero-rated/exempt purchases'],
    ];

    public const SALES_LINES = [self::S_STANDARD, self::S_GCC, self::S_REVERSE, self::S_ZERO, self::S_EXPORTS, self::S_EXEMPT];

    public const PURCHASE_LINES = [self::P_STANDARD, self::P_IMPORTS_CUSTOMS, self::P_IMPORTS_DEFERRED, self::P_IMPORTS_REVERSE, self::P_REVERSE, self::P_OTHER];

    /** Lines the ERP has no source for: the accountant fills them by hand. */
    public const MANUAL_LINES = [self::S_GCC, self::S_REVERSE, self::S_EXPORTS, self::S_EXEMPT, self::P_IMPORTS_CUSTOMS, self::P_IMPORTS_DEFERRED, self::P_IMPORTS_REVERSE, self::P_REVERSE];

    public const HOME = 'BH';

    /**
     * Treatments the accountant must confirm. Shown on the page and in the CSV; the
     * figures are NOT changed for any of them.
     */
    public const TO_CONFIRM = [
        'A trip cancelled for a coupon stays on the bill, and the coupon then pays for a new order: the same money may be taxed twice.',
        'The negative Adjustments for cancelled trips have no credit note document behind them yet.',
        'If NBR confirms that trips from Bahrain to another country are zero-rated, they belong on line 5 (Exports), not line 4.',
        'Chauffeur hire by the hour (a car with a driver at the customer\'s disposal) may be standard-rated (10%) rather than zero-rated transport.',
        'Car hire orders with no VAT may need VAT worked out as 1/11 of the price and declared on line 1(a).',
        'Line 13 takes every limousine expense without VAT, including salaries and fees that are not purchases.',
        'VAT on purchases comes only from limousine expenses; VAT paid on other costs is not in the ERP, so line 8(a) is understated.',
        'Trips with no destination country are treated as inside Bahrain.',
    ];

    public readonly Carbon $from;

    public readonly Carbon $to;

    /**
     * @param  int|null  $month  1–12 for a monthly return; null for the quarter
     */
    public function __construct(public readonly int $year, public readonly int $quarter, public readonly ?int $month = null)
    {
        if ($month !== null) {
            $this->from = Carbon::create($year, $month, 1)->startOfDay();
            $this->to = $this->from->copy()->endOfMonth();
        } else {
            $this->from = Carbon::create($year, ($quarter - 1) * 3 + 1, 1)->startOfDay();
            $this->to = $this->from->copy()->addMonths(2)->endOfMonth();
        }
    }

    public static function current(): self
    {
        $now = Carbon::now();

        return new self((int) $now->year, (int) ceil($now->month / 3));
    }

    /** The return and payment are due on the last day of the month after the period. */
    public function dueDate(): Carbon
    {
        return $this->to->copy()->addDay()->endOfMonth()->startOfDay();
    }

    /**
     * @return array{
     *   lines: array<string, array{number: string, label: string, amount: float, adjustment: float, vat: float, manual: bool, rows: list<array<string, mixed>>}>,
     *   totals: array{sales_amount: float, sales_adjustment: float, sales_vat: float, purchases_amount: float, purchases_adjustment: float, purchases_vat: float, vat_due: float},
     *   attention: list<array{key: string, title: string, note: string, amount: float, vat: float, rows: list<array<string, mixed>>}>,
     *   out_of_scope: list<array<string, mixed>>
     * }
     */
    public function report(): array
    {
        $lines = [];
        foreach (self::LINES as $key => [$number, $label]) {
            $lines[$key] = ['number' => $number, 'label' => $label, 'amount' => 0.0, 'adjustment' => 0.0, 'vat' => 0.0, 'manual' => in_array($key, self::MANUAL_LINES, true), 'rows' => []];
        }
        $attention = [];
        $outOfScope = [];

        $this->rental($lines, $attention);
        $this->limousine($lines, $attention, $outOfScope);
        $this->pos($lines, $attention);
        $this->expenses($lines, $attention);

        foreach ($lines as &$line) {
            $line['amount'] = round($line['amount'], 3);
            $line['adjustment'] = round($line['adjustment'], 3);
            $line['vat'] = round($line['vat'], 3);
        }
        unset($line);

        $sum = static fn (array $keys, string $field): float => round(array_sum(array_map(static fn (string $k): float => $lines[$k][$field], $keys)), 3);
        // Line 2 (GCC) is display-only on the portal: not part of total sales.
        $salesKeys = array_values(array_diff(self::SALES_LINES, [self::S_GCC]));
        $totals = [
            'sales_amount' => $sum($salesKeys, 'amount'),
            'sales_adjustment' => $sum($salesKeys, 'adjustment'),
            'sales_vat' => $sum($salesKeys, 'vat'),
            'purchases_amount' => $sum(self::PURCHASE_LINES, 'amount'),
            'purchases_adjustment' => $sum(self::PURCHASE_LINES, 'adjustment'),
            'purchases_vat' => $sum(self::PURCHASE_LINES, 'vat'),
        ];
        $totals['vat_due'] = round($totals['sales_vat'] - $totals['purchases_vat'], 3);

        $attention = array_values(array_filter($attention, static fn (array $a): bool => $a['rows'] !== []));
        foreach ($attention as &$group) {
            $group['amount'] = round($group['amount'], 3);
            $group['vat'] = round($group['vat'], 3);
        }
        unset($group);

        return ['lines' => $lines, 'totals' => $totals, 'attention' => $attention, 'out_of_scope' => $outOfScope];
    }

    /** Net VAT due (line 18) = total VAT due (15) + corrections (16) − credit carried forward (17). */
    public static function netDue(float $vatDue, float $corrections, float $carriedForward): float
    {
        return round($vatDue + $corrections - $carriedForward, 3);
    }

    /**
     * The report reads orders and trips as they are NOW. One changed after the period ended
     * (an extension, an extra charge, a fuel charge, a re-priced trip) may differ from what
     * was filed for that period: listed so the accountant can compare.
     *
     * @param  array<string, array<string, mixed>>  $attention
     * @param  array<string, mixed>  $row
     */
    private function flagChangedLater(array &$attention, ?Carbon $updatedAt, array $row): void
    {
        $end = $this->to->copy()->endOfDay();
        if ($updatedAt === null || ! $end->isPast() || ! $updatedAt->greaterThan($end)) {
            return;
        }
        self::flag($attention, 'changed_after_period', 'Changed after the period ended',
            'These orders and trips were edited after the period closed. The figures here are as they are now; compare them with what was filed for this period.',
            ['changed' => $updatedAt->toDateString()] + $row, (float) $row['net'], (float) $row['vat']);
    }

    /** The first day of the return period (month or quarter, as this report) a date falls in. */
    private function periodStart(Carbon $date): Carbon
    {
        return $this->month !== null ? $date->copy()->startOfMonth() : $date->copy()->firstOfQuarter()->startOfDay();
    }

    private function inPeriod(?Carbon $date): bool
    {
        return $date !== null && $date->betweenIncluded($this->from, $this->to->copy()->endOfDay());
    }

    /** The earlier of two dates, either may be missing. */
    private static function earliest(?Carbon $a, ?Carbon $b): ?Carbon
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }

        return $a->lessThan($b) ? $a : $b;
    }

    /**
     * @param  array<string, array<string, mixed>>  $groups
     * @param  array<string, mixed>  $row
     */
    private static function flag(array &$groups, string $key, string $title, string $note, array $row, float $amount, float $vat): void
    {
        $groups[$key] ??= ['key' => $key, 'title' => $title, 'note' => $note, 'amount' => 0.0, 'vat' => 0.0, 'rows' => []];
        $groups[$key]['amount'] += $amount;
        $groups[$key]['vat'] += $vat;
        $groups[$key]['rows'][] = $row;
    }

    /**
     * @param  array<string, array<string, mixed>>  $lines
     * @param  array<string, array<string, mixed>>  $attention
     */
    private function rental(array &$lines, array &$attention): void
    {
        if (! class_exists(RentalOrder::class) || ! Schema::hasTable('rental_orders')) {
            return;
        }
        $hasInvoices = Schema::hasTable('rental_invoices');
        $hasPayments = Schema::hasTable('rental_order_payments');
        $hasFlag = Schema::hasColumn('rental_orders', 'delivery_taxed');
        // Money received: a payment taken on the order or a receipt (coupon credit is not money).
        $moneyIn = static fn ($p) => $p->whereIn('kind', [\Modules\Rental\Models\RentalOrderPayment::KIND_PAYMENT, \Modules\Rental\Models\RentalOrderPayment::KIND_RECEIPT])->where('amount', '>', 0);
        $to = $this->to->toDateString();

        $orders = RentalOrder::query()
            ->with(['customer:id,name,vat_number'])
            ->when($hasInvoices, fn ($q) => $q->withMin('invoices as first_invoice_date', 'issue_date'))
            ->when($hasPayments, fn ($q) => $q->withMin(['payments as first_payment_date' => $moneyIn], 'date'))
            // Drafts count once invoiced or paid; cancelled ones are sorted out below.
            ->where(function ($q) use ($hasInvoices, $hasPayments, $moneyIn): void {
                $q->whereIn('state', [RentalOrder::STATE_ACTIVE, RentalOrder::STATE_CLOSED, RentalOrder::STATE_CANCELLED]);
                if ($hasInvoices) {
                    $q->orWhereHas('invoices');
                }
                if ($hasPayments) {
                    $q->orWhereHas('payments', $moneyIn);
                }
            })
            // The tax date is never later than the start, so an order that started before the
            // period cannot fall in it; the exact earliest-of check is done below.
            ->where(fn ($s) => $s->whereNull('start_date')->orWhereDate('start_date', '>=', $this->from->toDateString()))
            ->where(function ($q) use ($hasInvoices, $hasPayments, $moneyIn, $to): void {
                $q->whereDate('start_date', '<=', $to);
                if ($hasInvoices) {
                    $q->orWhereHas('invoices', fn ($i) => $i->whereDate('issue_date', '<=', $to));
                }
                if ($hasPayments) {
                    $q->orWhereHas('payments', fn ($p) => $moneyIn($p)->whereDate('date', '<=', $to));
                }
            })
            ->orderBy('id')
            ->get();

        foreach ($orders as $order) {
            $invoiceDate = $order->getAttribute('first_invoice_date') !== null ? Carbon::parse((string) $order->getAttribute('first_invoice_date')) : null;
            $paymentDate = $order->getAttribute('first_payment_date') !== null ? Carbon::parse((string) $order->getAttribute('first_payment_date')) : null;
            // NBR: the earliest of supply, invoice and payment. The whole order is placed there
            // (an advance does not split the order across periods).
            $taxDate = self::earliest(self::earliest($invoiceDate, $paymentDate), $order->start_date);
            if (! $this->inPeriod($taxDate)) {
                continue;
            }
            $taxedDelivery = $hasFlag && (bool) $order->delivery_taxed;
            $base = round(max(0.0, (float) $order->subtotal - (float) $order->discount) + max(0.0, (float) $order->extra_charge) + ($taxedDelivery ? (float) $order->delivery_charges : 0.0), 3);
            $vat = round((float) $order->vat_amount, 3);
            $registered = trim((string) ($order->customer->vat_number ?? '')) !== '';
            $row = [
                'source' => 'rental', 'document' => (string) ($order->reference ?? ('#' . $order->id)), 'id' => $order->id,
                'date' => $taxDate?->toDateString(), 'customer' => (string) ($order->customer->name ?? ''),
                'registered' => $registered, 'net' => $base, 'vat' => $vat,
            ];
            $this->flagChangedLater($attention, $order->updated_at, $row);

            if ($order->state === RentalOrder::STATE_CANCELLED) {
                if ($invoiceDate !== null) {
                    // Invoiced then cancelled: the invoice still counts until a credit note reverses it.
                    $lines[self::S_STANDARD]['amount'] += $base;
                    $lines[self::S_STANDARD]['vat'] += $vat;
                    $lines[self::S_STANDARD]['rows'][] = $row + ['line' => self::S_STANDARD];
                    self::flag($attention, 'rental_cancelled_invoiced', 'Cancelled car hire orders that already had an invoice',
                        'Counted, because the invoice was issued. If the customer was not charged, issue a credit note; it then comes off in the period it is issued.', $row, $base, $vat);
                }

                continue;
            }

            if ($vat > 0.0) {
                $lines[self::S_STANDARD]['amount'] += $base;
                $lines[self::S_STANDARD]['vat'] += $vat;
                $lines[self::S_STANDARD]['rows'][] = $row + ['line' => self::S_STANDARD];
                if (abs(round($base * self::RATE / 100, 3) - $vat) > 0.01) {
                    self::flag($attention, 'rental_vat_mismatch', 'Car hire orders whose VAT is not 10% of the amount',
                        'Usually orders brought over from the old system. Check the invoice before filing.', $row + ['expected_vat' => round($base * self::RATE / 100, 3)], $base, $vat);
                }
            } elseif ($base > 0.0) {
                self::flag($attention, 'rental_no_vat', 'Car hire orders with no VAT',
                    'Car hire is standard-rated (10%) whatever the length. These orders carry no VAT and are not on any line; check them.', $row, $base, 0.0);
            }

            // Charges added on top without VAT (old orders' delivery, fuel / service charge): standard-rated under NBR.
            $untaxed = round(($taxedDelivery ? 0.0 : (float) $order->delivery_charges) + $order->fuelChargeTotal(), 3);
            if ($untaxed > 0.0) {
                self::flag($attention, 'rental_untaxed_charges', 'Delivery and fuel charges billed without VAT',
                    'NBR treats delivery, fuel recharges and similar fees as part of the rental (10%). They were billed without VAT and are not on any line. Ask the accountant how to treat them.',
                    ['net' => $untaxed, 'vat' => 0.0] + $row, $untaxed, 0.0);
            }
        }

        // Invoices raised without an order: the ERP does not know their VAT.
        if ($hasInvoices) {
            $loose = \Modules\Rental\Models\RentalInvoice::query()->whereNull('order_id')
                ->whereDate('issue_date', '>=', $this->from->toDateString())->whereDate('issue_date', '<=', $this->to->toDateString())->get();
            foreach ($loose as $invoice) {
                self::flag($attention, 'rental_loose_invoices', 'Car hire invoices made without an order',
                    'The ERP cannot tell their VAT. Add them by hand from the invoice.',
                    ['source' => 'rental', 'document' => (string) ($invoice->reference ?? ('#' . $invoice->id)), 'id' => $invoice->id, 'date' => $invoice->issue_date?->toDateString(), 'customer' => '', 'registered' => false, 'net' => (float) $invoice->total, 'vat' => 0.0],
                    (float) $invoice->total, 0.0);
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $lines
     * @param  array<string, array<string, mixed>>  $attention
     * @param  list<array<string, mixed>>  $outOfScope
     */
    private function limousine(array &$lines, array &$attention, array &$outOfScope): void
    {
        if (! class_exists(LimoLeg::class) || ! Schema::hasTable('limo_legs')) {
            return;
        }
        $hasInvoices = Schema::hasTable('limo_invoices');
        $hasReceipts = Schema::hasTable('limo_receipts');
        $receiptsBy = static fn (string $to) => \Modules\Limousine\Models\LimoReceipt::query()->select('booking_id')->whereNotNull('booking_id')->where('amount', '>', 0)->whereDate('date', '<=', $to);

        $legs = LimoLeg::query()
            ->where('legable_type', LimoBooking::class)
            ->with(['legable' => function ($q) use ($hasInvoices): void {
                $q->with('customer:id,name,vat_number');
                if ($hasInvoices) {
                    $q->with('invoices:id,booking_id,issue_date');
                }
            }])
            // The tax date is never later than the trip start, so a trip that started before the
            // period cannot fall in it (exact earliest-of check below); or cancelled inside it.
            ->where(function ($q) use ($hasInvoices, $hasReceipts, $receiptsBy): void {
                $from = $this->from->toDateString();
                $to = $this->to->toDateString();
                $q->where(function ($q) use ($hasInvoices, $hasReceipts, $receiptsBy, $from, $to): void {
                    $q->where(fn ($s) => $s->whereNull('start_at')->orWhereDate('start_at', '>=', $from));
                    $q->where(function ($q) use ($hasInvoices, $hasReceipts, $receiptsBy, $to): void {
                        $q->whereDate('start_at', '<=', $to);
                        if ($hasInvoices) {
                            $q->orWhereHasMorph('legable', [LimoBooking::class], fn ($b) => $b->whereHas('invoices', fn ($i) => $i->whereDate('issue_date', '<=', $to)));
                        }
                        if ($hasReceipts) {
                            $q->orWhereHasMorph('legable', [LimoBooking::class], fn ($b) => $b->whereIn('id', $receiptsBy($to)));
                        }
                    });
                })->orWhereBetween('cancelled_at', [$this->from, $this->to->copy()->endOfDay()]);
            })
            ->orderBy('id')
            ->get();

        // Money received per booking (date of each receipt), for the payment tax point.
        $receiptDates = [];
        if ($hasReceipts && $legs->isNotEmpty()) {
            \Modules\Limousine\Models\LimoReceipt::query()->whereIn('booking_id', $legs->pluck('legable_id')->unique()->all())
                ->where('amount', '>', 0)->whereNotNull('date')->get(['booking_id', 'date'])
                ->each(function ($r) use (&$receiptDates): void {
                    $receiptDates[(int) $r->booking_id][] = Carbon::parse((string) $r->date)->startOfDay();
                });
        }

        foreach ($legs as $leg) {
            $booking = $leg->legable;
            if (! $booking instanceof LimoBooking) {
                continue;
            }
            // A booking's invoice is raised when the booking is made and its total follows later
            // changes, so an invoice or receipt dated BEFORE this trip was added is not a tax point
            // for it (a trip added in November to a September booking belongs to November).
            $created = $leg->getAttribute('created_at');
            $added = ($created instanceof DateTimeInterface ? Carbon::instance($created) : $leg->start_at)?->copy()->startOfDay();
            $valid = static fn (?Carbon $d): bool => $d !== null && ($added === null || ! $d->lessThan($added));
            $invoiceDate = null;
            if ($hasInvoices) {
                foreach ($booking->invoices as $invoice) {
                    $d = $invoice->issue_date?->copy()->startOfDay();
                    if ($valid($d)) {
                        $invoiceDate = self::earliest($invoiceDate, $d);
                    }
                }
            }
            $paymentDate = null;
            foreach ($receiptDates[$booking->id] ?? [] as $d) {
                if ($valid($d)) {
                    $paymentDate = self::earliest($paymentDate, $d);
                }
            }
            $taxDate = self::earliest(self::earliest($invoiceDate, $paymentDate), $leg->start_at?->copy()->startOfDay());
            $vat = round((float) $leg->vat, 3);
            $net = round(max(0.0, (float) $leg->net_amount - $vat), 3);
            $from = strtoupper(trim((string) ($leg->from_country ?? ''))) ?: self::HOME;
            $to = strtoupper(trim((string) ($leg->to_country ?? ''))) ?: self::HOME;
            // Cancelled on a part-paid booking: only the part kept is charged, with the same share of
            // its VAT. Invoiced at its full price in an EARLIER period than the cancellation, it was
            // reported there in full, so the part that came off is a negative adjustment in the period
            // of the cancellation (the credit-note rule below, for the part instead of the whole).
            // Otherwise only the kept part ever counts.
            $offNet = 0.0;
            $offVat = 0.0;
            if ($leg->isPartCharged()) {
                $keptVat = $leg->billedVat();
                $keptNet = round(max(0.0, $leg->billedAmount() - $keptVat), 3);
                $reportedInFull = $invoiceDate !== null && $leg->cancelled_at !== null
                    && $this->periodStart($invoiceDate)->lessThan($this->periodStart($leg->cancelled_at));
                if ($reportedInFull) {
                    $offNet = round(max(0.0, $net - $keptNet), 3);
                    $offVat = round(max(0.0, $vat - $keptVat), 3);
                } else {
                    $net = $keptNet;
                    $vat = $keptVat;
                }
            }
            $row = [
                'source' => 'limousine', 'document' => (string) ($leg->reference ?? $booking->reference ?? ('#' . $leg->id)), 'id' => $leg->id,
                'date' => $taxDate?->toDateString(), 'customer' => (string) ($booking->customer->name ?? ''),
                'registered' => trim((string) ($booking->customer->vat_number ?? '')) !== '',
                'net' => $net, 'vat' => $vat, 'route' => $from . '→' . $to,
            ];
            $line = $vat > 0.0 ? self::S_STANDARD : self::S_ZERO;

            if (($offNet > 0.0 || $offVat > 0.0) && $from === self::HOME && $this->inPeriod($leg->cancelled_at)) {
                $lines[$line]['adjustment'] -= $offNet;
                $lines[$line]['vat'] -= $offVat;
                $lines[$line]['rows'][] = ['line' => $line, 'adjustment' => true, 'net' => -$offNet, 'vat' => -$offVat, 'date' => $leg->cancelled_at->toDateString()] + $row;
            }

            if (! $leg->isBillable()) {
                // Cancelled and not charged. If it had been invoiced in an EARLIER period than the
                // cancellation, it was reported there; it comes off as a negative adjustment in the
                // period of the cancellation (the credit-note rule). Otherwise it never counts.
                $reversedLater = $invoiceDate !== null && $leg->cancelled_at !== null
                    && $this->periodStart($invoiceDate)->lessThan($this->periodStart($leg->cancelled_at));
                if (! $reversedLater || $from !== self::HOME) {
                    continue;
                }
                if ($this->inPeriod($leg->cancelled_at)) {
                    $lines[$line]['adjustment'] -= $net;
                    $lines[$line]['vat'] -= $vat;
                    $lines[$line]['rows'][] = ['line' => $line, 'adjustment' => true, 'net' => -$net, 'vat' => -$vat, 'date' => $leg->cancelled_at->toDateString()] + $row;

                    continue;
                }
                // Falls through: counted in its invoice period like any other trip.
            }
            if (! $this->inPeriod($taxDate)) {
                continue;
            }

            if ($from !== self::HOME) {
                // Transport that starts outside Bahrain is outside Bahrain VAT.
                $outOfScope[] = $row;

                continue;
            }

            $lines[$line]['amount'] += $net;
            $lines[$line]['vat'] += $vat;
            $lines[$line]['rows'][] = $row + ['line' => $line];
            $updated = $leg->getAttribute('updated_at');
            $this->flagChangedLater($attention, $updated instanceof DateTimeInterface ? Carbon::instance($updated) : null, $row);

            if ($to !== self::HOME && $vat <= 0.0) {
                self::flag($attention, 'limo_international_zero', 'Limousine trips from Bahrain to another country with no VAT',
                    'Put on the zero-rated line as charged. NBR\'s transport guide makes international trips in a car with fewer than ten seats standard-rated (10%); the owner is confirming with NBR. If 10% applies, the VAT shown here is what would be due.',
                    $row + ['if_on_top' => round($net * self::RATE / 100, 3), 'if_included' => round($net / 11, 3)], $net, round($net / 11, 3));
            }
            if ($vat > 0.0 && abs(round($net * self::RATE / 100, 3) - $vat) > 0.01) {
                self::flag($attention, 'limo_vat_not_10', 'Limousine trips whose VAT is not 10%',
                    'The VAT was typed on the trip. Check the rate before filing.', $row, $net, $vat);
            }
        }

        // Bills with no booking behind them (a quotation, a charge typed by hand): their trips are not
        // counted above, so the ERP cannot place them on a line.
        if ($hasInvoices) {
            $loose = \Modules\Limousine\Models\LimoInvoice::query()->whereNull('booking_id')
                ->whereDate('issue_date', '>=', $this->from->toDateString())->whereDate('issue_date', '<=', $this->to->toDateString())->get();
            foreach ($loose as $invoice) {
                self::flag($attention, 'limo_loose_invoices', 'Limousine invoices without a booking',
                    'Their trips are not counted on any line. Add them by hand from the invoice.',
                    ['source' => 'limousine', 'document' => (string) ($invoice->reference ?? ('#' . $invoice->id)), 'id' => $invoice->id, 'date' => $invoice->issue_date?->toDateString(), 'customer' => '', 'registered' => false, 'net' => (float) $invoice->total, 'vat' => 0.0],
                    (float) $invoice->total, 0.0);
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $lines
     * @param  array<string, array<string, mixed>>  $attention
     */
    private function pos(array &$lines, array &$attention): void
    {
        if (! class_exists(PosOrder::class) || ! Schema::hasTable('pos_orders')) {
            return;
        }
        $orders = PosOrder::query()
            ->whereIn('state', [OrderState::Paid->value, OrderState::Done->value])
            ->where(function ($q): void {
                $q->whereBetween('ordered_at', [$this->from, $this->to->copy()->endOfDay()])
                    ->orWhere(fn ($n) => $n->whereNull('ordered_at')->whereBetween('created_at', [$this->from, $this->to->copy()->endOfDay()]));
            })
            ->orderBy('id')->get();

        foreach ($orders as $order) {
            // `tax_total` is worked out on the list price (before the customer discount and any
            // prepaid credit), and `total` also carries an untaxed delivery charge. So the amount
            // is the subtotal less discount and credit, and the VAT is scaled to it.
            $subtotal = (float) $order->subtotal;
            $net = round(max(0.0, $subtotal - (float) $order->credit_applied - (float) $order->customer_discount_total), 3);
            $vat = $subtotal > 0.0 ? round((float) $order->tax_total * $net / $subtotal, 3) : 0.0;
            $row = ['source' => 'pos', 'document' => (string) $order->reference, 'id' => $order->id, 'date' => ($order->ordered_at ?? $order->created_at)?->toDateString(), 'customer' => (string) ($order->customer_name ?? ''), 'registered' => false, 'net' => $net, 'vat' => $vat];
            if ((float) $order->delivery_charge > 0.0) {
                self::flag($attention, 'pos_delivery_untaxed', 'Shop delivery charges billed without VAT',
                    'The delivery charged to the customer is outside the VAT worked out on the sale and is not on any line. Delivery with a sale is usually part of it (10%); check with the accountant.',
                    ['net' => round((float) $order->delivery_charge, 3), 'vat' => 0.0] + $row, (float) $order->delivery_charge, 0.0);
            }
            if ($vat > 0.0) {
                $lines[self::S_STANDARD]['amount'] += $net;
                $lines[self::S_STANDARD]['vat'] += $vat;
                $lines[self::S_STANDARD]['rows'][] = $row + ['line' => self::S_STANDARD];
            } elseif ($net > 0.0) {
                self::flag($attention, 'pos_no_vat', 'Shop sales with no VAT', 'Not on any line. Check whether these items are standard-rated.', $row, $net, 0.0);
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $lines
     * @param  array<string, array<string, mixed>>  $attention
     */
    private function expenses(array &$lines, array &$attention): void
    {
        if (! class_exists(LimoExpense::class) || ! Schema::hasTable('limo_expenses')) {
            return;
        }
        $expenses = LimoExpense::query()
            ->whereDate('date', '>=', $this->from->toDateString())
            ->whereDate('date', '<=', $this->to->toDateString())
            ->orderBy('date')->orderBy('id')->get();

        foreach ($expenses as $expense) {
            $row = ['source' => 'expense', 'document' => (string) ($expense->reference ?? ('#' . $expense->id)), 'id' => $expense->id, 'date' => $expense->date?->toDateString(), 'customer' => (string) ($expense->payee ?? ''), 'registered' => false];
            if ($expense->vat_amount <= 0.0) {
                $lines[self::P_OTHER]['amount'] += (float) $expense->amount;
                $lines[self::P_OTHER]['rows'][] = $row + ['line' => self::P_OTHER, 'net' => round((float) $expense->amount, 3), 'vat' => 0.0];

                continue;
            }
            if ((int) $expense->vat_rate === ExpenseVatReport::BAHRAIN_RATE) {
                $lines[self::P_STANDARD]['amount'] += (float) $expense->net_amount;
                $lines[self::P_STANDARD]['vat'] += (float) $expense->vat_amount;
                $lines[self::P_STANDARD]['rows'][] = $row + ['line' => self::P_STANDARD, 'net' => round((float) $expense->net_amount, 3), 'vat' => round((float) $expense->vat_amount, 3)];
                if (trim((string) $expense->payee) === '' || (string) $expense->bill_path === '') {
                    self::flag($attention, 'expense_missing_invoice', 'Bahrain VAT bills with no supplier name or no photo of the bill',
                        'Claimed on the purchases line. A claim needs the supplier\'s tax invoice; add it before filing.', $row + ['net' => (float) $expense->net_amount, 'vat' => (float) $expense->vat_amount], (float) $expense->net_amount, (float) $expense->vat_amount);
                }
            } else {
                self::flag($attention, 'expense_foreign_vat', 'VAT paid in another country',
                    'Not claimable in Bahrain: a cost, left off the return.', $row + ['net' => (float) $expense->net_amount, 'vat' => (float) $expense->vat_amount], (float) $expense->net_amount, (float) $expense->vat_amount);
            }
        }
    }
}
