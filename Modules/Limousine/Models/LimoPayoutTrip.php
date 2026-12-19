<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One trip a payment paid, and how much of the payment went to it.
 *
 * `active_key` is unique while the payment stands, so the same trip cannot be
 * paid twice to the same name even when two people press Save at once. It is
 * emptied when the payment is cancelled; the row itself stays.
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

    /** The key that keeps one standing payment per trip and name. */
    public static function activeKey(string $payeeKind, string $payeeKey, int $legId): string
    {
        return match ($payeeKind) {
            LimoPayout::PAYEE_DRIVER => 'd:' . $payeeKey . ':' . $legId,
            LimoPayout::PAYEE_AGENT => 'a:' . $payeeKey . ':' . $legId,
            // A company key is free text of any length; its hash always fits.
            default => 'c:' . md5($payeeKey) . ':' . $legId,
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
