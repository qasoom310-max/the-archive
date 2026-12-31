<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use App\Erp\Security\AccessControl;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Credit from a cancelled trip, spendable against future bookings.
 *
 * The balance is the issued amount minus every redemption, never a stored
 * "remaining" figure: a coupon is spent in pieces (100 BD might go 15, 15, 15…)
 * and a running total kept in two places is a running total that eventually
 * disagrees with itself. Redemption rows are the truth; this derives from them.
 *
 * @property int $id
 * @property string $code
 * @property int|null $limo_booking_id
 * @property int|null $limo_leg_id
 * @property string|null $leg_reference
 * @property int|null $customer_id
 * @property float $amount
 * @property Carbon|null $expires_at
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $sent_at
 * @property string|null $sent_to
 * @property int|null $user_id
 * @property string|null $kind  refund (from a cancelled trip) | gift (given by the owner); null on a row older than the column = refund
 * @property Carbon|null $voided_at  When a given coupon was taken back; null = it stands
 * @property int|null $voided_by
 * @property array<int, string>|null $more_trip_references  Trip numbers added after the first ({@see tripNumbers()})
 * @property-read string $customer_name  The customer's name, for a plain download of the list
 * @property-read LimoCustomer|null $customer
 */
final class LimoCoupon extends Model implements DefinesIrModel
{
    protected $table = 'limo_coupons';

    /**
     * The key the Coupons page is registered under, which gives it its tab.
     * One value with the rule that decides who sees it, so the two cannot part.
     */
    public const MODEL_KEY = AccessControl::COUPON_MODEL;

    /** How long credit stays good, from the booking that paid for it. */
    public const VALID_MONTHS = 12;

    /** Credit from a cancelled trip: what every coupon was until 2026-12-20. */
    public const KIND_REFUND = 'refund';

    /** Given by the owner to a customer of his choice; no trip behind it. */
    public const KIND_GIFT = 'gift';

    /** @var list<string> */
    protected $fillable = [
        'code', 'limo_booking_id', 'limo_leg_id', 'leg_reference',
        'customer_id', 'amount', 'expires_at', 'note', 'user_id',
        'sent_at', 'sent_to', 'kind', 'voided_at', 'voided_by', 'more_trip_references',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'limo_booking_id' => 'integer',
            'limo_leg_id' => 'integer',
            'customer_id' => 'integer',
            'amount' => 'float',
            'expires_at' => 'datetime',
            'sent_at' => 'datetime',
            'user_id' => 'integer',
            'voided_at' => 'datetime',
            'voided_by' => 'integer',
            'more_trip_references' => 'array',
        ];
    }

    /**
     * Every trip number the coupon carries: the first (`leg_reference`), then
     * the ones added after it.
     *
     * @return list<string>
     */
    public function tripNumbers(): array
    {
        $numbers = [];
        foreach ([$this->leg_reference, ...$this->moreTripNumbers()] as $number) {
            $number = trim((string) $number);
            if ($number !== '' && ! in_array($number, $numbers, true)) {
                $numbers[] = $number;
            }
        }

        return $numbers;
    }

    /**
     * The trip numbers added after the first.
     *
     * @return list<string>
     */
    public function moreTripNumbers(): array
    {
        $more = $this->more_trip_references;

        return is_array($more)
            ? array_values(array_filter(array_map(static fn ($n): string => trim((string) $n), $more), static fn (string $n): bool => $n !== ''))
            : [];
    }

    /**
     * @return HasMany<LimoCouponRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(LimoCouponRedemption::class, 'limo_coupon_id');
    }

    /**
     * @return BelongsTo<LimoCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(LimoCustomer::class, 'customer_id');
    }

    /** What has been spent so far. */
    public function used(): float
    {
        return round((float) $this->redemptions()->sum('amount'), 3);
    }

    /** What is left to spend. Nothing, once the coupon was taken back. */
    public function remaining(): float
    {
        if ($this->isVoided()) {
            return 0.0;
        }

        return round(max(0.0, (float) $this->amount - $this->used()), 3);
    }

    /** Given by the owner, not made by a cancelled trip. */
    public function isGift(): bool
    {
        return $this->kind === self::KIND_GIFT;
    }

    /** Taken back by the owner: it stays on the list and can no longer be spent. */
    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /**
     * The next free code. Follows the newest row, and steps past a code that
     * is already on file, so a coupon never takes one that is in use.
     */
    public static function nextCode(): string
    {
        $number = (int) self::query()->max('id') + 1;
        do {
            $code = sprintf('CPN-%04d', $number++);
        } while (self::query()->where('code', $code)->exists());

        return $code;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Spendable right now: credit left, and still in date. */
    public function isUsable(): bool
    {
        return $this->remaining() > 0.001 && ! $this->isExpired();
    }

    /** active | used | expired | void — for the badge on the coupons page. */
    public function state(): string
    {
        if ($this->isVoided()) {
            return 'void';
        }

        if ($this->remaining() <= 0.001) {
            return 'used';
        }

        return $this->isExpired() ? 'expired' : 'active';
    }

    /**
     * @return Attribute<string, never>
     */
    protected function customerName(): Attribute
    {
        return Attribute::get(fn (): string => (string) ($this->customer->name ?? ''));
    }

    /**
     * Registered so the page gets its own tab in the Limousine app. Who may
     * open it is decided in {@see \App\Erp\Security\AccessControl}: the
     * people who may open bookings, reading only.
     *
     * The page itself is hand-written; this list is only what a plain download
     * of the coupons carries. The amount is named "Issued" (it is not what is
     * left), and the day a coupon was taken back is on it, so a coupon that no
     * longer stands can never be read as credit.
     */
    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: self::MODEL_KEY,
            name: 'Coupons',
            class: self::class,
            table: 'limo_coupons',
            module: 'limousine',
            fields: [
                new FieldDefinition('code', 'Code', 'char', readonly: true, sequence: 10),
                new FieldDefinition('amount', 'Issued', 'float', readonly: true, sequence: 20),
                new FieldDefinition('expires_at', 'Valid until', 'datetime', readonly: true, sequence: 30),
                new FieldDefinition('note', 'Note', 'char', readonly: true, sequence: 40),
                new FieldDefinition('voided_at', 'Taken back on', 'datetime', readonly: true, sequence: 50),
            ],
            views: [
                new ViewDefinition('Coupons', 'list', [
                    'columns' => [
                        ['field' => 'code', 'label' => 'Code', 'sortable' => true],
                        // An accessor that reads through the customer, loaded in one go below.
                        ['field' => 'customer_name', 'label' => 'Customer', 'sort_field' => 'customer_id'],
                        ['field' => 'amount', 'label' => 'Issued', 'format' => 'money', 'align' => 'right'],
                        ['field' => 'expires_at', 'label' => 'Valid until', 'format' => 'date', 'sortable' => true],
                        ['field' => 'note', 'label' => 'Note'],
                        ['field' => 'voided_at', 'label' => 'Taken back on', 'format' => 'datetime'],
                    ],
                    'eager' => ['customer'],
                    'default_sort' => [['field' => 'id', 'dir' => 'desc']],
                    'per_page' => 20,
                ]),
            ],
        );
    }
}
