<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use App\Erp\Office\OfficeTokens;
use App\Erp\Security\Permission;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Rental\Livewire\Concerns\GuardsRentFares;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Illuminate\Support\Carbon;
use Modules\Rental\Models\DeliveryPlace;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\FareCarImage;
use Modules\Rental\Services\FarePriceCalculator;
use Modules\Rental\Services\FarePriceException;
use Modules\Rental\Models\RentalExtra;
use Modules\Rental\Models\RentalSupplier;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\FareCarImages;
use Modules\Rental\Services\FareSeoDrafts;

/**
 * One Rent Car Fares card, in tabs: car & specs, pictures, prices, km &
 * insurance, extras, rules, SEO, GEO, sources (staff only) and the company's
 * own fleet cars behind it.
 *
 * Pictures need a saved card (they are stored against it), so a new card is
 * saved first. The website address (slug) can be changed until the card is
 * first switched on; after that it is fixed so Google keeps its ranking.
 */
#[Layout('components.layouts.app')]
#[Title('Rent Car Fare')]
final class FareCarForm extends Component
{
    use GuardsRentFares;
    use WithFileUploads;

    public const TABS = ['car', 'pictures', 'prices', 'km', 'extras', 'rules', 'seo', 'geo', 'sources', 'fleet'];

    /** Tabs (and their data) for the people who may change Rent Car Fares only: suppliers and fleet plates. */
    public const EDITOR_TABS = ['sources', 'fleet'];

    /** The tabs the Marketing Manager writes: his panel and its button show on these, for a new card too. */
    public const SEO_TABS = ['seo', 'geo'];

    /** For this long after someone asks, the page rings the office about it (once). */
    private const RING_FRESH_SECONDS = 120;

    #[Locked]
    public ?int $id = null;

    #[Url(except: 'car')]
    public string $tab = 'car';

    // Car & specs
    public string $name_en = '';

    public string $name_ar = '';

    public string $category = 'sedan';

    public string $year = '';

    public bool $or_similar = true;

    public string $seats = '';

    public string $doors = '';

    public string $bags = '';

    public string $transmission = 'automatic';

    public string $fuel = 'petrol';

    public string $sourcing = FareCar::SOURCING_OWNED;

    public bool $active = false;

    public string $sort = '0';

    // Prices (per day; the month is one amount)
    public string $rate_1d = '';

    public bool $rate_1d_enabled = true;

    public string $rate_3d = '';

    public bool $rate_3d_enabled = false;

    public string $rate_7d = '';

    public bool $rate_7d_enabled = false;

    public string $rate_14d = '';

    public bool $rate_14d_enabled = false;

    public string $monthly_amount = '';

    public bool $monthly_amount_enabled = false;

    public string $deposit = '';

    // Km & insurance
    public string $km_per_day = '';

    public string $extra_km_fee = '';

    public string $insurance_included_en = '';

    public string $insurance_included_ar = '';

    public string $excess_amount = '';

    // Rules
    public bool $saudi_allowed = false;

    public string $min_driver_age = '';

    // SEO
    public string $slug = '';

    public string $replaces_old_url = '';

    public string $seo_title_en = '';

    public string $seo_title_ar = '';

    public string $seo_description_en = '';

    public string $seo_description_ar = '';

    public string $focus_keyword = '';

    public string $long_description_en = '';

    public string $long_description_ar = '';

    public string $image_alt_en = '';

    public string $image_alt_ar = '';

    // GEO
    public string $summary_en = '';

    public string $summary_ar = '';

    /** @var list<array{q_en: string, a_en: string, q_ar: string, a_ar: string}> */
    public array $faq = [];

    /** One area per line. */
    public string $areas = '';

    /**
     * The shared extras for this car, by extra id: offered (on) or switched off,
     * and the car's own price for an extra that allows one ('' = shared price).
     *
     * @var array<int|string, array{on: bool, price: string}>
     */
    public array $extras = [];

    /** @var list<array{supplier_id: string, their_price_per_day: string, last_used_on: string, notes: string}> */
    public array $sources = [];

    /** @var list<int|string> */
    public array $vehicleIds = [];

    /** @var array<int, TemporaryUploadedFile> */
    public array $photos = [];

    public string $flash = '';

    public string $error = '';


    public function mount(int|string|null $id = null): void
    {
        $id = is_numeric($id) ? (int) $id : null;
        $this->guardFares($id === null ? Permission::Create : Permission::Read);

        if ($id === null) {
            $this->fillExtras(null);

            return;
        }
        $car = FareCar::query()->with($this->seesSources() ? ['extraSettings', 'sources', 'vehicles'] : ['extraSettings'])->findOrFail($id);
        $this->id = $car->id;
        $this->fillFrom($car);
        // Price check starts on a typical booking: tomorrow at 10:00, for 3 days.
        $start = Carbon::now(FarePriceCalculator::TIMEZONE)->addDay()->setTime(10, 0);
        $this->checkPickup = $start->format('Y-m-d\TH:i');
        $this->checkReturn = $start->copy()->addDays(3)->format('Y-m-d\TH:i');
    }

    private function fillFrom(FareCar $car): void
    {
        foreach (['name_en', 'name_ar', 'category', 'transmission', 'fuel', 'sourcing', 'slug', 'replaces_old_url',
            'seo_title_en', 'seo_title_ar', 'seo_description_en', 'seo_description_ar', 'focus_keyword',
            'long_description_en', 'long_description_ar', 'image_alt_en', 'image_alt_ar', 'summary_en', 'summary_ar',
            'insurance_included_en', 'insurance_included_ar'] as $field) {
            $this->{$field} = (string) ($car->{$field} ?? '');
        }
        foreach (['year', 'seats', 'doors', 'bags', 'sort', 'km_per_day', 'min_driver_age'] as $field) {
            $this->{$field} = $car->{$field} === null ? '' : (string) $car->{$field};
        }
        foreach ([...array_keys(FareCar::TIERS), 'monthly_amount', 'deposit', 'extra_km_fee', 'excess_amount'] as $field) {
            $this->{$field} = $car->{$field} === null ? '' : self::amount((float) $car->{$field});
        }
        foreach ([...array_keys(FareCar::TIERS), 'monthly_amount'] as $rate) {
            $this->{$rate . '_enabled'} = (bool) $car->{$rate . '_enabled'};
        }
        $this->or_similar = $car->or_similar;
        $this->active = $car->active;
        $this->saudi_allowed = $car->saudi_allowed;

        $this->faq = array_values(array_map(fn (array $row): array => [
            'q_en' => (string) ($row['q_en'] ?? ''), 'a_en' => (string) ($row['a_en'] ?? ''),
            'q_ar' => (string) ($row['q_ar'] ?? ''), 'a_ar' => (string) ($row['a_ar'] ?? ''),
        ], $car->faq ?? []));
        $this->areas = implode("\n", $car->areas_served ?? []);
        $this->fillExtras($car);
        // View-only people never receive supplier data, not even hidden in the page.
        $this->sources = ! $this->seesSources() ? [] : $car->sources->map(fn ($s): array => [
            'supplier_id' => (string) $s->supplier_id,
            'their_price_per_day' => $s->their_price_per_day === null ? '' : self::amount($s->their_price_per_day),
            'last_used_on' => (string) $s->last_used_on?->toDateString(),
            'notes' => (string) $s->notes,
        ])->values()->all();
        // Fleet plates, like suppliers, are for the people who may change fares only.
        $this->vehicleIds = ! $this->seesSources() ? [] : $car->vehicles->pluck('id')->map(fn ($v): string => (string) $v)->all();
    }

    /** Every shared extra starts on, at the shared price, unless the car set otherwise. */
    private function fillExtras(?FareCar $car): void
    {
        $settings = $car?->extraSettings->keyBy('id');
        $this->extras = [];
        foreach (RentalExtra::query()->orderBy('sort')->orderBy('id')->get() as $extra) {
            $pivot = $settings?->get($extra->id)?->getRelation('pivot');
            $override = $pivot?->getAttribute('price_override');
            $this->extras[$extra->id] = [
                'on' => $pivot === null || (bool) $pivot->getAttribute('enabled'),
                'price' => $override === null ? '' : self::amount((float) $override),
            ];
        }
    }

    /** One text from a posted row, whatever was sent (a tampered array or number is never trusted as text). */
    private static function text(mixed $row, string $key): string
    {
        $value = is_array($row) ? ($row[$key] ?? '') : '';

        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
    }

    private static function amount(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, self::TABS, true) && (! in_array($tab, self::EDITOR_TABS, true) || $this->seesSources())) {
            $this->tab = $tab;
        }
    }

    // ── Repeaters ──

    public function addFaq(): void
    {
        $this->guardFares(Permission::Write);
        $this->faq[] = ['q_en' => '', 'a_en' => '', 'q_ar' => '', 'a_ar' => ''];
    }

    public function removeFaq(int $i): void
    {
        $this->guardFares(Permission::Write);
        unset($this->faq[$i]);
        $this->faq = array_values($this->faq);
    }

    public function addSource(): void
    {
        $this->guardFares(Permission::Write);
        $this->sources[] = ['supplier_id' => '', 'their_price_per_day' => '', 'last_used_on' => '', 'notes' => ''];
    }

    public function removeSource(int $i): void
    {
        $this->guardFares(Permission::Write);
        unset($this->sources[$i]);
        $this->sources = array_values($this->sources);
    }

    // ── Pictures ──

    public function updatedPhotos(): void
    {
        $this->guardFares(Permission::Write);
        $this->error = '';
        if ($this->id === null) {
            $this->photos = [];
            $this->error = __('Save the car first, then add its pictures.');

            return;
        }
        $this->validate(['photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:' . (FareCarImages::MAX_BYTES / 1024)]]);

        $car = FareCar::query()->findOrFail($this->id);
        $service = app(FareCarImages::class);
        $added = 0;
        try {
            foreach ($this->photos as $photo) {
                $service->add($car, $photo->getRealPath());
                $added++;
            }
        } catch (InvalidArgumentException $e) {
            $this->error = $e->getMessage();
        }
        $this->photos = [];
        if ($added > 0) {
            $this->touchCar();
            $this->flash = trans_choice(':count picture added.|:count pictures added.', $added, ['count' => $added]);
        }
    }

    public function makeMainImage(int $imageId): void
    {
        $this->guardFares(Permission::Write);
        $image = $this->ownImage($imageId);
        app(FareCarImages::class)->makeMain($image);
        $this->touchCar();
    }

    public function removeImage(int $imageId): void
    {
        $this->guardFares(Permission::Write);
        app(FareCarImages::class)->remove($this->ownImage($imageId));
        $this->touchCar();
    }

    private function ownImage(int $imageId): FareCarImage
    {
        abort_if($this->id === null, 404);

        return FareCarImage::query()->where('fare_car_id', $this->id)->findOrFail($imageId);
    }

    /** Pictures change what the website shows: the card's "updated" date moves. */
    private function touchCar(): void
    {
        FareCar::query()->whereKey($this->id)->first()?->touch();
    }

    // ── Save ──

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $money = ['nullable', 'numeric', 'min:0', 'max:999999'];
        $rules = [
            'name_en' => ['required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'category' => ['required', Rule::in(FareCar::CATEGORIES)],
            'year' => ['nullable', 'integer', 'min:1990', 'max:2100'],
            'seats' => ['nullable', 'integer', 'min:1', 'max:60'],
            'doors' => ['nullable', 'integer', 'min:1', 'max:10'],
            'bags' => ['nullable', 'integer', 'min:0', 'max:30'],
            'transmission' => ['required', Rule::in(FareCar::TRANSMISSIONS)],
            'fuel' => ['required', Rule::in(FareCar::FUELS)],
            'sourcing' => ['required', Rule::in([FareCar::SOURCING_OWNED, FareCar::SOURCING_ON_REQUEST])],
            'sort' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'deposit' => $money,
            'km_per_day' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'extra_km_fee' => $money,
            'insurance_included_en' => ['nullable', 'string', 'max:2000'],
            'insurance_included_ar' => ['nullable', 'string', 'max:2000'],
            'excess_amount' => $money,
            'min_driver_age' => ['nullable', 'integer', 'min:18', 'max:99'],
            'slug' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('rental_fare_cars', 'slug')->ignore($this->id)],
            'replaces_old_url' => ['nullable', 'string', 'max:500'],
            'seo_title_en' => ['nullable', 'string', 'max:255'],
            'seo_title_ar' => ['nullable', 'string', 'max:255'],
            'seo_description_en' => ['nullable', 'string', 'max:500'],
            'seo_description_ar' => ['nullable', 'string', 'max:500'],
            'focus_keyword' => ['nullable', 'string', 'max:255'],
            'long_description_en' => ['nullable', 'string', 'max:20000'],
            'long_description_ar' => ['nullable', 'string', 'max:20000'],
            'image_alt_en' => ['nullable', 'string', 'max:255'],
            'image_alt_ar' => ['nullable', 'string', 'max:255'],
            'summary_en' => ['nullable', 'string', 'max:1000'],
            'summary_ar' => ['nullable', 'string', 'max:1000'],
            'areas' => ['nullable', 'string', 'max:3000'],
            'faq.*.q_en' => ['nullable', 'string', 'max:500'],
            'faq.*.a_en' => ['nullable', 'string', 'max:2000'],
            'faq.*.q_ar' => ['nullable', 'string', 'max:500'],
            'faq.*.a_ar' => ['nullable', 'string', 'max:2000'],
            'extras.*.on' => ['boolean'],
            'extras.*.price' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'sources.*.supplier_id' => ['required', 'integer', Rule::exists('rental_suppliers', 'id')],
            'sources.*.their_price_per_day' => $money,
            'sources.*.last_used_on' => ['nullable', 'date'],
            'sources.*.notes' => ['nullable', 'string', 'max:1000'],
            'vehicleIds.*' => ['integer'],
        ];
        foreach ([...array_keys(FareCar::TIERS), 'monthly_amount'] as $rate) {
            // A switched-on tier needs a price.
            $rules[$rate] = $this->{$rate . '_enabled'} ? ['required', 'numeric', 'gt:0', 'max:999999'] : $money;
        }

        return $rules;
    }

    public function save(): void
    {
        $isNew = $this->id === null;
        $car = $this->persist();
        $this->flash = __('Saved.');

        if ($isNew) {
            $this->redirect(url('/app/rental/fare_car/' . $car->id) . '?tab=pictures', navigate: true);
        }
    }

    /**
     * Check and store what is on the screen (a new card is created), and hand
     * back the card it now is. Save and "Generate with Marketing Manager" both
     * go through here, so they keep exactly the same rules.
     */
    private function persist(): FareCar
    {
        $this->guardFares($this->id === null ? Permission::Create : Permission::Write);
        $this->flash = '';
        $this->error = '';
        $this->validate();

        $car = $this->id !== null ? FareCar::query()->findOrFail($this->id) : new FareCar();

        // The website address is fixed once the card has been published.
        if ($car->exists && $car->isPublished()) {
            $this->slug = $car->slug;
        } else {
            $this->slug = trim($this->slug) !== '' ? trim($this->slug) : FareCar::slugFor($this->name_en, $car->exists ? $car->id : null);
        }

        $nullable = fn (string $v): ?string => trim($v) === '' ? null : trim($v);
        $car->fill([
            'name_en' => trim($this->name_en),
            'name_ar' => $nullable($this->name_ar),
            'category' => $this->category,
            'year' => $nullable($this->year),
            'or_similar' => $this->or_similar,
            'seats' => $nullable($this->seats),
            'doors' => $nullable($this->doors),
            'bags' => $nullable($this->bags),
            'transmission' => $this->transmission,
            'fuel' => $this->fuel,
            'sourcing' => $this->sourcing,
            'active' => $this->active,
            'sort' => (int) ($nullable($this->sort) ?? 0),
            'deposit' => $nullable($this->deposit),
            'km_per_day' => $nullable($this->km_per_day),
            'extra_km_fee' => $nullable($this->extra_km_fee),
            'insurance_included_en' => $nullable($this->insurance_included_en),
            'insurance_included_ar' => $nullable($this->insurance_included_ar),
            'excess_amount' => $nullable($this->excess_amount),
            'saudi_allowed' => $this->saudi_allowed,
            'min_driver_age' => $nullable($this->min_driver_age),
            'slug' => $this->slug,
            'replaces_old_url' => $nullable($this->replaces_old_url),
            'seo_title_en' => $nullable($this->seo_title_en),
            'seo_title_ar' => $nullable($this->seo_title_ar),
            'seo_description_en' => $nullable($this->seo_description_en),
            'seo_description_ar' => $nullable($this->seo_description_ar),
            'focus_keyword' => $nullable($this->focus_keyword),
            'long_description_en' => $nullable($this->long_description_en),
            'long_description_ar' => $nullable($this->long_description_ar),
            'image_alt_en' => $nullable($this->image_alt_en),
            'image_alt_ar' => $nullable($this->image_alt_ar),
            'summary_en' => $nullable($this->summary_en),
            'summary_ar' => $nullable($this->summary_ar),
            'faq' => array_values(array_filter(array_map(fn (mixed $r): array => [
                'q_en' => self::text($r, 'q_en'), 'a_en' => self::text($r, 'a_en'),
                'q_ar' => self::text($r, 'q_ar'), 'a_ar' => self::text($r, 'a_ar'),
            ], $this->faq),
                fn (array $r): bool => $r['q_en'] !== '' || $r['q_ar'] !== '')),
            'areas_served' => array_values(array_filter(array_map('trim', preg_split('/\r?\n|,/', $this->areas) ?: []), fn (string $a): bool => $a !== '')),
        ]);
        foreach ([...array_keys(FareCar::TIERS), 'monthly_amount'] as $rate) {
            $price = $nullable($this->{$rate});
            $car->{$rate} = $price === null ? null : round((float) $price, 3);
            $car->{$rate . '_enabled'} = $this->{$rate . '_enabled'};
        }

        DB::transaction(function () use ($car): void {
            $car->save();

            // A row only for what differs from the shared list: switched off, or
            // the car's own price (only kept for an extra that allows one).
            $settings = [];
            $shared = RentalExtra::query()->whereIn('id', array_map('intval', array_keys($this->extras)))->get()->keyBy('id');
            foreach ($this->extras as $extraId => $choice) {
                $extra = $shared->get((int) $extraId);
                if ($extra === null) {
                    continue;
                }
                $price = trim((string) $choice['price']);
                $override = $extra->price_per_car && $price !== '' ? round((float) $price, 3) : null;
                if (! (bool) $choice['on'] || $override !== null) {
                    $settings[$extra->id] = ['enabled' => (bool) $choice['on'], 'price_override' => $override];
                }
            }
            $car->extraSettings()->sync($settings);

            if ($this->seesSources()) {
                $car->sources()->delete();
                foreach ($this->sources as $source) {
                    $car->sources()->create([
                        'supplier_id' => (int) $source['supplier_id'],
                        'their_price_per_day' => trim((string) $source['their_price_per_day']) === '' ? null : (float) $source['their_price_per_day'],
                        'last_used_on' => trim((string) $source['last_used_on']) === '' ? null : $source['last_used_on'],
                        'notes' => trim((string) $source['notes']) ?: null,
                    ]);
                }

                // Only the company's own cars can stand behind a card — never an
                // outside (rented-in) car.
                $owned = Vehicle::query()->owned()->whereIn('id', array_map('intval', $this->vehicleIds))->pluck('id')->all();
                $car->vehicles()->sync($owned);
                $this->vehicleIds = array_map('strval', $owned);
            }
        });

        $this->id = $car->id;

        return $car;
    }

    // ── SEO by the office's Marketing Manager (owner, 2026-12-06) ──

    /**
     * "Generate with Marketing Manager" (owner, 2026-12-22): ask him to write
     * every SEO and GEO box of this car.
     *
     * He writes from the SAVED card, so what is on the screen is saved first and
     * a new card is created. Without that he would write from what the card said
     * before, and a new car could not be asked about at all. A card that does not
     * pass the checks is neither saved nor asked about.
     */
    public function askForSeo(): void
    {
        $isNew = $this->id === null;
        $car = $this->persist();
        app(FareSeoDrafts::class)->request($car, $this->currentUser());
        $this->flash = __('Saved, and the Marketing Manager was asked. His draft will show here for you to approve.');

        if ($isNew) {
            // Back on the tab the button was pressed on, where the waiting note shows.
            $tab = in_array($this->tab, self::SEO_TABS, true) ? $this->tab : 'seo';
            $this->redirect(url('/app/rental/fare_car/' . $car->id) . '?tab=' . $tab, navigate: true);
        }
    }

    /**
     * The tabs the Marketing Manager has nothing to write from yet, by their
     * screen name. He only uses what is on the card, so the button says what is
     * still empty before anyone spends a request on it.
     *
     * @return list<string>
     */
    private function emptyFactTabs(): array
    {
        $blank = fn (string ...$values): bool => array_filter(array_map('trim', $values), fn (string $v): bool => $v !== '') === [];
        $empty = [];
        if ($blank($this->year, $this->seats, $this->doors, $this->bags)) {
            $empty[] = 'Car & specs';
        }
        if ($blank($this->rate_1d, $this->rate_3d, $this->rate_7d, $this->rate_14d, $this->monthly_amount)) {
            $empty[] = 'Prices';
        }
        if ($blank($this->km_per_day, $this->insurance_included_en, $this->insurance_included_ar)) {
            $empty[] = 'Km & insurance';
        }

        return $empty;
    }

    /**
     * The address this company's office is rung at, while this car waits for the
     * Marketing Manager on the SEO or GEO tab; null when the office has none or
     * nothing waits. Looked up only then, so no other card pays for it.
     */
    private function officeRingUrl(?FareCar $car): ?string
    {
        if ($car === null || $car->seo_status !== FareSeoDrafts::REQUESTED || ! in_array($this->tab, self::SEO_TABS, true)) {
            return null;
        }

        return app(OfficeTokens::class)->fareSeoRingUrlFor(app(WorkspaceManager::class)->current());
    }

    /**
     * True on the page of the person who asked for this car's SEO a moment ago:
     * that page, and no other, rings the office.
     */
    private function justAskedHere(FareCar $car): bool
    {
        $me = Auth::id();

        return $me !== null
            && $car->seo_requested_by === (int) $me
            && $car->seo_requested_at?->gte(Carbon::now()->subSeconds(self::RING_FRESH_SECONDS)) === true;
    }

    /** Put the Marketing Manager's draft into the live fields. */
    public function approveSeoDraft(): void
    {
        $this->guardFares(Permission::Write);
        $car = FareCar::query()->findOrFail($this->id ?? 0);
        if (! app(FareSeoDrafts::class)->approve($car, $this->currentUser())) {
            $this->error = __('There is no draft to approve.');

            return;
        }
        $this->fillFrom($car->refresh());
        $this->flash = __('Draft approved: the SEO and GEO fields now hold it.');
    }

    public function discardSeoDraft(): void
    {
        $this->guardFares(Permission::Write);
        $car = FareCar::query()->findOrFail($this->id ?? 0);
        app(FareSeoDrafts::class)->discard($car, $this->currentUser());
        $this->flash = __('Draft discarded. Nothing on the card changed.');
    }

    private function currentUser(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    // Price check (Prices tab): a staff calculation from the SAVED card, open to
    // everyone who may look — it shows prices only, never sources or profit.
    public string $checkPickup = '';

    public string $checkReturn = '';

    public ?int $checkDropOff = null;

    public ?int $checkCollection = null;

    /** @var array<int|string, bool> shared extra id => ticked */
    public array $checkExtras = [];

    /**
     * Set only by priceCheck(): locked so a tampered request cannot feed the view.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $checkResult = null;

    #[Locked]
    public string $checkError = '';

    public function priceCheck(FarePriceCalculator $calculator): void
    {
        $this->guardFares(Permission::Read);
        $this->checkResult = null;
        $this->checkError = '';
        $car = $this->id !== null ? FareCar::query()->with('extraSettings')->find($this->id) : null;
        if ($car === null) {
            $this->checkError = __('Save the car first, then check a price.');

            return;
        }
        try {
            $pickup = Carbon::parse($this->checkPickup, FarePriceCalculator::TIMEZONE);
            $return = Carbon::parse($this->checkReturn, FarePriceCalculator::TIMEZONE);
        } catch (\Throwable) {
            $this->checkError = __('Enter the pick-up and return date and time.');

            return;
        }
        if ($this->checkPickup === '' || $this->checkReturn === '') {
            $this->checkError = __('Enter the pick-up and return date and time.');

            return;
        }
        $extras = [];
        foreach ($this->checkExtras as $id => $on) {
            if ($on) {
                $extras[(int) $id] = 1;
            }
        }
        try {
            $this->checkResult = $calculator->quote(
                $car, $pickup, $return,
                $this->checkDropOff !== null ? DeliveryPlace::query()->find($this->checkDropOff) : null,
                $this->checkCollection !== null ? DeliveryPlace::query()->find($this->checkCollection) : null,
                $extras,
            )->toArray();
        } catch (FarePriceException $e) {
            $this->checkError = $e->getMessage();
        }
    }

    public function render(): View
    {
        if (in_array($this->tab, self::EDITOR_TABS, true) && ! $this->seesSources()) {
            $this->tab = 'car';
        }
        $car = $this->id !== null ? FareCar::query()->with('images')->find($this->id) : null;
        $oneDay = is_numeric($this->rate_1d) ? (float) $this->rate_1d : null;
        $officeRing = $this->officeRingUrl($car);

        return view('rental::fare-car-form', [
            'car' => $car,
            'categories' => FareCar::categoryOptions(),
            'sharedExtras' => RentalExtra::query()->orderBy('sort')->orderBy('id')->get(),
            'seesSources' => $this->seesSources(),
            'suppliers' => ! $this->seesSources() ? collect() : RentalSupplier::query()->where('active', true)->orWhereIn('id', array_map('intval', array_column($this->sources, 'supplier_id')))->orderBy('company')->get(),
            // The company's own active cars only: an outside car is never offered.
            'ownedVehicles' => ! $this->seesSources() ? collect() : Vehicle::query()->owned()->where(fn ($q) => $q->where('active', true)->orWhereIn('id', array_map('intval', $this->vehicleIds)))->orderBy('name')->get(['id', 'name', 'plate_no', 'color']),
            'oneDay' => $oneDay,
            'slugLocked' => $car !== null && $car->isPublished(),
            'checkPlaces' => $this->tab === 'prices' ? DeliveryPlace::query()->where('active', true)->orderBy('sort')->orderBy('id')->get() : collect(),
            'checkOffered' => $this->tab === 'prices' && $car !== null ? $car->load('extraSettings')->offeredExtras() : [],
            'mayEdit' => $this->mayFares($this->id === null ? Permission::Create : Permission::Write),
            'seoLabels' => FareSeoDrafts::statusLabels(),
            // The office is told at the press, so the draft comes in minutes, not at its next 10-minute beat.
            'officeRings' => $officeRing !== null,
            // For the page to call, once: only the page of the person who just asked.
            'ringUrl' => $officeRing !== null && $car !== null && $this->justAskedHere($car) ? $officeRing : null,
            'emptyFactTabs' => in_array($this->tab, self::SEO_TABS, true) ? $this->emptyFactTabs() : [],
        ]);
    }
}
