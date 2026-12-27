<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use App\Erp\Web\WebsiteOrigin;
use App\Erp\Activity\ActivityLogger;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Livewire\Concerns\SelectsListRows;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Rental\Services\OrderPaymentLinks;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Services\ServiceOrderPortalClient;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Illuminate\Support\Facades\Auth;
use Livewire\WithPagination;
use Modules\Rental\Models\RentalInvoice;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalReceipt;
use Modules\Rental\Services\RentalAgreementSender;
use Modules\Rental\Services\RentalDocumentEmails;
use Modules\Rental\Services\RentalOrderRows;

/**
 * Rental orders list — one page covering "new / active / closed / all orders
 * and search by date" via status tabs and a pick-up date range filter.
 */
#[Layout('components.layouts.app')]
#[Title('Orders')]
final class Orders extends Component
{
    use GuardsModelAccess;
    use SelectsListRows;
    use WithPagination;

    /** all | draft | active | closed | cancelled */
    #[Url]
    public string $tab = 'all';

    protected function accessModelKey(): string
    {
        return 'rental.order';
    }

    public function mount(): void
    {
        $this->guardAccess(Permission::Read);

        // The order just saved on the order page, for the yellow bar. Kept on
        // the component (the flash is gone after this request), so the bar
        // stays while the user works the page, until closed.
        $savedId = session('order_status_id');
        if (is_numeric($savedId) && is_string(session('order_status'))) {
            $this->savedOrderId = (int) $savedId;
            $this->savedMessage = (string) session('order_status');
            // The order used the customer's coupon balance: the bar offers to
            // send them the new figure. Kept with the bar for the same reason.
            $balanceOf = session('coupon_balance_customer');
            $this->savedBalanceCustomerId = is_numeric($balanceOf) ? (int) $balanceOf : null;
        }
    }

    /** The order the yellow "Order done successfully" bar is about. */
    #[Locked]
    public ?int $savedOrderId = null;

    #[Locked]
    public string $savedMessage = '';

    /** The customer whose coupon balance the saved order used, for the bar's Send button. */
    #[Locked]
    public ?int $savedBalanceCustomerId = null;

    public function closeSaved(): void
    {
        $this->savedOrderId = null;
        $this->savedMessage = '';
        $this->savedBalanceCustomerId = null;
    }

    /** What the last bulk action did, shown above the list. */
    public string $bulkMessage = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $search = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedTab(): void
    {
        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedFrom(): void
    {
        $this->resetPage();
        $this->clearSelection();
    }

    public function updatedTo(): void
    {
        $this->resetPage();
        $this->clearSelection();
    }

    /**
     * @return list<int>
     */
    protected function currentPageIds(): array
    {
        return app(RentalOrderRows::class)->query($this->tab, $this->from, $this->to, $this->search)
            ->forPage($this->getPage(), 20)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, RentalOrder>
     */
    private function selectedOrders(): \Illuminate\Database\Eloquent\Collection
    {
        return RentalOrder::query()
            ->whereKey(array_map('intval', $this->selected))
            ->orderBy('id')
            ->get();
    }

    /** Cancel every ticked order that is still open (frees the cars they hold). */
    public function cancelSelected(): void
    {
        $this->guardAccess(Permission::Write);

        $cancelled = [];
        foreach ($this->selectedOrders() as $order) {
            if (in_array($order->state, [RentalOrder::STATE_CLOSED, RentalOrder::STATE_CANCELLED], true)) {
                continue;
            }
            $order->cancelOrder();
            app(ActivityLogger::class)->logFor($order, 'cancelled');
            app(RentalDocumentEmails::class)->orderCancelled((int) $order->id);
            $cancelled[] = $order->reference;
        }

        $this->clearSelection();
        $this->bulkMessage = ($cancelled === []
            ? __('Nothing to cancel — the ticked orders are already closed or cancelled.')
            : __(':count orders cancelled.', ['count' => count($cancelled)]));
    }

    /**
     * Delete the ticked orders for good. An order that already carries money —
     * an invoice raised, or anything received — is never deleted: the receipts
     * and the books would point at nothing. Those are skipped and named, so
     * the office can cancel them instead.
     */
    public function deleteSelected(): void
    {
        $this->guardAccess(Permission::Unlink);

        $orders = $this->selectedOrders();
        $invoiced = RentalInvoice::query()
            ->whereIn('order_id', $orders->modelKeys())
            ->pluck('order_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $deleted = [];
        $kept = [];
        foreach ($orders as $order) {
            if (in_array((int) $order->id, $invoiced, true) || (float) $order->advance_amount > 0) {
                $kept[] = $order->reference;

                continue;
            }

            DB::transaction(function () use ($order): void {
                // Free the car first, the same way a cancel would.
                $order->cancelOrder();
                if (Schema::hasTable('rental_web_bookings') && Schema::hasColumn('rental_web_bookings', 'rental_order_id')) {
                    DB::table('rental_web_bookings')->where('rental_order_id', $order->id)->update(['rental_order_id' => null]);
                }
                $order->delete();
            });
            $deleted[] = $order->reference;
        }

        if ($deleted !== []) {
            app(ActivityLogger::class)->log('deleted', 'Rental orders', implode(', ', $deleted));
        }

        $this->clearSelection();

        $message = __(':count orders deleted.', ['count' => count($deleted)]);
        if ($kept !== []) {
            $message .= ' ' . __('Not deleted because money is recorded on them (cancel them instead): :refs', ['refs' => implode(', ', $kept)]);
        }
        $this->bulkMessage = $message;
    }

    /**
     * Orders that still owe money — unpaid or part-paid on a live / closed order
     * (matches the dashboard money box). Draft and cancelled orders are excluded.
     *
     * @param  Builder<RentalOrder>  $query
     * @return Builder<RentalOrder>
     */
    private function applyOwing(Builder $query): Builder
    {
        return $query
            ->whereIn('payment_status', [RentalOrder::PAYMENT_UNPAID, RentalOrder::PAYMENT_PARTIAL])
            ->whereIn('state', [RentalOrder::STATE_ACTIVE, RentalOrder::STATE_CLOSED]);
    }

    /* ── Online payment link (Wanaan WordPress portal → Tap) ─────────────── */

    /** The order a payment link is being raised for, or null when shut. */
    #[Locked]
    public ?int $paymentOrderId = null;

    /** What the customer is asked to pay on this link. */
    public string $paymentAmount = '';

    /** The generated public link, shown to copy to the customer. */
    public string $paymentLinkUrl = '';

    /**
     * Add the refundable deposit still to collect on top of the amount. It is
     * kept apart when paid (recorded as deposit received, never as rental
     * income), so the amount box stays the rental money only.
     */
    public bool $paymentWithDeposit = false;

    /** The unpaid link the order already has (its address and what it asks for), if any. */
    #[Locked]
    public string $paymentExistingUrl = '';

    #[Locked]
    public float $paymentExistingAmount = 0.0;

    /** The dialog changed an existing link (the same address) and did not make a new one. */
    #[Locked]
    public bool $paymentLinkUpdated = false;

    /** The quick shares offered, as a percent of the order total. */
    public const PAYMENT_SHARES = [25, 50, 100];

    /**
     * Whether links can be made in this database: the limousine portal is
     * switched on and its link table knows about rental orders.
     */
    public function portalEnabled(): bool
    {
        return Schema::hasTable('limo_portal_configuration')
            && Schema::hasColumn('limo_payment_links', 'rental_order_id')
            && LimoPortalConfiguration::current()->isConfigured();
    }

    /** An order that can still be paid online: not cancelled, rental money or deposit owed. */
    private function payableOrder(?int $id): ?RentalOrder
    {
        $order = $id !== null ? RentalOrder::query()->find($id) : null;

        return $order !== null && $order->state !== RentalOrder::STATE_CANCELLED
            && ($order->balance > 0.0005 || $this->depositToCollect($order) > 0.0005)
            ? $order
            : null;
    }

    /** The deposit a link may still collect (0 before the deposit columns exist). */
    public function depositToCollect(RentalOrder $order): float
    {
        return $this->depositLinksSupported() ? $order->depositOutstanding() : 0.0;
    }

    private function depositLinksSupported(): bool
    {
        return Schema::hasColumn('limo_payment_links', 'deposit_amount')
            && Schema::hasColumn('rental_orders', 'deposit_received');
    }

    /** The order the payment-link dialog is open for (the view reads its deposit). */
    public function paymentOrder(): ?RentalOrder
    {
        return $this->payableOrder($this->paymentOrderId);
    }

    /** Email the agreement PDF to the order's customer, once (as on the order page). */
    public function emailAgreement(int $orderId): void
    {
        $this->guardAccess(Permission::Write);

        $order = RentalOrder::query()->find($orderId);
        if ($order === null || $order->state === RentalOrder::STATE_CANCELLED) {
            return;
        }

        $this->bulkMessage = app(RentalAgreementSender::class)->send($order);
    }

    /** Open the dialog, pre-filled with what is still owed. */
    public function openPaymentLink(int $orderId): void
    {
        $this->guardAccess(Permission::Write);

        $order = $this->payableOrder($orderId);
        if ($order === null || ! $this->portalEnabled()) {
            return;
        }
        // One link at a time (a second could be paid on top of the first): an
        // unpaid one is changed here and keeps its address.
        $existing = app(OrderPaymentLinks::class)->open((int) $order->id)->first();
        if ($existing === null && \Modules\Rental\Services\FareBookingRequests::hasOpenLink((int) $order->id)) {
            $this->bulkMessage = __('This order already has a payment link waiting to be paid.');

            return;
        }

        $this->resetValidation();
        $this->paymentOrderId = $order->id;
        $this->paymentLinkUrl = '';
        $this->paymentLinkUpdated = false;
        $this->paymentExistingUrl = $existing !== null ? (string) $existing->url : '';
        $this->paymentExistingAmount = $existing !== null ? round((float) $existing->amount, 3) : 0.0;

        if ($existing !== null) {
            // Open on what the link asks for now, so pressing Update changes nothing by accident.
            $deposit = $this->depositLinksSupported() ? (float) $existing->getAttribute('deposit_amount') : 0.0;
            $this->paymentAmount = number_format(min(max(0.0, $order->balance), max(0.0, (float) $existing->amount - $deposit)), 3, '.', '');
            $this->paymentWithDeposit = $deposit > 0.0005 && $this->depositToCollect($order) > 0.0005;

            return;
        }

        $this->paymentAmount = number_format(max(0.0, $order->balance), 3, '.', '');
        // Ticked whenever there is a deposit still to collect: the customer
        // pays the rental and the deposit in one go.
        $this->paymentWithDeposit = $this->depositToCollect($order) > 0.0005;
    }

    /**
     * 25% / 50% of the order TOTAL (a second 25% instalment is the same figure
     * as the first) and "Full" = the balance, each capped at the balance.
     *
     * @return list<array{percent: int, amount: float}>
     */
    public function paymentShares(): array
    {
        $order = $this->payableOrder($this->paymentOrderId);
        // Nothing of the rental left to pay (only the deposit): no shares.
        if ($order === null || $order->balance <= 0.0005) {
            return [];
        }

        return array_values(array_map(static fn (int $percent): array => [
            'percent' => $percent,
            'amount' => $percent === 100 ? round($order->balance, 3) : round(min($order->balance, $order->total * $percent / 100), 3),
        ], self::PAYMENT_SHARES));
    }

    public function usePaymentShare(int $percent): void
    {
        foreach ($this->paymentShares() as $share) {
            if ($share['percent'] === $percent) {
                $this->paymentAmount = number_format($share['amount'], 3, '.', '');
                $this->resetValidation('paymentAmount');

                return;
            }
        }
    }

    public function closePaymentLink(): void
    {
        $this->paymentOrderId = null;
        $this->paymentAmount = '';
        $this->paymentLinkUrl = '';
        $this->paymentWithDeposit = false;
        $this->paymentExistingUrl = '';
        $this->paymentExistingAmount = 0.0;
        $this->paymentLinkUpdated = false;
    }

    /**
     * Raise the link and push it to the portal. A WordPress outage shows as a
     * message, never a 500, and the half-made link is dropped so a broken URL
     * is never handed to a customer.
     */
    public function createPaymentLink(): void
    {
        $this->guardAccess(Permission::Write);

        $order = $this->payableOrder($this->paymentOrderId);
        if ($order === null || ! $this->portalEnabled()) {
            $this->closePaymentLink();

            return;
        }
        $existing = app(OrderPaymentLinks::class)->open((int) $order->id)->first();
        if ($existing === null && \Modules\Rental\Services\FareBookingRequests::hasOpenLink((int) $order->id)) {
            $this->bulkMessage = __('This order already has a payment link waiting to be paid.');
            $this->closePaymentLink();

            return;
        }

        // The balance shown at 2 decimals, typed back, is the balance.
        $typed = trim(str_replace(',', '', $this->paymentAmount));
        if (is_numeric($typed) && abs((float) $typed - $order->balance) < 0.005) {
            $this->paymentAmount = number_format(max(0.0, $order->balance), 3, '.', '');
        }

        $deposit = $this->paymentWithDeposit ? $this->depositToCollect($order) : 0.0;
        $balance = round(max(0.0, $order->balance), 3);

        $this->validate([
            // With the deposit on the link, the rental part may be nothing
            // (already paid, or only the deposit is being collected now).
            'paymentAmount' => ['required', 'numeric', $deposit > 0.0 ? 'min:0' : 'min:0.001', 'max:' . max($deposit > 0.0 ? 0.0 : 0.001, $balance)],
        ], [
            'paymentAmount.max' => __('That is more than the :amount still owed on this order.', [
                'amount' => \App\Erp\Views\ValueFormat::money($order->balance),
            ]),
        ], [
            'paymentAmount' => __('Amount'),
        ]);

        $rental = round((float) $this->paymentAmount, 3);
        if ($rental + $deposit <= 0.0) {
            $this->addError('paymentAmount', __('Type an amount to charge.'));

            return;
        }

        if ($existing !== null) {
            // The same link, with the order as it is now. Our copy changes only
            // when the website took the change, so it always holds what the
            // customer would really be charged.
            $was = round((float) $existing->amount, 3);
            $existing->amount = round($rental + $deposit, 3);
            if ($this->depositLinksSupported()) {
                $existing->setAttribute('deposit_amount', $deposit);
            }
            if (! app(ServiceOrderPortalClient::class)->push($existing)) {
                $this->bulkMessage = __('Could not update the payment link. It still asks for :amount. Try again in a moment.', [
                    'amount' => \App\Erp\Views\ValueFormat::money($was),
                ]);
                $this->closePaymentLink();

                return;
            }

            app(ActivityLogger::class)->log(
                'updated',
                __('Order :ref', ['ref' => (string) $order->reference]),
                'Payment link updated to ' . number_format((float) $existing->amount, 3, '.', '') . ' BHD (was ' . number_format($was, 3, '.', '') . ' BHD)'
                    . ($deposit > 0.0 ? ', incl. refundable deposit ' . number_format($deposit, 3, '.', '') . ' BHD' : ''),
            );

            $this->paymentLinkUpdated = true;
            $this->paymentLinkUrl = (string) $existing->refresh()->url;

            return;
        }

        $link = new LimoPaymentLink([
            'rental_order_id' => $order->id,
            'amount' => round($rental + $deposit, 3),
            'currency' => 'BHD',
            'created_by_user_id' => Auth::id(),
        ]);
        if ($deposit > 0.0) {
            $link->setAttribute('deposit_amount', $deposit);
        }
        $link->save();

        if (! app(ServiceOrderPortalClient::class)->push($link)) {
            $link->delete();
            $this->bulkMessage = __('Could not create the payment link. Check the portal settings and try again.');
            $this->closePaymentLink();

            return;
        }

        app(ActivityLogger::class)->log(
            'updated',
            __('Order :ref', ['ref' => (string) $order->reference]),
            'Payment link for ' . number_format((float) $link->amount, 3, '.', '') . ' BHD'
                . ($deposit > 0.0 ? ' (incl. refundable deposit ' . number_format($deposit, 3, '.', '') . ' BHD)' : ''),
        );

        $this->paymentLinkUrl = (string) $link->refresh()->url;
    }

    /**
     * The invoices raised from each order on this page (newest first, with
     * what is still owed on each) and the receipts written against them.
     * Two queries for the whole page. Each list only for someone who may
     * open it. Money taken at the counter sits on the order's advance and
     * has no receipt, and an imported invoice is tied to no order, so
     * neither shows here.
     *
     * @param  list<int>  $orderIds
     * @return array<int, array{invoices: list<array{id: int, reference: string, balance: float}>, receipts: list<array{id: int, reference: string, amount: float}>}>
     */
    private function paperwork(array $orderIds): array
    {
        $orderIds = array_values(array_unique($orderIds));
        if ($orderIds === []) {
            return [];
        }

        $user = Auth::user();
        $acl = app(AccessControl::class);
        $out = array_fill_keys($orderIds, ['invoices' => [], 'receipts' => []]);

        $invoices = RentalInvoice::query()
            ->whereIn('order_id', $orderIds)
            ->orderByDesc('id')
            ->get(['id', 'reference', 'order_id', 'total', 'amount_paid']);
        $invoiceOrder = $invoices->pluck('order_id', 'id')->map(static fn ($o): int => (int) $o)->all();

        if ($acl->allows($user, 'rental.invoice', Permission::Read)) {
            foreach ($invoices as $invoice) {
                $out[(int) $invoice->order_id]['invoices'][] = [
                    'id' => (int) $invoice->id,
                    'reference' => (string) $invoice->reference,
                    'balance' => max(0.0, round((float) $invoice->total - (float) $invoice->amount_paid, 3)),
                ];
            }
        }

        if ($invoiceOrder !== [] && $acl->allows($user, 'rental.receipt', Permission::Read)) {
            $receipts = RentalReceipt::query()
                ->whereIn('invoice_id', array_keys($invoiceOrder))
                ->orderByDesc('id')
                ->get(['id', 'reference', 'amount', 'invoice_id']);

            foreach ($receipts as $receipt) {
                $order = $invoiceOrder[(int) $receipt->invoice_id] ?? null;
                if ($order !== null) {
                    $out[$order]['receipts'][] = ['id' => (int) $receipt->id, 'reference' => (string) $receipt->reference, 'amount' => (float) $receipt->amount];
                }
            }
        }

        return $out;
    }

    public function render(): View
    {
        $query = app(RentalOrderRows::class)->query($this->tab, $this->from, $this->to, $this->search);

        $counts = RentalOrder::query()
            ->selectRaw('state, COUNT(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state');

        $unpaidCount = $this->applyOwing(RentalOrder::query())->count();

        $user = Auth::user();
        $orders = $query->paginate(20);

        $savedOrder = $this->savedOrderId !== null
            ? RentalOrder::query()->with(['customer', 'vehicle'])->find($this->savedOrderId)
            : null;

        return view('rental::orders', [
            'orders' => $orders,
            'savedOrder' => $savedOrder,
            'savedLines' => $savedOrder !== null ? \Modules\Rental\Support\OrderConfirmation::lines($savedOrder) : [],
            // Orders made on the website, for a "Website" badge on the row.
            'fromWebsite' => WebsiteOrigin::rentalOrders(array_map(static fn (RentalOrder $o): int => (int) $o->id, $orders->items())),
            // Each row's invoices and receipts, for its 3-dot menu.
            'paperwork' => $this->paperwork(array_map(static fn (RentalOrder $o): int => (int) $o->id, $orders->items())),
            'counts' => $counts,
            'unpaidCount' => $unpaidCount,
            'dueCount' => RentalOrder::query()->where('state', RentalOrder::STATE_ACTIVE)->whereDate('end_date', '<=', now())->count(),
            'totalCount' => (int) $counts->sum(),
            'canManage' => $user instanceof User && $user->canApproveMaintenance(),
            'canCancel' => $this->mayAccess(Permission::Write),
            'canDelete' => $this->mayAccess(Permission::Unlink),
            'canPayLink' => $this->mayAccess(Permission::Write) && $this->portalEnabled(),
        ]);
    }
}
