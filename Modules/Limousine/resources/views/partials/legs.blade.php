{{-- Shared trip-leg editor for the Limousine booking + quotation forms. The host
     component must expose: $legs (array), addLeg(), removeLeg($i); and pass the
     view vars $serviceTypes, $rateBasisOptions, $vehicleOptions, $locationsByCountry,
     $countryOptions, $canAddLocation. --}}
@php $lbl = 'mb-1 block text-sm font-medium text-chrome-700'; @endphp

{{-- Each From/To box suggests its country's places from $locationsByCountry
     (the selected customer's own repeat places first, see
     HandlesTripLegs::locationSuggestions(), then the saved list) in its own
     delayed list, see partials/leg-place. --}}

<div class="space-y-4">
    @error('legs') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
    @foreach ($legs as $i => $leg)
        @php
            $isChauffeur = ($leg['service_type'] ?? 'transfer') === 'chauffeur';
            $basis = $leg['rate_basis'] ?? 'trip';
            $rate = (float) (($leg['rate'] ?? '') === '' ? 0 : $leg['rate']);
            $hours = (float) (($leg['hours'] ?? '') === '' ? 0 : $leg['hours']);
            $days = max(1, (int) (($leg['days'] ?? '') === '' ? 1 : $leg['days']));
            // The model's own arithmetic, not a copy of it: this figure is read
            // off the screen and agreed with a customer, so it must be the one
            // that gets saved rather than a second formula that can drift.
            $units = $this->legUnits($i);
            $pricing = $this->legPricing($i);
            $gross = $pricing['gross'];
            $extrasTotal = $pricing['extras'];
            $net = $pricing['net'];
            $hasDeal = $pricing['final'] !== null;
            // What the rate works out to with no discount: the most a deal can be.
            $workedOut = round($pricing['gross'] + $pricing['vat'] + $pricing['extras'], 3);
        @endphp
        @php
            // A locked trip (booking page only): read-only for staff; the owner
            // and the Accountant may correct it, a person named to edit closed
            // trips a closed completed one ({@see \Modules\Limousine\Support\TripLock::mayEdit()}).
            $legLocked = isset($lock) && in_array((string) ($leg['id'] ?? ''), [...($lock['locked'] ?? []), ...($lock['partial'] ?? [])], true);
            $legFrozen = $legLocked && ! in_array((string) ($leg['id'] ?? ''), $lock['editable'] ?? [], true);
            // An active trip the driver has not started: open like any other,
            // with a shortcut to move its time or take the car and driver off.
            $legRetime = isset($lock) && in_array((string) ($leg['id'] ?? ''), $lock['retime'] ?? [], true);
        @endphp
        <fieldset @disabled($legFrozen) wire:key="leg-{{ $i }}" class="block rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06] sm:p-6 {{ $legFrozen ? 'opacity-80' : '' }}" @if ($legLocked) data-leg-locked @endif>
            @if ($legLocked || $legRetime)
                {{-- A <legend>, because a button in a fieldset's first legend is
                     the one control the fieldset's `disabled` leaves working. --}}
                <legend class="float-start mb-3 flex w-full flex-wrap items-center gap-2">
                    @if ($legLocked)
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-800">🔒 {{ in_array((string) ($leg['id'] ?? ''), $lock['partial'] ?? [], true) ? __('Active: locked') : __('Completed: locked') }}</span>
                    @endif
                    @if ($legRetime)
                        <button type="button" wire:click="openRetime({{ (int) $leg['id'] }})" data-retime-leg
                            class="inline-flex items-center gap-1.5 rounded-lg border border-primary-500 bg-primary-50 px-2.5 py-1 text-xs font-semibold text-primary-700 hover:bg-primary-100">
                            <svg class="size-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/></svg>
                            {{ __('Change date & time') }}
                        </button>
                    @endif
                </legend>
                <div class="clear-both"></div>
            @endif
            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-sm font-semibold text-chrome-800">{{ __('Leg') }} {{ $i + 1 }}</h3>
                <div class="flex items-center gap-3">
                    {{-- Service type toggle (buttons → reliable field switch) --}}
                    <div class="flex gap-1">
                        @foreach ($serviceTypes as $opt)
                            @php $active = ($leg['service_type'] ?? 'transfer') === $opt['value']; @endphp
                            <button type="button" wire:key="leg-{{ $i }}-st-{{ $opt['value'] }}"
                                wire:click="$set('legs.{{ $i }}.service_type', '{{ $opt['value'] }}')"
                                class="rounded-lg border px-2.5 py-1 text-xs transition {{ $active ? 'border-primary-500 bg-primary-50 font-medium text-primary-700' : 'border-chrome-200 text-chrome-600 hover:bg-chrome-50' }}">
                                {{ __($opt['label']) }}
                            </button>
                        @endforeach
                    </div>
                    @if (count($legs) > 1)
                        <button type="button" wire:click="removeLeg({{ $i }})" class="inline-flex items-center gap-1 text-xs font-medium text-red-600 hover:text-red-700">
                            <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M8.75 1a1 1 0 0 0-.96.72L7.5 3H4a1 1 0 0 0 0 2h12a1 1 0 1 0 0-2h-3.5l-.29-1.28A1 1 0 0 0 11.25 1h-2.5ZM5.06 7l.66 9.24A2 2 0 0 0 7.72 18h4.56a2 2 0 0 0 2-1.76L14.94 7H5.06Z" clip-rule="evenodd"/></svg>
                            {{ __('Remove') }}
                        </button>
                    @endif
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    @include('limousine::partials.leg-place', ['side' => 'from', 'label' => __('From'), 'placeholder' => __('e.g. Bahrain Airport')])
                    {{-- An address finds the street; a pin finds the door. The link
                         rides along to the driver in the trip message. --}}
                    <input type="url" wire:model="legs.{{ $i }}.from_location_url" class="o-input mt-1 w-full text-xs"
                           placeholder="{{ __('Pick-up map link (optional)') }}">
                    @error('legs.'.$i.'.from_location_url') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                {{-- Each branch's boxes carry their own wire:key. Without them,
                     switching Transfer -> Chauffeur reused the To box as the start
                     date box, whose script then started before its inputs existed:
                     a date picked from the calendar reached the server but the box
                     stayed blank. --}}
                @if ($isChauffeur)
                    <div wire:key="leg-{{ $i }}-chauffeur-start">
                        <label class="{{ $lbl }}">{{ __('Start date & time') }} *</label>
                        <x-date-field type="datetime-local" :calendar="$calendar ?? false" wire:model.live="legs.{{ $i }}.start_at" class="o-input w-full" />
                        @error('legs.'.$i.'.start_at') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div wire:key="leg-{{ $i }}-chauffeur-hours">
                        <label class="{{ $lbl }}">{{ __('Hours per day') }} *</label>
                        <input type="number" step="0.5" min="0" wire:model.live="legs.{{ $i }}.hours" class="o-input w-full" placeholder="{{ __('e.g. 8') }}">
                        @error('legs.'.$i.'.hours') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        {{-- When the car is free again: start time + hours per
                             day (09:15 + 4 = 1:15 PM), the same every day of a
                             several-day job. --}}
                        @php
                            $dayStart = $hours > 0 ? $this->legStart($leg) : null;
                            $dayEnd = $dayStart?->copy()->addMinutes((int) round($hours * 60));
                        @endphp
                        @if ($dayStart !== null && $dayEnd !== null)
                            @php $endTime = $dayEnd->isoFormat('h:mm A') . ($dayEnd->isSameDay($dayStart) ? '' : ' ' . __('(next day)')); @endphp
                            <p class="mt-1 text-xs text-chrome-500" data-chauffeur-end>
                                {{ $days > 1 ? __('Each day ends at :time', ['time' => $endTime]) : __('Ends at :time', ['time' => $endTime]) }}
                            </p>
                        @endif
                    </div>
                    <div wire:key="leg-{{ $i }}-chauffeur-days">
                        <label class="{{ $lbl }}">{{ __('Number of days') }} *</label>
                        <input type="number" min="1" wire:model.live="legs.{{ $i }}.days" class="o-input w-full">
                        @error('legs.'.$i.'.days') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                @else
                    <div wire:key="leg-{{ $i }}-transfer-to">
                        @include('limousine::partials.leg-place', ['side' => 'to', 'label' => __('To'), 'placeholder' => __('e.g. Manama')])
                        <input type="url" wire:model="legs.{{ $i }}.to_location_url" class="o-input mt-1 w-full text-xs"
                               placeholder="{{ __('Drop-off map link (optional)') }}">
                        @error('legs.'.$i.'.to_location_url') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div wire:key="leg-{{ $i }}-transfer-start">
                        <label class="{{ $lbl }}">{{ __('Date & time') }} *</label>
                        <x-date-field type="datetime-local" :calendar="$calendar ?? false" wire:model.live="legs.{{ $i }}.start_at" class="o-input w-full" />
                        @error('legs.'.$i.'.start_at') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    {{-- Roughly how long the journey itself takes — the same
                         question the website's fare finder asks. It is a note
                         about the trip, never part of the price: the Hours box
                         below is what an hourly rate multiplies by. Required on
                         a transfer: the ETA on the bookings list comes from it. --}}
                    @php
                        $estimated = (int) (($leg['estimated_hours'] ?? '') === '' ? 0 : $leg['estimated_hours']);
                        $arrives = $estimated > 0 ? $this->legStart($leg)?->copy()->addHours($estimated) : null;
                    @endphp
                    <div wire:key="leg-{{ $i }}-transfer-eta">
                        <label class="{{ $lbl }}">{{ __('Estimated time') }} *</label>
                        <select wire:model.live="legs.{{ $i }}.estimated_hours" class="o-input w-full">
                            <option value="">{{ __('— Select —') }}</option>
                            @for ($h = 1; $h <= \Modules\Limousine\Models\LimoLeg::MAX_ESTIMATED_HOURS; $h++)
                                <option value="{{ $h }}">{{ $h === 1 ? __('1 hour') : __(':hours hours', ['hours' => $h]) }}</option>
                            @endfor
                        </select>
                        @error('legs.'.$i.'.estimated_hours') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        @if ($arrives !== null)
                            <p class="mt-1 text-xs text-chrome-500">{{ __('Arrives about :time', ['time' => $arrives->isoFormat('ddd D MMM, h:mm A')]) }}</p>
                        @endif
                    </div>
                @endif

                {{-- Bookings are taken before anyone knows which vehicle will run
                     them, so the booking form passes $showCar => false and the car
                     is assigned later from the Bookings list (Queue tab). Defaults
                     to ON so the quotation form, which shares this partial, keeps
                     its picker. --}}
                @if ($showCar ?? true)
                    <div>
                        <label class="{{ $lbl }}">{{ __('Car') }}</label>
                        <x-searchable-select wire:model="legs.{{ $i }}.car_id" class="o-input w-full"
                            :options="$carOptions"
                            :empty="__('No cars available')"
                            :search-placeholder="__('Search plate or model…')" />
                        @error('legs.'.$i.'.car_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                @endif
                {{-- Asked for on every booking trip, and on a quotation line for
                     several cars (unless one was picked from the fleet). --}}
                @php $carNamed = ($carDetailsRequired ?? false) || $this->legNeedsCarNamed($i); @endphp
                <div>
                    <label class="{{ $lbl }}">{{ __('Car details') }}{{ $carNamed ? ' *' : '' }}</label>
                    <input type="text" wire:model="legs.{{ $i }}.car_details" class="o-input w-full"
                           placeholder="{{ $carNamed ? __('Which car was asked for') : __('Any note about the car') }}">
                    @error('legs.'.$i.'.car_details') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                {{-- A quotation only ($ownUnits): one line can be for several cars
                     of the same kind, so "30 Mercedes Vito" is one line and not
                     thirty. A booking has one Units box for the whole job. --}}
                @if ($ownUnits ?? false)
                    {{-- Its own row, so Rate / Rate basis and Discount / VAT stay
                         side by side under it. --}}
                    <div wire:key="leg-{{ $i }}-units" class="sm:col-span-2" data-leg-cars>
                        <label for="leg-{{ $i }}-units" class="{{ $lbl }}">{{ __('Number of cars') }} *</label>
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <input id="leg-{{ $i }}-units" type="number" min="1" max="{{ \Modules\Limousine\Support\QuoteLineCars::MAX_CARS }}" step="1" inputmode="numeric"
                                   wire:model.live.debounce.300ms="legs.{{ $i }}.units" class="o-input w-28">
                            <p class="min-w-0 flex-1 basis-56 text-xs text-chrome-500">{{ __('The rate is the price of one car, and this leg costs that many times it: 30 cars of the same kind on the same trip = 30. The discount, VAT, extras and commission you type are for the whole leg.') }}</p>
                        </div>
                        {{-- Said as it is typed, not only at the save: the price beside it is already worked out for the most the quotation may have. --}}
                        @error('legs.'.$i.'.units')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @else
                            @if ($this->legOverCarCeiling($i))
                                <p class="mt-1 text-xs text-red-600" data-too-many-cars>{{ $this->carCeilingMessage() }}</p>
                            @endif
                        @enderror
                    </div>
                @endif

                <div>
                    @php $legCurrency = $leg['currency'] ?? 'BHD'; @endphp
                    <div class="mb-1 flex items-center justify-between gap-2">
                        <label class="{{ $lbl }} !mb-0">{{ $legCurrency === 'BHD' ? __('Rate (BHD)') : __('Rate') }} *</label>
                        {{-- Defaults to BHD — picking anything else asks for the
                             exchange rate below rather than assuming one. --}}
                        <select wire:model.live="legs.{{ $i }}.currency" class="rounded-md border-chrome-200 bg-white py-0.5 ps-1.5 pe-6 text-xs text-chrome-600">
                            @foreach ($currencyOptions as $opt)
                                <option value="{{ $opt['value'] }}">{{ $opt['value'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($legCurrency === 'BHD')
                        <input type="number" step="0.001" min="0" placeholder="0" wire:model.live="legs.{{ $i }}.rate" class="o-input w-full">
                        @error('legs.'.$i.'.rate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    @else
                        <input type="number" step="0.001" min="0" placeholder="0" wire:model.live="legs.{{ $i }}.quote_rate" class="o-input w-full">
                        @error('legs.'.$i.'.quote_rate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

                        {{-- The exchange rate is looked up live, never typed — this is a
                             status readout (result / failed-with-retry), not an input.
                             By the time this renders, a lookup has already run (fired
                             from `updated()` the moment currency or quote_rate changed),
                             so a blank result here always means it failed, not "pending". --}}
                        @if ($errors->has('legs.'.$i.'.exchange_rate'))
                            <p class="mt-1 text-xs text-red-600">
                                {{ $errors->first('legs.'.$i.'.exchange_rate') }}
                                <button type="button" wire:click="retryLegExchangeRate({{ $i }})" class="ms-1 font-semibold underline">{{ __('Retry') }}</button>
                            </p>
                        @elseif (($leg['quote_rate'] ?? '') !== '' && ($leg['exchange_rate'] ?? '') !== '' && ($leg['rate'] ?? '') !== '')
                            <p class="mt-1 text-xs text-chrome-500">
                                {{ __(':quote :currency ≈ :amount BHD', ['quote' => $leg['quote_rate'], 'currency' => $legCurrency, 'amount' => number_format((float) $leg['rate'], 3)]) }}
                            </p>
                        @elseif (($leg['quote_rate'] ?? '') !== '')
                            <p class="mt-1 text-xs text-red-600">
                                {{ __("Could not fetch today's exchange rate. Check your connection and try again.") }}
                                <button type="button" wire:click="retryLegExchangeRate({{ $i }})" class="ms-1 font-semibold underline">{{ __('Retry') }}</button>
                            </p>
                        @endif
                    @endif
                </div>
                <div>
                    <label class="{{ $lbl }}">{{ __('Rate basis') }} *</label>
                    <select wire:model.live="legs.{{ $i }}.rate_basis" class="o-input w-full">
                        @foreach ($rateBasisOptions as $opt)<option value="{{ $opt['value'] }}">{{ __($opt['label']) }}</option>@endforeach
                    </select>
                </div>
                {{-- A rate per hour is nothing without the hours, and a rate per
                     day nothing without the days. A chauffeur leg asks for both
                     further up; any other leg had nowhere to put them, so the
                     multiplier stayed empty and a 12 BD/hour trip totalled 0.00
                     with nothing on screen to say why. --}}
                @unless ($isChauffeur)
                    @if ($basis === 'hour')
                        <div>
                            <label class="{{ $lbl }}">{{ __('Hours') }} *</label>
                            <input type="number" step="0.5" min="0.5" wire:model.live="legs.{{ $i }}.hours"
                                   class="o-input w-full" placeholder="{{ __('e.g. 3') }}">
                            @error('legs.'.$i.'.hours') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @elseif ($basis === 'day')
                        <div>
                            <label class="{{ $lbl }}">{{ __('Number of days') }} *</label>
                            <input type="number" min="1" wire:model.live="legs.{{ $i }}.days" class="o-input w-full">
                            @error('legs.'.$i.'.days') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif
                @endunless
                <div>
                    <label class="{{ $lbl }}">{{ __('Discount (BHD)') }}</label>
                    @if ($hasDeal)
                        {{-- With a final deal the discount is the gap it stands for, not typed. --}}
                        <input type="text" readonly tabindex="-1" value="{{ number_format($pricing['discount'], \App\Erp\Money\Currencies::active()->decimals, '.', '') }}"
                               class="o-input w-full cursor-default bg-chrome-50 text-chrome-600" data-deal-discount aria-label="{{ __('Discount (BHD)') }}">
                        <p class="mt-1 text-xs text-chrome-500">{{ __('Worked out from the final deal.') }}</p>
                    @else
                        <input type="number" step="0.001" min="0" placeholder="0" wire:model.live="legs.{{ $i }}.discount" class="o-input w-full">
                    @endif
                </div>
                <div>
                    <label class="{{ $lbl }}">{{ __('VAT (BHD)') }}</label>
                    <input type="number" step="0.001" min="0" placeholder="0" wire:model.live="legs.{{ $i }}.vat" class="o-input w-full">
                </div>

                {{-- The price agreed with the customer. In the ERP's own colour
                     (primary follows each user's accent, yellow by default) so it
                     stands out as the figure that wins. Chauffeur trips only. --}}
                @if ($isChauffeur)
                <div wire:key="leg-{{ $i }}-final-deal" class="rounded-xl border-2 border-primary-400 bg-primary-50 p-3 sm:col-span-2" data-final-deal>
                    <label for="leg-{{ $i }}-final" class="mb-1 block text-sm font-semibold text-primary-700">{{ __('Final deal (BHD)') }}</label>
                    <input id="leg-{{ $i }}-final" type="number" step="0.001" min="0" inputmode="decimal"
                           wire:model.live.debounce.500ms="legs.{{ $i }}.final_amount"
                           class="o-input w-full bg-white text-base font-semibold" placeholder="{{ \App\Erp\Views\ValueFormat::money($workedOut) }}">
                    <p class="mt-1 text-xs text-chrome-600">
                        {{ __('The price agreed with the customer for this trip, VAT and extras included. It replaces the total worked out from the rate. Leave it empty to use the worked-out price.') }}
                    </p>
                    @error('legs.'.$i.'.final_amount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                @endif
            </div>

            {{-- Meet & greet at this trip's pick-up (a booking only): someone
                 waits for the passenger holding a name. Its price is added to
                 the booking's total, and the driver page shows the welcome
                 paper for this trip only. --}}
            @if ($meetGreet ?? false)
                <div class="mt-4 rounded-xl border border-chrome-200 p-3" wire:key="leg-{{ $i }}-meet-greet" data-meet-greet>
                    <label class="inline-flex items-center gap-2 text-sm font-medium text-chrome-800">
                        <input type="checkbox" value="1" wire:model.live="legs.{{ $i }}.meet_greet" class="rounded border-chrome-300 text-primary-600">
                        {{ __('Meet & greet') }}
                    </label>
                    @if (in_array($leg['meet_greet'] ?? '', [true, 1, '1', 'true', 'on'], true))
                        <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2" data-meet-greet-fields>
                            <div>
                                <label class="text-sm font-medium text-chrome-700">{{ __('Name to meet') }} *</label>
                                <input type="text" wire:model="legs.{{ $i }}.meet_greet_name" class="o-input w-full">
                                @error('legs.'.$i.'.meet_greet_name') <p class="mt-1 text-xs text-red-600">{{ __('Type the name to meet.') }}</p> @enderror
                            </div>
                            <div>
                                <label class="text-sm font-medium text-chrome-700">{{ __('Meet & greet price (BHD)') }} *</label>
                                <input type="number" step="any" min="0" wire:model.blur="legs.{{ $i }}.meet_greet_price" class="o-input w-full" dir="ltr">
                                @error('legs.'.$i.'.meet_greet_price') <p class="mt-1 text-xs text-red-600">{{ __('Type the price (0 or more).') }}</p> @enderror
                                <p class="mt-1 text-xs text-chrome-500">{{ __('Added to the booking total. You can change it.') }}</p>
                            </div>
                        </div>
                    @endif
                </div>
            @endif

            {{-- Extras sold with the trip (child seat, Causeway Plus…): pick one
                 from the price list, or "Other" to type a name and price. Each
                 has its own count, and lands on the bill as its own line. --}}
            <div class="mt-4 rounded-xl border border-chrome-200 p-3" wire:key="leg-{{ $i }}-extras">
                <div class="mb-2 flex items-center justify-between gap-2">
                    <p class="text-sm font-medium text-chrome-700">{{ __('Extras') }}</p>
                    @if ($extrasTotal > 0)
                        <span class="text-xs text-chrome-500">{{ __('Extras total') }} <span class="font-semibold text-chrome-700">{{ \App\Erp\Views\ValueFormat::money($extrasTotal) }}</span></span>
                    @endif
                </div>

                <div class="space-y-2">
                    @foreach ($this->legExtras[$i] ?? [] as $j => $extra)
                        @php
                            $isOther = ($extra['extra'] ?? '') === 'other';
                            $priceEditable = in_array((string) ($extra['extra'] ?? ''), $editableExtraIds ?? [], true);
                            $rowAmount = (float) (($extra['price'] ?? '') === '' ? 0 : $extra['price']) * max(1, (int) ($extra['qty'] ?? 1));
                        @endphp
                        <div wire:key="leg-{{ $i }}-extra-{{ $j }}" class="rounded-lg bg-chrome-50 p-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <select wire:model.live="legExtras.{{ $i }}.{{ $j }}.extra" class="o-input min-w-0 flex-1 basis-48">
                                    <option value="">{{ __('— Select —') }}</option>
                                    @foreach ($extraOptions as $opt)
                                        <option value="{{ $opt['value'] }}">{{ $opt['label'] }}</option>
                                    @endforeach
                                    <option value="other">{{ __('Other') }}</option>
                                </select>

                                {{-- How many: − / + around the count. --}}
                                <div class="flex items-center overflow-hidden rounded-lg border border-chrome-200 bg-white">
                                    <button type="button" wire:click="stepLegExtra({{ $i }}, {{ $j }}, -1)" class="px-2.5 py-1.5 text-chrome-600 hover:bg-chrome-100" aria-label="{{ __('Fewer') }}">−</button>
                                    <input type="number" min="1" max="99" wire:model.live.debounce.400ms="legExtras.{{ $i }}.{{ $j }}.qty"
                                           class="w-12 border-0 p-1 text-center text-sm focus:ring-0" aria-label="{{ __('Count') }}">
                                    <button type="button" wire:click="stepLegExtra({{ $i }}, {{ $j }}, 1)" class="px-2.5 py-1.5 text-chrome-600 hover:bg-chrome-100" aria-label="{{ __('More') }}">+</button>
                                </div>

                                <span class="min-w-20 text-end text-sm font-medium text-chrome-700">{{ \App\Erp\Views\ValueFormat::money($rowAmount) }}</span>

                                <button type="button" wire:click="removeLegExtra({{ $i }}, {{ $j }})" class="rounded-md p-1 text-red-600 hover:bg-red-50" aria-label="{{ __('Remove') }}">
                                    <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"/></svg>
                                </button>
                            </div>

                            @if ($isOther)
                                <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                    <input type="text" maxlength="100" wire:model.blur="legExtras.{{ $i }}.{{ $j }}.name" class="o-input sm:col-span-2" placeholder="{{ __('What is it?') }}">
                                    <input type="number" step="0.001" min="0" wire:model.live.debounce.400ms="legExtras.{{ $i }}.{{ $j }}.price" class="o-input" placeholder="{{ __('Price (BHD)') }}">
                                </div>
                            @elseif ($priceEditable)
                                {{-- A starting price (Hala Bahrain): filled in, the office types this trip's own. --}}
                                <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                    <label class="flex flex-col gap-1 sm:col-start-3">
                                        <span class="text-xs text-chrome-500">{{ __('Price for this trip (BHD)') }}</span>
                                        <input type="number" step="0.001" min="0" wire:model.live.debounce.400ms="legExtras.{{ $i }}.{{ $j }}.price" class="o-input" data-extra-price>
                                    </label>
                                </div>
                            @endif

                            @foreach (['extra', 'qty', 'name', 'price'] as $f)
                                @error('legExtras.'.$i.'.'.$j.'.'.$f) <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            @endforeach
                        </div>
                    @endforeach
                </div>

                <button type="button" wire:click="addLegExtra({{ $i }})" class="mt-2 inline-flex items-center gap-1 text-sm font-medium text-primary-700 hover:text-primary-800">
                    <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 5a1 1 0 0 1 1 1v3h3a1 1 0 1 1 0 2h-3v3a1 1 0 1 1-2 0v-3H6a1 1 0 1 1 0-2h3V6a1 1 0 0 1 1-1Z"/></svg>
                    {{ __('Add extra') }}
                </button>
            </div>

            {{-- Who brought this job and the commission we pay them. Our cost:
                 it never touches the customer's price or papers. Once paid it
                 is history and cannot be changed here.

                 "Commission" means THIS and nothing else (the owner,
                 2026-12-19): what a driver or another company is paid for the
                 trip is asked in the Assign car & driver box, under their own
                 name, and the heading and the note below say so. --}}
            @php $agentPaidOn = ($agentPaid ?? [])[(string) ($leg['id'] ?? '')] ?? null; @endphp
            <div class="mt-4 rounded-xl border border-chrome-200 p-3" wire:key="leg-{{ $i }}-commission" data-trip-commission
                 x-data="{ adding: false, name: '', phone: '' }">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <p class="text-sm font-medium text-chrome-700">{{ __('Commission for the person who brought this job') }}</p>
                    @if ($agentPaidOn !== null)
                        <span class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-semibold text-emerald-800" data-commission-paid>{{ __('Paid :when', ['when' => $agentPaidOn]) }}</span>
                    @endif
                </div>
                <fieldset @disabled($agentPaidOn !== null) class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <div class="mb-1 flex items-center justify-between gap-2">
                            <label class="{{ $lbl }} !mb-0">{{ __('Brought by') }}</label>
                            @if (($canAddAgent ?? false) && $agentPaidOn === null)
                                <button type="button" x-on:click="adding = ! adding" class="text-xs font-medium text-primary-700 hover:underline" data-new-agent>+ {{ __('New person') }}</button>
                            @endif
                        </div>
                        <x-searchable-select wire:model="legs.{{ $i }}.agent_id" class="o-input w-full"
                            :options="$agentOptions ?? []"
                            :empty="__('No one on the list yet')"
                            :search-placeholder="__('Search a name…')" />
                        @error('legs.'.$i.'.agent_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Commission (BHD)') }}</label>
                        <input type="number" step="0.001" min="0" inputmode="decimal" placeholder="0" wire:model="legs.{{ $i }}.agent_commission" class="o-input w-full" data-commission-amount>
                        @error('legs.'.$i.'.agent_commission') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </fieldset>
                @if (($canAddAgent ?? false) && $agentPaidOn === null)
                    <div x-show="adding" x-cloak class="mt-3 grid grid-cols-1 gap-2 rounded-lg bg-chrome-50 p-2 sm:grid-cols-3">
                        <input type="text" maxlength="120" x-model="name" class="o-input" placeholder="{{ __('Name') }}" x-on:keydown.enter.prevent="if (name.trim() !== '') { $wire.addAgent({{ $i }}, name, phone); adding = false; name = ''; phone = '' }">
                        <input type="text" maxlength="40" x-model="phone" class="o-input" placeholder="{{ __('Phone (optional)') }}">
                        <button type="button" class="o-btn-primary justify-center" x-bind:disabled="name.trim() === ''"
                            x-on:click="$wire.addAgent({{ $i }}, name, phone); adding = false; name = ''; phone = ''">{{ __('Add and choose') }}</button>
                    </div>
                @endif
                <p class="mt-2 text-xs text-chrome-500">{{ __('What we pay the person who brought this job. It is not added to the customer\'s price.') }} {{ __('What we pay a driver or another company for the trip is not typed here: it is asked in Assign car & driver.') }}</p>
            </div>

            {{-- Chauffeur day-by-day schedule preview (auto-generated). The date
                 is still being typed half the time this renders, so it waits for
                 a real one rather than failing on a half-typed value. --}}
            @php $start = $isChauffeur ? $this->legStart($leg) : null; @endphp
            @if ($start !== null)
                <div class="mt-4 rounded-lg bg-chrome-50 p-3">
                    <p class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Schedule') }} · {{ $days }} {{ __('day(s)') }}</p>
                    <div class="flex flex-wrap gap-1.5">
                        @for ($d = 0; $d < min($days, 60); $d++)
                            <span class="rounded-md bg-white px-2 py-1 text-xs text-chrome-600 ring-1 ring-chrome-200">
                                {{ $start->copy()->addDays($d)->isoFormat('ddd D MMM') }}@if ($hours > 0) · {{ rtrim(rtrim(number_format($hours, 1), '0'), '.') }}h @endif
                            </span>
                        @endfor
                    </div>
                </div>
            @endif

            {{-- Live leg total + net --}}
            <div class="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-chrome-100 pt-3 text-sm">
                <span class="text-chrome-500">{{ __('Leg total') }} <span class="font-medium text-chrome-700">{{ \App\Erp\Views\ValueFormat::money($gross) }}</span>@if ($units > 1) <span class="text-xs text-chrome-500" data-leg-units-note>({{ ($ownUnits ?? false) ? __(':count cars, :price each', ['count' => $units, 'price' => \App\Erp\Views\ValueFormat::money(round($gross / $units, 3))]) : __(':units units', ['units' => $units]) }})</span>@endif</span>
                <span class="flex items-center gap-2 rounded-lg bg-primary-50 px-3 py-1.5"><span class="font-semibold text-primary-800">{{ $hasDeal ? __('Final deal') : __('Net') }}</span><span class="font-bold text-primary-700">{{ \App\Erp\Views\ValueFormat::money($net) }}</span></span>
            </div>
        </fieldset>
    @endforeach

    <button type="button" wire:click="addLeg" class="flex w-full items-center justify-center gap-2 rounded-2xl border-2 border-dashed border-chrome-300 bg-white/60 py-3 text-sm font-medium text-chrome-600 hover:border-primary-400 hover:text-primary-700">
        <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 5a1 1 0 0 1 1 1v3h3a1 1 0 1 1 0 2h-3v3a1 1 0 1 1-2 0v-3H6a1 1 0 1 1 0-2h3V6a1 1 0 0 1 1-1Z"/></svg>
        {{ __('Add another leg') }}
    </button>
</div>
