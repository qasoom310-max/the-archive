<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An extra offered with a Rent Car Fares card (full insurance, child seat,
 * extra driver, cleaning…), charged per day or once per booking.
 *
 * @property int $id
 * @property int $fare_car_id
 * @property string $name_en
 * @property string|null $name_ar
 * @property float $price
 * @property string $per  day | booking
 * @property bool $enabled
 * @property int $sort
 */
final class FareCarExtra extends Model
{
    protected $table = 'rental_fare_extras';

    public const PER = ['day', 'booking'];

    /** @var list<string> */
    protected $fillable = ['fare_car_id', 'name_en', 'name_ar', 'price', 'per', 'enabled', 'sort'];

    /** @var array<string, mixed> */
    protected $attributes = ['price' => 0, 'per' => 'booking', 'enabled' => true, 'sort' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['price' => 'float', 'enabled' => 'boolean', 'sort' => 'integer'];
    }

    /**
     * @return BelongsTo<FareCar, $this>
     */
    public function fareCar(): BelongsTo
    {
        return $this->belongsTo(FareCar::class, 'fare_car_id');
    }
}
