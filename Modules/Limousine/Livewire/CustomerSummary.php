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
        $this->resetErrorBag();
        $this->paying = true;
    }

    public function closePay(): void
    {
        $this->paying = false;
    }

    /**
     * Spread the payment across the account, oldest bill first.
     *
     * Refused when it is more than the account can absorb: money with nowhere
     * to go would either vanish or sit as an untracked credit, and neither is
     * something the office could later explain.
     */
    public function savePay(AccountPayment $account): void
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

        $settleable = $account->owed($customer);

        if ($settleable <= 0.0) {
            $this->addError('payAmount', __('Nothing on this account can take a payment yet.'));

            return;
        }

        if (round((float) $this->payAmount, 3) > $settleable + 0.0005) {
            $this->addError('payAmount', __('That is more than this account owes (:amount).', [
                'amount' => \App\Erp\Views\ValueFormat::money($settleable),
            ]));

            return;
        }

        $result = $account->settle($customer, (float) $this->payAmount, $this->payMethod, $this->payNote !== '' ? $this->payNote : null);

        $this->paying = false;
        session()->flash('toast', __(':amount received across :count invoices.', [
            'amount' => \App\Erp\Views\ValueFormat::money($result['allocated']),
            'count' => $result['receipts'],
        ]));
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

        return view('limousine::customer-summary', [
            'customer' => $customer,
            'billed' => $billed,
            'received' => $received,
            // Floored: an overpaid account is settled, not owed a negative.
            'outstanding' => round(max(0.0, $billed - $received - $paidElsewhere) + $uninvoicedOwed, 3),
            'paidElsewhere' => $paidElsewhere,
            'uninvoiced' => $uninvoiced,
            'uninvoicedOwed' => $uninvoicedOwed,
            'canInvoice' => $uninvoiced->isNotEmpty() && $this->mayInvoice(),
            'tripCount' => $tripCount,
            'legs' => $legs,
            'openInvoices' => $invoices->filter(fn (LimoInvoice $i) => $i->balance() > 0)->take(self::SHOWN),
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
