<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company Wanaan rents cars IN from, when a website request is for a model it
 * does not own (owner, 2026-12-06: "we win the booking, then rent the car from
 * them"). Linked to Rent Car Fares cards through {@see FareCarSource}.
 *
 * INTERNAL ONLY. Supplier names, phones and prices must never be sent to the
 * website or any public API.
 *
 * @property int $id
 * @property string $company
 * @property string|null $contact_person
 * @property string|null $phone
 * @property string|null $whatsapp
 * @property string|null $notes
 * @property bool $active
 */
final class RentalSupplier extends Model implements DefinesIrModel
{
    protected $table = 'rental_suppliers';

    /** @var list<string> */
    protected $fillable = ['company', 'contact_person', 'phone', 'whatsapp', 'notes', 'active'];

    /** @var array<string, mixed> */
    protected $attributes = ['active' => true];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /**
     * @return HasMany<FareCarSource, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(FareCarSource::class, 'supplier_id');
    }

    /** A wa.me link for the WhatsApp number (or the phone), or null when there is none. */
    public function whatsappUrl(): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) ($this->whatsapp ?: $this->phone)) ?? '';
        if ($digits === '') {
            return null;
        }
        // A local 8-digit Bahrain number gets the country code.
        if (strlen($digits) === 8) {
            $digits = '973' . $digits;
        }

        return 'https://wa.me/' . $digits;
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'rental.supplier',
            name: 'Car Suppliers',
            class: self::class,
            table: 'rental_suppliers',
            module: 'rental',
            fields: [
                new FieldDefinition('company', 'Company', 'char', required: true, sequence: 10),
                new FieldDefinition('contact_person', 'Contact person', 'char', sequence: 20),
                new FieldDefinition('phone', 'Phone', 'char', sequence: 30),
                new FieldDefinition('whatsapp', 'WhatsApp', 'char', sequence: 40),
                new FieldDefinition('notes', 'Notes', 'text', sequence: 50),
                new FieldDefinition('active', 'Active', 'boolean', sequence: 60),
            ],
            views: [
                new ViewDefinition('Car Suppliers', 'list', [
                    'columns' => [
                        ['field' => 'company', 'label' => 'Company', 'sortable' => true],
                        ['field' => 'contact_person', 'label' => 'Contact person'],
                        ['field' => 'phone', 'label' => 'Phone'],
                        ['field' => 'whatsapp', 'label' => 'WhatsApp'],
                        ['field' => 'active', 'label' => 'Active', 'format' => 'bool'],
                    ],
                    'default_sort' => [['field' => 'company', 'dir' => 'asc']],
                    'per_page' => 25,
                    'searchable' => ['company', 'contact_person', 'phone', 'whatsapp'],
                    'open' => '/app/rental/supplier/{id}',
                ]),
                new ViewDefinition('Car Supplier', 'form', [
                    'cols' => 2,
                    'fields' => [
                        ['field' => 'company', 'label' => 'Company', 'widget' => 'text', 'required' => true],
                        ['field' => 'contact_person', 'label' => 'Contact person', 'widget' => 'text'],
                        ['field' => 'phone', 'label' => 'Phone', 'widget' => 'tel'],
                        ['field' => 'whatsapp', 'label' => 'WhatsApp', 'widget' => 'tel'],
                        ['field' => 'notes', 'label' => 'Notes', 'widget' => 'textarea'],
                        ['field' => 'active', 'label' => 'Active', 'widget' => 'checkbox'],
                    ],
                ]),
            ],
        );
    }
}
