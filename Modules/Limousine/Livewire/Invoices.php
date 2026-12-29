<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use Modules\Limousine\Livewire\Concerns\DeletesRecords;
use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Livewire\Concerns\PicksDocumentCurrency;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Limousine\Models\LimoBulkInvoice;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Services\BulkInvoices;
use Modules\Limousine\Services\CustomerDocumentEmails;
use Modules\Limousine\Support\QuoteLineCars;
use Modules\Limousine\Support\TripInvoiceLookup;

/**
 * The bills, and the three things anyone does with one.
 *
 * There is no invoice page to open: a bill is a document, not a workspace, so
 * the row offers Download, Create trip and Receive payment and nothing else —
 * the same shape the receipts list took for the same reason. Everything here
 * goes through the services the rest of the module uses, so money taken from a
 * row and money taken at the counter cannot come to mean different things.
 */
#[Layout('components.layouts.app')]
#[Title('Invoices')]
final class Invoices extends Component
{
    use DeletesRecords;
    use GuardsModelAccess;
    use PicksDocumentCurrency;
    use WithPagination;

    #[Url]
    public string $tab = 'all';

    /** Free text across the bill, the customer and the trip it bills for. */
    #[Url(except: '')]
    public string $search = '';

    /** Issue-date window — how "this month's invoices" is asked for. */
    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    /**
     * Invoices ticked for a combined bill.
     *
     * Kept on the component rather than in the URL so a selection survives
     * paging and re-filtering: picking a month, ticking it, then picking
     * another month is exactly how a quarter gets billed in one go.
     *
     * @var list<int>
     */
    public array $selected = [];

    /** Show only the invoices of this bulk invoice (opened from its row). */
    #[Url(as: 'bulk', except: 0)]
    public int $bulkFilter = 0;

    /** What the last bulk-invoice action did, said on the page. */
    public string $notice = '';

    /** Payment dialog for a whole bulk invoice, or null. */
    #[Locked]
    public ?int $payingBulkId = null;

    /** "Add invoices" dialog for a bulk invoice, or null. */
    #[Locked]
    public ?int $addingBulkId = null;

    /** @var list<int|string> the invoices ticked to put in it */
    public array $addPicked = [];

    /** Narrows the list in the "Add invoices" dialog. */
    public string $addSearch = '';

    /** "Remove invoices" dialog for a bulk invoice, or null. */
    #[Locked]
    public ?int $removingBulkId = null;

    /** @var list<int|string> the invoices ticked to take out of it */
    public array $removePicked = [];

    /** The payment link just made for a bulk invoice, shown to copy. */
    public string $bulkLinkUrl = '';

    public string $bulkLinkRef = '';

    public float $bulkLinkAmount = 0.0;

    protected function accessModelKey(): string
    {
        return 'limousine.invoice';
    }

    public function mount(): void
    {
        $this->guardAccess(Permission::Read);
    }

    public function updatedTab(): void
    {
        $this->bulkFilter = 0;
        $this->notice = '';
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFrom(): void
    {
        $this->resetPage();
    }

    public function updatedTo(): void
    {
        $this->resetPage();
    }

    /** Tick everything the current filter shows, not just this page. */
    public function selectAll(): void
    {
        $this->selected = $this->baseQuery()->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    protected function deleteKind(): string
    {
        return 'invoice';
    }

    /** @return list<int> */
    protected function idsToDelete(): array
    {
        return array_values(array_map('intval', $this->selected));
    }

    /**
     * The list as filtered, before paging.
     *
     * @return \Illuminate\Database\Eloquent\Builder<LimoInvoice>
     */
    private function baseQuery(): \Illuminate\Database\Eloquent\Builder
    {
        // One definition of the list, shared with its exports.
        return app(\Modules\Limousine\Services\LimoInvoiceRows::class)
            ->query($this->tab, $this->from, $this->to, $this->search, false, $this->bulkFilter);
    }

    /**
     * Save the ticked invoices as one bulk invoice.
     *
     * The service refuses a mix of customers and any invoice that is already
     * in a bulk invoice; its message lands under the `bulk` error.
     */
    public function createBulk(BulkInvoices $bulks): void
    {
        $this->guardAccess(Permission::Write);
        $this->resetErrorBag('bulk');

        $bulk = $bulks->create($this->selected, $this->from, $this->to, (int) Auth::id());
        app(\App\Erp\Activity\ActivityLogger::class)->log('bulk_invoice_created', (string) $bulk->reference);

        $this->selected = [];
        $this->tab = 'bulk';
        $this->bulkFilter = 0;
        $this->resetPage();
        $this->notice = __(':reference is saved. Download it here and send it to the customer.', ['reference' => (string) $bulk->reference]);
    }

    /** Drop from the selection whatever is already in a bulk invoice. */
    public function untickBulked(): void
    {
        $free = LimoInvoice::query()->whereIn('id', $this->selected)->whereNull('bulk_invoice_id')->pluck('id');

        $this->selected = $free->map(fn ($id): int => (int) $id)->all();
        $this->resetErrorBag('bulk');
    }

    /** Open the invoices of one bulk invoice in the main list. */
    public function showBulk(int $id): void
    {
        $this->tab = 'all';
        $this->search = '';
        $this->from = '';
        $this->to = '';
        $this->bulkFilter = $id;
        $this->notice = '';
        $this->resetPage();
    }

    public function clearBulkFilter(): void
    {
        $this->bulkFilter = 0;
        $this->resetPage();
    }

    public function openBulkPay(int $id, BulkInvoices $bulks): void
    {
        $this->guardAccess(Permission::Write);

        $bulk = LimoBulkInvoice::query()->find($id);
        if ($bulk === null || $bulk->isCancelled()) {
            return;
        }

        $this->payingBulkId = $bulk->id;
        $this->collectAmount = (string) $bulks->payableBalance($bulk);
        $this->collectMethod = 'cash';
        $this->collectNote = '';
        $this->collectDate = now()->toDateString();
        $this->resetErrorBag();
    }

    public function closeBulkPay(): void
    {
        $this->payingBulkId = null;
    }

    /** One payment for the whole bulk invoice, shared over its invoices. */
    public function saveBulkPay(BulkInvoices $bulks): void
    {
        $this->guardAccess(Permission::Write);

        $bulk = $this->payingBulkId !== null ? LimoBulkInvoice::query()->find($this->payingBulkId) : null;
        if ($bulk === null) {
            return;
        }

        $this->validate([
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

        try {
            $result = $bulks->pay($bulk, (float) $this->collectAmount, $this->collectMethod, $this->collectNote !== '' ? $this->collectNote : null, \Illuminate\Support\Carbon::parse($this->collectDate));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->addError('collectAmount', (string) ($e->validator->errors()->first('bulk') ?: $e->getMessage()));

            return;
        }

        app(\App\Erp\Activity\ActivityLogger::class)->log('bulk_invoice_paid', (string) $bulk->reference);

        $this->payingBulkId = null;
        $this->notice = __('Payment recorded on :reference: :count receipts.', [
            'reference' => (string) $bulk->reference,
            'count' => $result['receipts'],
        ]);
    }

    /**
     * The link the customer pays the whole bulk invoice with. Made (or brought
     * up to date) at the moment of the press, never ahead of time.
     */
    public function bulkPaymentLink(int $id, BulkInvoices $bulks): void
    {
        $this->guardAccess(Permission::Write);
        $this->resetErrorBag('bulk');
        $this->notice = '';

        $bulk = LimoBulkInvoice::query()->find($id);
        if ($bulk === null) {
            return;
        }

        $link = $bulks->paymentLink($bulk, (int) Auth::id());

        app(\App\Erp\Activity\ActivityLogger::class)->log('bulk_invoice_payment_link', (string) $bulk->reference);

        $this->bulkLinkUrl = (string) $link->url;
        $this->bulkLinkRef = (string) $bulk->reference;
        $this->bulkLinkAmount = (float) $link->amount;
    }

    public function closeBulkLink(): void
    {
        $this->bulkLinkUrl = '';
    }

    /** Open the customer's free invoices, to put some in this bulk invoice. */
    public function openBulkAdd(int $id): void
    {
        $this->guardAccess(Permission::Write);
        $this->resetErrorBag('addPicked');

        $bulk = LimoBulkInvoice::query()->find($id);
        if ($bulk === null || $bulk->isCancelled()) {
            return;
        }

        $this->addingBulkId = $bulk->id;
        $this->addPicked = [];
        $this->addSearch = '';
    }

    public function closeBulkAdd(): void
    {
        $this->addingBulkId = null;
        $this->addPicked = [];
        $this->addSearch = '';
    }

    /** Put the ticked invoices in the bulk invoice. */
    public function saveBulkAdd(BulkInvoices $bulks): void
    {
        $this->guardAccess(Permission::Write);
        $this->resetErrorBag('addPicked');

        $bulk = $this->addingBulkId !== null ? LimoBulkInvoice::query()->find($this->addingBulkId) : null;
        if ($bulk === null) {
            $this->closeBulkAdd();

            return;
        }

        try {
            $added = $bulks->add($bulk, array_map('intval', $this->addPicked));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->addError('addPicked', (string) ($e->validator->errors()->first('bulk') ?: $e->getMessage()));

            return;
        }

        app(\App\Erp\Activity\ActivityLogger::class)->log(
            'bulk_invoice_invoices_added',
            (string) $bulk->reference,
            implode(', ', $added),
        );

        $this->closeBulkAdd();
        $this->notice = __(':count invoice(s) added to :reference: :list', [
            'count' => count($added),
            'reference' => (string) $bulk->reference,
            'list' => implode(', ', array_slice($added, 0, 10)),
        ]);
    }

    /** Open the list of a bulk invoice's invoices, to take some out. */
    public function openBulkRemove(int $id): void
    {
        $this->guardAccess(Permission::Write);
        $this->resetErrorBag('removePicked');

        $bulk = LimoBulkInvoice::query()->find($id);
        if ($bulk === null || $bulk->isCancelled()) {
            return;
        }

        $this->removingBulkId = $bulk->id;
        $this->removePicked = [];
    }

    public function closeBulkRemove(): void
    {
        $this->removingBulkId = null;
        $this->removePicked = [];
    }

    /** Take the ticked invoices out of the bulk invoice. */
    public function saveBulkRemove(BulkInvoices $bulks): void
    {
        $this->guardAccess(Permission::Write);
        $this->resetErrorBag('removePicked');

        $bulk = $this->removingBulkId !== null ? LimoBulkInvoice::query()->find($this->removingBulkId) : null;
        if ($bulk === null) {
            $this->closeBulkRemove();

            return;
        }

        try {
            $removed = $bulks->remove($bulk, array_map('intval', $this->removePicked));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->addError('removePicked', (string) ($e->validator->errors()->first('bulk') ?: $e->getMessage()));

            return;
        }

        app(\App\Erp\Activity\ActivityLogger::class)->log(
            'bulk_invoice_invoices_removed',
            (string) $bulk->reference,
            implode(', ', $removed),
        );

        $this->closeBulkRemove();
        $this->notice = __(':count invoice(s) removed from :reference: :list', [
            'count' => count($removed),
            'reference' => (string) $bulk->reference,
            'list' => implode(', ', array_slice($removed, 0, 10)),
        ]);
    }

    /** Mark it as sent to the customer today, or take the mark off. */
    public function toggleBulkSent(int $id): void
    {
        $this->guardAccess(Permission::Write);

        $bulk = LimoBulkInvoice::query()->find($id);
        if ($bulk === null || $bulk->isCancelled()) {
            return;
        }

        $bulk->sent_at = $bulk->sent_at === null ? now() : null;
        $bulk->save();
    }

    /** Cancel a bulk invoice and free its invoices (managers only). */
    public function cancelBulk(int $id, BulkInvoices $bulks): void
    {
        $this->guardAccess(Permission::Write);
        $user = Auth::user();
        abort_unless($user instanceof User && $user->canApproveMaintenance(), 403);

        $bulk = LimoBulkInvoice::query()->find($id);
        if ($bulk === null || $bulk->isCancelled()) {
            return;
        }

        $bulks->cancel($bulk, (int) $user->getKey());
        app(\App\Erp\Activity\ActivityLogger::class)->log('bulk_invoice_cancelled', (string) $bulk->reference);

        $this->notice = __(':reference is cancelled. Its invoices are free again.', ['reference' => (string) $bulk->reference]);
    }

    /** Payment dialog: the invoice being collected against, or null. */
    #[Locked]
    public ?int $collectingId = null;

    public string $collectAmount = '0';

    public string $collectMethod = 'cash';

    public string $collectNote = '';

    /** The day the money was received (Y-m-d): today unless the office says otherwise. */
    public string $collectDate = '';

    /**
     * Take money against a bill, with the whole balance offered.
     *
     * That is what is being asked for far more often than a part of it, and a
     * figure already in the box is one less thing to get wrong at the counter.
     */
    public function openCollect(int $id): void
    {
        $this->guardAccess(Permission::Write);

        $invoice = LimoInvoice::query()->find($id);
        if ($invoice === null) {
            return;
        }

        $this->collectingId = $invoice->id;
        $this->collectAmount = (string) max(0.0, $invoice->balance());
        $this->collectMethod = 'cash';
        $this->collectNote = '';
        $this->collectDate = now()->toDateString();
        $this->resetErrorBag();
    }

    public function closeCollect(): void
    {
        $this->collectingId = null;
    }

    /**
     * Record the payment through the SAME service the bookings queue uses, so
     * one receipt and one truth come out of either door. An invoice with no
     * trip behind it is not payable: a receipt belongs to a job.
     */
    public function saveCollect(BookingPayments $payments): void
    {
        $this->guardAccess(Permission::Write);

        $invoice = $this->collectingId !== null
            ? LimoInvoice::query()->with('booking')->find($this->collectingId)
            : null;

        if ($invoice === null) {
            return;
        }

        $this->validate([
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

        // A charge with no journey behind it (a late fee) is receipted against
        // the document alone.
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

        $this->collectingId = null;
        session()->flash('toast', __('Payment recorded.'));
    }

    /**
     * Dispatch the journey a bill is for.
     *
     * Only reachable on an invoice raised from a quotation — that is what holds
     * the legs. An invoice issued alongside a booking already has its trip.
     */
    public function createTrip(int $id): void
    {
        $this->guardAccess(Permission::Write);

        $invoice = LimoInvoice::query()->find($id);
        if ($invoice === null) {
            return;
        }

        $booking = $invoice->createTrip();
        if ($booking === null) {
            session()->flash('toast', __('This invoice has no quotation to build a trip from.'));

            return;
        }

        $made = $invoice->tripsMadeMessage();
        if ($made !== null) {
            session()->flash('toast', $made);
        }

        $this->redirect('/app/limousine/booking/' . $booking->id, navigate: true);
    }

    /**
     * For the rows that still offer "Create trip": how many trips the press
     * makes, where that is more than the quotation has lines (a line for
     * several cars becomes a trip for each). Keyed by quotation; one query for
     * the page.
     *
     * @param  array<int, LimoInvoice>  $invoices
     * @return array<int, int>
     */
    private function tripsToMake(array $invoices): array
    {
        $quoteIds = [];
        foreach ($invoices as $invoice) {
            if ($invoice->booking_id === null && $invoice->quotation_id !== null) {
                $quoteIds[] = (int) $invoice->quotation_id;
            }
        }
        if ($quoteIds === []) {
            return [];
        }

        $counts = [];
        $rows = LimoLeg::query()
            ->where('legable_type', (new LimoQuotation())->getMorphClass())
            ->whereIn('legable_id', array_values(array_unique($quoteIds)))
            ->get(['legable_id', 'units']);
        foreach ($rows->groupBy('legable_id') as $quoteId => $lines) {
            $trips = QuoteLineCars::tripCount($lines);
            if ($trips > $lines->count()) {
                $counts[(int) $quoteId] = $trips;
            }
        }

        return $counts;
    }

    public function render(): View
    {
        $query = $this->baseQuery();

        $counts = LimoInvoice::query()->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        $collecting = $this->collectingId !== null ? LimoInvoice::query()->find($this->collectingId) : null;

        // A combined bill is ONE customer's — a document addressed to two
        // companies is not a document. Said plainly rather than silently
        // dropping the odd ones out.
        $picked = $this->selected !== []
            ? LimoInvoice::query()->whereIn('id', $this->selected)->get(['id', 'customer_id', 'bulk_invoice_id'])
            : collect();
        $pickedBulked = $picked->filter(static fn (LimoInvoice $i): bool => $i->bulk_invoice_id !== null)->count();

        // The Bulk invoices tab lists the saved bulk invoices instead.
        $onBulkTab = $this->tab === 'bulk';
        $term = trim($this->search);
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';
        $bulks = $onBulkTab
            ? LimoBulkInvoice::query()
                ->with(['customer:id,name', 'invoices:id,bulk_invoice_id,reference,total,amount_paid'])
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                    ->where('reference', 'like', $like)
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like))
                    ->orWhereHas('invoices', fn ($i) => $i->where('reference', 'like', $like))))
                ->orderByDesc('id')
                ->paginate(20)
            : null;
        $payingBulk = $this->payingBulkId !== null ? LimoBulkInvoice::query()->with('invoices')->find($this->payingBulkId) : null;
        $shownBulk = $this->bulkFilter > 0 ? LimoBulkInvoice::query()->find($this->bulkFilter) : null;
        $customerIds = $picked->pluck('customer_id')->unique()->values();
        $user = Auth::user();

        $addingBulk = $this->addingBulkId !== null ? LimoBulkInvoice::query()->with('customer:id,name')->find($this->addingBulkId) : null;

        $invoices = $onBulkTab ? null : $query->with([
            'bulkInvoice:id,reference',
            // The trip numbers on each row: what the PDF prints as "Ref. #".
            'booking.legs' => fn ($l) => $l->select(['id', 'legable_type', 'legable_id', 'reference', 'status', 'sequence'])->orderBy('sequence'),
        ])->paginate(20);

        return view('limousine::invoices', [
            'canManage' => $user instanceof User && $user->canApproveMaintenance(),
            'canRemove' => $this->mayAccess(Permission::Write),
            // Only for whoever can settle them: owner and accountants.
            'customerCheckCount' => $user instanceof User && $user->canConfirmPayments()
                ? count(app(\Modules\Limousine\Support\CustomerCheck::class)->cases())
                : 0,
            // Searched a trip number: say which invoice bills it, and why it
            // may not be in the list (none yet, already in a bulk invoice,
            // outside the dates or tab picked). Worked out before paging.
            'tripHints' => ! $onBulkTab && TripInvoiceLookup::isTripNumber($term)
                ? TripInvoiceLookup::hints($term, (clone $query)->pluck('id')->map(fn ($id): int => (int) $id)->all())
                : [],
            'invoices' => $invoices,
            'tripsToMake' => $this->tripsToMake($invoices !== null ? $invoices->items() : []),
            'onBulkTab' => $onBulkTab,
            'bulks' => $bulks,
            'bulkCount' => LimoBulkInvoice::query()->whereNull('cancelled_at')->count(),
            'payingBulk' => $payingBulk,
            'addingBulk' => $addingBulk,
            'addable' => $addingBulk !== null ? app(BulkInvoices::class)->addable($addingBulk, $this->addSearch) : collect(),
            'removingBulk' => $this->removingBulkId !== null
                ? LimoBulkInvoice::query()->with(['customer:id,name', 'invoices' => static fn ($q) => $q->orderByRaw('COALESCE(service_date, issue_date)')->orderBy('id')])->find($this->removingBulkId)
                : null,
            // Money that came in online after the bills were already paid.
            'bulkOverpaid' => $bulks !== null && $bulks->isNotEmpty()
                ? \Modules\Limousine\Models\LimoPaymentLink::query()
                    ->whereIn('bulk_invoice_id', $bulks->pluck('id')->all())
                    ->where('unallocated', '>', 0)
                    ->selectRaw('bulk_invoice_id, SUM(unallocated) as left_over')
                    ->groupBy('bulk_invoice_id')
                    ->pluck('left_over', 'bulk_invoice_id')
                    ->all()
                : [],
            'portalOn' => $onBulkTab && \Modules\Limousine\Models\LimoPortalConfiguration::current()->isConfigured(),
            'payingBulkBalance' => $payingBulk !== null ? app(BulkInvoices::class)->payableBalance($payingBulk) : 0.0,
            'shownBulk' => $shownBulk,
            'pickedBulked' => $pickedBulked,
            'collecting' => $collecting,
            'selectedCount' => $picked->count(),
            'mixedCustomers' => $customerIds->count() > 1,
            'combinedUrl' => $picked->count() > 0 && $customerIds->count() === 1
                ? url('/app/limousine/invoice/combined?' . http_build_query(array_filter([
                    'ids' => implode(',', $this->selected),
                    // The window picked, so the bill's Period says which month it is.
                    'from' => $this->from, 'to' => $this->to,
                ], static fn (string $v): bool => $v !== '')))
                : null,
            'pickedCustomer' => $customerIds->count() === 1
                ? LimoCustomer::query()->find($customerIds->first())?->name
                : null,
            'collectBalance' => $collecting !== null ? $collecting->balance() : 0.0,
            'counts' => $counts,
            'totalCount' => (int) $counts->sum(),
        ]);
    }
}
