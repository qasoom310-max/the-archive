<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use App\Models\Concerns\HasReference;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * One payment on the Money to pay page: who was paid, how much, when, how,
 * with the photo or file that proves it, and the trips it paid.
 *
 * Two kinds. A `payment` is money sent now and always carries its proof. A
 * `before_start` row is a "Start clean" answer: money that was handed over
 * before the list existed and was never written down.
 *
 * Cancelled with a reason, never deleted.
 *
 * @property int $id
 * @property string|null $reference
 * @property string $payee_kind driver | company | agent
 * @property int|null $driver_id
 * @property int|null $agent_id
 * @property string|null $company_key the company's name with capitals, spaces and dots taken out
 * @property string $payee_name the name as it read when the payment was saved
 * @property string $kind payment | before_start
 * @property float $amount
 * @property Carbon $paid_on
 * @property string|null $method transfer | benefit | cash
 * @property string|null $proof_path the photo or file of the transfer (private disk)
 * @property string|null $proof_name
 * @property string|null $proof_mime
 * @property int|null $driver_payment_id the row on Driver payments that carries the same money
 * @property Carbon|null $paid_mark_at the "paid" stamp written on the commission trips
 * @property int|null $expense_id the Commission expense written for it
 * @property int|null $recorded_by_user_id
 * @property string|null $note
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by_user_id
 * @property string|null $cancel_reason
 * @property Carbon|null $created_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, LimoPayoutTrip> $trips
 * @property-read User|null $recordedBy
 * @property-read User|null $cancelledBy
 */
final class LimoPayout extends Model implements DefinesIrModel
{
    use HasReference;

    protected $table = 'limo_payouts';

    /** The key the page is registered and guarded under. */
    public const MODEL_KEY = 'limousine.money_to_pay';

    public const PAYEE_DRIVER = 'driver';

    public const PAYEE_COMPANY = 'company';

    public const PAYEE_AGENT = 'agent';

    /** @var list<string> */
    public const PAYEE_KINDS = [self::PAYEE_DRIVER, self::PAYEE_COMPANY, self::PAYEE_AGENT];

    public const KIND_PAYMENT = 'payment';

    public const KIND_BEFORE_START = 'before_start';

    /** How a payment was made. Bank transfer first: it is how the owner pays. */
    public const METHODS = ['transfer', 'benefit', 'cash'];

    /** Where the photo or file of a transfer is kept: the private disk, never a public folder. */
    public const PROOF_DISK = 'local';

    public const PROOF_FOLDER = 'limo_payment_proofs';

    /** @var list<string> */
    protected $fillable = [
        'payee_kind', 'driver_id', 'agent_id', 'company_key', 'payee_name', 'kind', 'amount', 'paid_on', 'method',
        'proof_path', 'proof_name', 'proof_mime', 'driver_payment_id', 'paid_mark_at', 'expense_id',
        'recorded_by_user_id', 'note',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['kind' => self::KIND_PAYMENT];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'driver_id' => 'integer',
            'agent_id' => 'integer',
            'amount' => 'float',
            'paid_on' => 'date',
            'driver_payment_id' => 'integer',
            'paid_mark_at' => 'datetime',
            'expense_id' => 'integer',
            'recorded_by_user_id' => 'integer',
            'cancelled_at' => 'datetime',
            'cancelled_by_user_id' => 'integer',
        ];
    }

    public function referencePrefix(): string
    {
        return 'PAY';
    }

    /**
     * False until the module's migration has run (a deploy copies the code
     * first), so the older pages that look here keep working meanwhile.
     */
    public static function tableReady(): bool
    {
        return Schema::hasTable('limo_payouts') && Schema::hasTable('limo_payout_trips');
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function isBeforeStart(): bool
    {
        return $this->kind === self::KIND_BEFORE_START;
    }

    public function hasProof(): bool
    {
        return trim((string) $this->proof_path) !== '';
    }

    /** The name's key within its kind: a driver or agent id, or a company key. */
    public function payeeKey(): string
    {
        return match ($this->payee_kind) {
            self::PAYEE_DRIVER => (string) ($this->driver_id ?? ''),
            self::PAYEE_AGENT => (string) ($this->agent_id ?? ''),
            default => (string) ($this->company_key ?? ''),
        };
    }

    /**
     * Every row written for one name, cancelled ones included.
     *
     * @return Builder<LimoPayout>
     */
    public static function forPayee(string $kind, string $key): Builder
    {
        $query = self::query()->where('payee_kind', $kind);

        return match ($kind) {
            self::PAYEE_DRIVER => $query->where('driver_id', (int) $key),
            self::PAYEE_AGENT => $query->where('agent_id', (int) $key),
            default => $query->where('company_key', $key),
        };
    }

    /** @return HasMany<LimoPayoutTrip, $this> */
    public function trips(): HasMany
    {
        return $this->hasMany(LimoPayoutTrip::class, 'payout_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }

    /**
     * Registered so the page gets its own tab in the Limousine app. Who may
     * open it is decided in {@see \App\Erp\Security\AccessControl}: the owner
     * and the accountant, nobody else.
     *
     * The page itself is hand-written; this list is only what a plain download
     * of the payments carries. It names the note and the reason a payment was
     * cancelled, so a cancelled row can never be read as money paid.
     */
    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: self::MODEL_KEY,
            name: 'Money to pay',
            class: self::class,
            table: 'limo_payouts',
            module: 'limousine',
            fields: [
                new FieldDefinition('reference', 'Reference', 'char', readonly: true, sequence: 10),
                new FieldDefinition('paid_on', 'Paid on', 'date', readonly: true, sequence: 20),
                new FieldDefinition('payee_name', 'Name', 'char', readonly: true, sequence: 30),
                new FieldDefinition('amount', 'Amount', 'float', readonly: true, sequence: 40),
                new FieldDefinition('note', 'Note', 'char', readonly: true, sequence: 50),
                new FieldDefinition('cancel_reason', 'Cancelled because', 'char', readonly: true, sequence: 60),
            ],
            views: [
                new ViewDefinition('Money to pay', 'list', [
                    'columns' => [
                        ['field' => 'reference', 'label' => 'Reference', 'sortable' => true],
                        ['field' => 'paid_on', 'label' => 'Paid on', 'format' => 'date', 'sortable' => true],
                        ['field' => 'payee_name', 'label' => 'Name', 'sortable' => true],
                        ['field' => 'amount', 'label' => 'Amount', 'format' => 'money', 'align' => 'right'],
                        ['field' => 'note', 'label' => 'Note'],
                        ['field' => 'cancel_reason', 'label' => 'Cancelled because'],
                    ],
                    'default_sort' => [['field' => 'id', 'dir' => 'desc']],
                    'per_page' => 20,
                ]),
            ],
        );
    }
}
