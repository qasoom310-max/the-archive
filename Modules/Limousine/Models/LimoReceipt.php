<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * A payment received against a limousine invoice. Saving/removing recomputes
 * the parent invoice's amount_paid + status.
 *
 * @property int $id
 * @property string|null $reference
 * @property int|null $booking_id
 * @property float|null $balance_after
 * @property bool $auto
 * @property int|null $invoice_id
 * @property int|null $customer_id
 * @property Carbon|null $date
 * @property float $amount
 * @property string $method
 * @property string|null $notes
 * @property Carbon|null $confirmed_at
 * @property string|null $confirmed_by
 * @property string|null $prepared_by
 * @property Carbon|null $statement_date
 * @property string|null $batch_id
 * @property Carbon|null $created_at
 * @property-read LimoBooking|null $booking
 * @property-read LimoInvoice|null $invoice
 * @property-read LimoCustomer|null $customer
 */
final class LimoReceipt extends Model implements DefinesIrModel
{
    use \App\Models\Concerns\HasReference;

    protected $table = 'limo_receipts';

    /** @var list<string> */
    protected $fillable = [
        'reference', 'invoice_id', 'booking_id', 'customer_id', 'date',
        'amount', 'balance_after', 'method', 'auto', 'notes',
        'confirmed_at', 'confirmed_by', 'statement_date', 'batch_id',
        'prepared_by',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['amount' => 0, 'method' => 'cash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'invoice_id' => 'integer',
            'booking_id' => 'integer',
            'customer_id' => 'integer',
            'date' => 'date',
            'amount' => 'float',
            'balance_after' => 'float',
            'auto' => 'boolean',
            'confirmed_at' => 'datetime',
            'statement_date' => 'date',
        ];
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /** Cash is checked against the drawer; everything else against the bank. */
    public function isCash(): bool
    {
        return $this->method === 'cash';
    }

    /**
     * The accountant closes the receipt: the money is REALLY here.
     *
     * For a bank method the statement date is what was checked — the day the
     * amount showed on the company statement — and confirming without having
     * found it there is exactly what this step exists to prevent.
     */
    public function confirm(string $byName, ?Carbon $statementDate = null): void
    {
        $this->confirmed_at = Carbon::now();
        $this->confirmed_by = $byName;
        $this->statement_date = $statementDate;
        $this->save();
    }

    /** A confirmation taken back — a mistake, not a deletion of history. */
    public function unconfirm(): void
    {
        $this->confirmed_at = null;
        $this->confirmed_by = null;
        $this->statement_date = null;
        $this->save();
    }

    public function referencePrefix(): string
    {
        return 'RCP';
    }

    protected static function booted(): void
    {
        // Who raised the receipt, stamped here rather than at each of the five
        // places one gets created, so no path can forget. It is the account's
        // NAME — the username people sign in and are known by — never the
        // email, which is not what anyone would write on a receipt. A CLI
        // import runs with nobody signed in and simply leaves it unset.
        static::creating(function (LimoReceipt $receipt): void {
            if ((string) ($receipt->prepared_by ?? '') !== '') {
                return;
            }

            $user = Auth::user();
            if ($user instanceof User) {
                $receipt->prepared_by = $user->name;
            }
        });

        static::created(function (LimoReceipt $receipt): void {
            $receipt->invoice?->recomputePaid();
        });

        static::deleted(function (LimoReceipt $receipt): void {
            $receipt->invoice?->recomputePaid();
        });
    }

    /**
     * @return BelongsTo<LimoInvoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(LimoInvoice::class, 'invoice_id');
    }

    /**
     * The job this money was for.
     *
     * Receipts can exist without an invoice — money is taken on the booking
     * itself — so this is what names the trip on the customer's copy.
     *
     * @return BelongsTo<LimoBooking, $this>
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(LimoBooking::class, 'booking_id');
    }

    /**
     * @return BelongsTo<LimoCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(LimoCustomer::class, 'customer_id');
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
            // The value the payment-portal callback already stamps on a
            // receipt it settles ({@see \Modules\Limousine\Http\Controllers\
            // PaymentCallbackController}) — offered here too so one raised by
            // hand for an out-of-portal Tap payment matches the same figure.
            ['value' => 'online', 'label' => 'Online (Tap)'],
        ];
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'limousine.receipt',
            name: 'Receipt',
            class: self::class,
            table: 'limo_receipts',
            module: 'limousine',
            fields: [
                new FieldDefinition('reference', 'Reference', 'char', sequence: 10),
                new FieldDefinition('customer_id', 'Customer', 'many2one', relation: 'limousine.customer', sequence: 20),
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
                    // No 'open': a receipt records money already taken, so there
                    // is nothing to open it for. The list offers Download and
                    // Send, which is the whole of what anyone needs.
                ]),
            ],
        );
    }
}
