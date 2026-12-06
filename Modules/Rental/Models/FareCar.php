<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A Rent Car Fares card: one car model as the website sells it ("Toyota Camry
 * or similar"), run from the ERP only — the website just shows it (owner,
 * 2026-12-06).
 *
 * Prices are PER DAY for the 1, 3, 7 and 14-day tiers and one amount for a
 * month; each tier has its own on/off switch. The price calculator (a later
 * step) picks the tier a rental's length reaches.
 *
 * `sourcing`: `owned` — the company's own cars ({@see vehicles()}, never an
 * outside car); `on_request` — rented in from a supplier when a request comes
 * ({@see sources()}, staff-only).
 *
 * The slug is the car's website address (/rent/<slug>/). Once the card has
 * been published it never changes, so Google keeps its ranking.
 *
 * {@see publicPayload()} is the ONLY shape meant for the website. It never
 * carries sources, suppliers, their prices or the linked fleet plates.
 *
 * @property int $id
 * @property string $name_en
 * @property string|null $name_ar
 * @property string $category
 * @property int|null $year
 * @property bool $or_similar
 * @property int|null $seats
 * @property int|null $doors
 * @property int|null $bags
 * @property string $transmission
 * @property string $fuel
 * @property string $sourcing
 * @property bool $active
 * @property int $sort
 * @property float|null $rate_1d
 * @property bool $rate_1d_enabled
 * @property float|null $rate_3d
 * @property bool $rate_3d_enabled
 * @property float|null $rate_7d
 * @property bool $rate_7d_enabled
 * @property float|null $rate_14d
 * @property bool $rate_14d_enabled
 * @property float|null $monthly_amount
 * @property bool $monthly_amount_enabled
 * @property float|null $deposit
 * @property int|null $km_per_day
 * @property float|null $extra_km_fee
 * @property string|null $insurance_included_en
 * @property string|null $insurance_included_ar
 * @property float|null $excess_amount
 * @property bool $saudi_allowed
 * @property int|null $min_driver_age
 * @property string $slug
 * @property string|null $replaces_old_url
 * @property string|null $seo_title_en
 * @property string|null $seo_title_ar
 * @property string|null $seo_description_en
 * @property string|null $seo_description_ar
 * @property string|null $focus_keyword
 * @property string|null $long_description_en
 * @property string|null $long_description_ar
 * @property string|null $image_alt_en
 * @property string|null $image_alt_ar
 * @property string|null $summary_en
 * @property string|null $summary_ar
 * @property list<array{q_en?: string, a_en?: string, q_ar?: string, a_ar?: string}>|null $faq
 * @property list<string>|null $areas_served
 * @property Carbon|null $published_at
 * @property Carbon|null $updated_at
 * @property string $seo_status  none | requested | draft | approved ({@see \Modules\Rental\Services\FareSeoDrafts})
 * @property Carbon|null $seo_requested_at
 * @property int|null $seo_requested_by
 * @property array<string, mixed>|null $seo_draft  the Marketing Manager's draft, kept apart until a person approves it
 * @property Carbon|null $seo_draft_at
 * @property Carbon|null $seo_reviewed_at
 * @property int|null $seo_reviewed_by
 */
final class FareCar extends Model implements DefinesIrModel
{
    use \Modules\Rental\Models\Concerns\TouchesFareCatalogue;

    protected $table = 'rental_fare_cars';

    /**
     * The picture rows read just before a delete, whose files go once the delete is done.
     *
     * @var \Illuminate\Database\Eloquent\Collection<int, FareCarImage>|null
     */
    public ?\Illuminate\Database\Eloquent\Collection $imagesToRemove = null;

    public const CATEGORIES = ['economy', 'sedan', 'suv', 'luxury', 'van'];

    public const TRANSMISSIONS = ['automatic', 'manual'];

    public const FUELS = ['petrol', 'hybrid', 'electric', 'diesel'];

    public const SOURCING_OWNED = 'owned';

    public const SOURCING_ON_REQUEST = 'on_request';

    /** The price tiers: column => days it starts at. The month is one amount, not per day. */
    public const TIERS = ['rate_1d' => 1, 'rate_3d' => 3, 'rate_7d' => 7, 'rate_14d' => 14];

    /** Google shows about this many characters of a title / description. */
    public const SEO_TITLE_MAX = 60;

    public const SEO_DESCRIPTION_MAX = 155;

    public const MAX_GALLERY = 8;

    /** @var list<string> */
    protected $fillable = [
        'name_en', 'name_ar', 'category', 'year', 'or_similar', 'seats', 'doors', 'bags', 'transmission', 'fuel',
        'sourcing', 'active', 'sort',
        'rate_1d', 'rate_1d_enabled', 'rate_3d', 'rate_3d_enabled', 'rate_7d', 'rate_7d_enabled',
        'rate_14d', 'rate_14d_enabled', 'monthly_amount', 'monthly_amount_enabled', 'deposit',
        'km_per_day', 'extra_km_fee', 'insurance_included_en', 'insurance_included_ar', 'excess_amount',
        'saudi_allowed', 'min_driver_age',
        'slug', 'replaces_old_url', 'seo_title_en', 'seo_title_ar', 'seo_description_en', 'seo_description_ar',
        'focus_keyword', 'long_description_en', 'long_description_ar', 'image_alt_en', 'image_alt_ar',
        'summary_en', 'summary_ar', 'faq', 'areas_served',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'category' => 'sedan', 'or_similar' => true, 'transmission' => 'automatic', 'fuel' => 'petrol',
        'sourcing' => self::SOURCING_OWNED, 'active' => false, 'sort' => 0, 'saudi_allowed' => false,
        'rate_1d_enabled' => false, 'rate_3d_enabled' => false, 'rate_7d_enabled' => false,
        'rate_14d_enabled' => false, 'monthly_amount_enabled' => false, 'seo_status' => 'none',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        $casts = [
            'year' => 'integer', 'or_similar' => 'boolean', 'seats' => 'integer', 'doors' => 'integer', 'bags' => 'integer',
            'active' => 'boolean', 'sort' => 'integer', 'deposit' => 'float', 'km_per_day' => 'integer',
            'extra_km_fee' => 'float', 'excess_amount' => 'float', 'saudi_allowed' => 'boolean', 'min_driver_age' => 'integer',
            'faq' => 'array', 'areas_served' => 'array', 'published_at' => 'datetime',
            'seo_draft' => 'array', 'seo_requested_at' => 'datetime', 'seo_draft_at' => 'datetime',
            'seo_reviewed_at' => 'datetime', 'seo_requested_by' => 'integer', 'seo_reviewed_by' => 'integer',
        ];
        foreach ([...array_keys(self::TIERS), 'monthly_amount'] as $rate) {
            $casts[$rate] = 'float';
            $casts[$rate . '_enabled'] = 'boolean';
        }

        return $casts;
    }

    protected static function booted(): void
    {
        // The first time a card is switched on it counts as published: from
        // then on its website address is fixed.
        self::saving(function (self $car): void {
            if ($car->active && $car->published_at === null) {
                $car->published_at = Carbon::now();
            }
        });

        // The picture rows go with the card (foreign key cascade); their files
        // must go too, once the card is really gone.
        // Collected before the DELETE (the rows cascade away with it), removed
        // only once it went through — and, inside a transaction, once that commits.
        self::deleting(function (self $car): void {
            $car->imagesToRemove = $car->images()->get();
        });
        self::deleted(function (self $car): void {
            $images = $car->imagesToRemove;
            $car->imagesToRemove = null;
            if ($images !== null) {
                DB::afterCommit(static fn () => $images->each(fn (FareCarImage $image) => $image->deleteFiles()));
            }
        });
    }

    /**
     * @return BelongsToMany<Vehicle, $this>
     */
    public function vehicles(): BelongsToMany
    {
        return $this->belongsToMany(Vehicle::class, 'rental_fare_car_vehicle', 'fare_car_id', 'vehicle_id');
    }

    /**
     * @return HasMany<FareCarImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(FareCarImage::class, 'fare_car_id')->orderByDesc('is_main')->orderBy('sort')->orderBy('id');
    }

    /**
     * What this car set for shared extras: switched off, or its own price.
     * An active shared extra with no row here is offered at the shared price.
     *
     * @return BelongsToMany<RentalExtra, $this>
     */
    public function extraSettings(): BelongsToMany
    {
        return $this->belongsToMany(RentalExtra::class, 'rental_fare_car_extra', 'fare_car_id', 'extra_id')->withPivot(['enabled', 'price_override']);
    }

    /**
     * The shared extras as this car offers them: every active extra, minus the
     * ones it switched off, at its own price where the extra allows one.
     *
     * @return list<array{extra: RentalExtra, price: float}>
     */
    public function offeredExtras(): array
    {
        $settings = $this->extraSettings->keyBy('id');
        $offered = [];
        foreach (RentalExtra::query()->where('active', true)->orderBy('sort')->orderBy('id')->get() as $extra) {
            $pivot = $settings->get($extra->id)?->getRelation('pivot');
            if ($pivot !== null && ! (bool) $pivot->getAttribute('enabled')) {
                continue;
            }
            $own = $pivot?->getAttribute('price_override');
            $override = $own === null ? null : (float) $own;
            $offered[] = ['extra' => $extra, 'price' => $extra->priceFor($override)];
        }

        return $offered;
    }

    /**
     * INTERNAL: who can supply this model and at what price. Never public.
     *
     * @return HasMany<FareCarSource, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(FareCarSource::class, 'fare_car_id');
    }

    /**
     * @param  Builder<FareCar>  $query
     * @return Builder<FareCar>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    public function mainImage(): ?FareCarImage
    {
        return $this->images->first();
    }

    /**
     * The "from" price: the lowest switched-on PER-DAY tier (1/3/7/14 days), or
     * null. The month is not spread over 30 days (owner, 2026-12-06): a card
     * with only a monthly amount has no "from" per-day price, and shows
     * monthlyAmount() instead.
     */
    public function fromPricePerDay(): ?float
    {
        $prices = [];
        foreach (array_keys(self::TIERS) as $rate) {
            if ($this->{$rate . '_enabled'} && $this->{$rate} !== null && $this->{$rate} > 0) {
                $prices[] = (float) $this->{$rate};
            }
        }

        return $prices === [] ? null : min($prices);
    }

    /** The monthly amount when it is switched on and priced, or null. */
    public function monthlyAmount(): ?float
    {
        return $this->monthly_amount_enabled && $this->monthly_amount !== null && $this->monthly_amount > 0 ? (float) $this->monthly_amount : null;
    }

    /** The monthly amount with 10% VAT in, rounded like a quote, or null. */
    public function monthlyAmountInclVat(): ?float
    {
        return self::withVat($this->monthlyAmount());
    }

    /** A net price with 10% VAT added, rounded exactly as a quote rounds: VAT to fils first, then added. */
    private static function withVat(?float $net): ?float
    {
        return $net === null ? null : round($net + round($net * RentalOrder::DEFAULT_VAT_RATE / 100, 3), 3);
    }

    /**
     * The "from" price per day as a customer must see it: with 10% VAT in
     * (Bahrain: prices shown to consumers include VAT), or null.
     */
    public function fromPricePerDayInclVat(): ?float
    {
        return self::withVat($this->fromPricePerDay());
    }

    /** A website address made from the name: "Toyota Camry 2024" → "toyota-camry-2024". */
    public static function slugFor(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'car';
        $slug = $base;
        $n = 2;
        while (self::query()->where('slug', $slug)->when($ignoreId !== null, fn (Builder $q) => $q->whereKeyNot($ignoreId))->exists()) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }

    /**
     * What the website may know about this car — nothing internal: no
     * suppliers, supplier prices or fleet plates. The public API (a later step)
     * builds on this and nothing else.
     *
     * @return array<string, mixed>
     */
    public function publicPayload(): array
    {
        $tiers = [];
        foreach (self::TIERS as $rate => $days) {
            if ($this->{$rate . '_enabled'} && $this->{$rate} !== null) {
                $tiers[] = ['from_days' => $days, 'per_day' => (float) $this->{$rate}];
            }
        }

        return [
            'slug' => $this->slug,
            'replaces_old_url' => $this->replaces_old_url,
            'name' => ['en' => $this->name_en, 'ar' => $this->name_ar],
            'category' => $this->category,
            'year' => $this->year,
            'or_similar' => $this->or_similar,
            'specs' => ['seats' => $this->seats, 'doors' => $this->doors, 'bags' => $this->bags, 'transmission' => $this->transmission, 'fuel' => $this->fuel],
            'on_request' => $this->sourcing === self::SOURCING_ON_REQUEST,
            'prices' => [
                'tiers' => $tiers,
                'monthly' => $this->monthlyAmount(),
                'deposit' => $this->deposit,
                // What a customer is shown (Bahrain: consumer prices include VAT).
                // A month-only card has no per-day "from" price: show the month.
                'from_per_day_incl_vat' => $this->fromPricePerDayInclVat(),
                'monthly_incl_vat' => $this->monthlyAmountInclVat(),
            ],
            'km' => ['per_day' => $this->km_per_day, 'extra_fee' => $this->extra_km_fee],
            'insurance' => ['included' => ['en' => $this->insurance_included_en, 'ar' => $this->insurance_included_ar], 'excess' => $this->excess_amount],
            'rules' => ['saudi_allowed' => $this->saudi_allowed, 'min_driver_age' => $this->min_driver_age],
            'extras' => array_map(fn (array $o): array => [
                'id' => $o['extra']->id, 'name' => ['en' => $o['extra']->name_en, 'ar' => $o['extra']->name_ar], 'price' => $o['price'], 'per' => $o['extra']->per,
            ], $this->offeredExtras()),
            'images' => $this->images->map(fn (FareCarImage $i): array => ['main' => $i->is_main] + $i->urls())->values()->all(),
            'seo' => [
                'title' => ['en' => $this->seo_title_en, 'ar' => $this->seo_title_ar],
                'description' => ['en' => $this->seo_description_en, 'ar' => $this->seo_description_ar],
                'focus_keyword' => $this->focus_keyword,
                'long_description' => ['en' => $this->long_description_en, 'ar' => $this->long_description_ar],
                'image_alt' => ['en' => $this->image_alt_en, 'ar' => $this->image_alt_ar],
            ],
            'geo' => [
                'summary' => ['en' => $this->summary_en, 'ar' => $this->summary_ar],
                'faq' => $this->faq ?? [],
                'areas_served' => $this->areas_served ?? [],
            ],
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, string> */
    public static function categoryOptions(): array
    {
        return ['economy' => 'Economy', 'sedan' => 'Sedan', 'suv' => 'SUV', 'luxury' => 'Luxury', 'van' => 'Van'];
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'rental.fare_car',
            name: 'Rent Car Fares',
            class: self::class,
            table: 'rental_fare_cars',
            module: 'rental',
            fields: [
                new FieldDefinition('name_en', 'Name (English)', 'char', required: true, sequence: 10),
                new FieldDefinition('name_ar', 'Name (Arabic)', 'char', sequence: 20),
                new FieldDefinition('category', 'Category', 'selection', selection: array_map(
                    static fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
                    array_keys(self::categoryOptions()),
                    array_values(self::categoryOptions()),
                ), sequence: 30),
                new FieldDefinition('slug', 'Website address', 'char', sequence: 40),
                new FieldDefinition('rate_1d', '1 day (per day)', 'float', sequence: 50),
                new FieldDefinition('monthly_amount', 'Month', 'float', sequence: 60),
                new FieldDefinition('active', 'Active', 'boolean', sequence: 70),
            ],
        );
    }
}
