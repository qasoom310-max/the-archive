<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One trip a payment paid, and how much of the payment went to it.
 *
 * `active_key` is unique while the payment stands, so the same trip cannot be
 * paid twice even when two people press Save at once. It is emptied when the
 * payment is cancelled; the row itself stays.
 *
 * @property int $id
 * @property int $payout_id
 * @property int|null $leg_id null for the "left from before" line, which is not one trip
 * @property float $amount
 * @property string|null $label what the line read when it was paid
 * @property string|null $active_key
 * @property-read LimoPayout|null $payout
 * @property-read LimoLeg|null $leg
 */
final class LimoPayoutTrip extends Model
{
    protected $table = 'limo_payout_trips';

    /** @var list<string> */
    protected $fillable = ['payout_id', 'leg_id', 'amount', 'label', 'active_key'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payout_id' => 'integer',
            'leg_id' => 'integer',
            'amount' => 'float',
        ];
    }

    /**
     * The key that keeps one standing payment per trip.
     *
     * A driver is paid as a person, so his id is part of it: a trip moved to
     * another driver after it was paid is owed to the new one, and the first
     * keeps what he got as money ahead. The car of another company and a
     * commission are paid once for the trip itself, whatever name the trip
     * carries today: a company's spelling corrected after the payment, or
     * the person who brought the job changed, must never open a second
     * payment for the same trip. A wrong payment is cancelled first.
     */
    public static function activeKey(string $payeeKind, string $payeeKey, int $legId): string
    {
        return match ($payeeKind) {
            LimoPayout::PAYEE_DRIVER => 'd:' . $payeeKey . ':' . $legId,
            LimoPayout::PAYEE_AGENT => 'a:' . $legId,
            default => 'c:' . $legId,
        };
    }

    /** @return BelongsTo<LimoPayout, $this> */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(LimoPayout::class, 'payout_id');
    }

    /** @return BelongsTo<LimoLeg, $this> */
    public function leg(): BelongsTo
    {
        return $this->belongsTo(LimoLeg::class, 'leg_id');
    }
}
