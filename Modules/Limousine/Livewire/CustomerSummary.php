<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\AccountPayment;
use Modules\Limousine\Services\LimoStatement;
use Modules\Limousine\Services\ReceiptAllocation;
use Modules\Limousine\Support\UninvoicedBookings;

/**
 * Everything one customer has asked us for, on one page.
 *
 * A company like Dadabhai books over and over, and until now the only way to
 * see their account was to search the queue and read rows off it — which shows
 * trips but never answers "what do they owe us" or "what have they asked for
 * that we have not priced yet".
 *
 * The money comes from the INVOICES, not from the bookings' own fare/advance:
 * the invoice is the document the customer owes under, and it stops following
 * a trip's price once money has landed against it. Adding up fares instead
 * would quietly re-price history.
 *
 * The one exception is a booking that owes money and was never invoiced (old
 * trips imported as unpaid): it is added to Outstanding and listed with a
 * button that raises its invoice, see {@see UninvoicedBookings}.
 */
#[Layout('components.layouts.app')]
#[Title('Customer')]
final class CustomerSummary extends Component
{
    use GuardsModelAccess;

    /** Whose account this is — server-set; the browser must not repoint it. */
    #[Locked]
    public int $id = 0;

    protected function accessModelKey(): string
    {
        return 'limousine.customer';
    }

    public function mount(int $id): void
    {
        $this->guardAccess(Permission::Read);
        $this->id = $id;
    }

    /**
     * The statement period. In the URL so a range can be sent to a colleague,
     * and so the download link and the screen can never disagree about it.
     */
    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    /** Late-fee dialog: open when set. */
    public bool $charging = false;

    public string $feeAmount = '0';

    public string $feeDate = '';

    public string $feePeriod = '';

    public string $feeReason = '';

    /**
     * Raising a penalty is a management decision, not a counter action.
     *
     * Taking money that is owed is ordinary work; deciding the customer owes
     * MORE than we quoted is not, so it takes an admin. mount() would not hold
     * it on its own — Livewire dispatches straight to methods.
     */
    private function guardCharge(): void
    {
        abort_unless(Auth::user()?->canChargeLateFees() ?? false, 403);
    }

    public function openFee(): void
    {
        $this->guardCharge();

        $this->feeAmount = '0';
        $this->feeDate = now()->format('Y-m-d');
        // Prefilled from the statement period when one is set: a late fee is
        // almost always charged for the months just looked at.
        $this->feePeriod = $this->periodLabel();
        $this->feeReason = '';
        $this->resetErrorBag();
        $this->charging = true;
    }

    public function closeFee(): void
    {
        $this->charging = false;
    }

    /** "June 2026 — July 2026" from the statement range, or this month. */
    private function periodLabel(): string
    {
        if ($this->from === '' && $this->to === '') {
            return now()->isoFormat('MMMM YYYY');
        }

        $start = $this->from !== '' ? Carbon::parse($this->from)->isoFormat('MMMM YYYY') : '';
        $end = $this->to !== '' ? Carbon::parse($this->to)->isoFormat('MMMM YYYY') : '';

        if ($start === '' || $start === $end) {
            return $end !== '' ? $end : $start;
        }

        return $end === '' ? $start : $start . ' — ' . $end;
    }

    /**
     * Charge a late-payment penalty.
     *
     * Raised as an invoice, because that is where every other debt lives — a
     * fee in its own side table would have to be taught to the statement, the
     * outstanding balance and the payment screens separately, and one of them
     * would be forgotten. The label is what the document prints instead of a
     * route.
     */
    public function saveFee(): void
    {
        $this->guardCharge();

        $customer = LimoCustomer::query()->find($this->id);
        if ($customer === null) {
            return;
        }

        $this->validate([
            'feeAmount' => ['required', 'numeric', 'min:0.001'],
            'feeDate' => ['required', 'date'],
            'feePeriod' => ['required', 'string', 'max:120'],
            'feeReason' => ['nullable', 'string', 'max:255'],
        ]);

        $amount = round((float) $this->feeAmount, 3);
        $invoice = new LimoInvoice();
        $invoice->customer_id = $customer->id;
        $invoice->issue_date = Carbon::parse($this->feeDate);
        $invoice->due_date = Carbon::parse($this->feeDate);
        $invoice->subtotal = $amount;
        $invoice->total = $amount;
        $invoice->charge_label = __('Late payment charge — :period', ['period' => $this->feePeriod]);
        $invoice->notes = $this->feeReason !== '' ? $this->feeReason : null;
        $invoice->save();

        $this->charging = false;
        session()->flash('toast', __('Late payment charge added.'));
    }

    /** Who may raise an invoice for a trip that has none. */
    private function mayInvoice(): bool
    {
        return app(AccessControl::class)->allows(Auth::user(), 'limousine.invoice', Permission::Create);
    }

    /**
     * Raise invoices for this customer's owed trips that have none: one
     * booking, or every one listed. Only bookings still on that list are
     * touched, so a stale page cannot invoice something twice or invoice
     * another customer's booking.
     */
    public function invoiceTrips(?int $bookingId = null): void
    {
        $this->guardAccess(Permission::Read);
        abort_unless($this->mayInvoice(), 403);

        $bookings = UninvoicedBookings::forCustomer($this->id)
            ->filter(fn (LimoBooking $b): bool => ($bookingId === null || (int) $b->id === $bookingId)
                && ! UninvoicedBookings::hasMoneyWithoutReceipts($b));

        $references = [];
        foreach ($bookings as $booking) {
            $references[] = UninvoicedBookings::invoice($booking)->reference;
        }

        if ($references === []) {
            session()->flash('toast', __('Nothing to invoice.'));

            return;
        }

        app(ActivityLogger::class)->log('invoiced', __('Limousine invoices'), implode(', ', $references));
        session()->flash('toast', __(':count invoices raised.', ['count' => count($references)]));
    }

    /** Pay-on-account dialog: open when set. */
    public bool $paying = false;

    public string $payAmount = '0';

    public string $payMethod = 'cash';

    public string $payNote = '';

    /**
     * Split by hand instead of oldest bill first: the customer said which
     * invoices this money is for.
     */
    public bool $payManual = false;

    /** @var array<int|string, string> invoice id => amount typed for it */
    public array $payAlloc = [];

    /**
     * Take a lump sum against the whole account.
     *
     * A company hands over a round figure rather than settling one trip, so the
     * whole outstanding balance is offered — the office types over it when the
     * customer is paying less, which is the usual case.
     */
    public function openPay(AccountPayment $account): void
    {
        $this->guardAccess(Permission::Write);

        $customer = LimoCustomer::query()->find($this->id);
        if ($customer === null) {
            return;
        }

        // What the account can really take: a bill whose trip is already paid
        // is not offered, whatever balance it still shows.
        $owed = $account->owed($customer);

        $this->payAmount = (string) $owed;
        $this->payMethod = 'cash';
        $this->payNote = '';
        $this->payManual = false;
        $this->payAlloc = [];
        $this->resetErrorBag();
        $this->paying = true;
    }

    public function closePay(): void
    {
        $this->paying = false;
    }

    /** Switching to a split by hand starts from the oldest-first spread. */
    public function updatedPayManual(bool $on): void
    {
        $customer = LimoCustomer::query()->find($this->id);
        if (! $on || $customer === null) {
            return;
        }

        $this->payAlloc = [];
        foreach (app(AccountPayment::class)->plan($customer, (float) $this->payAmount) as $slice) {
            $this->payAlloc[(int) $slice['invoice']->id] = (string) $slice['amount'];
        }
    }

    /**
     * Take the payment: over the bills (oldest first, or as split by hand),
     * and whatever is more than they owe kept as the customer's credit.
     *
     * Money that is more than the account owes used to be refused. A customer
     * paying in advance is ordinary, so it is now kept on account, shown as
     * customer credit, and applied to the next invoice from this page.
     */
    public function savePay(AccountPayment $account, ReceiptAllocation $allocation): void
    {
        $this->guardAccess(Permission::Write);

        $customer = LimoCustomer::query()->find($this->id);
        if ($customer === null) {
            return;
        }

        $this->validate([
            'payAmount' => ['required', 'numeric', 'min:0.001'],
            'payMethod' => ['required', 'in:' . implode(',', array_column(LimoReceipt::methodOptions(), 'value'))],
            'payNote' => ['nullable', 'string', 'max:255'],
        ]);

        $amount = round((float) $this->payAmount, 3);
        $plan = $this->payManual ? $this->manualPlan($account, $customer, $amount) : $account->plan($customer, $amount);
        if ($plan === null) {
            return; // the reason is on the form
        }

        $note = $this->payNote !== '' ? $this->payNote : null;
        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($account, $allocation, $customer, $plan, $amount, $note): array {
            $result = $account->apply($plan, $amount, $this->payMethod, $note);
            $allocation->keepOnAccount($customer, $result['unallocated'], $this->payMethod, $note);

            return $result;
        });

        $this->paying = false;
        $message = $result['receipts'] > 0
            ? __(':amount received across :count invoices.', [
                'amount' => \App\Erp\Views\ValueFormat::money($result['allocated']),
                'count' => $result['receipts'],
            ])
            : '';
        if ($result['unallocated'] > 0.0005) {
            $message = trim($message . ' ' . __(':amount kept as customer credit.', [
                'amount' => \App\Erp\Views\ValueFormat::money($result['unallocated']),
            ]));
        }
        session()->flash('toast', $message);
    }

    /**
     * The split typed by hand, checked: each bill takes no more than it can,
     * and together no more than the money handed over. Null, with the reason on
     * the form, when it does not add up.
     *
     * @return list<array{invoice: LimoInvoice, amount: float, settles: bool}>|null
     */
    private function manualPlan(AccountPayment $account, LimoCustomer $customer, float $amount): ?array
    {
        $rows = [];
        foreach ($account->position($customer)['bills'] as $row) {
            $rows[(int) $row['invoice']->id] = $row;
        }

        $plan = [];
        $total = 0.0;
        foreach ($this->payAlloc as $id => $typed) {
            $take = round((float) $typed, 3);
            if ($take <= 0.0) {
                continue;
            }
            $row = $rows[(int) $id] ?? null;
            if ($row === null || $take > $row['amount'] + 0.0005) {
                $this->addError('payAlloc', __('An invoice was given more than it still owes (:amount).', [
                    'amount' => \App\Erp\Views\ValueFormat::money($row['amount'] ?? 0.0),
                ]));

                return null;
            }
            $plan[] = ['invoice' => $row['invoice'], 'amount' => $take, 'settles' => $take + 0.0005 >= $row['amount']];
            $total = round($total + $take, 3);
        }

        if ($total > $amount + 0.0005) {
            $this->addError('payAlloc', __('The invoices add up to more than the payment (:amount).', [
                'amount' => \App\Erp\Views\ValueFormat::money($amount),
            ]));

            return null;
        }

        return $plan;
    }

    /** Apply-credit dialog: the loose payment being matched, when open. */
    public ?int $matchingId = null;

    public string $matchInvoiceId = '';

    public string $matchAmount = '';

    public function openMatch(int $receiptId, ReceiptAllocation $allocation): void
    {
        $this->guardAccess(Permission::Write);

        $receipt = LimoReceipt::query()->where('customer_id', $this->id)->whereNull('invoice_id')->find($receiptId);
        if ($receipt === null) {
            return;
        }

        $first = $allocation->targets($receipt)[0] ?? null;
        $this->matchingId = (int) $receipt->id;
        $this->matchInvoiceId = $first !== null ? (string) $first['invoice']->id : '';
        $this->matchAmount = $first !== null ? (string) $first['amount'] : '';
        $this->resetErrorBag();
    }

    public function closeMatch(): void
    {
        $this->matchingId = null;
    }

    /** Put a loose payment, or part of it, on the invoice the office picked. */
    public function saveMatch(ReceiptAllocation $allocation): void
    {
        $this->guardAccess(Permission::Write);

        $this->validate([
            'matchInvoiceId' => ['required', 'integer'],
            'matchAmount' => ['required', 'numeric', 'min:0.001'],
        ]);

        // Only this customer's own payment and own bill: a stale page or an
        // edited request cannot reach another account.
        $receipt = LimoReceipt::query()->where('customer_id', $this->id)->find($this->matchingId);
        $invoice = LimoInvoice::query()->where('customer_id', $this->id)->find((int) $this->matchInvoiceId);
        if ($receipt === null || $invoice === null) {
            $this->addError('matchInvoiceId', __('That payment or invoice is no longer there.'));

            return;
        }

        try {
            $paid = $allocation->apply($receipt, $invoice, (float) $this->matchAmount);
        } catch (\Modules\Limousine\Services\PaymentRefused $e) {
            $this->addError('matchAmount', $e->getMessage());

            return;
        }

        $this->matchingId = null;
        session()->flash('toast', __(':receipt matched to invoice :invoice.', [
            'receipt' => (string) $paid->reference,
            'invoice' => (string) $invoice->reference,
        ]));
    }

    /** Match every loose payment it can, oldest first. */
    public function matchAll(ReceiptAllocation $allocation): void
    {
        $this->guardAccess(Permission::Write);

        $customer = LimoCustomer::query()->find($this->id);
        if ($customer === null) {
            return;
        }

        $result = $allocation->applyAll($customer);
        session()->flash('toast', $result['matched'] > 0
            ? __(':amount matched to invoices.', ['amount' => \App\Erp\Views\ValueFormat::money($result['amount'])])
            : __('Nothing could be matched: no open invoice can take these payments.'));
    }

    /** How many of each are shown before the "see all" link takes over. */
    private const SHOWN = 15;

    public function render(AccountPayment $account): View
    {
        $customer = LimoCustomer::query()->findOrFail($this->id);

        $invoices = LimoInvoice::query()
            ->where('customer_id', $customer->id)
            ->orderByDesc('id')
            ->get();

        $billed = round((float) $invoices->sum('total'), 3);
        $received = round((float) $invoices->sum('amount_paid'), 3);

        // Owed trips with no invoice at all: counted in Outstanding so this
        // page agrees with the bookings list, and listed so they get billed.
        $uninvoiced = UninvoicedBookings::forCustomer($customer->id);
        $uninvoicedOwed = UninvoicedBookings::owed($uninvoiced);

        // Their trips, newest first — the same unit the queue dispatches, so
        // what they see here matches what they see there.
        $legs = LimoLeg::query()
            ->whereMorphedTo('legable', LimoBooking::class)
            ->whereHasMorph('legable', LimoBooking::class, fn ($b) => $b->where('customer_id', $customer->id))
            ->with('legable')
            ->orderByDesc('start_at')
            ->orderBy('sequence')
            ->limit(self::SHOWN)
            ->get();

        $tripCount = LimoLeg::query()
            ->whereMorphedTo('legable', LimoBooking::class)
            ->whereHasMorph('legable', LimoBooking::class, fn ($b) => $b->where('customer_id', $customer->id))
            ->count();

        // Quotes still waiting on an answer: asked for, not yet billed. The
        // half of an account that a list of trips cannot show.
        $openQuotes = LimoQuotation::query()
            ->where('customer_id', $customer->id)
            ->doesntHave('invoice')
            ->whereNull('booking_id')
            ->where('status', '!=', LimoQuotation::STATUS_DECLINED)
            ->orderByDesc('id')
            ->limit(self::SHOWN)
            ->get();

        // A balance left on a bill whose trip is already paid is not owed: the
        // bookings list reads that trip paid, and no payment can land on it.
        $position = $account->position($customer);
        $paidElsewhere = $position['paidElsewhere'];

        // The whole account, read the way the statement reads it, so this page
        // and the PDF and Excel copies always show the same figures.
        $ledger = app(LimoStatement::class)->build($customer);
        $allocation = app(ReceiptAllocation::class);
        $loose = $ledger['reconciliation']['unallocated']->map(fn (LimoReceipt $r): array => [
            'receipt' => $r,
            'onAccount' => ReceiptAllocation::isOnAccount($r),
            'canMatch' => $allocation->targets($r) !== [],
        ]);
        $matching = $this->matchingId !== null ? LimoReceipt::query()->where('customer_id', $customer->id)->find($this->matchingId) : null;

        return view('limousine::customer-summary', [
            'customer' => $customer,
            'billed' => $billed,
            'received' => $received,
            // Never negative: money paid beyond the charges is the customer's
            // credit, shown apart, not an unpaid amount below zero.
            'outstanding' => $ledger['outstanding'],
            'customerCredit' => $ledger['customerCredit'],
            'status' => $ledger['status'],
            'statusLabel' => $ledger['statusLabel'],
            'overdue' => $ledger['reconciliation']['overdue'],
            'needsReconciliation' => $ledger['needsReconciliation'],
            'loose' => $loose,
            'overpaid' => $ledger['reconciliation']['overpaid'],
            'matching' => $matching,
            'matchTargets' => $matching !== null ? $allocation->targets($matching) : [],
            'canWrite' => $this->mayAccess(Permission::Write),
            'statementExcelUrl' => url('/app/limousine/customer/' . $customer->id . '/statement/excel'
                . '?from=' . urlencode($this->from) . '&to=' . urlencode($this->to)),
            'paidElsewhere' => $paidElsewhere,
            'uninvoiced' => $uninvoiced,
            'uninvoicedOwed' => $uninvoicedOwed,
            'canInvoice' => $uninvoiced->isNotEmpty() && $this->mayInvoice(),
            'tripCount' => $tripCount,
            'legs' => $legs,
            // Bills with money still to take, read like the statement: a bill
            // whose trip is already paid is not listed as owed.
            'openInvoices' => array_slice($ledger['reconciliation']['openInvoices'], 0, self::SHOWN),
            'payRows' => $position['bills'],
            'invoiceCount' => $invoices->count(),
            'openQuotes' => $openQuotes,
            'shown' => self::SHOWN,
            // What is actually payable, and how the typed figure would land.
            // A payment that spreads itself silently is one nobody can check.
            'settleable' => collect($position['bills'])->map(static fn (array $row): LimoInvoice => $row['invoice'])->values(),
            'canCharge' => Auth::user()?->canChargeLateFees() ?? false,
            'statementUrl' => url('/app/limousine/customer/' . $customer->id . '/statement'
                . '?from=' . urlencode($this->from) . '&to=' . urlencode($this->to)),
            'payPlan' => $this->paying ? $account->plan($customer, (float) $this->payAmount) : [],
        ]);
    }
}
