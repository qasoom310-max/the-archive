<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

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
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\CustomerDocumentEmails;

/**
 * Bespoke limousine receipt form: record a payment against an invoice (pre-fill
 * from `?invoice=`). Saving recomputes the invoice balance.
 */
#[Layout('components.layouts.app')]
#[Title('Receipt')]
final class ReceiptForm extends Component
{
    use GuardsModelAccess;
    use ScrollsToFirstError;

    protected function accessModelKey(): string
    {
        return 'limousine.receipt';
    }

    /** The record being edited — server-set only; the browser must not repoint it. */
    #[Locked]
    public ?int $id = null;

    public ?int $invoice_id = null;

    public string $date = '';

    public string $amount = '0';

    public string $method = 'cash';

    public string $notes = '';

    public string $reference = '';

    /**
     * This screen is reserved to whoever may vouch that money arrived: the
     * owner, and the Accountant.
     *
     * Money taken on a booking issues its own receipt, so touching one by hand
     * — writing it or repairing it — is a correction rather than the normal way
     * in, and two receipts for the same payment is a hard mistake to spot after
     * the fact. Same pairing as {@see \App\Models\User::canConfirmPayments()} —
     * confirming a receipt and writing one by hand are both "vouching for
     * money", so they stay behind the same gate.
     */
    private function guardManualCreate(): void
    {
        abort_unless(Auth::user()?->canConfirmPayments() ?? false, 403);
    }

    public function mount(int|string|null $id = null): void
    {
        // A route segment is always a string, and a non-numeric one
        // ("new") means a new record rather than a bad request.
        $id = is_numeric($id) ? (int) $id : null;

        $this->guardAccess(Permission::Read);

        // Nothing links here any more: a receipt is a record of money already
        // taken, and the list offers Download and Send instead. The screen is
        // kept only so the owner can write one by hand, or repair one — so the
        // same rule guards BOTH doors rather than just the new one.
        $this->guardManualCreate();
        if ($id !== null) {
            $receipt = LimoReceipt::query()->find($id);
            if ($receipt !== null) {
                $this->id = $receipt->id;
                $this->invoice_id = $receipt->invoice_id;
                $this->date = $receipt->date?->format('Y-m-d') ?? '';
                $this->amount = (string) $receipt->amount;
                $this->method = $receipt->method;
                $this->notes = $receipt->notes ?? '';
                $this->reference = $receipt->reference ?? '';

                return;
            }
        }

        $this->date = now()->format('Y-m-d');

        $preInvoice = request()->integer('invoice');
        if ($preInvoice > 0) {
            $this->invoice_id = $preInvoice;
            $this->syncFromInvoice();
        }
    }

    public function updatedInvoiceId(): void
    {
        $this->syncFromInvoice();
    }

    private function syncFromInvoice(): void
    {
        $invoice = $this->invoice_id !== null ? LimoInvoice::query()->find($this->invoice_id) : null;
        if ($invoice !== null) {
            $this->amount = (string) max(0.0, $invoice->balance());
        }
    }

    /**
     * @return array<string, list<string>>
     */
    protected function rules(): array
    {
        return [
            'invoice_id' => ['required', 'integer'],
            'date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.001'],
            'method' => ['required', 'in:' . implode(',', array_column(LimoReceipt::methodOptions(), 'value'))],
            'notes' => ['nullable', 'string'],
        ];
    }

    public function save(): void
    {
        $this->guardSave($this->id === null);
        if ($this->id === null) {
            // mount() gates are not gates on their own — Livewire dispatches to
            // methods directly, so the create path re-checks here.
            $this->guardManualCreate();
        }
        $this->validateFocusing();

        $invoice = LimoInvoice::query()->find($this->invoice_id);
        if ($invoice === null) {
            return;
        }

        if ($this->id === null) {
            $this->recordNew($invoice);

            return;
        }

        $receipt = LimoReceipt::query()->find($this->id);
        if ($receipt !== null) {
            // A correction may not push the invoice past its total either.
            $left = max(0.0, $invoice->balance()) + ((int) $receipt->invoice_id === (int) $invoice->id ? (float) $receipt->amount : 0.0);
            if (round((float) $this->amount, 3) > round($left, 3) + 0.0005) {
                $this->addError('amount', __('That is more than what is left to pay on this invoice (:amount).', [
                    'amount' => \App\Erp\Views\ValueFormat::money($left),
                ]));

                return;
            }
        }
        if ($receipt === null) {
            return;
        }

        // Where the receipt sat before this edit: moving it to another invoice
        // takes the money off that one, which used to stay marked paid.
        $previousInvoiceId = $receipt->exists ? $receipt->invoice_id : null;

        $receipt->invoice_id = $invoice->id;
        $receipt->customer_id = $invoice->customer_id;
        $receipt->date = Carbon::parse($this->date);
        $receipt->amount = (float) $this->amount;
        $receipt->method = $this->method;
        $receipt->notes = $this->notes !== '' ? $this->notes : null;
        $receipt->save();

        $invoice->refresh()->recomputePaid();
        $this->followBooking($invoice);

        if ($previousInvoiceId !== null && (int) $previousInvoiceId !== (int) $invoice->id) {
            $previous = LimoInvoice::query()->find($previousInvoiceId);
            if ($previous !== null) {
                $previous->recomputePaid();
                $this->followBooking($previous);
            }
        }

        if ($receipt->wasRecentlyCreated) {
            app(CustomerDocumentEmails::class)->paymentReceived((int) $receipt->id);
        }

        session()->flash('toast', __('Payment recorded.'));
        $this->redirect('/app/limousine/invoice', navigate: true);
    }

    /**
     * A new receipt written by hand goes through the same path as money taken
     * on a booking: it is tied to the invoice AND its trip, counted on the
     * booking, capped at what is still owed and refused when the same payment
     * was recorded a moment ago. Written straight onto the invoice, it used to
     * reach the invoice only, so the booking's payment dialog still offered
     * the full fare and the money could be taken twice.
     */
    private function recordNew(LimoInvoice $invoice): void
    {
        $payments = app(\Modules\Limousine\Services\BookingPayments::class);
        $booking = $invoice->booking_id !== null ? LimoBooking::query()->find($invoice->booking_id) : null;
        $on = Carbon::parse($this->date);
        $note = $this->notes !== '' ? $this->notes : null;

        try {
            $receipt = $booking !== null
                ? $payments->receive($booking, (float) $this->amount, $this->method, $note, null, $on, $invoice, checked: true)
                : $payments->receiveForCharge($invoice, (float) $this->amount, $this->method, $note, null, $on, checked: true);
        } catch (\Modules\Limousine\Services\PaymentRefused $refused) {
            $this->addError('amount', $refused->getMessage());

            return;
        }

        if ($receipt !== null) {
            app(CustomerDocumentEmails::class)->paymentReceived((int) $receipt->id);
        }

        session()->flash('toast', __('Payment recorded.'));
        $this->redirect('/app/limousine/invoice', navigate: true);
    }

    /**
     * An invoice's booking works its paid flag out again: an invoice only ever
     * marks its booking paid, so a corrected or moved receipt used to leave
     * the booking saying paid with the money gone.
     */
    private function followBooking(LimoInvoice $invoice): void
    {
        if ($invoice->booking_id === null) {
            return;
        }

        LimoBooking::query()->find($invoice->booking_id)?->syncPaymentFromAdvance();
    }

    /**
     * Delete this receipt — or, when it is part of a bulk payment, the whole
     * bulk payment, since one slice alone would leave the rest misleading.
     */
    public function deletePayment(): void
    {
        $this->guardManualCreate();
        $receipt = $this->id !== null ? LimoReceipt::query()->find($this->id) : null;
        if ($receipt === null) {
            return;
        }

        $receipts = $receipt->batch_id !== null
            ? LimoReceipt::query()->where('batch_id', $receipt->batch_id)->get()
            : collect([$receipt]);
        $done = app(\Modules\Limousine\Services\BookingPayments::class)->remove($receipts, 'by ' . (string) (Auth::user()->name ?? ''));

        session()->flash('toast', __('Payment deleted: :count receipts, :total', [
            'count' => $done['count'],
            'total' => \App\Erp\Views\ValueFormat::money($done['total']),
        ]));
        $this->redirect(url('/app/limousine/receipt'), navigate: true);
    }

    public function render(): View
    {
        $invoice = $this->invoice_id !== null ? LimoInvoice::query()->with('customer:id,name')->find($this->invoice_id) : null;

        return view('limousine::receipt-form', [
            'invoices' => LimoInvoice::query()
                ->with('customer:id,name')
                ->where(function ($q): void {
                    $q->where('status', '!=', LimoInvoice::STATUS_PAID);
                    if ($this->invoice_id !== null) {
                        $q->orWhere('id', $this->invoice_id);
                    }
                })
                ->orderByDesc('id')
                ->get(),
            'selectedInvoice' => $invoice,
            'isEditing' => $this->id !== null,
            // What Delete would take away: this receipt, or its whole bulk payment.
            'deleteGroup' => ($r = $this->id !== null ? LimoReceipt::query()->find($this->id) : null) === null
                ? null
                : ($r->batch_id !== null ? LimoReceipt::query()->where('batch_id', $r->batch_id)->get() : collect([$r])),
        ]);
    }
}
