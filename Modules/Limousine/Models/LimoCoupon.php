<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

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
 */
final class LimoCoupon extends Model
{
    protected $table = 'limo_coupons';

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
        'sent_at', 'sent_to', 'kind', 'voided_at', 'voided_by',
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
        ];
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
}
