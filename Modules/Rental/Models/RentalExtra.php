<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One extra from the SHARED list offered with every Rent Car Fares car (owner,
 * 2026-12-06, option B): child seat, extra driver, cleaning, full insurance…
 * charged per day or once per booking.
 *
 * Every active extra is offered on every car unless that car switches it off
 * (`rental_fare_car_extra.enabled = false`). When `price_per_car` is on, a car
 * may set its own price (`price_override`), e.g. full insurance on a luxury car.
 *
 * @property int $id
 * @property string $name_en
 * @property string|null $name_ar
 * @property float $price
 * @property string $per  day | booking
 * @property bool $price_per_car
 * @property bool $active
 * @property int $sort
 */
final class RentalExtra extends Model implements DefinesIrModel
{
    use \Modules\Rental\Models\Concerns\TouchesFareCatalogue;

    protected $table = 'rental_extras';

    public const PER = ['day', 'booking'];

    /** @var list<string> */
    protected $fillable = ['name_en', 'name_ar', 'price', 'per', 'price_per_car', 'active', 'sort'];

    /** @var array<string, mixed> */
    protected $attributes = ['price' => 0, 'per' => 'booking', 'price_per_car' => false, 'active' => true, 'sort' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['price' => 'float', 'price_per_car' => 'boolean', 'active' => 'boolean', 'sort' => 'integer'];
    }

    /** The record editor has no minimum: a negative price is stored as 0, never as a discount. */
    protected static function booted(): void
    {
        self::saving(function (self $extra): void {
            $extra->price = max(0.0, round((float) $extra->price, 3));
        });
    }

    /**
     * The cars that set something for this extra (switched off, or their own price).
     *
     * @return BelongsToMany<FareCar, $this>
     */
    public function fareCars(): BelongsToMany
    {
        return $this->belongsToMany(FareCar::class, 'rental_fare_car_extra', 'extra_id', 'fare_car_id')->withPivot(['enabled', 'price_override']);
    }

    /** The price for a car: its own when this extra allows one and it set one, else the shared price. */
    public function priceFor(?float $override): float
    {
        return $this->price_per_car && $override !== null ? $override : $this->price;
    }

    /** @return list<array{value: string, label: string}> */
    public static function perOptions(): array
    {
        return [['value' => 'day', 'label' => 'Per day'], ['value' => 'booking', 'label' => 'Once per booking']];
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'rental.extra',
            name: 'Extras',
            class: self::class,
            table: 'rental_extras',
            module: 'rental',
            fields: [
                new FieldDefinition('name_en', 'Name (English)', 'char', required: true, sequence: 10),
                new FieldDefinition('name_ar', 'Name (Arabic)', 'char', sequence: 20),
                new FieldDefinition('price', 'Price', 'float', sequence: 30),
                new FieldDefinition('per', 'Charged', 'selection', selection: self::perOptions(), sequence: 40),
                new FieldDefinition('price_per_car', 'Each car may set its own price', 'boolean', sequence: 50),
                new FieldDefinition('sort', 'Order', 'integer', sequence: 60),
                new FieldDefinition('active', 'Active', 'boolean', sequence: 70),
            ],
            views: [
                new ViewDefinition('Extras', 'list', [
                    'columns' => [
                        ['field' => 'name_en', 'label' => 'Name (English)', 'sortable' => true],
                        ['field' => 'name_ar', 'label' => 'Name (Arabic)'],
                        ['field' => 'price', 'label' => 'Price', 'format' => 'money', 'sortable' => true],
                        ['field' => 'per', 'label' => 'Charged', 'format' => 'badge'],
                        ['field' => 'price_per_car', 'label' => 'Each car may set its own price', 'format' => 'bool'],
                        ['field' => 'active', 'label' => 'Active', 'format' => 'bool'],
                    ],
                    'default_sort' => [['field' => 'sort', 'dir' => 'asc']],
                    'per_page' => 25,
                    'searchable' => ['name_en', 'name_ar'],
                    'open' => '/app/rental/extra/{id}',
                ]),
                new ViewDefinition('Extra', 'form', [
                    'cols' => 2,
                    'fields' => [
                        ['field' => 'name_en', 'label' => 'Name (English)', 'widget' => 'text', 'required' => true],
                        ['field' => 'name_ar', 'label' => 'Name (Arabic)', 'widget' => 'text'],
                        ['field' => 'price', 'label' => 'Price', 'widget' => 'number'],
                        ['field' => 'per', 'label' => 'Charged', 'widget' => 'select'],
                        ['field' => 'price_per_car', 'label' => 'Each car may set its own price', 'widget' => 'checkbox'],
                        ['field' => 'sort', 'label' => 'Order', 'widget' => 'number'],
                        ['field' => 'active', 'label' => 'Active', 'widget' => 'checkbox'],
                    ],
                ]),
            ],
        );
    }
}
