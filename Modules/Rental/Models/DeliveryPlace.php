<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use Illuminate\Database\Eloquent\Model;

/**
 * A place a hired car can be delivered to or collected from (airport, Juffair,
 * home or hotel…) with its fee, one list for every car (Rent Car Fares,
 * 2026-12-06). Delivery and collection each charge the place's fee; the fee
 * carries VAT like the rental (NBR, see RentalOrder::recalcTotals()).
 *
 * @property int $id
 * @property string $name_en
 * @property string|null $name_ar
 * @property float $fee
 * @property bool $active
 * @property int $sort
 */
final class DeliveryPlace extends Model implements DefinesIrModel
{
    use \Modules\Rental\Models\Concerns\TouchesFareCatalogue;

    protected $table = 'rental_delivery_places';

    /** @var list<string> */
    protected $fillable = ['name_en', 'name_ar', 'fee', 'active', 'sort'];

    /** @var array<string, mixed> */
    protected $attributes = ['active' => true, 'fee' => 0, 'sort' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['fee' => 'float', 'active' => 'boolean', 'sort' => 'integer'];
    }

    /** The record editor has no minimum: a negative fee is stored as 0, never as a discount. */
    protected static function booted(): void
    {
        self::saving(function (self $place): void {
            $place->fee = max(0.0, round((float) $place->fee, 3));
        });
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'rental.delivery_place',
            name: 'Delivery Places',
            class: self::class,
            table: 'rental_delivery_places',
            module: 'rental',
            fields: [
                new FieldDefinition('name_en', 'Name (English)', 'char', required: true, sequence: 10),
                new FieldDefinition('name_ar', 'Name (Arabic)', 'char', sequence: 20),
                new FieldDefinition('fee', 'Fee', 'float', sequence: 30),
                new FieldDefinition('sort', 'Order', 'integer', sequence: 40),
                new FieldDefinition('active', 'Active', 'boolean', sequence: 50),
            ],
            views: [
                new ViewDefinition('Delivery Places', 'list', [
                    'columns' => [
                        ['field' => 'name_en', 'label' => 'Name (English)', 'sortable' => true],
                        ['field' => 'name_ar', 'label' => 'Name (Arabic)'],
                        ['field' => 'fee', 'label' => 'Fee', 'format' => 'money', 'sortable' => true],
                        ['field' => 'active', 'label' => 'Active', 'format' => 'bool'],
                    ],
                    'default_sort' => [['field' => 'sort', 'dir' => 'asc']],
                    'per_page' => 25,
                    'searchable' => ['name_en', 'name_ar'],
                    'open' => '/app/rental/delivery_place/{id}',
                ]),
                new ViewDefinition('Delivery Place', 'form', [
                    'cols' => 2,
                    'fields' => [
                        ['field' => 'name_en', 'label' => 'Name (English)', 'widget' => 'text', 'required' => true],
                        ['field' => 'name_ar', 'label' => 'Name (Arabic)', 'widget' => 'text'],
                        ['field' => 'fee', 'label' => 'Fee', 'widget' => 'number'],
                        ['field' => 'sort', 'label' => 'Order', 'widget' => 'number'],
                        ['field' => 'active', 'label' => 'Active', 'widget' => 'checkbox'],
                    ],
                ]),
            ],
        );
    }
}
