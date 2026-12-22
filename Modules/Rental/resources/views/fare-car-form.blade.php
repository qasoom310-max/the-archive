{{--
    One Rent Car Fares card, in tabs. Everything here (except Sources and the
    linked fleet cars, which are staff-only) is what the website will show.
--}}
@php
    use App\Erp\Views\ValueFormat;
    $tabs = [
        'car' => __('Car & specs'),
        'pictures' => __('Pictures'),
        'prices' => __('Prices'),
        'km' => __('Km & insurance'),
        'extras' => __('Extras'),
        'rules' => __('Rules'),
        'seo' => __('SEO'),
        'geo' => __('GEO (AI answers)'),
        'sources' => __('Sources'),
        'fleet' => __('Our cars'),
    ];
    $label = 'block text-xs font-medium text-chrome-600 mb-1';
    $counter = function (string $text, int $max): array {
        $n = mb_strlen(trim($text));
        return [$n, $n === 0 ? 'text-chrome-400' : ($n > $max ? 'text-red-600' : 'text-emerald-700')];
    };
@endphp
<div class="mx-auto max-w-5xl p-4 sm:p-6">
    <x-form-breadcrumb :parent="__('Rent Car Fares')" :parent-url="url('/app/rental/fare_car')" :current="$car?->name_en ?? __('New car')" />

    @if ($flash !== '')
        <p class="mb-3 rounded-xl bg-emerald-50 px-4 py-2 text-sm text-emerald-800 ring-1 ring-emerald-200" role="status">{{ $flash }}</p>
    @endif
    @if ($error !== '')
        <p class="mb-3 rounded-xl bg-red-50 px-4 py-2 text-sm text-red-800 ring-1 ring-red-200" role="alert">{{ $error }}</p>
    @endif
    @if ($errors->any())
        <p class="mb-3 rounded-xl bg-red-50 px-4 py-2 text-sm text-red-800 ring-1 ring-red-200" role="alert">{{ __('Some fields need fixing. Check the tabs marked in red.') }}</p>
    @endif

    <nav class="mb-4 flex flex-wrap gap-1 border-b border-chrome-200" aria-label="{{ __('Sections') }}">
        @foreach ($seesSources ? $tabs : array_diff_key($tabs, ['sources' => true, 'fleet' => true]) as $key => $title)
            @php
                $tabFields = [
                    'car' => ['name_en', 'name_ar', 'category', 'year', 'seats', 'doors', 'bags', 'transmission', 'fuel', 'sourcing', 'sort'],
                    'prices' => ['rate_1d', 'rate_3d', 'rate_7d', 'rate_14d', 'monthly_amount', 'deposit'],
                    'km' => ['km_per_day', 'extra_km_fee', 'insurance_included_en', 'insurance_included_ar', 'excess_amount'],
                    'extras' => ['extras.*'],
                    'rules' => ['min_driver_age'],
                    'seo' => ['slug', 'replaces_old_url', 'seo_title_en', 'seo_title_ar', 'seo_description_en', 'seo_description_ar', 'focus_keyword', 'long_description_en', 'long_description_ar', 'image_alt_en', 'image_alt_ar'],
                    'geo' => ['summary_en', 'summary_ar', 'areas', 'faq.*'],
                    'sources' => ['sources.*'],
                ][$key] ?? [];
                $hasError = collect($tabFields)->contains(fn ($f) => $errors->has($f));
            @endphp
            <button type="button" wire:click="setTab('{{ $key }}')" aria-current="{{ $tab === $key ? 'page' : 'false' }}"
                    class="-mb-px rounded-t-lg px-3 py-2 text-xs font-medium transition {{ $tab === $key ? 'border border-b-white border-chrome-200 bg-white text-chrome-900' : 'text-chrome-600 hover:text-chrome-900' }} {{ $hasError ? 'text-red-600' : '' }}">
                {{ $title }}@if ($hasError) <span aria-hidden="true">•</span>@endif
            </button>
        @endforeach
    </nav>

    {{--
        SEO by the office's Marketing Manager: ask, then approve or discard his draft.
        On a NEW card too (owner, 2026-12-22): the button saves the card first.
    --}}
    @if (in_array($tab, \Modules\Rental\Livewire\FareCarForm::SEO_TABS, true))
        @php
            $seoStatus = $car?->seo_status ?? 'none';
            $draft = is_array($car?->seo_draft) ? $car->seo_draft : [];
            $draftLabels = [
                'slug' => __('Website address'),
                'seo_title_en' => __('Google title') . ' (' . __('English') . ')', 'seo_title_ar' => __('Google title') . ' (' . __('Arabic') . ')',
                'seo_description_en' => __('Google description') . ' (' . __('English') . ')', 'seo_description_ar' => __('Google description') . ' (' . __('Arabic') . ')',
                'focus_keyword' => __('Main search keyword'),
                'long_description_en' => __('Car page text (English)'), 'long_description_ar' => __('Car page text (Arabic)'),
                'image_alt_en' => __('Picture text for Google (English)'), 'image_alt_ar' => __('Picture text for Google (Arabic)'),
                'summary_en' => __('Short summary (English, 2–3 sentences)'), 'summary_ar' => __('Short summary (Arabic, 2–3 sentences)'),
                'faq' => __('Questions and answers'), 'areas_served' => __('Areas served (one per line)'),
            ];
            $show = function (mixed $value): string {
                if (is_array($value)) {
                    return collect($value)->map(fn ($row) => is_array($row)
                        ? trim(($row['q_en'] ?? '') . ' — ' . ($row['a_en'] ?? '') . ' / ' . ($row['q_ar'] ?? '') . ' — ' . ($row['a_ar'] ?? ''), ' —/')
                        : (string) $row)->implode("\n");
                }

                return (string) ($value ?? '');
            };
        @endphp
        <section class="mb-4 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/[0.06]" aria-labelledby="seo-by-marketing" data-seo-by-marketing>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="seo-by-marketing" class="text-sm font-semibold text-chrome-800">{{ __('SEO by the Marketing Manager') }}</h2>
                <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $seoStatus === 'draft' ? 'bg-amber-50 text-amber-800' : ($seoStatus === 'approved' ? 'bg-emerald-50 text-emerald-800' : ($seoStatus === 'requested' ? 'bg-sky-50 text-sky-800' : 'bg-chrome-50 text-chrome-600')) }}">{{ __($seoLabels[$seoStatus] ?? $seoStatus) }}</span>
            </div>
            <p class="mt-1 text-xs text-chrome-500">{{ __('The office\'s Marketing Manager writes every box on the SEO and GEO tabs, from what is entered on this card and his SEO plan. His draft waits here; nothing changes until you approve it.') }}</p>
            @if ($seoStatus === 'requested' && $car?->seo_requested_at)
                @php $seoLate = $car->seo_requested_at->lt(now()->subHour()); @endphp
                <p class="mt-1 text-xs {{ $seoLate ? 'font-medium text-amber-700' : 'text-sky-800' }}" data-seo-waiting @if ($seoLate) data-seo-late @endif>{{ __('Asked :time.', ['time' => $car->seo_requested_at->diffForHumans()]) }}
                    @if ($seoLate) {{ __('No draft after an hour. Press Ask again. If it still does not come, tell the owner: the office may not be answering.') }}
                    @elseif ($officeRings) {{ __('He usually answers within a few minutes. The bell at the top tells you when the draft is ready, so you can carry on working.') }}
                    @else {{ __('He usually answers within half an hour. The bell at the top tells you when the draft is ready, so you can carry on working.') }}
                    @endif</p>
                @if ($ringUrl !== null)
                    {{-- Tells the office "someone just asked", once, so the draft does not wait for the office's timer. The call carries nothing; if it fails, the timer finds the request. --}}
                    <span class="hidden" wire:key="seo-ring-{{ $car->id }}-{{ $car->seo_requested_at->timestamp }}" data-seo-ring="{{ $ringUrl }}" x-data
                          x-init="(() => { const k = 'seoRing:{{ $car->id }}:{{ $car->seo_requested_at->timestamp }}'; try { if (sessionStorage.getItem(k)) { return; } sessionStorage.setItem(k, '1'); } catch (e) {} const u = $el.dataset.seoRing; try { if (navigator.sendBeacon) { navigator.sendBeacon(u); } else { fetch(u, { method: 'POST', mode: 'no-cors', keepalive: true }).catch(() => {}); } } catch (e) {} })()"></span>
                @endif
            @endif

            @if ($seoStatus === 'draft' && $draft !== [])
                <div class="mt-3 space-y-2">
                    @foreach ($draft as $field => $value)
                        <div class="grid gap-2 rounded-lg bg-chrome-50 p-2 text-xs sm:grid-cols-[12rem_1fr_1fr]">
                            <span class="font-medium text-chrome-700">{{ $draftLabels[$field] ?? $field }}</span>
                            <span class="whitespace-pre-line text-chrome-500" @if (str_ends_with($field, '_ar')) dir="rtl" @endif><span class="block text-[11px] uppercase text-chrome-400">{{ __('Now') }}</span>{{ $show($car->{$field}) ?: '—' }}</span>
                            <span class="whitespace-pre-line text-chrome-900" @if (str_ends_with($field, '_ar')) dir="rtl" @endif><span class="block text-[11px] uppercase text-amber-700">{{ __('Draft') }}</span>{{ $show($value) }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($mayEdit)
                <div class="mt-3 flex flex-wrap gap-2">
                    @if ($seoStatus === 'draft')
                        <button type="button" wire:click="approveSeoDraft" wire:confirm="{{ __('Put this draft into the SEO and GEO fields?') }}" class="rounded-lg bg-primary-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-700">{{ __('Approve the draft') }}</button>
                        <button type="button" wire:click="discardSeoDraft" class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 hover:bg-chrome-50">{{ __('Discard the draft') }}</button>
                    @elseif ($seoStatus === 'requested')
                        <button type="button" wire:click="askForSeo" wire:loading.attr="disabled" wire:target="askForSeo" data-ask-again class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 hover:bg-chrome-50 disabled:opacity-60">{{ __('Ask again') }}</button>
                    @else
                        <button type="button" wire:click="askForSeo" wire:loading.attr="disabled" wire:target="askForSeo" data-generate-with-manager class="rounded-lg bg-primary-400 px-3 py-1.5 text-xs font-semibold text-chrome-900 hover:bg-primary-500 disabled:opacity-60">{{ __('Generate with Marketing Manager') }}</button>
                    @endif
                </div>
                @if ($seoStatus !== 'draft')
                    <p class="mt-2 text-xs text-chrome-500" data-generate-hint>{{ __('Pressing it saves this card first, so he writes from what you see here. He only uses what is on the card and never makes anything up.') }}
                        @if ($emptyFactTabs !== [])
                            <span class="font-medium text-amber-700" data-empty-fact-tabs>{{ __('Still empty: :tabs. Fill them first for a better text.', ['tabs' => collect($emptyFactTabs)->map(fn (string $name): string => __($name))->implode(' · ')]) }}</span>
                        @endif
                    </p>
                @endif
            @endif
        </section>
    @endif

    <form wire:submit="save" class="space-y-4">
        <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/[0.06] sm:p-6">
        {{-- Someone who may only look sees every field greyed out. --}}
        <fieldset class="contents" @disabled(! $mayEdit)>

            {{-- Car & specs --}}
            @if ($tab === 'car')
                <div class="grid gap-4 sm:grid-cols-2">
                    <div><label class="{{ $label }}" for="name_en">{{ __('Name (English)') }} *</label><input id="name_en" wire:model="name_en" class="o-input" placeholder="Toyota Camry 2024">@error('name_en')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                    <div><label class="{{ $label }}" for="name_ar">{{ __('Name (Arabic)') }}</label><input id="name_ar" wire:model="name_ar" class="o-input" dir="rtl"></div>
                    <div><label class="{{ $label }}" for="category">{{ __('Category') }}</label>
                        <select id="category" wire:model="category" class="o-input">@foreach ($categories as $v => $l)<option value="{{ $v }}">{{ __($l) }}</option>@endforeach</select></div>
                    <div><label class="{{ $label }}" for="year">{{ __('Year') }}</label><input id="year" wire:model="year" type="number" class="o-input">@error('year')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                    <div class="grid grid-cols-3 gap-2">
                        <div><label class="{{ $label }}" for="seats">{{ __('Seats') }}</label><input id="seats" wire:model="seats" type="number" class="o-input"></div>
                        <div><label class="{{ $label }}" for="doors">{{ __('Doors') }}</label><input id="doors" wire:model="doors" type="number" class="o-input"></div>
                        <div><label class="{{ $label }}" for="bags">{{ __('Bags') }}</label><input id="bags" wire:model="bags" type="number" class="o-input"></div>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div><label class="{{ $label }}" for="transmission">{{ __('Gear') }}</label>
                            <select id="transmission" wire:model="transmission" class="o-input"><option value="automatic">{{ __('Automatic') }}</option><option value="manual">{{ __('Manual') }}</option></select></div>
                        <div><label class="{{ $label }}" for="fuel">{{ __('Fuel') }}</label>
                            <select id="fuel" wire:model="fuel" class="o-input"><option value="petrol">{{ __('Petrol') }}</option><option value="hybrid">{{ __('Hybrid') }}</option><option value="electric">{{ __('Electric') }}</option><option value="diesel">{{ __('Diesel') }}</option></select></div>
                    </div>
                    <div><label class="{{ $label }}" for="sourcing">{{ __('Where the car comes from') }}</label>
                        <select id="sourcing" wire:model="sourcing" class="o-input">
                            <option value="owned">{{ __('Our own cars') }}</option>
                            <option value="on_request">{{ __('On request (rented in from a supplier)') }}</option>
                        </select></div>
                    <div><label class="{{ $label }}" for="sort">{{ __('Order on the website') }}</label><input id="sort" wire:model="sort" type="number" class="o-input"></div>
                    <label class="flex items-center gap-2 text-sm text-chrome-700"><input type="checkbox" wire:model="or_similar" class="rounded border-chrome-300 text-primary-600"> {{ __('Show "or similar"') }}</label>
                    <label class="flex items-center gap-2 text-sm font-medium text-chrome-800"><input type="checkbox" wire:model="active" class="rounded border-chrome-300 text-primary-600"> {{ __('Active (shown on the website)') }}</label>
                </div>
            @endif

            {{-- Pictures --}}
            @if ($tab === 'pictures')
                @if ($car === null)
                    <p class="text-sm text-chrome-600">{{ __('Save the car first, then add its pictures.') }}</p>
                @else
                    <p class="mb-3 text-sm text-chrome-600">{{ __('One main picture and up to :n more. Every picture is cut to the same shape (4:3) and saved in the sizes the website uses, so all cars look the same.', ['n' => \Modules\Rental\Models\FareCar::MAX_GALLERY]) }}</p>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        @foreach ($car->images as $image)
                            <figure wire:key="img-{{ $image->id }}" class="overflow-hidden rounded-xl ring-1 {{ $image->is_main ? 'ring-2 ring-primary-400' : 'ring-chrome-200' }}">
                                <img src="{{ $image->urls()['medium'] }}" alt="{{ $image_alt_en }}" class="aspect-[4/3] w-full object-cover" loading="lazy">
                                <figcaption class="flex items-center justify-between gap-2 px-2 py-1.5 text-xs">
                                    @if ($image->is_main)
                                        <span class="font-semibold text-primary-700">{{ __('Main picture') }}</span>
                                    @elseif ($mayEdit)
                                        <button type="button" wire:click="makeMainImage({{ $image->id }})" class="text-chrome-700 hover:underline">{{ __('Make main') }}</button>
                                    @endif
                                    @if ($mayEdit)
                                        <button type="button" wire:click="removeImage({{ $image->id }})" wire:confirm="{{ __('Remove this picture?') }}" class="text-red-600 hover:underline">{{ __('Remove') }}</button>
                                    @endif
                                </figcaption>
                            </figure>
                        @endforeach
                    </div>
                    @if ($mayEdit && $car->images->count() < \Modules\Rental\Models\FareCar::MAX_GALLERY + 1)
                        <label class="mt-4 block">
                            <span class="{{ $label }}">{{ __('Add pictures (JPG, PNG or WebP)') }}</span>
                            <input type="file" wire:model="photos" multiple accept="image/jpeg,image/png,image/webp" class="text-sm">
                        </label>
                        <div wire:loading wire:target="photos" class="mt-2 text-xs text-chrome-500">{{ __('Uploading…') }}</div>
                        @error('photos.*')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    @endif
                @endif
            @endif

            {{-- Prices --}}
            @if ($tab === 'prices')
                <p class="mb-3 text-sm text-chrome-600">{{ __('Prices are per day, before VAT. A rental uses the price of the longest tier it reaches (4 days uses the 3-day price). The month is one amount. A switched-off tier is skipped.') }}</p>
                <div class="space-y-2">
                    @foreach (['rate_1d' => __('1 day and more'), 'rate_3d' => __('3 days and more'), 'rate_7d' => __('7 days and more'), 'rate_14d' => __('14 days and more'), 'monthly_amount' => __('Month (one amount)')] as $rate => $title)
                        <div class="grid grid-cols-[auto_1fr_10rem] items-center gap-3 rounded-lg px-2 py-1.5 {{ $this->{$rate . '_enabled'} ? 'bg-emerald-50/50' : '' }}">
                            <input type="checkbox" wire:model.live="{{ $rate }}_enabled" class="rounded border-chrome-300 text-primary-600" aria-label="{{ __('Switch on') }} {{ $title }}">
                            <span class="text-sm text-chrome-800">{{ $title }}</span>
                            <div><input wire:model="{{ $rate }}" type="number" step="0.001" min="0" class="o-input text-end" placeholder="0.000" aria-label="{{ $title }}" @disabled(! $this->{$rate . '_enabled'})>
                                @error($rate)<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                        </div>
                    @endforeach
                    <div class="grid grid-cols-[auto_1fr_10rem] items-center gap-3 px-2 py-1.5">
                        <span class="w-4"></span>
                        <span class="text-sm text-chrome-800">{{ __('Deposit (refundable, no VAT)') }}</span>
                        <input wire:model="deposit" type="number" step="0.001" min="0" class="o-input text-end" placeholder="0.000" aria-label="{{ __('Deposit (refundable, no VAT)') }}">
                    </div>
                </div>
            @endif

            {{-- Km & insurance --}}
            @if ($tab === 'km')
                <div class="grid gap-4 sm:grid-cols-2">
                    <div><label class="{{ $label }}" for="km_per_day">{{ __('Free km per day (empty = unlimited)') }}</label><input id="km_per_day" wire:model="km_per_day" type="number" class="o-input"></div>
                    <div><label class="{{ $label }}" for="extra_km_fee">{{ __('Price per extra km') }}</label><input id="extra_km_fee" wire:model="extra_km_fee" type="number" step="0.001" class="o-input"></div>
                    <div><label class="{{ $label }}" for="insurance_included_en">{{ __('Insurance included (English)') }}</label><textarea id="insurance_included_en" wire:model="insurance_included_en" rows="3" class="o-input"></textarea></div>
                    <div><label class="{{ $label }}" for="insurance_included_ar">{{ __('Insurance included (Arabic)') }}</label><textarea id="insurance_included_ar" wire:model="insurance_included_ar" rows="3" class="o-input" dir="rtl"></textarea></div>
                    <div><label class="{{ $label }}" for="excess_amount">{{ __('Excess (what the customer pays in an accident)') }}</label><input id="excess_amount" wire:model="excess_amount" type="number" step="0.001" class="o-input"></div>
                </div>
            @endif

            {{-- Extras --}}
            @if ($tab === 'extras')
                <p class="mb-3 text-sm text-chrome-600">{{ __('The shared list of extras, offered with every car. Untick one this car does not offer. Where the extra allows it, type this car\'s own price; leave it empty for the shared price.') }}</p>
                <div class="space-y-2">
                    @forelse ($sharedExtras as $extra)
                        <div wire:key="extra-{{ $extra->id }}" class="grid items-center gap-2 rounded-lg p-2 sm:grid-cols-[auto_1fr_auto_10rem] {{ ($extras[$extra->id]['on'] ?? true) ? 'bg-emerald-50/50' : 'bg-chrome-50' }}">
                            <input type="checkbox" wire:model.live="extras.{{ $extra->id }}.on" class="rounded border-chrome-300 text-primary-600" aria-label="{{ __('Offer :name with this car', ['name' => $extra->name_en]) }}">
                            <span class="text-sm text-chrome-800">{{ $extra->name_en }}@if ($extra->name_ar) <span class="text-chrome-500" dir="rtl">· {{ $extra->name_ar }}</span>@endif
                                @unless ($extra->active)<span class="ms-1 rounded-full bg-chrome-200 px-1.5 text-[10px] text-chrome-600">{{ __('Not active') }}</span>@endunless</span>
                            <span class="text-xs text-chrome-500">{{ \App\Erp\Views\ValueFormat::money($extra->price) }} {{ $extra->per === 'day' ? __('per day') : __('once per booking') }}</span>
                            @if ($extra->price_per_car)
                                <div>
                                    <input wire:model="extras.{{ $extra->id }}.price" type="number" step="0.001" min="0" class="o-input text-end" placeholder="{{ __('This car\'s price') }}" aria-label="{{ __('This car\'s price') }}" @disabled(! ($extras[$extra->id]['on'] ?? true))>
                                    @error('extras.' . $extra->id . '.price')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                                </div>
                            @else
                                <span class="text-end text-xs text-chrome-400">{{ __('Shared price') }}</span>
                            @endif
                        </div>
                    @empty
                        <p class="text-sm text-chrome-500">{{ __('No extras yet.') }}</p>
                    @endforelse
                </div>
                <a href="{{ url('/app/rental/extra') }}" wire:navigate class="mt-3 inline-block rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 hover:bg-chrome-50">{{ __('Edit the list of extras') }}</a>
            @endif

            {{-- Rules --}}
            @if ($tab === 'rules')
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="flex items-center gap-2 text-sm text-chrome-800"><input type="checkbox" wire:model="saudi_allowed" class="rounded border-chrome-300 text-primary-600"> {{ __('May be driven to Saudi Arabia') }}</label>
                    <div><label class="{{ $label }}" for="min_driver_age">{{ __('Minimum driver age') }}</label><input id="min_driver_age" wire:model="min_driver_age" type="number" class="o-input">@error('min_driver_age')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                </div>
            @endif

            {{-- SEO --}}
            @if ($tab === 'seo')
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label class="{{ $label }}" for="slug">{{ __('Website address') }}</label>
                        <div class="flex items-center gap-1 text-sm text-chrome-500"><span>/rent/</span><input id="slug" wire:model="slug" class="o-input" placeholder="{{ __('made from the name when empty') }}" @disabled($slugLocked)><span>/</span></div>
                        @if ($slugLocked)<p class="mt-1 text-xs text-chrome-500">{{ __('Fixed: the car has been on the website, and changing its address would lose its Google ranking.') }}</p>@endif
                        @error('slug')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-2"><label class="{{ $label }}" for="replaces_old_url">{{ __('Replaces old page (old website address that should lead here)') }}</label><input id="replaces_old_url" wire:model="replaces_old_url" class="o-input" placeholder="/rent/toyota-crown/"></div>
                    @foreach (['en' => __('English'), 'ar' => __('Arabic')] as $lang => $langName)
                        @php [$tn, $tc] = $counter($this->{'seo_title_' . $lang}, \Modules\Rental\Models\FareCar::SEO_TITLE_MAX); [$dn, $dc] = $counter($this->{'seo_description_' . $lang}, \Modules\Rental\Models\FareCar::SEO_DESCRIPTION_MAX); @endphp
                        <div>
                            <label class="{{ $label }}" for="seo_title_{{ $lang }}">{{ __('Google title') }} ({{ $langName }})</label>
                            <input id="seo_title_{{ $lang }}" wire:model.live.debounce.400ms="seo_title_{{ $lang }}" class="o-input" @if ($lang === 'ar') dir="rtl" @endif>
                            <p class="mt-1 text-xs {{ $tc }}">{{ __(':n of about :max characters', ['n' => $tn, 'max' => \Modules\Rental\Models\FareCar::SEO_TITLE_MAX]) }}@if ($tn === 0) · {{ __('missing') }}@elseif ($tn > \Modules\Rental\Models\FareCar::SEO_TITLE_MAX) · {{ __('too long: Google will cut it') }}@endif</p>
                        </div>
                        <div>
                            <label class="{{ $label }}" for="seo_description_{{ $lang }}">{{ __('Google description') }} ({{ $langName }})</label>
                            <textarea id="seo_description_{{ $lang }}" wire:model.live.debounce.400ms="seo_description_{{ $lang }}" rows="2" class="o-input" @if ($lang === 'ar') dir="rtl" @endif></textarea>
                            <p class="mt-1 text-xs {{ $dc }}">{{ __(':n of about :max characters', ['n' => $dn, 'max' => \Modules\Rental\Models\FareCar::SEO_DESCRIPTION_MAX]) }}@if ($dn === 0) · {{ __('missing') }}@elseif ($dn > \Modules\Rental\Models\FareCar::SEO_DESCRIPTION_MAX) · {{ __('too long: Google will cut it') }}@endif</p>
                        </div>
                    @endforeach
                    <div class="sm:col-span-2"><label class="{{ $label }}" for="focus_keyword">{{ __('Main search keyword') }}</label><input id="focus_keyword" wire:model="focus_keyword" class="o-input" placeholder="{{ __('e.g. rent Toyota Camry Bahrain') }}"></div>
                    <div><label class="{{ $label }}" for="long_description_en">{{ __('Car page text (English)') }}</label><textarea id="long_description_en" wire:model="long_description_en" rows="6" class="o-input"></textarea></div>
                    <div><label class="{{ $label }}" for="long_description_ar">{{ __('Car page text (Arabic)') }}</label><textarea id="long_description_ar" wire:model="long_description_ar" rows="6" class="o-input" dir="rtl"></textarea></div>
                    <div><label class="{{ $label }}" for="image_alt_en">{{ __('Picture text for Google (English)') }}</label><input id="image_alt_en" wire:model="image_alt_en" class="o-input"></div>
                    <div><label class="{{ $label }}" for="image_alt_ar">{{ __('Picture text for Google (Arabic)') }}</label><input id="image_alt_ar" wire:model="image_alt_ar" class="o-input" dir="rtl"></div>
                </div>
            @endif

            {{-- GEO --}}
            @if ($tab === 'geo')
                <p class="mb-3 text-sm text-chrome-600">{{ __('Clear facts that AI tools (ChatGPT, Google AI answers) can quote when someone asks about renting a car in Bahrain.') }}</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div><label class="{{ $label }}" for="summary_en">{{ __('Short summary (English, 2–3 sentences)') }}</label><textarea id="summary_en" wire:model="summary_en" rows="3" class="o-input"></textarea></div>
                    <div><label class="{{ $label }}" for="summary_ar">{{ __('Short summary (Arabic, 2–3 sentences)') }}</label><textarea id="summary_ar" wire:model="summary_ar" rows="3" class="o-input" dir="rtl"></textarea></div>
                    <div class="sm:col-span-2"><label class="{{ $label }}" for="areas">{{ __('Areas served (one per line)') }}</label><textarea id="areas" wire:model="areas" rows="3" class="o-input" placeholder="Bahrain International Airport&#10;Juffair&#10;Manama"></textarea></div>
                </div>
                <h3 class="mb-2 mt-5 text-sm font-semibold text-chrome-800">{{ __('Questions and answers') }}</h3>
                <div class="space-y-3">
                    @foreach ($faq as $i => $row)
                        <div wire:key="faq-{{ $i }}" class="grid gap-2 rounded-lg bg-chrome-50 p-3 sm:grid-cols-2">
                            <input wire:model="faq.{{ $i }}.q_en" class="o-input" placeholder="{{ __('Question (English)') }}" aria-label="{{ __('Question (English)') }}">
                            <input wire:model="faq.{{ $i }}.q_ar" class="o-input" dir="rtl" placeholder="{{ __('Question (Arabic)') }}" aria-label="{{ __('Question (Arabic)') }}">
                            <textarea wire:model="faq.{{ $i }}.a_en" rows="2" class="o-input" placeholder="{{ __('Answer (English)') }}" aria-label="{{ __('Answer (English)') }}"></textarea>
                            <textarea wire:model="faq.{{ $i }}.a_ar" rows="2" class="o-input" dir="rtl" placeholder="{{ __('Answer (Arabic)') }}" aria-label="{{ __('Answer (Arabic)') }}"></textarea>
                            <button type="button" wire:click="removeFaq({{ $i }})" class="justify-self-start text-xs text-red-600 hover:underline">{{ __('Remove') }}</button>
                        </div>
                    @endforeach
                </div>
                <button type="button" wire:click="addFaq" class="mt-3 rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 hover:bg-chrome-50">+ {{ __('Add a question') }}</button>
            @endif

            {{-- Sources (staff only) --}}
            @if ($tab === 'sources')
                <p class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200">{{ __('Staff only. Suppliers and their prices are never shown on the website.') }}</p>
                <div class="space-y-2">
                    @foreach ($sources as $i => $source)
                        @php
                            $supplier = $suppliers->firstWhere('id', (int) $source['supplier_id']);
                            $their = is_numeric($source['their_price_per_day']) ? (float) $source['their_price_per_day'] : null;
                            $profit = ($oneDay !== null && $their !== null) ? round($oneDay - $their, 3) : null;
                        @endphp
                        <div wire:key="source-{{ $i }}" class="grid gap-2 rounded-lg bg-chrome-50 p-2 sm:grid-cols-[1fr_8rem_9rem_1fr_auto]">
                            <select wire:model.live="sources.{{ $i }}.supplier_id" class="o-input" aria-label="{{ __('Supplier') }}">
                                <option value="">{{ __('Choose a supplier') }}</option>
                                @foreach ($suppliers as $s)<option value="{{ $s->id }}">{{ $s->company }}</option>@endforeach
                            </select>
                            <input wire:model.live.debounce.400ms="sources.{{ $i }}.their_price_per_day" type="number" step="0.001" class="o-input text-end" placeholder="{{ __('Their price/day') }}" aria-label="{{ __('Their price per day') }}">
                            <input wire:model="sources.{{ $i }}.last_used_on" type="date" class="o-input" aria-label="{{ __('Last used') }}">
                            <input wire:model="sources.{{ $i }}.notes" class="o-input" placeholder="{{ __('Notes') }}" aria-label="{{ __('Notes') }}">
                            <button type="button" wire:click="removeSource({{ $i }})" class="text-xs text-red-600 hover:underline">{{ __('Remove') }}</button>
                            <div class="flex flex-wrap items-center gap-3 text-xs sm:col-span-5">
                                @if ($supplier)
                                    <span class="text-chrome-700">{{ $supplier->contact_person ?: '—' }} · {{ $supplier->phone ?: '—' }}</span>
                                    @if ($supplier->whatsappUrl())<a href="{{ $supplier->whatsappUrl() }}" target="_blank" rel="noopener" class="font-medium text-emerald-700 hover:underline">{{ __('WhatsApp') }}</a>@endif
                                @endif
                                @if ($profit !== null)
                                    <span class="ms-auto font-semibold {{ $profit >= 0 ? 'text-emerald-700' : 'text-red-600' }}">{{ __('Profit per day: :amount', ['amount' => ValueFormat::money($profit)]) }}</span>
                                @endif
                            </div>
                            @error('sources.' . $i . '.*')<p class="text-xs text-red-600 sm:col-span-5">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <button type="button" wire:click="addSource" class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 hover:bg-chrome-50">+ {{ __('Add a source') }}</button>
                    <a href="{{ url('/app/rental/supplier/new') }}" wire:navigate class="text-xs text-chrome-600 hover:underline">{{ __('New supplier') }}</a>
                </div>
            @endif

            {{-- Our own fleet cars behind the card (owned only) --}}
            @if ($tab === 'fleet')
                <p class="mb-3 text-sm text-chrome-600">{{ __('The company\'s own cars of this model. Outside (rented-in) cars are never listed here.') }}</p>
                <div class="grid gap-1 sm:grid-cols-2">
                    @forelse ($ownedVehicles as $vehicle)
                        <label wire:key="veh-{{ $vehicle->id }}" class="flex items-center gap-2 rounded-lg px-2 py-1 text-sm hover:bg-chrome-50">
                            <input type="checkbox" wire:model="vehicleIds" value="{{ $vehicle->id }}" class="rounded border-chrome-300 text-primary-600"> {{ $vehicle->displayName() }}
                        </label>
                    @empty
                        <p class="text-sm text-chrome-500">{{ __('No own cars in the fleet.') }}</p>
                    @endforelse
                </div>
            @endif
        </fieldset>
        </div>

        @if ($mayEdit)
            <div class="flex items-center justify-end gap-3">
                <a href="{{ url('/app/rental/fare_car') }}" wire:navigate class="text-sm text-chrome-600 hover:text-chrome-900">{{ __('Back to the list') }}</a>
                <button type="submit" class="o-btn-primary" wire:loading.attr="disabled" wire:target="save">{{ __('Save') }}</button>
            </div>
        @endif
    </form>

    {{-- Price check: what a customer would pay, from the SAVED card. Open to anyone who may look. --}}
    @if ($tab === 'prices' && $car !== null)
        <section class="mt-4 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/[0.06] sm:p-6" aria-labelledby="price-check-h">
            <h2 id="price-check-h" class="text-sm font-semibold text-chrome-800">{{ __('Price check') }}</h2>
            <p class="mt-1 text-xs text-chrome-500">{{ __('What a customer would pay, worked out from the saved prices. Save your changes first.') }}</p>
            <form wire:submit="priceCheck" class="mt-3 grid gap-3 sm:grid-cols-2">
                <label class="text-xs text-chrome-600">{{ __('Pick-up') }}
                    <input wire:model="checkPickup" type="datetime-local" class="o-input mt-1" required></label>
                <label class="text-xs text-chrome-600">{{ __('Return') }}
                    <input wire:model="checkReturn" type="datetime-local" class="o-input mt-1" required></label>
                <label class="text-xs text-chrome-600">{{ __('Delivery to') }}
                    <select wire:model="checkDropOff" class="o-input mt-1">
                        <option value="">{{ __('No delivery') }}</option>
                        @foreach ($checkPlaces as $place)<option value="{{ $place->id }}">{{ app()->getLocale() === 'ar' && $place->name_ar ? $place->name_ar : $place->name_en }}</option>@endforeach
                    </select></label>
                <label class="text-xs text-chrome-600">{{ __('Collection from') }}
                    <select wire:model="checkCollection" class="o-input mt-1">
                        <option value="">{{ __('No collection') }}</option>
                        @foreach ($checkPlaces as $place)<option value="{{ $place->id }}">{{ app()->getLocale() === 'ar' && $place->name_ar ? $place->name_ar : $place->name_en }}</option>@endforeach
                    </select></label>
                @if ($checkOffered !== [])
                    <fieldset class="sm:col-span-2">
                        <legend class="text-xs text-chrome-600">{{ __('Extras') }}</legend>
                        <div class="mt-1 flex flex-wrap gap-3">
                            @foreach ($checkOffered as $o)
                                <label class="flex items-center gap-1.5 text-sm text-chrome-800"><input type="checkbox" wire:model="checkExtras.{{ $o['extra']->id }}" class="rounded border-chrome-300 text-primary-600">
                                    {{ app()->getLocale() === 'ar' && $o['extra']->name_ar ? $o['extra']->name_ar : $o['extra']->name_en }}</label>
                            @endforeach
                        </div>
                    </fieldset>
                @endif
                <div class="sm:col-span-2"><button type="submit" class="o-btn-ghost" wire:loading.attr="disabled" wire:target="priceCheck">{{ __('Work out the price') }}</button></div>
            </form>

            @if ($checkError !== '')
                <p class="mt-3 text-sm text-red-600" role="alert">{{ $checkError }}</p>
            @endif
            @if ($checkResult !== null)
                @php($loc = app()->getLocale() === 'ar' ? 'ar' : 'en')
                <dl class="mt-4 space-y-1.5 text-sm" aria-live="polite">
                    @foreach ($checkResult['lines'] as $line)
                        <div class="flex justify-between gap-3"><dt class="text-chrome-600">{{ $line['label'][$loc] }}@unless ($line['kind'] === 'rental' && $checkResult['capped_to'] !== null) · {{ rtrim(rtrim(number_format($line['qty'], 3), '0'), '.') }} × {{ ValueFormat::money($line['unit']) }}@endunless</dt><dd class="text-chrome-800">{{ ValueFormat::money($line['amount']) }}</dd></div>
                    @endforeach
                    <div class="flex justify-between gap-3 border-t border-chrome-100 pt-2"><dt class="text-chrome-600">{{ __('Before VAT') }}</dt><dd>{{ ValueFormat::money($checkResult['subtotal']) }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-chrome-600">{{ __('VAT :rate%', ['rate' => rtrim(rtrim(number_format($checkResult['vat_rate'], 1), '0'), '.')]) }}</dt><dd>{{ ValueFormat::money($checkResult['vat_amount']) }}</dd></div>
                    <div class="flex justify-between gap-3 font-semibold"><dt>{{ __('Total') }} · {{ trans_choice(':count day|:count days', $checkResult['days'], ['count' => $checkResult['days']]) }}</dt><dd>{{ ValueFormat::money($checkResult['total']) }}</dd></div>
                    <div class="flex justify-between gap-3 text-xs text-chrome-500"><dt>{{ __('Deposit (refundable, no VAT)') }}</dt><dd>{{ ValueFormat::money($checkResult['deposit']) }}</dd></div>
                </dl>
            @endif
        </section>
    @endif
</div>
