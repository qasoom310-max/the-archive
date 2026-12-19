<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use App\Models\User;
use App\Models\Concerns\HasReference;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A payment received against a rental invoice. Saving or deleting a receipt
 * recomputes the parent invoice's amount_paid + status.
 *
 * @property int $id
 * @property string|null $reference
 * @property int|null $invoice_id
 * @property int|null $customer_id
 * @property Carbon|null $date
 * @property float $amount
 * @property float|null $new_money
 * @property string $method
 * @property string|null $notes
 * @property-read RentalInvoice|null $invoice
 * @property-read RentalCustomer|null $customer
 * @property Carbon|null $created_at
 * @property string|null $prepared_by
 */
final class RentalReceipt extends Model implements DefinesIrModel
{
    use HasReference;

    protected $table = 'rental_receipts';

    /** @var list<string> */
    protected $fillable = [
        'reference', 'invoice_id', 'customer_id', 'date', 'amount', 'method', 'notes',
        'prepared_by',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'amount' => 0,
        'method' => 'cash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'invoice_id' => 'integer',
            'customer_id' => 'integer',
            'date' => 'date',
            'amount' => 'float',
            'new_money' => 'float',
        ];
    }

    public function referencePrefix(): string
    {
        return 'RCP';
    }

    protected static function booted(): void
    {
        // Who entered it, stamped here rather than in each place a receipt
        // is made, so no path can forget. The account's NAME, as people know
        // it. An import run with nobody signed in leaves it blank.
        self::creating(function (RentalReceipt $receipt): void {
            // The column arrives by migration a moment after the code on a
            // deploy; a receipt written in between must still save.
            if ((string) ($receipt->prepared_by ?? '') !== '' || ! Schema::hasColumn('rental_receipts', 'prepared_by')) {
                return;
            }

            $user = Auth::user();
            if ($user instanceof User) {
                $receipt->prepared_by = $user->name;
            }
        });

        self::created(function (RentalReceipt $receipt): void {
            $receipt->invoice?->recomputePaid();
        });

        self::deleted(function (RentalReceipt $receipt): void {
            $receipt->takeOffOrder();
            $receipt->invoice?->recomputePaid();
        });
    }

    /**
     * Put this receipt's money on its order ONCE (the owner, 2026-12-03: no
     * payment recorded twice). Only the part the order still owes is new money:
     * it goes onto the order's Received and is kept in new_money. A receipt for
     * money the order already shows received is the paper only (new_money 0).
     * A receipt on an invoice with no order brings its whole amount.
     *
     * For an edit, pass what the receipt was before ($previousOrderId and its
     * $previousNew money): the order is moved by the DIFFERENCE in one step, so
     * an edit never drops a fully paid order to unpaid on the way (which would
     * clear Accounts' payment confirmation). Older receipts on the same order
     * (from before this rule, new_money null) are brought onto the order here,
     * so its Received and status agree with every receipt it has.
     *
     * Call inside a transaction: the order row is locked while it moves.
     */
    public function syncOnOrder(?int $previousOrderId = null, ?float $previousNew = null): void
    {
        $previousNew = round(max(0.0, (float) ($previousNew ?? 0.0)), 3);
        $orderId = $this->invoice?->order_id;
        $order = $orderId !== null ? RentalOrder::query()->lockForUpdate()->find($orderId) : null;

        // Moved to another order's invoice: the old order gives its money back.
        if ($previousOrderId !== null && $previousNew > 0.0 && $previousOrderId !== $order?->id) {
            self::moveAdvance($previousOrderId, -$previousNew, $this->method, 'Receipt '.(string) $this->reference.' moved');
        }

        if ($order === null) {
            $this->new_money = round((float) $this->amount, 3);
            $this->saveQuietly();

            return;
        }

        $order->recalcTotals();
        $total = (float) $order->total;
        // What the order holds without this receipt's own earlier money.
        $working = round((float) $order->advance_amount - ($previousOrderId === $order->id ? $previousNew : 0.0), 3);

        $legacy = self::query()
            ->whereNull('new_money')
            ->whereKeyNot($this->id)
            ->whereIn('invoice_id', RentalInvoice::query()->where('order_id', $order->id)->select('id'))
            ->get();
        foreach ($legacy as $old) {
            $working = round($working + min(max(0.0, (float) $old->amount), max(0.0, $total - $working)), 3);
            // Its money now lives on the order; the Daily Summary still counts it
            // the same (new_money = amount), and the targets stop adding it again.
            $old->new_money = round((float) $old->amount, 3);
            $old->saveQuietly();
        }

        $new = round(min(max(0.0, (float) $this->amount), max(0.0, $total - $working)), 3);
        $target = round($working + $new, 3);
        if (abs($target - (float) $order->advance_amount) > 0.0005) {
            $order->paymentKind = RentalOrderPayment::KIND_RECEIPT;
            $order->paymentMethod = $this->method;
            $order->paymentNote = 'Receipt '.(string) $this->reference;
            $order->paymentDate = $this->date?->toDateString();
            $order->advance_amount = $target;
            $order->recalcTotals();
            $order->save();
        }

        $this->new_money = $new;
        $this->saveQuietly();
    }

    /**
     * What a receipt counts as money in: its new money, or its amount for an
     * older receipt (and before the column exists). For sum() in reports.
     */
    public static function countedSql(): Expression|string
    {
        return Schema::hasColumn('rental_receipts', 'new_money')
            ? DB::raw('COALESCE(new_money, amount)')
            : 'amount';
    }

    /** Undo syncOnOrder(): take this receipt's new money back off its order. */
    public function takeOffOrder(): void
    {
        $new = round((float) ($this->new_money ?? 0.0), 3);
        $orderId = $this->invoice?->order_id;
        if ($new <= 0.0 || $orderId === null) {
            return;
        }

        DB::transaction(fn () => self::moveAdvance((int) $orderId, -$new, $this->method, 'Receipt '.(string) $this->reference.' removed'));
    }

    /** Move an order's Received by $delta (never below 0), as a receipt line. */
    private static function moveAdvance(int $orderId, float $delta, string $method, string $note): void
    {
        $order = RentalOrder::query()->lockForUpdate()->find($orderId);
        if ($order === null) {
            return;
        }

        $order->paymentKind = RentalOrderPayment::KIND_RECEIPT;
        $order->paymentMethod = $method;
        $order->paymentNote = $note;
        $order->advance_amount = round(max(0.0, (float) $order->advance_amount + $delta), 3);
        $order->recalcTotals();
        $order->save();
    }

    /**
     * @return BelongsTo<RentalInvoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(RentalInvoice::class, 'invoice_id');
    }

    /**
     * @return BelongsTo<RentalCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(RentalCustomer::class, 'customer_id');
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function methodOptions(): array
    {
        return [
            ['value' => 'cash', 'label' => 'Cash'],
            ['value' => 'card', 'label' => 'Card'],
            ['value' => 'benefit', 'label' => 'Benefit'],
            ['value' => 'transfer', 'label' => 'Bank transfer'],
        ];
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'rental.receipt',
            name: 'Receipt',
            class: self::class,
            table: 'rental_receipts',
            module: 'rental',
            fields: [
                new FieldDefinition('reference', 'Reference', 'char', sequence: 10),
                new FieldDefinition('customer_id', 'Customer', 'many2one', relation: 'rental.customer', sequence: 20),
                new FieldDefinition('date', 'Date', 'date', sequence: 30),
                new FieldDefinition('amount', 'Amount', 'float', sequence: 40),
                new FieldDefinition('method', 'Method', 'selection', selection: self::methodOptions(), sequence: 50),
            ],
            views: [
                new ViewDefinition('Receipts', 'list', [
                    'columns' => [
                        ['field' => 'reference', 'label' => 'Reference', 'sortable' => true],
                        ['field' => 'date', 'label' => 'Date', 'format' => 'date', 'sortable' => true],
                        ['field' => 'amount', 'label' => 'Amount', 'format' => 'money', 'align' => 'right', 'sortable' => true],
                        ['field' => 'method', 'label' => 'Method', 'format' => 'badge'],
                    ],
                    'default_sort' => [['field' => 'id', 'dir' => 'desc']],
                    'per_page' => 20,
                    'searchable' => ['reference'],
                    'open' => '/app/rental/receipt/{id}',
                ]),
            ],
        );
    }
}
