<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use App\Models\Concerns\ActiveOrSelected;
use App\Models\Concerns\GuardsDeletionWhenReferenced;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A fleet vehicle. Belongs to a branch, carries a full rate card and a
 * security deposit, and a live status that drives the dashboard KPIs.
 *
 * @property int $id
 * @property string $name
 * @property string|null $plate_no
 * @property int|null $branch_id
 * @property string|null $make
 * @property string|null $model
 * @property int|null $year
 * @property string|null $color
 * @property string|null $category
 * @property string|null $fuel_type
 * @property string $status
 * @property float $daily_rate
 * @property float $weekly_rate
 * @property float $monthly_rate
 * @property float $deposit
 * @property float $monthly_target
 * @property float $yearly_target
 * @property float $purchase_price
 * @property string|null $purchase_invoice
 * @property string|null $agreement_copy
 * @property int|null $odometer
 * @property Carbon|null $next_maintenance_date
 * @property int|null $next_maintenance_mileage
 * @property Carbon|null $registration_expiry
 * @property string|null $registration_doc
 * @property Carbon|null $insurance_expiry
 * @property string|null $insurance_doc
 * @property bool $active
 * @property bool $is_outside
 */
final class Vehicle extends Model implements DefinesIrModel
{
    use ActiveOrSelected;
    use GuardsDeletionWhenReferenced;

    /**
     * A car with history stays on the books — deactivate it instead. Rental
     * rows would blank their car (`nullOnDelete`) and limousine trips keep a
     * dangling id, so either way the record of what ran would stop adding up.
     *
     * @return array<string, array{0: list<string>, 1: string}>
     */
    protected static function deletionReferences(): array
    {
        return [
            'rental_orders' => [['vehicle_id'], __('rental orders')],
            'rental_vehicle_documents' => [['vehicle_id'], __('saved papers')],
            'rental_travel_permits' => [['vehicle_id'], __('travel authorizations')],
            'rental_quotations' => [['vehicle_id'], __('rental quotations')],
            'rental_replacements' => [['original_vehicle_id', 'replacement_vehicle_id'], __('replacements')],
            'rental_maintenance' => [['vehicle_id'], __('maintenance records')],
            'rental_car_finances' => [['vehicle_id'], __('car installments')],
            'limo_legs' => [['car_id'], __('limousine trips')],
        ];
    }
    protected $table = 'rental_vehicles';

    /** Status values a vehicle moves through. */
    public const STATUS_AVAILABLE = 'available';

    public const STATUS_RENTED = 'rented';

    public const STATUS_MAINTENANCE = 'maintenance';

    public const STATUS_RESERVED = 'reserved';

    /** Cars expiring within this many days are flagged for renewal. */
    public const RENEWAL_REMINDER_DAYS = 30;

    /** @var list<string> */
    protected $fillable = [
        'name', 'plate_no', 'branch_id', 'make', 'model', 'year', 'color',
        'category', 'fuel_type', 'status', 'daily_rate', 'weekly_rate', 'monthly_rate',
        'deposit', 'monthly_target', 'yearly_target', 'purchase_price', 'purchase_invoice', 'agreement_copy',
        'odometer', 'next_maintenance_date', 'next_maintenance_mileage',
        'registration_expiry', 'registration_doc', 'insurance_expiry', 'insurance_doc', 'active', 'is_outside',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => self::STATUS_AVAILABLE,
        'daily_rate' => 0,
        'weekly_rate' => 0,
        'monthly_rate' => 0,
        'deposit' => 0,
        'monthly_target' => 0,
        'yearly_target' => 0,
        'active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'year' => 'integer',
            'daily_rate' => 'float',
            'weekly_rate' => 'float',
            'monthly_rate' => 'float',
            'deposit' => 'float',
            'monthly_target' => 'float',
            'yearly_target' => 'float',
            'purchase_price' => 'float',
            'odometer' => 'integer',
            'next_maintenance_date' => 'date',
            'next_maintenance_mileage' => 'integer',
            'registration_expiry' => 'date',
            'insurance_expiry' => 'date',
            'active' => 'boolean',
            'is_outside' => 'boolean',
        ];
    }

    /**
     * Revenue this car earned in the current calendar month — the sum of order
     * totals for rentals that started this month (cancelled orders excluded).
     * Compared against {@see $monthly_target} on the car page.
     */
    public function revenueThisMonth(): float
    {
        return (float) RentalOrder::query()
            ->where('vehicle_id', $this->id)
            ->where('state', '!=', RentalOrder::STATE_CANCELLED)
            ->whereBetween('start_date', [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()])
            ->selectRaw('COALESCE(SUM(total - outside_cost), 0) as net')
            ->value('net');
    }

    /**
     * Both papers present and not yet expired — a car is only roadworthy to
     * rent out when its registration AND insurance are valid today.
     */
    public function documentsValid(): bool
    {
        $today = Carbon::today();

        return $this->registration_expiry !== null
            && $this->insurance_expiry !== null
            && $this->registration_expiry->gte($today)
            && $this->insurance_expiry->gte($today);
    }

    /**
     * What exactly is wrong with the papers, one line per paper, so the desk
     * knows which date to fix. Empty when both are valid. Renewing one paper
     * while the other has also lapsed used to leave the same vague warning up,
     * which read as "the system ignored my change".
     *
     * @return list<string>
     */
    public function paperProblems(): array
    {
        $today = Carbon::today();
        $problems = [];

        foreach (['registration_expiry' => 'Registration', 'insurance_expiry' => 'Insurance'] as $field => $label) {
            /** @var Carbon|null $date */
            $date = $this->{$field};
            if ($date === null) {
                $problems[] = __(':paper expiry date is not recorded.', ['paper' => __($label)]);
            } elseif ($date->lt($today)) {
                $problems[] = __(':paper expired on :date.', ['paper' => __($label), 'date' => $date->format('Y-m-d')]);
            }
        }

        return $problems;
    }

    /** A paper is missing or its date has passed — needs renewal before use. */
    public function needsRenewal(): bool
    {
        return ! $this->documentsValid();
    }

    /** The sooner of the two expiry dates (null if either paper is missing). */
    public function nextDocExpiry(): ?Carbon
    {
        if ($this->registration_expiry === null || $this->insurance_expiry === null) {
            return null;
        }

        return $this->registration_expiry->lte($this->insurance_expiry)
            ? $this->registration_expiry
            : $this->insurance_expiry;
    }

    /**
     * The car is still valid but a paper expires within the reminder window —
     * the cue to renew it before it falls out of the bookable list.
     */
    public function expiringSoon(int $days = self::RENEWAL_REMINDER_DAYS): bool
    {
        if (! $this->documentsValid()) {
            return false;
        }

        $next = $this->nextDocExpiry();

        return $next !== null && $next->lte(Carbon::today()->addDays($days));
    }

    /**
     * Company-owned cars (not rented in from outside) — the basis for the fleet
     * KPIs and owned-fleet reporting.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Vehicle>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Vehicle>
     */
    public function scopeOwned(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('is_outside', false);
    }

    /**
     * Bookable cars: active, with valid registration AND insurance. Drives the
     * order form's car picker for everyone except a super-admin (who may use a
     * car with lapsed papers for an urgent case).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Vehicle>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Vehicle>
     */
    public function scopeBookable(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        $today = Carbon::today();

        return $query->where('active', true)
            ->whereNotNull('registration_expiry')
            ->whereNotNull('insurance_expiry')
            ->whereDate('registration_expiry', '>=', $today)
            ->whereDate('insurance_expiry', '>=', $today);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Display label used everywhere a vehicle is listed — includes the plate
     * number and colour so cars of the same brand/model are told apart
     * (e.g. "Eco Sport · 123456 · White"). Empty parts are skipped.
     */
    public function displayName(): string
    {
        $parts = array_filter([$this->name, $this->plate_no, $this->color], static fn (?string $p): bool => $p !== null && $p !== '');

        return implode(' · ', $parts);
    }

    /**
     * Selectable status options (shared by the form widget and the registry).
     *
     * @return list<array{value: string, label: string}>
     */
    public static function statusOptions(): array
    {
        return [
            ['value' => self::STATUS_AVAILABLE, 'label' => 'Available'],
            ['value' => self::STATUS_RENTED, 'label' => 'Rented'],
            ['value' => self::STATUS_MAINTENANCE, 'label' => 'Maintenance'],
            ['value' => self::STATUS_RESERVED, 'label' => 'Reserved'],
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function categoryOptions(): array
    {
        return [
            // 'economy' is the stored value from before the owner's list; it
            // reads "Small car" now, so cars already filed under it keep it.
            ['value' => 'economy', 'label' => 'Small car'],
            ['value' => 'sedan', 'label' => 'Sedan'],
            ['value' => 'semi_luxury', 'label' => 'Semi luxury'],
            ['value' => 'luxury', 'label' => 'Luxury'],
            ['value' => 'suv', 'label' => 'SUV'],
            ['value' => 'semi_luxury_suv', 'label' => 'Semi luxury SUV'],
            ['value' => 'luxury_suv', 'label' => 'Luxury SUV'],
            ['value' => 'van', 'label' => 'Van'],
            ['value' => 'bus', 'label' => 'Bus'],
        ];
    }

    /**
     * The category names as the screen prints them, in the owner's order.
     * Outside cars are too many to read one by one, so they are filed and
     * reported by these.
     *
     * @return array<string, string>
     */
    public static function categoryLabels(): array
    {
        return [
            'economy' => __('Small car'),
            'sedan' => __('Sedan'),
            'semi_luxury' => __('Semi luxury'),
            'luxury' => __('Luxury'),
            'suv' => __('SUV'),
            'semi_luxury_suv' => __('Semi luxury SUV'),
            'luxury_suv' => __('Luxury SUV'),
            'van' => __('Van'),
            'bus' => __('Bus'),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function fuelTypeOptions(): array
    {
        return [
            ['value' => 'petrol', 'label' => 'Petrol'],
            ['value' => 'diesel', 'label' => 'Diesel'],
            ['value' => 'hybrid', 'label' => 'Hybrid'],
            ['value' => 'electric', 'label' => 'Electric'],
        ];
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'rental.vehicle',
            name: 'Car',
            class: self::class,
            table: 'rental_vehicles',
            module: 'rental',
            fields: [
                new FieldDefinition('name', 'Name', 'char', required: true, sequence: 10),
                new FieldDefinition('plate_no', 'Plate no.', 'char', sequence: 20),
                new FieldDefinition('is_outside', 'Outside car', 'boolean', sequence: 25),
                new FieldDefinition('branch_id', 'Branch', 'many2one', relation: 'rental.branch', sequence: 30),
                new FieldDefinition('category', 'Category', 'selection', selection: self::categoryOptions(), sequence: 40),
                new FieldDefinition('status', 'Status', 'selection', selection: self::statusOptions(), sequence: 50),
                new FieldDefinition('daily_rate', 'Daily rate', 'float', sequence: 60),
                new FieldDefinition('weekly_rate', 'Weekly rate', 'float', sequence: 70),
                new FieldDefinition('monthly_rate', 'Monthly rate', 'float', sequence: 80),
                new FieldDefinition('deposit', 'Deposit', 'float', sequence: 90),
                new FieldDefinition('make', 'Make', 'char', sequence: 100),
                new FieldDefinition('model', 'Model', 'char', sequence: 110),
                new FieldDefinition('year', 'Year', 'integer', sequence: 120),
                new FieldDefinition('color', 'Colour', 'char', sequence: 130),
                new FieldDefinition('fuel_type', 'Fuel type', 'selection', selection: self::fuelTypeOptions(), sequence: 135),
                new FieldDefinition('odometer', 'KM', 'integer', sequence: 140),
                new FieldDefinition('next_maintenance_date', 'Next maintenance date', 'date', sequence: 142),
                new FieldDefinition('next_maintenance_mileage', 'Next maintenance KM', 'integer', sequence: 144),
                new FieldDefinition('registration_expiry', 'Registration expiry', 'date', sequence: 146),
                new FieldDefinition('insurance_expiry', 'Insurance expiry', 'date', sequence: 148),
                new FieldDefinition('active', 'Active', 'boolean', sequence: 150),
            ],
            views: [
                new ViewDefinition('Cars', 'list', [
                    'columns' => [
                        ['field' => 'name', 'label' => 'Name', 'sortable' => true],
                        ['field' => 'plate_no', 'label' => 'Plate'],
                        ['field' => 'color', 'label' => 'Colour'],
                        ['field' => 'category', 'label' => 'Category', 'format' => 'badge', 'sortable' => true],
                        ['field' => 'status', 'label' => 'Status', 'format' => 'badge', 'sortable' => true],
                        ['field' => 'is_outside', 'label' => 'Outside', 'format' => 'bool', 'sortable' => true],
                        ['field' => 'daily_rate', 'label' => 'Daily', 'format' => 'money', 'align' => 'right', 'sortable' => true],
                        ['field' => 'registration_expiry', 'label' => 'Registration', 'format' => 'date', 'sortable' => true],
                        ['field' => 'insurance_expiry', 'label' => 'Insurance', 'format' => 'date', 'sortable' => true],
                        ['field' => 'active', 'label' => 'Active', 'format' => 'bool'],
                    ],
                    'default_sort' => [['field' => 'name', 'dir' => 'asc']],
                    'per_page' => 20,
                    'searchable' => ['name', 'plate_no', 'make', 'model', 'status'],
                    'open' => '/app/rental/vehicle/{id}',
                ]),
                new ViewDefinition('Car', 'form', [
                    'cols' => 2,
                    'fields' => [
                        ['field' => 'name', 'label' => 'Name', 'widget' => 'text', 'required' => true, 'placeholder' => 'e.g. Toyota Yaris 2023'],
                        ['field' => 'plate_no', 'label' => 'Plate no.', 'widget' => 'text'],
                        ['field' => 'is_outside', 'label' => 'Outside car (rented in from another company)', 'widget' => 'checkbox', 'help' => 'Tick only if this car is NOT owned — it won’t count in the fleet, and its revenue is the mark-up over the cost you pay the outside owner.'],
                        [
                            'field' => 'branch_id',
                            'label' => 'Branch',
                            'widget' => 'select',
                            'optionsFrom' => ['model' => Branch::class, 'value' => 'id', 'label' => 'name', 'orderBy' => 'name'],
                        ],
                        ['field' => 'category', 'label' => 'Category', 'widget' => 'select', 'options' => self::categoryOptions()],
                        ['field' => 'status', 'label' => 'Status', 'widget' => 'select', 'options' => self::statusOptions()],
                        ['field' => 'daily_rate', 'label' => 'Daily rate (BHD)', 'widget' => 'number'],
                        ['field' => 'weekly_rate', 'label' => 'Weekly rate (BHD)', 'widget' => 'number'],
                        ['field' => 'monthly_rate', 'label' => 'Monthly rate (BHD)', 'widget' => 'number'],
                        ['field' => 'deposit', 'label' => 'Deposit (BHD)', 'widget' => 'number'],
                        ['field' => 'make', 'label' => 'Make', 'widget' => 'text'],
                        ['field' => 'model', 'label' => 'Model', 'widget' => 'text'],
                        ['field' => 'year', 'label' => 'Year', 'widget' => 'number'],
                        ['field' => 'color', 'label' => 'Colour', 'widget' => 'text'],
                        ['field' => 'fuel_type', 'label' => 'Fuel type', 'widget' => 'select', 'options' => self::fuelTypeOptions()],
                        ['field' => 'odometer', 'label' => 'Current KM', 'widget' => 'number'],
                        ['field' => 'next_maintenance_date', 'label' => 'Next maintenance date', 'widget' => 'date'],
                        ['field' => 'next_maintenance_mileage', 'label' => 'Next maintenance KM', 'widget' => 'number'],
                        ['field' => 'registration_expiry', 'label' => 'Registration expiry', 'widget' => 'date', 'help' => 'Car is hidden from booking once this passes (super-admin can override).'],
                        ['field' => 'registration_doc', 'label' => 'Registration card (PDF)', 'widget' => 'file', 'accept' => 'pdf'],
                        ['field' => 'insurance_expiry', 'label' => 'Insurance expiry', 'widget' => 'date', 'help' => 'Renewal date of the insurance.'],
                        ['field' => 'insurance_doc', 'label' => 'Insurance receipt / papers (PDF)', 'widget' => 'file', 'accept' => 'pdf'],
                        ['field' => 'active', 'label' => 'Active', 'widget' => 'checkbox'],
                    ],
                ]),
            ],
        );
    }
}
