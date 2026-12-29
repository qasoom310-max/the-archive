<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Livewire\Concerns\ScrollsToFirstError;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Services\CustomerDocumentEmails;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Support\LegacyInvoiceBookings;

/**
 * Bespoke limousine invoice form: the bill, its running balance + receipts,
 * taking money against it, and dispatching the trip it bills for.
 *
 * The invoice is the middle of the chain — quote → invoice → trip → receipt —
 * so both of those actions belong here rather than somewhere the office has to
 * go looking for.
 */
#[Layout('components.layouts.app')]
#[Title('Invoice')]
final class InvoiceForm extends Component
{
    use GuardsModelAccess;
    use ScrollsToFirstError;

    protected function accessModelKey(): string
    {
        return 'limousine.invoice';
    }

    /** The record being edited — server-set only; the browser must not repoint it. */
    #[Locked]
    public ?int $id = null;

    public ?int $customer_id = null;

    public string $issue_date = '';

    public string $due_date = '';

    public string $subtotal = '0';

    public string $discount = '0';

    public string $notes = '';

    public string $reference = '';

    public string $status = LimoInvoice::STATUS_UNPAID;

    public float $amount_paid = 0;

    #[Locked]
    public ?int $booking_id = null;

    /** Search box of the "Link to a booking" picker on an invoice with no trips. */
    public string $linkSearch = '';

    /**
     * The quotation this new invoice will bill — server-set from the picker.
     *
     * A bill is raised from a price the customer already agreed, so the new
     * invoice screen summons a quote instead of asking the office to retype
     * totals it has on file. Locked: it decides which quote gets billed.
     */
    #[Locked]
    public ?int $quotation_id = null;

    /**
     * What to bill when the chosen quote carries no price — the old system's
     * quotation register came over without prices, so the office types it.
     */
    public string $quoteAmount = '';

    /** Free text over the quote picker — a quote number, or a customer's name. */
    public string $quoteSearch = '';

    public function mount(int|string|null $id = null): void
    {
        // A route segment is always a string, and a non-numeric one
        // ("new") means a new record rather than a bad request.
        $id = is_numeric($id) ? (int) $id : null;

        $this->guardAccess(Permission::Read);
        if ($id !== null) {
            // Anyone who may read invoices may OPEN one (the bookings list's
            // "Open invoice" leads here). Changing it by hand stays the
            // owner's: the page is read-only for others and save() refuses.
            $invoice = LimoInvoice::query()->find($id);
            if ($invoice !== null) {
                $this->id = $invoice->id;
                $this->customer_id = $invoice->customer_id;
                $this->issue_date = $invoice->issue_date?->format('Y-m-d') ?? '';
                $this->due_date = $invoice->due_date?->format('Y-m-d') ?? '';
                $this->subtotal = (string) $invoice->subtotal;
                $this->discount = (string) $invoice->discount;
                $this->notes = $invoice->notes ?? '';
                $this->reference = $invoice->reference ?? '';
                $this->status = $invoice->status;
                $this->amount_paid = $invoice->amount_paid;
                $this->booking_id = $invoice->booking_id;

                return;
            }
        }

        $this->issue_date = now()->format('Y-m-d');
        $this->due_date = now()->addWeek()->format('Y-m-d');
    }

    /**
     * Correcting an existing bill by hand is the owner's job alone.
     *
     * An invoice follows its trip's price and takes a quote's, so retyping one
     * overrides a figure the system derived, and that is not an everyday act.
     * Everyone else sees the page read-only (view, payments, download, take
     * payment). Livewire dispatches straight to methods, so save() asks.
     */
    private function guardManualEdit(): void
    {
        abort_unless(Auth::user()?->isSuperAdmin() ?? false, 403);
    }

    /**
     * @return array<string, list<string>>
     */
    protected function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer'],
            'issue_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'subtotal' => ['required', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ];
    }

    private function previewTotal(): float
    {
        $sub = (float) ($this->subtotal === '' ? '0' : $this->subtotal);
        $disc = (float) ($this->discount === '' ? '0' : $this->discount);

        return round(max(0.0, $sub - $disc), 3);
    }

    /**
     * Save an existing bill.
     *
     * There is no blank-form create any more — an invoice is raised from a
     * quotation (see issueInvoice) or issued with a booking. Livewire
     * dispatches straight to methods, so a stale page still reaching here is
     * refused rather than conjuring a bill from nothing.
     */
    public function save(): void
    {
        if ($this->id === null) {
            $this->addError('quotation_id', __('Pick a quotation to bill.'));

            return;
        }

        $this->guardManualEdit();
        $this->guardSave(false);
        $this->validateFocusing();

        $invoice = LimoInvoice::query()->find($this->id);
        if ($invoice === null) {
            return;
        }

        $invoice->customer_id = $this->customer_id;
        $invoice->issue_date = Carbon::parse($this->issue_date);
        $invoice->due_date = $this->due_date !== '' ? Carbon::parse($this->due_date) : null;
        $invoice->subtotal = (float) $this->subtotal;
        $invoice->discount = (float) ($this->discount === '' ? '0' : $this->discount);
        $invoice->total = $this->previewTotal();
        $invoice->notes = $this->notes !== '' ? $this->notes : null;
        $invoice->save();
        $invoice->recomputePaid();

        session()->flash('toast', __('Invoice saved.'));
        $this->redirect('/app/limousine/invoice', navigate: true);
    }

    /**
     * Quotations waiting to be billed, for the picker on a new invoice.
     *
     * Scoped to the chosen customer, because that is how the office looks for
     * one — and searchable by quote number for when they already know it.
     * Excluded: a quote already invoiced (billing it twice is the whole thing
     * this guards), one that has already become a trip under the old
     * quote-straight-to-booking flow (its trip carries the bill), and a
     * declined one, which is a price nobody agreed. A quote with no price (the
     * old system's register came over without any) is still offered: the
     * office types the amount when billing it.
     *
     * @return \Illuminate\Support\Collection<int, LimoQuotation>
     */
    private function billableQuotes(): \Illuminate\Support\Collection
    {
        $search = trim($this->quoteSearch);

        return LimoQuotation::query()
            ->with('customer:id,name')
            ->doesntHave('invoice')
            ->whereNull('booking_id')
            ->where('status', '!=', LimoQuotation::STATUS_DECLINED)
            ->when($this->customer_id !== null, fn ($q) => $q->where('customer_id', $this->customer_id))
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($w) use ($search): void {
                    $w->where('reference', 'like', '%' . $search . '%')
                        ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', '%' . $search . '%'));
                });
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get();
    }

    /**
     * Choose the quote to bill.
     *
     * Re-checked against the same billable set the list is drawn from — the
     * picker is a convenience, not the rule, and this is what a crafted call
     * meets.
     */
    public function selectQuote(int $id): void
    {
        $this->guardAccess(Permission::Write);

        $quote = LimoQuotation::query()
            ->doesntHave('invoice')
            ->whereNull('booking_id')
            ->where('status', '!=', LimoQuotation::STATUS_DECLINED)
            ->find($id);

        if ($quote === null) {
            $this->addError('quotation_id', __('That quotation cannot be billed.'));

            return;
        }

        $this->resetErrorBag(['quotation_id', 'quoteAmount']);
        $this->quotation_id = $quote->id;
        $this->quoteAmount = '';
        // Following the quote rather than the box: searching a number is how
        // the office finds a quote when it does not remember whose it is.
        $this->customer_id = $quote->customer_id;
    }

    public function clearQuote(): void
    {
        $this->quotation_id = null;
    }

    /** A quote picked for another customer stops applying when the box changes. */
    public function updatedCustomerId(): void
    {
        if ($this->quotation_id === null) {
            return;
        }

        $quote = LimoQuotation::query()->find($this->quotation_id);
        if ($quote === null || $quote->customer_id !== $this->customer_id) {
            $this->quotation_id = null;
        }
    }

    /**
     * Raise the invoice for the picked quotation.
     *
     * The same conversion the quotations list uses, so a bill raised from
     * either door is the same document — idempotent by quotation, so a double
     * press lands on the invoice that already exists rather than a second one.
     */
    public function issueInvoice(): void
    {
        $this->guardSave(true);

        if ($this->quotation_id === null) {
            $this->addError('quotation_id', __('Pick a quotation to bill.'));

            return;
        }

        $quote = LimoQuotation::query()
            ->doesntHave('invoice')
            ->whereNull('booking_id')
            ->where('status', '!=', LimoQuotation::STATUS_DECLINED)
            ->find($this->quotation_id);

        if ($quote === null) {
            $this->addError('quotation_id', __('That quotation cannot be billed.'));

            return;
        }

        // No price on file: the amount typed here becomes the quote's price
        // too, so the quote and its invoice agree.
        if ((float) $quote->fare <= 0) {
            $this->validate(
                ['quoteAmount' => ['required', 'numeric', 'gt:0']],
                ['quoteAmount.required' => __('This quotation has no price. Enter the amount to bill.')],
            );
            $quote->fare = round((float) $this->quoteAmount, 3);
            $quote->save();
        }

        $invoice = $quote->convertToInvoice();
        if ($invoice->wasRecentlyCreated) {
            app(CustomerDocumentEmails::class)->invoiceIssued((int) $invoice->id);
        }

        session()->flash('toast', __('Invoice issued from the quotation.'));
        // The list, not a form: a bill is a document, and everything anyone
        // does with one — download it, dispatch its trip, take money — is a
        // button on its row.
        $this->redirect('/app/limousine/invoice', navigate: true);
    }

    /** Payment dialog: open when set, with the balance offered. */
    public bool $collecting = false;

    public string $collectAmount = '0';

    public string $collectMethod = 'cash';

    public string $collectNote = '';

    /** The day the money was received (Y-m-d): today unless the office says otherwise. */
    public string $collectDate = '';

    /**
     * Take money against this invoice.
     *
     * Offered as the whole remaining balance, because that is what is being
     * asked for far more often than a part of it — and a figure already in the
     * box is one less thing to get wrong at the counter.
     */
    public function openCollect(): void
    {
        $this->guardAccess(Permission::Write);

        $invoice = $this->invoice();
        if ($invoice === null) {
            return;
        }

        $this->collectAmount = (string) max(0.0, $invoice->balance());
        $this->collectMethod = 'cash';
        $this->collectNote = '';
        $this->collectDate = now()->toDateString();
        $this->collecting = true;
    }

    public function closeCollect(): void
    {
        $this->collecting = false;
    }

    /**
     * Record the payment — through the SAME path the bookings queue uses.
     *
     * One service issues the receipt and settles the booking, so money taken
     * here and money taken at the counter cannot end up meaning different
     * things. An invoice with no trip behind it is not payable this way: the
     * receipt belongs to a job.
     */
    public function saveCollect(BookingPayments $payments): void
    {
        $this->guardAccess(Permission::Write);

        $invoice = $this->invoice();
        if ($invoice === null) {
            return;
        }

        $this->validateFocusing([
            'collectAmount' => ['required', 'numeric', 'min:0.001'],
            'collectDate' => ['required', 'date', 'before_or_equal:today'],
            'collectMethod' => ['required', 'in:' . implode(',', array_column(LimoReceipt::methodOptions(), 'value'))],
            'collectNote' => ['nullable', 'string', 'max:255'],
        ], [
            'collectDate.before_or_equal' => __('A payment cannot be dated in the future.'),
        ], [
            'collectAmount' => __('Amount'),
            'collectDate' => __('Date received'),
        ]);

        if (round((float) $this->collectAmount, 3) > max(0.0, $invoice->balance()) + 0.0005) {
            $this->addError('collectAmount', __('That is more than what is left to pay on this invoice (:amount).', [
                'amount' => \App\Erp\Views\ValueFormat::money(max(0.0, $invoice->balance())),
            ]));

            return;
        }

        if ($invoice->isAwaitingTrip()) {
            $this->addError('collectAmount', __('Create the trip first — a receipt belongs to a job.'));

            return;
        }

        $note = $this->collectNote !== '' ? $this->collectNote : null;
        $on = \Illuminate\Support\Carbon::parse($this->collectDate);
        $booking = $invoice->booking;

        try {
            $receipt = $booking !== null
                ? $payments->receive($booking, (float) $this->collectAmount, $this->collectMethod, $note, null, $on, $invoice, checked: true)
                : $payments->receiveForCharge($invoice, (float) $this->collectAmount, $this->collectMethod, $note, null, $on, checked: true);
        } catch (\Modules\Limousine\Services\PaymentRefused $refused) {
            $this->addError('collectAmount', $refused->getMessage());

            return;
        }
        if ($receipt !== null) {
            app(CustomerDocumentEmails::class)->paymentReceived((int) $receipt->id);
        }

        $this->collecting = false;
        session()->flash('toast', __('Payment recorded.'));
    }

    /**
     * Dispatch the journey this invoice bills for.
     *
     * Only reachable on an invoice raised from a quotation — that is what holds
     * the legs. An invoice raised alongside a booking already has its trip.
     */
    public function createTrip(): void
    {
        $this->guardAccess(Permission::Write);

        $invoice = $this->invoice();
        if ($invoice === null) {
            return;
        }

        $booking = $invoice->createTrip();
        if ($booking === null) {
            $this->addError('id', __('This invoice has no quotation to build a trip from.'));

            return;
        }

        session()->flash('toast', $invoice->tripsMadeMessage() ?? __('Trip created from this invoice.'));
        $this->redirect('/app/limousine/booking/' . $booking->id, navigate: true);
    }

    private function invoice(): ?LimoInvoice
    {
        return $this->id !== null
            ? LimoInvoice::query()->with(['booking', 'quotation'])->find($this->id)
            : null;
    }

    /**
     * Bookings an invoice with no trips behind it can be linked to.
     *
     * Some invoices reached this system without their booking (the ones raised
     * here and brought back after the September wipe, mainly), so their PDF
     * prints "Limousine services" and no journey. Only the same customer's
     * bookings that have no invoice of their own and cost exactly what the
     * invoice bills are offered: a linked invoice follows its booking's price
     * from then on, so a different fare would quietly change the bill.
     *
     * @return \Illuminate\Database\Eloquent\Builder<LimoBooking>
     */
    private function linkableBookingsQuery(LimoInvoice $invoice): \Illuminate\Database\Eloquent\Builder
    {
        $total = round((float) $invoice->total, 3);

        return LimoBooking::query()
            ->where('customer_id', $invoice->customer_id)
            ->where('status', '!=', LimoBooking::STATUS_CANCELLED)
            ->doesntHave('invoices')
            ->whereBetween('fare', [$total - 0.0005, $total + 0.0005]);
    }

    private function mayLink(?LimoInvoice $invoice): bool
    {
        return $invoice !== null
            && $invoice->booking_id === null
            && $invoice->quotation_id === null
            && $this->mayAccess(Permission::Write);
    }

    /** @return \Illuminate\Support\Collection<int, LimoBooking> */
    private function linkableBookings(LimoInvoice $invoice): \Illuminate\Support\Collection
    {
        $search = trim($this->linkSearch);

        return $this->linkableBookingsQuery($invoice)
            ->with(['legs' => fn ($q) => $q->orderBy('sequence')])
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($w) use ($search): void {
                    $w->where('reference', 'like', '%' . $search . '%')
                        ->orWhereHas('legs', fn ($l) => $l->where(fn ($r) => $r->where('reference', 'like', '%' . $search . '%')
                            ->orWhere('previous_reference', 'like', '%' . $search . '%')));
                });
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get();
    }

    /**
     * Tie this invoice to its booking, so its trips print on the invoice and
     * the combined invoice. The booking's unclaimed receipts come with it.
     * Re-checked against the same rule the picker is drawn from.
     */
    public function linkBooking(int $bookingId): void
    {
        $invoice = $this->id !== null ? LimoInvoice::query()->find($this->id) : null;
        abort_unless($this->mayLink($invoice), 403);
        /** @var LimoInvoice $invoice */
        $booking = $this->linkableBookingsQuery($invoice)->find($bookingId);
        if ($booking === null) {
            $this->addError('linkSearch', __('That booking cannot be linked to this invoice.'));

            return;
        }

        LegacyInvoiceBookings::link($invoice, (int) $booking->id);
        $this->booking_id = (int) $booking->id;
        $this->linkSearch = '';

        app(ActivityLogger::class)->log(
            'updated',
            (string) $invoice->reference,
            __('Linked to booking :reference', ['reference' => (string) $booking->reference]),
        );

        session()->flash('toast', __('Invoice linked to booking :reference.', ['reference' => (string) $booking->reference]));
    }

    public function render(): View
    {
        $invoice = $this->id !== null ? LimoInvoice::query()->with(['receipts', 'booking', 'quotation'])->find($this->id) : null;
        $receipts = $invoice !== null ? $invoice->receipts : collect();
        $balance = $invoice !== null ? $invoice->balance() : $this->previewTotal();

        // The new-invoice screen is a quote picker, not a blank form, so the
        // list and the chosen quote are only built on that path.
        $selectedQuote = $this->id === null && $this->quotation_id !== null
            ? LimoQuotation::query()->with('customer:id,name')->find($this->quotation_id)
            : null;

        // Only the owner edits an existing bill; everyone else reads it, so
        // they are not sent the whole customer list (thousands of names) a
        // picker needs.
        $canEdit = $invoice === null || (Auth::user()?->isSuperAdmin() ?? false);
        $mayWrite = $this->mayAccess(Permission::Write);

        return view('limousine::invoice-form', [
            // See BookingForm::render() — an already-selected customer must
            // stay visible even if it was deactivated after this invoice
            // was raised.
            'customers' => $canEdit ? LimoCustomer::activeOrSelected($this->customer_id, ['id', 'name', 'phone']) : collect(),
            'customerName' => $invoice !== null ? (string) (LimoCustomer::query()->whereKey($invoice->customer_id)->value('name') ?? '—') : '',
            'canEdit' => $canEdit,
            'quotes' => $this->id === null ? $this->billableQuotes() : collect(),
            'selectedQuote' => $selectedQuote,
            'previewTotal' => $selectedQuote !== null
                ? ((float) $selectedQuote->fare > 0 ? (float) $selectedQuote->fare : round((float) (is_numeric($this->quoteAmount) ? $this->quoteAmount : 0), 3))
                : $this->previewTotal(),
            'balance' => $balance,
            'receipts' => $receipts,
            'invoice' => $invoice,
            // The trip action only makes sense on an invoice that came from a
            // quotation and has not been dispatched yet.
            'canCreateTrip' => $mayWrite && $invoice !== null && $invoice->booking_id === null && $invoice->quotation_id !== null,
            // Said before the press: a line for several cars makes a trip for each.
            'tripsToMake' => $invoice !== null && $invoice->booking_id === null && ($invoice->quotation?->hasLinesForSeveralCars() ?? false)
                ? $invoice->quotation->tripCount()
                : 0,
            'canCollect' => $mayWrite && $invoice !== null && $invoice->balance() > 0,
            'canLink' => $this->mayLink($invoice),
            'linkable' => $invoice !== null && $this->mayLink($invoice) ? $this->linkableBookings($invoice) : collect(),
            'isEditing' => $this->id !== null,
        ]);
    }
}
