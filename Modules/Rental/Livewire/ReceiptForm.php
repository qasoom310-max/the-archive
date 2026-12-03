<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use App\Erp\Money\Currencies;
use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Livewire\Concerns\ScrollsToFirstError;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Rental\Models\RentalInvoice;
use Modules\Rental\Models\RentalReceipt;
use Modules\Rental\Services\RentalDocumentEmails;

/**
 * Bespoke receipt form: record a payment against an invoice. Reachable
 * standalone ("New receipt") or pre-filled from an invoice's "Record payment"
 * (the `?invoice=` query param). Saving recomputes the invoice's balance.
 */
#[Layout('components.layouts.app')]
#[Title('Receipt')]
final class ReceiptForm extends Component
{
    use GuardsModelAccess;
    use ScrollsToFirstError;

    protected function accessModelKey(): string
    {
        return 'rental.receipt';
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

    public function mount(int|string|null $id = null): void
    {
        // A route segment is always a string, and a non-numeric one
        // ("new") means a new record rather than a bad request.
        $id = is_numeric($id) ? (int) $id : null;

        $this->guardAccess(Permission::Read);
        if ($id !== null) {
            $receipt = RentalReceipt::query()->find($id);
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

        // Pre-select an invoice when arriving from its "Record payment" button.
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

    /**
     * Default the amount to what is still owed: the invoice's balance, but never
     * more than its order still owes, since money already received on the order
     * (typed there, or paid online) must not be entered again.
     */
    private function syncFromInvoice(): void
    {
        $invoice = $this->invoice_id !== null ? RentalInvoice::query()->with('order')->find($this->invoice_id) : null;
        if ($invoice !== null) {
            $owed = max(0.0, $invoice->balance());
            if ($invoice->order !== null) {
                $orderOwes = max(0.0, round((float) $invoice->order->total - (float) $invoice->order->advance_amount, 3));
                // Nothing left on the order: this receipt is the paper for money
                // already received, so offer the invoice's amount to print on it.
                $owed = $orderOwes > 0.0005 ? min($owed, $orderOwes) : $owed;
            }
            $this->amount = (string) $owed;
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
            'method' => ['required', 'in:cash,card,benefit,transfer'],
            'notes' => ['nullable', 'string'],
        ];
    }

    public function save(): void
    {
        $this->guardSave($this->id === null);
        $this->validateFocusing();

        $invoice = RentalInvoice::query()->find($this->invoice_id);
        if ($invoice === null) {
            return;
        }

        $isNew = $this->id === null;
        $receipt = $this->id !== null ? RentalReceipt::query()->find($this->id) : new RentalReceipt;
        if ($receipt === null) {
            return;
        }

        // What the receipt was before an edit, so its order moves by the difference.
        // Receipts from before the one-record rule (new_money null) never touched
        // their order and still don't.
        $previousInvoiceId = $receipt->invoice_id;
        $previousOrderId = $receipt->invoice?->order_id;
        $previousNew = $receipt->new_money;
        $onOrder = $isNew || $previousNew !== null;

        DB::transaction(function () use ($receipt, $invoice, $previousInvoiceId, $previousOrderId, $previousNew, $onOrder): void {
            $receipt->invoice_id = $invoice->id;
            $receipt->customer_id = $invoice->customer_id;
            $receipt->date = Carbon::parse($this->date);
            $receipt->amount = (float) $this->amount;
            $receipt->method = $this->method;
            $receipt->notes = $this->notes !== '' ? $this->notes : null;
            $receipt->save();

            // created-hook recomputes on insert; do it explicitly so edits also
            // re-settle the invoice, and the old one when it moved.
            $invoice->refresh()->recomputePaid();
            if ($previousInvoiceId !== null && $previousInvoiceId !== $invoice->id) {
                RentalInvoice::query()->find($previousInvoiceId)?->recomputePaid();
            }

            if ($onOrder) {
                $receipt->refresh()->syncOnOrder($previousOrderId, $previousNew);
            }
        });

        $message = __('Payment recorded.');
        $order = $invoice->order;
        $new = (float) ($receipt->new_money ?? $receipt->amount);
        if ($onOrder && $order !== null && $new < (float) $receipt->amount - 0.0005) {
            $message = $new <= 0.0005
                ? __('Receipt saved as the paper only: :order already shows this money received, so it is not counted again.', ['order' => (string) $order->reference])
                : __('Receipt saved. Only :amount was still owed on :order, so only that is counted as new money.', ['amount' => Currencies::format($new), 'order' => (string) $order->reference]);
        }

        if ($isNew) {
            app(RentalDocumentEmails::class)->paymentReceived((int) $receipt->id);
        }

        session()->flash('toast', $message);
        $this->redirect('/app/rental/invoice/'.$invoice->id, navigate: true);
    }

    public function render(): View
    {
        $invoice = $this->invoice_id !== null ? RentalInvoice::query()->with('customer:id,name')->find($this->invoice_id) : null;

        return view('rental::receipt-form', [
            // Pickable invoices: anything not fully paid, plus the current one.
            'invoices' => RentalInvoice::query()
                ->with('customer:id,name')
                ->where(function ($q): void {
                    $q->where('status', '!=', RentalInvoice::STATUS_PAID);
                    if ($this->invoice_id !== null) {
                        $q->orWhere('id', $this->invoice_id);
                    }
                })
                ->orderByDesc('id')
                ->get(),
            'selectedInvoice' => $invoice,
            'isEditing' => $this->id !== null,
        ]);
    }
}
