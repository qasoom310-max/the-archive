<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something the customer took after their trip had ended, added by
 * operations ({@see \Modules\Limousine\Services\TripAdditions}). The money is
 * on the trip itself; this is who added it, and customer service having seen it.
 *
 * @property int $id
 * @property int $booking_id
 * @property int $leg_id  The trip it was added to (a new leg: the trip it followed)
 * @property string $kind  extra|time|other|leg
 * @property string $description
 * @property float $quantity
 * @property float $amount  What the customer is charged for it (BD)
 * @property float|null $driver_extra  What the driver gets on top for it (BD)
 * @property int|null $new_leg_id  The trip a new leg became
 * @property string|null $note
 * @property int|null $added_by_id
 * @property string|null $added_by
 * @property int|null $seen_by_id
 * @property string|null $seen_by
 * @property Carbon|null $seen_at
 * @property Carbon|null $invoice_sent_at
 * @property Carbon|null $created_at
 */
final class LimoTripAddition extends Model
{
    public const KIND_EXTRA = 'extra';

    public const KIND_TIME = 'time';

    public const KIND_OTHER = 'other';

    public const KIND_LEG = 'leg';

    public const KINDS = [self::KIND_LEG, self::KIND_TIME, self::KIND_EXTRA, self::KIND_OTHER];

    protected $table = 'limo_trip_additions';

    /** @var list<string> */
    protected $fillable = [
        'booking_id', 'leg_id', 'kind', 'description', 'quantity', 'amount', 'driver_extra',
        'new_leg_id', 'note', 'added_by_id', 'added_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'booking_id' => 'integer',
            'leg_id' => 'integer',
            'quantity' => 'float',
            'amount' => 'float',
            'driver_extra' => 'float',
            'new_leg_id' => 'integer',
            'added_by_id' => 'integer',
            'seen_by_id' => 'integer',
            'seen_at' => 'datetime',
            'invoice_sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<LimoLeg, $this> */
    public function leg(): BelongsTo
    {
        return $this->belongsTo(LimoLeg::class, 'leg_id');
    }

    /** @return BelongsTo<LimoLeg, $this> */
    public function newLeg(): BelongsTo
    {
        return $this->belongsTo(LimoLeg::class, 'new_leg_id');
    }

    public function isSeen(): bool
    {
        return $this->seen_at !== null;
    }
}
