{{--
    Rent Car Fares — the cars the website sells, run from the ERP only.
    One row per card: picture, name, category, from-price, sourcing and the
    Active switch that decides whether the website shows it.
--}}
@php use App\Erp\Views\ValueFormat; @endphp
<div class="mx-auto max-w-7xl p-4 sm:p-6">

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-lg font-bold text-chrome-900">{{ __('Rent Car Fares') }}</h1>
            <p class="text-sm text-chrome-500">{{ __('The cars the website sells. Change them here only; the website shows what is active.') }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ url('/app/rental/delivery_place') }}" wire:navigate
               class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 transition hover:bg-chrome-50">{{ __('Delivery places') }}</a>
            <a href="{{ url('/app/rental/extra') }}" wire:navigate
               class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 transition hover:bg-chrome-50">{{ __('Extras') }}</a>
            @if ($seesSources)
            <a href="{{ url('/app/rental/supplier') }}" wire:navigate
               class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 transition hover:bg-chrome-50">{{ __('Car suppliers') }}</a>
            @endif
            @if ($mayCreate)
                <a href="{{ url('/app/settings/rent-car-catalogue') }}" wire:navigate
                   class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 transition hover:bg-chrome-50">{{ __('Website settings') }}</a>
                <a href="{{ url('/app/rental/fare_car/new') }}" wire:navigate class="o-btn-primary">{{ __('New car') }}</a>
            @endif
        </div>
    </div>

    @if ($flash !== '')
        <p class="mb-3 rounded-xl bg-emerald-50 px-4 py-2 text-sm text-emerald-800 ring-1 ring-emerald-200" role="status">{{ $flash }}</p>
    @endif

    <div class="mb-3 flex flex-wrap items-center gap-2">
        @foreach (['' => __('All'), 'active' => __('Active'), 'inactive' => __('Not active')] as $value => $label)
            <button type="button" wire:click="$set('status', '{{ $value }}')"
                    class="rounded-lg px-3 py-1.5 text-xs font-medium transition {{ $status === $value ? 'bg-primary-400 text-chrome-900' : 'border border-chrome-200 text-chrome-700 hover:bg-chrome-50' }}">{{ $label }}</button>
        @endforeach
        <span class="mx-1 h-5 w-px bg-chrome-200"></span>
        <select wire:model.live="category" class="o-input w-auto text-sm" aria-label="{{ __('Category') }}">
            <option value="">{{ __('All categories') }}</option>
            @foreach ($categories as $value => $label)
                <option value="{{ $value }}">{{ __($label) }}</option>
            @endforeach
        </select>
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search cars…') }}"
               class="o-input ms-auto w-full max-w-xs text-sm" aria-label="{{ __('Search cars…') }}">
    </div>

    <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
        <table class="w-full min-w-[44rem] divide-y divide-chrome-100 text-sm">
            <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-700">
                <tr>
                    <th class="px-3 py-2 text-start">{{ __('Car') }}</th>
                    <th class="whitespace-nowrap px-3 py-2 text-start">{{ __('Category') }}</th>
                    <th class="whitespace-nowrap px-3 py-2 text-end">{{ __('From (per day)') }}</th>
                    <th class="whitespace-nowrap px-3 py-2 text-start">{{ __('Source') }}</th>
                    <th class="whitespace-nowrap px-3 py-2 text-start">{{ __('Website') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-chrome-100">
                @forelse ($cars as $car)
                    @php $image = $car->mainImage(); $from = $car->fromPricePerDay(); @endphp
                    <tr wire:key="fare-car-{{ $car->id }}" class="hover:bg-chrome-50/60">
                        <td class="px-3 py-2">
                            <a href="{{ url('/app/rental/fare_car/' . $car->id) }}" wire:navigate class="flex items-center gap-3">
                                @if ($image)
                                    <img src="{{ $image->urls()['small'] }}" alt="" class="h-12 w-16 shrink-0 rounded-md object-cover ring-1 ring-chrome-200" loading="lazy">
                                @else
                                    <span class="flex h-12 w-16 shrink-0 items-center justify-center rounded-md bg-chrome-100 text-[10px] text-chrome-500">{{ __('No picture') }}</span>
                                @endif
                                <span>
                                    <span class="block font-medium text-chrome-900">{{ $car->name_en }}@if ($car->or_similar) <span class="text-xs font-normal text-chrome-500">{{ __('or similar') }}</span>@endif</span>
                                    @if ($car->name_ar)<span class="block text-xs text-chrome-500" dir="rtl">{{ $car->name_ar }}</span>@endif
                                    <span class="block text-xs text-chrome-400">/rent/{{ $car->slug }}/</span>
                                    @if (in_array($car->seo_status ?? 'none', ['requested', 'draft'], true))
                                        <span class="mt-0.5 inline-block rounded-full px-2 py-0.5 text-[11px] font-medium {{ $car->seo_status === 'draft' ? 'bg-amber-50 text-amber-800' : 'bg-sky-50 text-sky-800' }}">{{ __(\Modules\Rental\Services\FareSeoDrafts::statusLabels()[$car->seo_status]) }}@if ($car->seo_status === 'requested' && $car->seo_requested_at) · {{ $car->seo_requested_at->diffForHumans() }}@endif</span>
                                    @endif
                                </span>
                            </a>
                        </td>
                        <td class="whitespace-nowrap px-3 py-2 text-chrome-700">{{ __($categories[$car->category] ?? $car->category) }}</td>
                        {{-- A month-only card has no per-day "from" price: its monthly amount shows instead. --}}
                        <td class="whitespace-nowrap px-3 py-2 text-end font-medium text-chrome-800">@if ($from !== null){{ ValueFormat::money($from) }}@elseif ($car->monthlyAmount() !== null){{ __(':amount / month', ['amount' => ValueFormat::money($car->monthlyAmount())]) }}@else—@endif</td>
                        <td class="whitespace-nowrap px-3 py-2 text-xs">
                            @if ($car->sourcing === \Modules\Rental\Models\FareCar::SOURCING_ON_REQUEST)
                                <span class="rounded-full bg-amber-50 px-2 py-0.5 text-amber-800 ring-1 ring-amber-200">{{ __('On request') }}</span>
                            @else
                                <span class="rounded-full bg-sky-50 px-2 py-0.5 text-sky-800 ring-1 ring-sky-200">{{ __('Our cars: :n', ['n' => $car->vehicles_count]) }}</span>
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-3 py-2">
                            @if ($mayEdit)
                                <button type="button" wire:click="toggleActive({{ $car->id }})" role="switch" aria-checked="{{ $car->active ? 'true' : 'false' }}"
                                        class="rounded-full px-3 py-1 text-xs font-semibold transition {{ $car->active ? 'bg-emerald-100 text-emerald-800 ring-1 ring-emerald-300' : 'bg-chrome-100 text-chrome-600 ring-1 ring-chrome-200' }}">
                                    {{ $car->active ? __('Active') : __('Not active') }}
                                </button>
                            @else
                                <span class="text-xs {{ $car->active ? 'text-emerald-700' : 'text-chrome-500' }}">{{ $car->active ? __('Active') : __('Not active') }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-3 py-8 text-center text-chrome-500">{{ __('No cars yet. Press New car to add the first one.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
