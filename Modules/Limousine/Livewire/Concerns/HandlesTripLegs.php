<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire\Concerns;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Money\Currencies;
use App\Erp\Money\ExchangeRateService;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoExtra;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoLocation;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Support\QuoteLineCars;
use Modules\Rental\Models\Vehicle;

/**
 * Shared trip-leg editing for the Limousine booking + quotation forms: an array
 * of legs (transfer or chauffeur), add/remove, validation, persistence and the
 * grand total. Both forms bind to `$legs` and render the `limousine::partials.legs`
 * editor.
 */
trait HandlesTripLegs
{
    /** @var list<array<string, string>> */
    public array $legs = [];

    /**
     * The car each saved trip had when this page was opened (leg id => car
     * id, '' for none), so a save writes a car only where it was changed
     * HERE: one put on from the Bookings list or the staff app while this
     * page sat open used to be put back to the car the page loaded with.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $legCarsAtLoad = [];

    /**
     * Each saved trip's extras as they stood when the page opened (trip id =>
     * fingerprint). Something added after the trip from the booking page's
     * own box reloads the page; one added from another tab means this page's
     * copy is out of date, and saving it would take the line off the bill.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $legExtrasAtLoad = [];

    /**
     * The extras on each trip, keyed like `$legs` (leg index => rows). A row
     * is `extra` (a price-list id, or `other`), `qty`, and the `name` and
     * `price` it is sold at: filled from the price list when one is picked,
     * typed by hand for "other".
     *
     * @var array<int, list<array<string, string>>>
     */
    public array $legExtras = [];

    /** @var array{0: string, 1: \Illuminate\Support\Collection<int, LimoExtra>}|null */
    private ?array $extraCatalogueCache = null;

    /**
     * @return array<string, string>
     */
    protected function emptyLeg(): array
    {
        return [
            // Blank on a new leg; carries the DB row id once saved, so an edit
            // updates that row instead of replacing it and burning its reference.
            'id' => '',
            'service_type' => LimoLeg::TYPE_TRANSFER,
            'car_id' => '',
            'from_country' => LimoLocation::DEFAULT_COUNTRY, 'from_location' => '', 'from_location_url' => '',
            'to_country' => LimoLocation::DEFAULT_COUNTRY, 'to_location' => '', 'to_location_url' => '', 'start_at' => '',
            'hours' => '', 'estimated_hours' => '', 'days' => '1', 'car_details' => '',
            'rate' => '', 'currency' => LimoLeg::DEFAULT_CURRENCY, 'quote_rate' => '', 'exchange_rate' => '',
            'rate_basis' => LimoLeg::BASIS_TRIP, 'discount' => '', 'vat' => '',
            // The price agreed with the customer; blank = worked out from the rate.
            'final_amount' => '',
            // Who brought the job and what we pay them; our cost, not the price.
            'agent_id' => '', 'agent_commission' => '',
            // How many cars this one line is for, where each line has its own
            // count (a quotation). A booking keeps one count for the whole job.
            ...($this->legsHaveOwnUnits() ? ['units' => '1'] : []),
            // Meet & greet at this trip's pick-up (a booking only).
            ...($this->legsHaveMeetGreet() ? ['meet_greet' => '', 'meet_greet_name' => '', 'meet_greet_price' => ''] : []),
        ];
    }

    /**
     * The final deal typed on a trip, or null when the box is empty. Only a
     * chauffeur trip has the box (the owner's call): a pick & drop trip is
     * priced from its rate and discount, so a deal left behind by switching a
     * chauffeur trip to pick & drop is ignored rather than silently winning.
     *
     * @param  array<string, string>  $leg
     */
    public function legFinal(array $leg): ?float
    {
        if (($leg['service_type'] ?? '') !== LimoLeg::TYPE_CHAUFFEUR) {
            return null;
        }

        $value = trim((string) ($leg['final_amount'] ?? ''));

        return $value === '' || ! is_numeric($value) ? null : round((float) $value, 3);
    }

    /**
     * One trip's money, from the live inputs: what the rate works out to
     * (`gross`), its VAT and extras, the discount in force and what the trip
     * costs (`net`). With a final deal typed, `net` IS the deal and the
     * discount is the gap the deal stands for. The live total on screen, the
     * grand total and the save all read this, so they cannot disagree.
     *
     * @return array{gross: float, vat: float, extras: float, discount: float, net: float, final: float|null}
     */
    public function legPricing(int $i): array
    {
        $leg = $this->legs[$i] ?? [];
        $basis = $leg['rate_basis'] ?? LimoLeg::BASIS_TRIP;
        $rate = (float) (($leg['rate'] ?? '') === '' ? 0 : $leg['rate']);
        // Hours and days count only where the price depends on them, exactly
        // as persistLegs() saves them.
        $chauffeur = ($leg['service_type'] ?? '') === LimoLeg::TYPE_CHAUFFEUR;
        $hours = ($chauffeur || $basis === LimoLeg::BASIS_HOUR) && ($leg['hours'] ?? '') !== '' ? (float) $leg['hours'] : null;
        $days = $chauffeur || $basis === LimoLeg::BASIS_DAY ? max(1, (int) (($leg['days'] ?? '') === '' ? 1 : $leg['days'])) : 1;
        $vat = (float) (($leg['vat'] ?? '') === '' ? 0 : $leg['vat']);
        $extras = $this->legExtrasTotal($i);
        $gross = LimoLeg::grossFor($basis, $rate, $hours, $days, $this->legUnits($i));
        $final = $this->legFinal($leg);

        if ($final !== null) {
            return [
                'gross' => $gross, 'vat' => $vat, 'extras' => $extras,
                'discount' => LimoLeg::discountForFinal($gross, $vat, $extras, $final),
                'net' => $final, 'final' => $final,
            ];
        }

        $discount = (float) (($leg['discount'] ?? '') === '' ? 0 : $leg['discount']);

        return [
            'gross' => $gross, 'vat' => $vat, 'extras' => $extras, 'discount' => $discount,
            'net' => round(LimoLeg::netFor($basis, $rate, $hours, $days, $discount, $vat, $this->legUnits($i)) + $extras, 3),
            'final' => null,
        ];
    }

    public function addLeg(): void
    {
        $this->legs[] = $this->emptyLeg();
    }

    /**
     * Livewire lifecycle hook — fires after any public property is updated.
     * `rate` is BHD everywhere downstream ({@see LimoLeg::grossFor()},
     * `grandTotal()`, `persistLegs()`, the live total in the legs partial),
     * so a leg quoted in another currency keeps that contract by having its
     * BHD-typed `rate` DERIVED here rather than typed directly. The exchange
     * rate itself is never typed by the office — it's looked up live (see
     * {@see fetchExchangeRateFor()}) — so only `currency` and `quote_rate`
     * are bound to an input and can trigger this.
     */
    public function updated(string $name): void
    {
        // Picking an extra from the price list fills its name and price;
        // "other" clears them for typing.
        if (preg_match('/^legExtras\.(\d+)\.(\d+)\.extra$/', $name, $ex)) {
            $this->fillLegExtra((int) $ex[1], (int) $ex[2]);

            return;
        }
        // A chauffeur job is hours of a car, so switching a leg to chauffeur
        // prices it per hour: left on "per trip" the hours were ignored and an
        // 8-hour job at 20 BD an hour totalled 20. Back to a transfer, a
        // per-hour price goes back to per trip. A basis chosen by hand (per
        // day) is left alone.
        if (preg_match('/^legs\.(\d+)\.service_type$/', $name, $st) && isset($this->legs[(int) $st[1]])) {
            $leg = &$this->legs[(int) $st[1]];
            $basis = $leg['rate_basis'] ?? LimoLeg::BASIS_TRIP;
            if ($leg['service_type'] === LimoLeg::TYPE_CHAUFFEUR && $basis === LimoLeg::BASIS_TRIP) {
                $leg['rate_basis'] = LimoLeg::BASIS_HOUR;
            } elseif ($leg['service_type'] === LimoLeg::TYPE_TRANSFER && $basis === LimoLeg::BASIS_HOUR) {
                $leg['rate_basis'] = LimoLeg::BASIS_TRIP;
            }
            unset($leg);

            return;
        }

        // Ticking meet & greet on a trip fills the price (5 BHD) and the name
        // (the passenger) when they are empty; both can be changed after.
        if (preg_match('/^legs\.(\d+)\.meet_greet$/', $name, $mg) && isset($this->legs[(int) $mg[1]])) {
            $i = (int) $mg[1];
            if (self::ticked($this->legs[$i]['meet_greet'] ?? '')) {
                if (trim((string) ($this->legs[$i]['meet_greet_price'] ?? '')) === '') {
                    $this->legs[$i]['meet_greet_price'] = (string) LimoBooking::MEET_GREET_PRICE;
                }
                if (trim((string) ($this->legs[$i]['meet_greet_name'] ?? '')) === '') {
                    $this->legs[$i]['meet_greet_name'] = $this->meetGreetDefaultName();
                }
            }

            return;
        }

        // Country first, then the place: a place picked from the old
        // country's list does not belong to the new one, so it is cleared.
        if (preg_match('/^legs\.(\d+)\.(from|to)_country$/', $name, $cc) && isset($this->legs[(int) $cc[1]])) {
            $this->clearPlaceOutsideCountry((int) $cc[1], $cc[2]);

            return;
        }

        if (! preg_match('/^legs\.(\d+)\.(currency|quote_rate)$/', $name, $m)) {
            return;
        }

        $i = (int) $m[1];
        if (! isset($this->legs[$i])) {
            return;
        }

        if ($m[2] === 'currency') {
            $this->switchLegCurrency($i);

            return;
        }

        $this->recomputeLegRate($i);
    }

    /**
     * After the country of one side changes: drop the place when it is a saved
     * place of another country only. Anything typed by hand is kept.
     */
    private function clearPlaceOutsideCountry(int $i, string $side): void
    {
        $place = trim($this->legs[$i][$side . '_location'] ?? '');
        if ($place === '') {
            return;
        }

        $country = LimoLocation::knownCountry($this->legs[$i][$side . '_country'] ?? null) ?? LimoLocation::DEFAULT_COUNTRY;
        $countries = LimoLocation::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($place)])
            ->pluck('country')
            ->all();

        if ($countries !== [] && ! in_array($country, $countries, true)) {
            $this->legs[$i][$side . '_location'] = '';
        }
    }

    /**
     * The "Add" button under a From/To box: save a place that is not on the
     * list yet, under the country chosen for that side, and use it on the leg.
     */
    public function addLegLocation(int $i, string $side, string $name): void
    {
        if (! isset($this->legs[$i]) || ! in_array($side, ['from', 'to'], true)) {
            return;
        }

        abort_unless($this->mayAddLocation(), 403);

        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 255) {
            return;
        }

        $country = LimoLocation::knownCountry($this->legs[$i][$side . '_country'] ?? null) ?? LimoLocation::DEFAULT_COUNTRY;

        $existing = LimoLocation::query()
            ->where('country', $country)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();

        if ($existing instanceof LimoLocation) {
            if (! $existing->active) {
                $existing->active = true;
                $existing->save();
            }
            $name = $existing->name;
        } else {
            LimoLocation::query()->create(['name' => $name, 'country' => $country]);
            app(ActivityLogger::class)->log('created', __('Location'), $name . ' (' . $country . ')');
        }

        $this->legs[$i][$side . '_country'] = $country;
        $this->legs[$i][$side . '_location'] = $name;
    }

    private function mayAddLocation(): bool
    {
        return app(AccessControl::class)->allows(Auth::user(), 'limousine.location', Permission::Create);
    }

    /**
     * "+ New person" under "Brought by": add someone who is not on the list yet
     * and put them on this trip. The same name (any case) is reused, never
     * doubled, or one person's commissions would split across two names.
     */
    public function addAgent(int $i, string $name, string $phone = ''): void
    {
        if (! isset($this->legs[$i])) {
            return;
        }

        abort_unless($this->mayAddAgent(), 403);

        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $phone = trim($phone);
        if ($name === '' || mb_strlen($name) > 120 || mb_strlen($phone) > 40) {
            return;
        }

        $agent = LimoAgent::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($agent instanceof LimoAgent) {
            if (! $agent->active) {
                $agent->active = true;
                $agent->save();
            }
        } else {
            $agent = LimoAgent::query()->create(['name' => $name, 'phone' => $phone !== '' ? $phone : null]);
            app(ActivityLogger::class)->log('created', __('Commission agent'), $name);
        }

        $this->legs[$i]['agent_id'] = (string) $agent->id;
    }

    /** Anyone who may save this booking or quotation may name who brought it. */
    private function mayAddAgent(): bool
    {
        return app(AccessControl::class)->allows(Auth::user(), $this->accessModelKey(), Permission::Write)
            || app(AccessControl::class)->allows(Auth::user(), $this->accessModelKey(), Permission::Create);
    }

    /**
     * The people offered under "Brought by": the active ones, plus anyone
     * already on a trip of this form (switched off since, but still theirs).
     *
     * @return list<array{value: int, label: string}>
     */
    private function agentOptions(): array
    {
        $selected = collect($this->legs)->pluck('agent_id')->filter()->map(static fn (mixed $x): int => (int) $x)->all();

        return LimoAgent::query()
            ->where(static function ($q) use ($selected): void {
                $q->where('active', true);
                if ($selected !== []) {
                    $q->orWhereIn('id', $selected);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'phone'])
            ->map(static fn (LimoAgent $a): array => [
                'value' => $a->id,
                'label' => $a->name . ($a->phone !== null && $a->phone !== '' ? ' · ' . $a->phone : ''),
            ])
            ->all();
    }

    /**
     * Trips on this form whose commission is already paid: shown, not editable.
     *
     * @return array<string, string>  leg id => "3-Dec-2026 by Name"
     */
    private function agentPaidLegs(): array
    {
        $ids = array_values(array_filter(array_map(static fn (array $l): int => (int) ($l['id'] ?? 0), $this->legs)));
        if ($ids === []) {
            return [];
        }

        return LimoLeg::query()->whereKey($ids)->whereNotNull('agent_paid_at')->get(['id', 'agent_paid_at', 'agent_paid_by'])
            ->mapWithKeys(static fn (LimoLeg $l): array => [(string) $l->id => trim($l->agent_paid_at?->format('j-M-Y') . ' ' . ($l->agent_paid_by !== null ? __('by :name', ['name' => $l->agent_paid_by]) : ''))])
            ->all();
    }

    /**
     * Saved place name (lower case) → its country, to work out the country of
     * a trip saved before trips had one.
     *
     * @return array<string, string>
     */
    private function placeCountries(): array
    {
        $map = [];
        foreach (LimoLocation::query()->orderBy('id')->get(['name', 'country']) as $loc) {
            $map[mb_strtolower(trim($loc->name))] ??= $loc->country ?? LimoLocation::DEFAULT_COUNTRY;
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $placeCountries
     */
    private function countryOfPlace(?string $stored, ?string $place, array $placeCountries): string
    {
        return LimoLocation::knownCountry($stored)
            ?? $placeCountries[mb_strtolower(trim((string) $place))]
            ?? LimoLocation::DEFAULT_COUNTRY;
    }

    /**
     * Flip a leg between BHD (typed straight into `rate`) and a foreign
     * currency (typed as `quote_rate`, converted at a live-looked-up rate).
     *
     * Seeds the new currency's rate box with whatever BHD figure was already
     * there rather than dropping it — the office was quoted a number, and
     * switching currency mid-entry should not throw it away, only ask for
     * the rate to convert it with.
     */
    private function switchLegCurrency(int $i): void
    {
        $currency = $this->legs[$i]['currency'] ?? LimoLeg::DEFAULT_CURRENCY;

        if ($currency === LimoLeg::DEFAULT_CURRENCY) {
            $this->legs[$i]['quote_rate'] = '';
            $this->legs[$i]['exchange_rate'] = '';

            return;
        }

        $this->legs[$i]['quote_rate'] = $this->legs[$i]['rate'] ?? '';
        $this->legs[$i]['exchange_rate'] = '';
        $this->legs[$i]['rate'] = '';
        $this->fetchExchangeRateFor($i, $currency);
    }

    /**
     * Look up today's rate for one leg and re-derive its BHD `rate` from it.
     * Left blank (not thrown) on failure — {@see legRules()} blocks the save
     * until a rate is present, and the legs partial offers a Retry button.
     */
    private function fetchExchangeRateFor(int $i, string $currency): void
    {
        $rate = app(ExchangeRateService::class)->rate($currency, LimoLeg::DEFAULT_CURRENCY);
        $this->legs[$i]['exchange_rate'] = $rate !== null ? (string) $rate : '';
        $this->applyLegRate($i);
    }

    /** Called after typing the foreign amount: use the rate already on hand, or fetch one if we don't have it yet. */
    private function recomputeLegRate(int $i): void
    {
        $currency = $this->legs[$i]['currency'] ?? LimoLeg::DEFAULT_CURRENCY;

        if ($currency === LimoLeg::DEFAULT_CURRENCY) {
            return;
        }

        if (($this->legs[$i]['exchange_rate'] ?? '') === '' && ($this->legs[$i]['quote_rate'] ?? '') !== '') {
            $this->fetchExchangeRateFor($i, $currency);

            return;
        }

        $this->applyLegRate($i);
    }

    /** Pure computation from whatever currency/quote_rate/exchange_rate are already in state — never fetches. */
    private function applyLegRate(int $i): void
    {
        $leg = &$this->legs[$i];
        $currency = $leg['currency'] ?? LimoLeg::DEFAULT_CURRENCY;

        if ($currency === LimoLeg::DEFAULT_CURRENCY) {
            return;
        }

        $quoteRate = ($leg['quote_rate'] ?? '') !== '' ? (float) $leg['quote_rate'] : null;
        $exchangeRate = ($leg['exchange_rate'] ?? '') !== '' ? (float) $leg['exchange_rate'] : null;

        $leg['rate'] = $quoteRate !== null && $exchangeRate !== null
            ? (string) LimoLeg::bhdRate($currency, $quoteRate, $exchangeRate)
            : '';
    }

    /** Retry button in the legs partial, for when the live lookup failed. */
    public function retryLegExchangeRate(int $i): void
    {
        $currency = $this->legs[$i]['currency'] ?? null;

        if ($currency === null || $currency === LimoLeg::DEFAULT_CURRENCY) {
            return;
        }

        $this->fetchExchangeRateFor($i, $currency);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function currencyOptions(): array
    {
        return collect(Currencies::all())
            ->map(fn ($c): array => ['value' => $c->code, 'label' => $c->code . ' — ' . $c->name])
            ->values()
            ->all();
    }

    public function removeLeg(int $index): void
    {
        unset($this->legs[$index]);
        $this->legs = array_values($this->legs);

        // The extras follow their trip down a place.
        $extras = [];
        foreach ($this->legExtras as $k => $rows) {
            if ($k < $index) {
                $extras[$k] = $rows;
            } elseif ($k > $index) {
                $extras[$k - 1] = $rows;
            }
        }
        $this->legExtras = $extras;
        if ($this->legs === []) {
            $this->legs = [$this->emptyLeg()];
        }
    }

    /** Seed one empty leg for a brand-new record. */
    protected function seedLegs(): void
    {
        if ($this->legs === []) {
            $this->legs = [$this->emptyLeg()];
        }
    }

    /** Load legs from a saved parent into the form array. */
    /**
     * One saved trip as the form holds it. Also what a save is compared
     * against when the trip is locked ({@see \Modules\Limousine\Support\TripLock}).
     *
     * @param  array<string, string>  $placeCountries
     * @return array<string, string>
     */
    protected function legRow(LimoLeg $l, array $placeCountries): array
    {
        return [
            'id' => (string) $l->id,
            'service_type' => $l->service_type,
            'car_id' => $l->car_id !== null ? (string) $l->car_id : '',
            // A trip saved before trips had a country takes it from the
            // saved place of that name, else Bahrain.
            'from_country' => $this->countryOfPlace($l->from_country, $l->from_location, $placeCountries),
            'from_location' => $l->from_location ?? '',
            'from_location_url' => $l->from_location_url ?? '',
            'to_country' => $this->countryOfPlace($l->to_country, $l->to_location, $placeCountries),
            'to_location' => $l->to_location ?? '',
            'to_location_url' => $l->to_location_url ?? '',
            'start_at' => $l->start_at?->format('Y-m-d\TH:i') ?? '',
            'hours' => $l->hours !== null ? (string) $l->hours : '',
            'estimated_hours' => $l->estimated_hours !== null ? (string) $l->estimated_hours : '',
            'days' => (string) $l->days,
            // A trip brought over from the old system recorded the car it was
            // booked for in `vehicle`, not `vehicle_details` — so fall back to
            // it, or editing an imported booking would ask for a car detail
            // the record has had all along.
            'car_details' => trim((string) ($l->vehicle_details ?? '')) !== '' ? (string) $l->vehicle_details : (string) ($l->vehicle ?? ''),
            'rate' => (string) $l->rate,
            'currency' => $l->currency ?? LimoLeg::DEFAULT_CURRENCY,
            'quote_rate' => $l->quote_rate !== null ? (string) $l->quote_rate : '',
            'exchange_rate' => $l->exchange_rate !== null ? (string) $l->exchange_rate : '',
            'rate_basis' => $l->rate_basis,
            'discount' => (string) $l->discount,
            'vat' => (string) $l->vat,
            'final_amount' => $l->final_amount !== null ? (string) $l->final_amount : '',
            'agent_id' => $l->agent_id !== null ? (string) $l->agent_id : '',
            'agent_commission' => $l->agent_commission !== null ? (string) $l->agent_commission : '',
            ...($this->legsHaveOwnUnits() ? ['units' => (string) max(1, (int) $l->units)] : []),
            ...($this->legsHaveMeetGreet() ? [
                'meet_greet' => (bool) $l->meet_greet ? '1' : '',
                'meet_greet_name' => (bool) $l->meet_greet ? (string) ($l->meet_greet_name ?? '') : '',
                'meet_greet_price' => (bool) $l->meet_greet && $l->meet_greet_price !== null ? (string) $l->meet_greet_price : '',
            ] : []),
        ];
    }

    /**
     * `addition` ties a line to what was added after the trip
     * ({@see \Modules\Limousine\Models\LimoTripAddition}), so a save keeps the tie.
     *
     * @return list<array{extra: string, qty: string, name: string, price: string, addition: string}>
     */
    protected function legExtrasRow(LimoLeg $l): array
    {
        return array_map(static fn (array $e): array => [
            'extra' => isset($e['extra_id']) ? (string) $e['extra_id'] : 'other',
            'qty' => (string) max(1, (int) ($e['qty'] ?? 1)),
            'name' => (string) ($e['name'] ?? ''),
            'price' => (string) ($e['price'] ?? '0'),
            'addition' => isset($e['addition_id']) ? (string) $e['addition_id'] : '',
        ], array_values(array_filter((array) ($l->extras ?? []), 'is_array')));
    }

    /** A trip's stored extras, reduced to something two moments can be compared by. */
    protected static function extrasFingerprint(LimoLeg $l): string
    {
        return md5((string) json_encode(array_values(array_filter((array) ($l->extras ?? []), 'is_array'))));
    }

    protected function loadLegs(LimoBooking|LimoQuotation $parent): void
    {
        $placeCountries = $this->placeCountries();

        $this->legs = $parent->legs->map(fn (LimoLeg $l): array => $this->legRow($l, $placeCountries))->all();

        $this->legExtras = [];
        foreach ($parent->legs->values() as $k => $l) {
            $this->legExtras[$k] = $this->legExtrasRow($l);
        }

        $this->legExtrasAtLoad = $parent->legs->mapWithKeys(static fn (LimoLeg $l): array => [
            (string) $l->id => self::extrasFingerprint($l),
        ])->all();

        $this->legCarsAtLoad = $parent->legs->mapWithKeys(static fn (LimoLeg $l): array => [
            (string) $l->id => $l->car_id !== null ? (string) $l->car_id : '',
        ])->all();

        $this->seedLegs();
    }

    /**
     * Validation rules for the legs (per-index so transfer vs chauffeur differ).
     * Strings, rule objects and closures.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function legRules(): array
    {
        $rules = ['legs' => ['required', 'array', 'min:1']];

        // A trip already done or cancelled is not asked for an estimate it
        // never had (thousands came over from the old system without one).
        $savedIds = array_values(array_filter(array_map(static fn (array $l): int => (int) ($l['id'] ?? 0), $this->legs)));
        $finished = $savedIds === [] ? [] : LimoLeg::query()->whereKey($savedIds)
            ->whereIn('status', [LimoLeg::STATUS_COMPLETED, LimoLeg::STATUS_CANCELLED])
            ->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        foreach ($this->legs as $i => $leg) {
            $rules["legs.$i.service_type"] = ['required', 'in:transfer,chauffeur'];
            // The car is assigned later, when the trip is dispatched — not when
            // the booking is taken. A quotation never needs one at all. The
            // requirement is enforced at the point it actually matters, in
            // BookingForm::start().
            $rules["legs.$i.car_id"] = ['nullable', 'integer'];
            $rules["legs.$i.from_country"] = ['required', Rule::in(LimoLocation::COUNTRIES)];
            $rules["legs.$i.from_location"] = ['required', 'string', 'max:255'];
            // Map pins are optional, but must be a real URL if given — a
            // mistyped link is worse than none for a driver at speed.
            $rules["legs.$i.from_location_url"] = ['nullable', 'url', 'max:500'];
            $rules["legs.$i.to_location_url"] = ['nullable', 'url', 'max:500'];
            $rules["legs.$i.start_at"] = ['required', 'date'];
            // How long the journey takes, in whole hours. It is a note about
            // the trip, never a multiplier: `hours` is what an hourly job is
            // priced by, and the two must not be confused. Required on a
            // transfer (the owner's call, 2026-10-21: the ETA and the car's
            // next job depend on it); a chauffeur job has no such box, and a
            // finished trip is not held up for one.
            $optional = ($leg['service_type'] ?? '') === LimoLeg::TYPE_CHAUFFEUR
                || in_array((int) ($leg['id'] ?? 0), $finished, true);
            $rules["legs.$i.estimated_hours"] = [$optional ? 'nullable' : 'required', 'integer', 'min:1', 'max:'.LimoLeg::MAX_ESTIMATED_HOURS];
            // The car itself is picked at dispatch, so on a booking this line
            // is what says which car was asked for — the office needs it on
            // every trip. A quotation prices a service, not a named car, so
            // it stays optional there (see carDetailsRequired()).
            $rules["legs.$i.car_details"] = [$this->carDetailsRequired() ? 'required' : 'nullable', 'string', 'max:255'];
            $rules["legs.$i.rate"] = ['required', 'numeric', 'min:0'];
            if ($this->legsHaveOwnUnits()) {
                $rules["legs.$i.units"] = ['required', 'integer', 'min:1', 'max:'.QuoteLineCars::MAX_CARS];
                // The ceiling is for the quotation, not the leg: two legs of
                // thirty are sixty trips on the booking.
                if ($this->legOverCarCeiling($i)) {
                    $tooMany = $this->carCeilingMessage();
                    $rules["legs.$i.units"][] = static function (string $attribute, mixed $value, \Closure $fail) use ($tooMany): void {
                        $fail($tooMany);
                    };
                }
                // Several cars and no word on which: the paper would offer
                // "30" of nothing, and every one of their trips would reach
                // the booking with the question still to answer.
                if ($this->legNeedsCarNamed($i)) {
                    $rules["legs.$i.car_details"] = ['required', 'string', 'max:255'];
                }
            }
            $rules["legs.$i.currency"] = ['required', 'string', Rule::in(array_keys(Currencies::all()))];
            // Only asked for once a currency other than BHD is picked — BHD
            // needs no conversion, so a rate typed straight into `rate` is
            // already the figure everything downstream reads. `exchange_rate`
            // is never typed by the office (it's looked up live), so its
            // `required` here isn't "you forgot a field" — it's "the live
            // lookup hasn't produced a rate yet" (see messages() below).
            $foreign = ($leg['currency'] ?? LimoLeg::DEFAULT_CURRENCY) !== LimoLeg::DEFAULT_CURRENCY;
            $rules["legs.$i.quote_rate"] = [$foreign ? 'required' : 'nullable', 'numeric', 'min:0'];
            $rules["legs.$i.exchange_rate"] = [$foreign ? 'required' : 'nullable', 'numeric', 'min:0.000001'];
            $rules["legs.$i.rate_basis"] = ['required', 'in:trip,hour,day'];
            $rules["legs.$i.discount"] = ['nullable', 'numeric', 'min:0'];
            $rules["legs.$i.vat"] = ['nullable', 'numeric', 'min:0'];
            // A deal can bring the price down to the VAT and extras, never
            // below (that would need a discount bigger than the trip), and
            // never above what the rate works out to: charging more is a
            // higher rate, not a negative discount on the customer's paper.
            // Chauffeur trips only; a pick & drop trip has no box, so a value
            // left over from a switch must not block the save.
            if ($this->legsHaveMeetGreet()) {
                $met = self::ticked($leg['meet_greet'] ?? '');
                $rules["legs.$i.meet_greet"] = ['nullable'];
                $rules["legs.$i.meet_greet_name"] = [$met ? 'required' : 'nullable', 'string', 'max:255'];
                $rules["legs.$i.meet_greet_price"] = [$met ? 'required' : 'nullable', 'numeric', 'min:0', 'max:10000'];
            }
            $rules["legs.$i.final_amount"] = ($leg['service_type'] ?? '') !== LimoLeg::TYPE_CHAUFFEUR ? ['nullable'] : ['nullable', 'numeric', 'min:0', function (string $attribute, mixed $value, \Closure $fail) use ($i): void {
                if (! is_numeric($value)) {
                    return;
                }
                $p = $this->legPricing($i);
                $ceiling = round($p['gross'] + $p['vat'] + $p['extras'], 3);
                $floor = round($p['vat'] + $p['extras'], 3);
                if ((float) $value > $ceiling + 0.0005) {
                    $fail(__('The final deal cannot be more than the price worked out from the rate (:amount). To charge more, raise the rate.', ['amount' => \App\Erp\Views\ValueFormat::money($ceiling)]));
                } elseif ((float) $value < $floor - 0.0005) {
                    $fail(__('The final deal cannot be less than the VAT and extras on this trip (:amount).', ['amount' => \App\Erp\Views\ValueFormat::money($floor)]));
                }
            }];

            // A commission is owed to somebody: an amount with no name could
            // never be paid or added up.
            $rules["legs.$i.agent_id"] = ['nullable', 'integer', Rule::exists('limo_agents', 'id')];
            $rules["legs.$i.agent_commission"] = ['nullable', 'numeric', 'min:0', 'max:100000', function (string $attribute, mixed $value, \Closure $fail) use ($leg): void {
                if (is_numeric($value) && (float) $value > 0 && trim((string) ($leg['agent_id'] ?? '')) === '') {
                    $fail(__('Choose who brought this job, or clear the commission.'));
                }
            }];

            foreach ($this->legExtras[$i] ?? [] as $j => $extra) {
                $other = ($extra['extra'] ?? '') === 'other';
                $rules["legExtras.$i.$j.extra"] = ['required', Rule::in([...$this->extraCatalogue()->keys()->map(static fn (int $id): string => (string) $id)->all(), 'other'])];
                $rules["legExtras.$i.$j.qty"] = ['required', 'integer', 'min:1', 'max:99'];
                $rules["legExtras.$i.$j.name"] = [$other ? 'required' : 'nullable', 'string', 'max:100'];
                $rules["legExtras.$i.$j.price"] = ['required', 'numeric', 'min:0', 'max:100000'];
            }

            $chauffeur = ($leg['service_type'] ?? '') === LimoLeg::TYPE_CHAUFFEUR;
            $basis = $leg['rate_basis'] ?? LimoLeg::BASIS_TRIP;

            if ($chauffeur) {
                $rules["legs.$i.hours"] = ['required', 'numeric', 'min:0.5'];
                $rules["legs.$i.days"] = ['required', 'integer', 'min:1'];
            } else {
                $rules["legs.$i.to_country"] = ['required', Rule::in(LimoLocation::COUNTRIES)];
                $rules["legs.$i.to_location"] = ['required', 'string', 'max:255'];

                // Asked for only where the price actually depends on it, so a
                // per-hour trip cannot be saved with no hours and a total of
                // nothing — the failure it used to make silently.
                if ($basis === LimoLeg::BASIS_HOUR) {
                    $rules["legs.$i.hours"] = ['required', 'numeric', 'min:0.5'];
                } elseif ($basis === LimoLeg::BASIS_DAY) {
                    $rules["legs.$i.days"] = ['required', 'integer', 'min:1'];
                }
            }
        }

        return $rules;
    }

    /**
     * `legs.*.exchange_rate` is never a visible input (see {@see legRules()}),
     * so Laravel's default "The legs.0.exchange rate field is required."
     * would point at a field the office never sees. This is shown next to
     * the Retry button in the legs partial instead.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        $lookupFailed = __('Could not fetch today\'s exchange rate. Check your connection and try again.');

        return [
            'legs.*.car_details.required' => __('Say which car was asked for.'),
            'legs.*.units.required' => __('Say how many cars: 1 or more.'),
            'legs.*.units.integer' => __('Say how many cars: 1 or more.'),
            'legs.*.units.min' => __('Say how many cars: 1 or more.'),
            'legs.*.units.max' => $this->carCeilingMessage(),
            'legs.*.estimated_hours.required' => __('Choose roughly how long the trip takes.'),
            'legs.*.exchange_rate.required' => $lookupFailed,
            'legs.*.exchange_rate.numeric' => $lookupFailed,
            'legs.*.exchange_rate.min' => $lookupFailed,
            'legExtras.*.*.extra.required' => __('Pick an extra, or remove the line.'),
            'legExtras.*.*.name.required' => __('Say what the extra is.'),
            'legExtras.*.*.price.required' => __('Give the extra a price.'),
        ];
    }

    /**
     * A line for several cars has to say which car, unless one was picked
     * from the fleet (its name answers). One car may still go unnamed.
     */
    public function legNeedsCarNamed(int $i): bool
    {
        return $this->legUnits($i) > 1 && trim((string) ($this->legs[$i]['car_id'] ?? '')) === '';
    }

    /**
     * Whether each trip carries its own number of cars. A quotation does: one
     * line can be "30 Mercedes Vito" instead of thirty lines. A booking keeps
     * one count for the whole job (its Units box), so its trips carry none.
     */
    protected function legsHaveOwnUnits(): bool
    {
        return false;
    }

    /**
     * Whether each trip has a Meet & greet box. A booking does (the welcome
     * paper is for the trip where someone is met); a quotation does not.
     */
    protected function legsHaveMeetGreet(): bool
    {
        return false;
    }

    /** The name a trip's meet & greet starts with when ticked. */
    protected function meetGreetDefaultName(): string
    {
        return '';
    }

    /** A checkbox value from the browser (true, '1', 'on') as yes or no. */
    protected static function ticked(mixed $value): bool
    {
        return $value === true || $value === 1 || in_array($value, ['1', 'true', 'on'], true);
    }

    /**
     * Meet & greet on every trip ticked, added up: what the booking is charged
     * for it, and the names to meet.
     *
     * @return array{ticked: bool, price: float, names: list<string>}
     */
    protected function meetGreetTotals(): array
    {
        $price = 0.0;
        $names = [];
        $ticked = false;
        if (! $this->legsHaveMeetGreet()) {
            return ['ticked' => false, 'price' => 0.0, 'names' => []];
        }
        foreach ($this->legs as $leg) {
            if (! self::ticked($leg['meet_greet'] ?? '')) {
                continue;
            }
            $ticked = true;
            $typed = trim((string) ($leg['meet_greet_price'] ?? ''));
            $price += is_numeric($typed) ? max(0.0, (float) $typed) : 0.0;
            $name = trim((string) ($leg['meet_greet_name'] ?? ''));
            if ($name !== '' && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return ['ticked' => $ticked, 'price' => round($price, 3), 'names' => $names];
    }

    /**
     * How many cars trip `$i` is sold for (two cars for the same trip = 2); its
     * price is multiplied by it. The trip's own count where trips have one
     * ({@see legsHaveOwnUnits()}), otherwise one. The booking form answers
     * with its Units box for every trip.
     *
     * A count still being typed (empty, zero) prices as one car: the box is
     * live, and the save refuses anything that is not 1 or more.
     */
    public function legUnits(?int $i = null): int
    {
        if ($i === null || ! $this->legsHaveOwnUnits()) {
            return 1;
        }

        return max(1, min(QuoteLineCars::MAX_CARS, (int) ($this->legs[$i]['units'] ?? 1)));
    }

    /** The cars on every leg together: how many trips the booking will have. */
    public function carsOnAllLines(): int
    {
        return array_sum(array_map(fn (int|string $i): int => $this->legUnits((int) $i), array_keys($this->legs)));
    }

    /**
     * Whether leg `$i` asks for more cars than one quotation may have, on its
     * own or together with the other legs. Said on the legs that are for
     * several cars; a leg for one car is never the one to change. The form
     * says so as it is typed, and the save refuses it.
     */
    public function legOverCarCeiling(int $i): bool
    {
        if (! $this->legsHaveOwnUnits()) {
            return false;
        }
        $typed = (int) ($this->legs[$i]['units'] ?? 1);

        return $typed > QuoteLineCars::MAX_CARS
            || ($typed > 1 && $this->carsOnAllLines() > QuoteLineCars::MAX_CARS);
    }

    public function carCeilingMessage(): string
    {
        return __('One quotation can be for :max cars at most on all its legs together, because each car becomes its own trip on the booking. Make a second quotation for the rest.', ['max' => QuoteLineCars::MAX_CARS]);
    }

    /**
     * Charges on the whole job rather than on a trip (meet & greet on a
     * booking). None unless the host form adds some.
     */
    public function jobCharges(): float
    {
        return 0.0;
    }

    /** Grand total = sum of leg nets (plus job charges), recomputed from the live inputs. */
    public function grandTotal(): float
    {
        $sum = $this->legs === [] ? 0.0 : $this->jobCharges();
        foreach (array_keys($this->legs) as $i) {
            $sum += $this->legPricing($i)['net'];
        }

        return round($sum, 3);
    }

    /**
     * A leg's start date, or null when it is not a date yet.
     *
     * The date box updates live, so the server re-renders on every keystroke
     * holding whatever the browser has at that instant — a year still standing
     * at `0000`, a pasted string, digits in another numeral set. `Carbon::parse`
     * throws on those, and a throw during render is a 500 on a form somebody is
     * halfway through filling. A half-typed date is an ordinary state of a form,
     * not an error: it reads as "no date yet" and the schedule waits for it.
     *
     * @param  array<string, string>  $leg
     */
    public function legStart(array $leg): ?Carbon
    {
        $value = trim($leg['start_at'] ?? '');

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /** Replace the parent's legs from the form array and recalc its total. */
    /**
     * Write the on-screen legs back to the parent, UPDATING rows that already
     * exist rather than replacing them.
     *
     * This used to `delete()` every leg and recreate the lot. That was harmless
     * while a leg was just a line of pricing, but a leg now owns a reference the
     * office quotes over the phone and a status it is dispatched by — recreating
     * it would issue a new number and reset its progress on every save. So each
     * on-screen leg carries its row id, existing rows are updated in place, and
     * only legs actually removed from the form are deleted.
     *
     * The ids arrive from the browser, so they are checked against the parent's
     * own legs: an id belonging to somebody else's booking is treated as new
     * rather than hijacked.
     */
    protected function persistLegs(LimoBooking|LimoQuotation $parent): void
    {
        $existing = $parent->legs()->get()->keyBy('id');
        $keptIds = [];

        // Snapshot the car label so a leg still shows its car if the fleet changes.
        $carIds = collect($this->legs)->pluck('car_id')->filter()->map(fn ($x): int => (int) $x)->all();
        $carLabels = Vehicle::query()->whereIn('id', $carIds)->get()
            ->mapWithKeys(fn (Vehicle $v): array => [$v->id => $v->displayName()]);

        foreach ($this->legs as $i => $leg) {
            $chauffeur = ($leg['service_type'] ?? '') === LimoLeg::TYPE_CHAUFFEUR;
            $basis = $leg['rate_basis'] ?? LimoLeg::BASIS_TRIP;
            $currency = $leg['currency'] ?? LimoLeg::DEFAULT_CURRENCY;
            $quoteRate = ($leg['quote_rate'] ?? '') !== '' ? (float) $leg['quote_rate'] : null;
            $exchangeRate = ($leg['exchange_rate'] ?? '') !== '' ? (float) $leg['exchange_rate'] : null;
            // The saved BHD rate is always DERIVED here from currency + quote
            // rate + exchange rate, never trusted from whatever the browser
            // last computed client-side — the same reasoning every other
            // money figure in this method is recomputed server-side for.
            $rate = $currency === LimoLeg::DEFAULT_CURRENCY
                ? (float) ($leg['rate'] === '' ? '0' : $leg['rate'])
                : LimoLeg::bhdRate($currency, $quoteRate ?? 0.0, $exchangeRate);
            // A quantity counts wherever the PRICE depends on it — a chauffeur
            // leg always, any other leg when its rate is per hour or per day.
            // Reading these off the service type alone left an hourly transfer
            // multiplying by nothing, so it saved at 0.00 however big the rate.
            $wantsHours = $chauffeur || $basis === LimoLeg::BASIS_HOUR;
            $wantsDays = $chauffeur || $basis === LimoLeg::BASIS_DAY;

            $hours = $wantsHours && ($leg['hours'] ?? '') !== '' ? (float) $leg['hours'] : null;
            $days = $wantsDays ? max(1, (int) (($leg['days'] ?? '') === '' ? '1' : $leg['days'])) : 1;
            // A chauffeur job is already measured in hours a day, so the
            // estimate belongs to a point-to-point trip only — and is clamped
            // to the range the box offers, whatever the browser sends.
            $estimated = ! $chauffeur && ($leg['estimated_hours'] ?? '') !== ''
                ? min(LimoLeg::MAX_ESTIMATED_HOURS, max(1, (int) $leg['estimated_hours']))
                : null;
            $discount = (float) ($leg['discount'] === '' ? '0' : $leg['discount']);
            $vat = (float) ($leg['vat'] === '' ? '0' : $leg['vat']);
            $carId = ($leg['car_id'] ?? '') !== '' ? (int) $leg['car_id'] : null;
            $extras = $this->legExtrasForSave($i);
            $extrasTotal = LimoLeg::extrasTotalFor($extras);
            $units = $this->legUnits($i);
            $gross = LimoLeg::grossFor($basis, $rate, $hours, $days, $units);
            // A final deal stands in for the discount, so the invoice and the
            // quotation still add up to the agreed price on their own.
            $final = $this->legFinal($leg);
            if ($final !== null) {
                $discount = LimoLeg::discountForFinal($gross, $vat, $extrasTotal, $final);
            }

            $attributes = [
                'sequence' => $i,
                'service_type' => $leg['service_type'] ?? LimoLeg::TYPE_TRANSFER,
                'from_country' => LimoLocation::knownCountry($leg['from_country'] ?? null) ?? LimoLocation::DEFAULT_COUNTRY,
                'from_location' => $this->blankToNull($leg['from_location'] ?? ''),
                'from_location_url' => $this->blankToNull($leg['from_location_url'] ?? ''),
                'to_country' => $chauffeur ? null : (LimoLocation::knownCountry($leg['to_country'] ?? null) ?? LimoLocation::DEFAULT_COUNTRY),
                'to_location' => $chauffeur ? null : $this->blankToNull($leg['to_location'] ?? ''),
                'to_location_url' => $chauffeur ? null : $this->blankToNull($leg['to_location_url'] ?? ''),
                'start_at' => ($leg['start_at'] ?? '') !== '' ? Carbon::parse($leg['start_at']) : null,
                'hours' => $hours,
                'estimated_hours' => $estimated,
                'days' => $days,
                'units' => $units,
                'vehicle_details' => $this->blankToNull($leg['car_details'] ?? ''),
                'rate' => $rate,
                'currency' => $currency,
                'quote_rate' => $currency === LimoLeg::DEFAULT_CURRENCY ? null : $quoteRate,
                'exchange_rate' => $currency === LimoLeg::DEFAULT_CURRENCY ? null : $exchangeRate,
                'rate_basis' => $basis,
                'discount' => $discount,
                'vat' => $vat,
                'line_total' => $gross,
                'extras' => $extras === [] ? null : $extras,
                'extras_total' => $extrasTotal,
                // Extras are sold on top of the trip, after its discount and VAT.
                // With a deal the trip costs exactly the deal.
                'net_amount' => $final ?? round(LimoLeg::netFor($basis, $rate, $hours, $days, $discount, $vat, $units) + $extrasTotal, 3),
                'final_amount' => $final,
            ];

            if ($this->legsHaveMeetGreet() && $this->legsHoldMeetGreet()) {
                $met = self::ticked($leg['meet_greet'] ?? '');
                $attributes['meet_greet'] = $met;
                $attributes['meet_greet_name'] = $met ? $this->blankToNull((string) ($leg['meet_greet_name'] ?? '')) : null;
                $attributes['meet_greet_price'] = $met && is_numeric($leg['meet_greet_price'] ?? null) ? round(max(0.0, (float) $leg['meet_greet_price']), 3) : null;
            }

            // The car is only carried through the form where the form actually
            // offers one (quotations). On a booking it is assigned from the
            // queue, so leaving it out here keeps this from wiping it — and on
            // a saved trip it is written only when it was changed on this page.
            $id = (int) ($leg['id'] ?? 0);
            $loadedCar = $id > 0 ? ($this->legCarsAtLoad[(string) $id] ?? null) : null;
            $changedHere = $loadedCar === null || (string) ($leg['car_id'] ?? '') !== $loadedCar;
            if ($carId !== null && $changedHere) {
                $attributes['car_id'] = $carId;
                $attributes['vehicle'] = $carLabels[$carId] ?? null;
            }

            $row = $id > 0 ? $existing->get($id) : null;

            // Who brought the job. Once their commission is paid the figure is
            // history: the form cannot rewrite what was handed over.
            if (! ($row instanceof LimoLeg && $row->agent_paid_at !== null)) {
                $agentId = ($leg['agent_id'] ?? '') !== '' ? (int) $leg['agent_id'] : null;
                $commission = trim((string) ($leg['agent_commission'] ?? ''));
                $attributes['agent_id'] = $agentId;
                $attributes['agent_commission'] = $agentId !== null && is_numeric($commission) ? round((float) $commission, 3) : null;
            }

            if ($row instanceof LimoLeg) {
                $row->fill($attributes)->save();
                $this->legExtrasAtLoad[(string) $row->id] = self::extrasFingerprint($row);
                $keptIds[] = $row->id;
                $this->legCarsAtLoad[(string) $row->id] = (string) ($leg['car_id'] ?? '');

                continue;
            }

            $created = $parent->legs()->create($attributes + [
                // A booking's legs are dispatched, so they start in the queue.
                // Quotation legs are not, and stay status-less.
                'status' => $parent instanceof LimoBooking ? LimoLeg::STATUS_QUEUE : null,
            ]);
            $keptIds[] = $created->id;

            // The form now holds this trip, so saving again updates it
            // instead of adding the same trip a second time.
            $this->legs[$i]['id'] = (string) $created->id;
            $this->legCarsAtLoad[(string) $created->id] = (string) ($leg['car_id'] ?? '');
        }

        // Only legs genuinely taken off the form are removed.
        $parent->legs()->whereNotIn('id', $keptIds === [] ? [0] : $keptIds)->delete();

        $parent->recalcTotal();
        $parent->save();

        // A bulk delete fires no model events: the bill's service date has to
        // be re-read for the trips that are left.
        \Modules\Limousine\Support\InvoiceServiceDates::syncForParent($parent->getMorphClass(), (int) $parent->id);
    }

    /** "+ Add extra" under a trip. */
    public function addLegExtra(int $i): void
    {
        if (! isset($this->legs[$i])) {
            return;
        }

        $this->legExtras[$i] ??= [];
        $this->legExtras[$i][] = ['extra' => '', 'qty' => '1', 'name' => '', 'price' => ''];
    }

    public function removeLegExtra(int $i, int $j): void
    {
        if (! isset($this->legExtras[$i][$j])) {
            return;
        }

        unset($this->legExtras[$i][$j]);
        $this->legExtras[$i] = array_values($this->legExtras[$i]);
    }

    /** The − / + buttons beside an extra: change its count, 1 to 99. */
    public function stepLegExtra(int $i, int $j, int $delta): void
    {
        if (! isset($this->legExtras[$i][$j])) {
            return;
        }

        $qty = (int) ($this->legExtras[$i][$j]['qty'] ?? 1) + ($delta >= 0 ? 1 : -1);
        $this->legExtras[$i][$j]['qty'] = (string) max(1, min(99, $qty));
    }

    private function fillLegExtra(int $i, int $j): void
    {
        if (! isset($this->legExtras[$i][$j])) {
            return;
        }

        $choice = $this->legExtras[$i][$j]['extra'] ?? '';
        $extra = ctype_digit($choice) ? $this->extraCatalogue()->get((int) $choice) : null;

        $this->legExtras[$i][$j]['name'] = $extra?->billName() ?? '';
        $this->legExtras[$i][$j]['price'] = $extra !== null ? (string) $extra->price : '';
    }

    /**
     * The extras of one trip as they are saved: price-list id (null for
     * "other"), name, price and count. Rows with nothing picked are dropped.
     *
     * @return list<array{extra_id: int|null, name: string, price: float, qty: int, addition_id?: int}>
     */
    private function legExtrasForSave(int $i): array
    {
        $rows = [];
        foreach ($this->legExtras[$i] ?? [] as $row) {
            $choice = (string) ($row['extra'] ?? '');
            if ($choice === '') {
                continue;
            }

            $extra = ctype_digit($choice) ? $this->extraCatalogue()->get((int) $choice) : null;
            $name = trim((string) ($row['name'] ?? ''));
            $price = (string) ($row['price'] ?? '');

            $line = [
                'extra_id' => $extra?->id,
                'name' => $name !== '' ? mb_substr($name, 0, 100) : ($extra?->billName() ?? ''),
                'price' => round($price !== '' ? (float) $price : (float) ($extra->price ?? 0), 3),
                'qty' => max(1, min(99, (int) ($row['qty'] ?? 1))),
            ];
            if (ctype_digit((string) ($row['addition'] ?? ''))) {
                $line['addition_id'] = (int) $row['addition'];
            }
            $rows[] = $line;
        }

        return $rows;
    }

    /** What the extras of one trip come to, from the live inputs. */
    public function legExtrasTotal(int $i): float
    {
        return LimoLeg::extrasTotalFor($this->legExtrasForSave($i));
    }

    /**
     * The price list: active extras, plus any a trip on this page already has
     * (so a retired extra still shows on the trip it was sold with).
     *
     * @return \Illuminate\Support\Collection<int, LimoExtra>
     */
    private function extraCatalogue(): \Illuminate\Support\Collection
    {
        $picked = [];
        foreach ($this->legExtras as $rows) {
            foreach ($rows as $row) {
                if (ctype_digit((string) ($row['extra'] ?? ''))) {
                    $picked[] = (int) $row['extra'];
                }
            }
        }

        sort($picked);
        $key = implode(',', array_unique($picked));

        // Read once per request (rules, totals and the view all ask).
        if ($this->extraCatalogueCache === null || $this->extraCatalogueCache[0] !== $key) {
            $this->extraCatalogueCache = [$key, LimoExtra::query()
                ->where(static fn ($q) => $q->where('active', true)->orWhereIn('id', $picked === [] ? [0] : $picked))
                ->orderBy('sequence')
                ->orderBy('id')
                ->get()
                ->keyBy('id')];
        }

        return $this->extraCatalogueCache[1];
    }

    /** The trips table has the meet & greet columns (the upload runs code before it migrates). */
    protected function legsHoldMeetGreet(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasColumn((new LimoLeg())->getTable(), 'meet_greet');
    }

    private function blankToNull(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /** Whether each leg must say which car was asked for. */
    protected function carDetailsRequired(): bool
    {
        return false;
    }

    /**
     * Shared view data for the legs editor.
     *
     * @return array<string, mixed>
     */
    protected function legViewData(): array
    {
        return [
            'carDetailsRequired' => $this->carDetailsRequired(),
            'ownUnits' => $this->legsHaveOwnUnits(),
            'meetGreet' => $this->legsHaveMeetGreet(),
            'serviceTypes' => LimoLeg::serviceTypeOptions(),
            'rateBasisOptions' => LimoLeg::rateBasisOptions(),
            'carOptions' => $this->carOptions(),
            'locationsByCountry' => $this->locationSuggestions(),
            'countryOptions' => LimoLocation::countryOptions(),
            'canAddLocation' => $this->mayAddLocation(),
            'agentOptions' => $this->agentOptions(),
            'canAddAgent' => $this->mayAddAgent(),
            'agentPaid' => $this->agentPaidLegs(),
            'grandTotal' => $this->grandTotal(),
            'currencyOptions' => $this->currencyOptions(),
            'extraOptions' => $this->extraCatalogue()
                ->map(static fn (LimoExtra $e): array => [
                    'value' => (string) $e->id,
                    'label' => $e->name . ' - ' . rtrim(rtrim(number_format($e->price, 3, '.', ''), '0'), '.') . ' BHD'
                        . ($e->price_editable ? ' (' . __('price can be changed') . ')' : ''),
                ])
                ->values()
                ->all(),
            // Extras whose price the office types per trip (Hala Bahrain).
            'editableExtraIds' => $this->extraCatalogue()
                ->filter(static fn (LimoExtra $e): bool => $e->price_editable)
                ->keys()
                ->map(static fn (int $id): string => (string) $id)
                ->values()
                ->all(),
        ];    }

    /**
     * The places offered in a From/To box, per country (the box lists the
     * country chosen beside it): the selected customer's own repeat places
     * first — their trips are usually to the same handful of places — then
     * the company-wide saved list. Both host forms declare
     * `public ?int $customer_id`.
     *
     * @return array<string, list<string>>
     */
    private function locationSuggestions(): array
    {
        /** @var int|null $customerId */
        $customerId = $this->customer_id ?? null;
        $customer = $customerId !== null ? LimoCustomer::query()->find($customerId) : null;

        $placeCountries = $this->placeCountries();
        $byCountry = [];

        foreach ($customer?->recentPlaces() ?? [] as $place) {
            $byCountry[$this->countryOfPlace($place['country'], $place['name'], $placeCountries)][] = $place['name'];
        }

        foreach (LimoLocation::query()->where('active', true)->orderBy('name')->get(['name', 'country']) as $loc) {
            $byCountry[LimoLocation::knownCountry($loc->country) ?? LimoLocation::DEFAULT_COUNTRY][] = $loc->name;
        }

        return array_map(
            static fn (array $names): array => array_values(array_unique($names)),
            $byCountry,
        );
    }

    /**
     * Cars the limo desk can pick: cars that are available in Rent A Car (active
     * and not rented / reserved / in maintenance) — owned and outside alike —
     * plus any car already chosen on a leg (so editing never loses the selection).
     *
     * @return list<array{value: int, label: string}>
     */
    private function carOptions(): array
    {
        // "Available in Rent A Car" = active and not rented / reserved / in
        // maintenance. Papers aren't required here (many fleet cars have no
        // expiry dates entered), so the list isn't emptied by that.
        $availableIds = Vehicle::query()
            ->where('active', true)
            ->where('status', Vehicle::STATUS_AVAILABLE)
            ->pluck('id')
            ->all();

        $selectedIds = collect($this->legs)->pluck('car_id')->filter()->map(fn ($x): int => (int) $x)->all();
        $ids = array_values(array_unique([...$availableIds, ...$selectedIds]));

        if ($ids === []) {
            return [];
        }

        return Vehicle::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get(['id', 'name', 'plate_no', 'color', 'is_outside'])
            ->map(fn (Vehicle $v): array => [
                'value' => $v->id,
                'label' => $v->displayName() . ($v->is_outside ? ' · ' . __('Outside') : ''),
            ])
            ->all();
    }
}
