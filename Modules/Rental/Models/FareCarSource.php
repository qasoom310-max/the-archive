<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * INTERNAL ONLY: a supplier that can rent Wanaan this Rent Car Fares model, at
 * their price per day. Staff see it on the card's Sources tab to call or
 * WhatsApp the supplier the moment a request comes in, and the profit per day
 * (our 1-day price − theirs).
 *
 * Never part of {@see FareCar::publicPayload()} and never sent to the website.
 *
 * @property int $id
 * @property int $fare_car_id
 * @property int $supplier_id
 * @property float|null $their_price_per_day
 * @property Carbon|null $last_used_on
 * @property string|null $notes
 */
final class FareCarSource extends Model
{
    protected $table = 'rental_fare_car_sources';

    /** @var list<string> */
    protected $fillable = ['fare_car_id', 'supplier_id', 'their_price_per_day', 'last_used_on', 'notes'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['their_price_per_day' => 'float', 'last_used_on' => 'date'];
    }

    /**
     * @return BelongsTo<FareCar, $this>
     */
    public function fareCar(): BelongsTo
    {
        return $this->belongsTo(FareCar::class, 'fare_car_id');
    }

    /**
     * @return BelongsTo<RentalSupplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(RentalSupplier::class, 'supplier_id');
    }
}
