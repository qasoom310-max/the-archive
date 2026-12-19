{{-- The "Assign car & driver" dialog for ONE trip. Shared by the Bookings
     list and the Car & driver box (TripCrewPanel); the host uses the
     AssignsTripCrew trait and passes its assignDialogData(). --}}
{{-- ── Assign car ──
     ONE leg, one picker. Legs run at different times on different days, so
     each is dispatched on its own — grouping them would make the office
     decide a trip it isn't sending yet. All they share is a receipt.

     It starts with "Who does this trip?" (the owner, 2026-12-19): our car
     and our driver, our car and a driver paid for the trip, or another
     company's car. Whoever is paid for the trip gets ONE question with their
     name in it. The word "Commission" is not used here: it belongs to the
     person who brought the job (the booking form's trip block).

     On a closed trip the owner and the Accountant get the money questions
     alone ($assignPayOnly). --}}
@if ($assigningLeg !== null)
    {{-- The page scrolls, not the box: its pickers open lists that a
         scrolling box would cut off. --}}
    <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4"
         wire:key="assign-{{ $assigningLeg->id }}"
         x-on:keydown.escape.window="$wire.closeAssign()"
         data-assign-box="{{ $assignPayOnly ? 'pay' : 'assign' }}">
        <div class="flex min-h-full items-center justify-center">
        <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeAssign()">
            <h2 class="text-sm font-semibold text-chrome-800">{{ $assignPayOnly ? __('What we pay for this trip') : __('Assign car & driver') }}</h2>
            <p class="mt-1 text-xs text-chrome-500">
                {{ $assigningLeg->reference }}
                @if ($assigningLeg->legable?->customer?->name) · {{ $assigningLeg->legable->customer->name }} @endif
            </p>
            <p class="mt-0.5 text-xs text-chrome-500">
                {{-- Held back until the crew is named: just the countries. --}}
                @if (\Modules\Limousine\Support\TripDetailsLock::hides($assigningLeg))
                    {{ \Modules\Limousine\Support\TripDetailsLock::place($assigningLeg->from_country) }}{{ $assigningLeg->to_location ? ' → ' . \Modules\Limousine\Support\TripDetailsLock::place($assigningLeg->to_country) : '' }}
                @else
                    {{ $assigningLeg->from_location ?? '—' }}{{ $assigningLeg->to_location ? ' → ' . $assigningLeg->to_location : '' }}
                @endif
                @if ($assigningLeg->start_at) · {{ $assigningLeg->start_at->isoFormat('DD-MMM-YY HH:mm') }} @endif
            </p>

            @if ($assignPayOnly)
                {{-- ── A closed trip: what we pay, and nothing else ── --}}
                <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200" data-pay-only-note>
                    {{ __('This trip is closed. Only what we pay can be changed here, and only by the owner or the accountant. The change is written in the activity log with your name and the time.') }}
                </p>

                <dl class="mt-3 space-y-1 text-xs" data-pay-only-facts>
                    <div class="flex gap-2">
                        <dt class="w-20 shrink-0 text-chrome-500">{{ __('Car') }}</dt>
                        <dd class="font-medium text-chrome-800">{{ $assignBox['carText'] !== '' ? $assignBox['carText'] : '—' }}</dd>
                    </div>
                    @if ($assignBox['savedCompany'] !== '')
                        <div class="flex gap-2">
                            <dt class="w-20 shrink-0 text-chrome-500">{{ __('Company') }}</dt>
                            <dd class="font-medium text-chrome-800">{{ $assignBox['savedCompany'] }}</dd>
                        </div>
                    @endif
                    <div class="flex gap-2">
                        <dt class="w-20 shrink-0 text-chrome-500">{{ __('Driver') }}</dt>
                        <dd class="font-medium text-chrome-800">{{ $assignBox['driverText'] !== '' ? $assignBox['driverText'] : '—' }}</dd>
                    </div>
                </dl>

                <div class="mt-4 space-y-4">
                    @if ($assignBox['askCompany'])
                        @include('limousine::partials.assign-pay-answer', [
                            'hook' => 'company',
                            'name' => $assignBox['companyName'],
                            'answerModel' => 'assignOutsideAnswer',
                            'amountModel' => 'assignOutsideCost',
                            'hint' => '',
                        ])
                    @endif

                    @if ($assignBox['askDriver'])
                        @include('limousine::partials.assign-pay-answer', [
                            'hook' => 'driver',
                            'name' => $assignBox['driverName'],
                            'answerModel' => 'assignDriverAnswer',
                            'amountModel' => 'assignDriverPay',
                            'hint' => $assignBox['driverHint'],
                        ])
                    @elseif ($assigningLeg->driver_id !== null && $assigningLeg->hasOutsideCar() && $assigningLeg->their_driver === true)
                        <p class="text-xs text-chrome-500" data-their-driver-note>{{ __('Their driver is paid by them. We pay one amount, to the company.') }}</p>
                    @endif
                    @error('assignDriver') <p class="text-xs text-red-600">{{ $message }}</p> @enderror

                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Reason (optional)') }}</label>
                        <input type="text" wire:model="assignPayReason" maxlength="255" class="o-input w-full"
                               placeholder="{{ __('e.g. their bill came after the trip') }}" data-pay-reason>
                    </div>
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeAssign" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveAssign" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Save') }}</button>
                </div>
            @else
                {{-- Opened by pressing Start trip: say that the press is still
                     going to happen, so naming the two does not feel like a
                     detour from what was actually asked for. --}}
                @if ($startAfterAssign)
                    <p class="mt-3 rounded-lg bg-primary-50 px-3 py-2 text-xs text-primary-800">
                        {{ __('The trip starts as soon as a car and a driver are named.') }}
                    </p>
                @endif

                <div class="mt-4 space-y-4">
                    {{-- Who does this trip? Three answers, and each one says
                         what it means for money. A driver the list has as paid
                         per trip is always the second: we pay him for it. --}}
                    <div>
                        <p class="mb-1 block text-sm font-medium text-chrome-700" id="assign-who-label">{{ __('Who does this trip?') }}</p>
                        <div class="space-y-1.5" role="radiogroup" aria-labelledby="assign-who-label" data-who="{{ $assignWho }}">
                            @foreach ([
                                'own' => [__('Our car, our driver'), __('Nothing extra to pay')],
                                'driver' => [__('Our car, outside driver'), __('We pay the driver for this trip')],
                                'outside' => [__("Another company's car"), __('We pay the company for this trip')],
                            ] as $who => [$whoLabel, $whoNote])
                                <button type="button" role="radio" aria-checked="{{ $assignWho === $who ? 'true' : 'false' }}"
                                        wire:click="chooseWho('{{ $who }}')" wire:key="assign-who-{{ $who }}"
                                        class="flex w-full items-center gap-3 rounded-lg border px-3 py-2 text-start transition {{ $assignWho === $who ? 'border-primary-500 bg-primary-50' : 'border-chrome-200 hover:bg-chrome-50' }}"
                                        data-who-choice="{{ $who }}">
                                    <span class="flex size-4 shrink-0 items-center justify-center rounded-full border {{ $assignWho === $who ? 'border-primary-600' : 'border-chrome-300' }}" aria-hidden="true">
                                        @if ($assignWho === $who)
                                            <span class="size-2 rounded-full bg-primary-600"></span>
                                        @endif
                                    </span>
                                    <span class="min-w-0">
                                        <span class="block text-sm font-semibold text-chrome-900">{{ $whoLabel }}</span>
                                        <span class="block text-xs text-chrome-500">{{ $whoNote }}</span>
                                    </span>
                                </button>
                            @endforeach
                        </div>
                        @error('assignWho') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

                        {{-- Leaving another company's car on a trip saved with
                             it: asked first, then said until it is saved. --}}
                        @if (in_array($assignAskSwitch, ['own', 'driver'], true))
                            <div class="mt-2">
                                @include('limousine::partials.assign-ask-clear')
                            </div>
                        @elseif ($assignBox['savedCompany'] !== '' && $assignWho !== 'outside')
                            <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200" data-clearing-note>
                                {{ __(':company and what we pay them (:paid) will be cleared when you save. It is written in the activity log.', ['company' => $assignBox['savedCompany'], 'paid' => $assignBox['savedPaid']]) }}
                            </p>
                        @endif
                    </div>

                    @if ($assignWho === 'outside')
                        <div class="space-y-3 rounded-lg border border-chrome-200 p-3" wire:key="assign-outside" data-outside-car>
                            {{-- The company (or the person) comes from ONE list,
                                 so it has one name everywhere. A new one is added
                                 on the spot. --}}
                            <div x-data="{ adding: false, name: '' }" data-company-picker>
                                <div class="mb-1 flex items-center justify-between gap-2">
                                    <label class="block text-xs font-medium text-chrome-600">{{ __('Which company?') }}</label>
                                    <button type="button" x-on:click="adding = ! adding" class="text-xs font-medium text-primary-700 hover:underline" data-new-company>+ {{ __('New company or person') }}</button>
                                </div>
                                <x-searchable-select wire:model.live="assignOutsideCompany" class="o-input w-full"
                                    :options="$companyOptions"
                                    :empty="__('No one on the list yet')"
                                    :search-placeholder="__('Search a name…')" />
                                <div x-show="adding" x-cloak class="mt-2 flex gap-2 rounded-lg bg-chrome-50 p-2" data-new-company-form>
                                    <input type="text" maxlength="150" x-model="name" class="o-input" placeholder="{{ __('Name of the company or person') }}"
                                           x-on:keydown.enter.prevent="if (name.trim() !== '') { $wire.addOutsideCompany(name); adding = false; name = '' }">
                                    <button type="button" class="o-btn-primary shrink-0 justify-center text-sm" x-bind:disabled="name.trim() === ''"
                                            x-on:click="$wire.addOutsideCompany(name); adding = false; name = ''">{{ __('Add and choose') }}</button>
                                </div>
                                @if ($assignCompanyNote !== '')
                                    <p class="mt-1 text-xs text-emerald-700" data-company-note>{{ $assignCompanyNote }}</p>
                                @endif
                                @error('assignOutsideCompany') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                <p class="mt-1 text-xs text-chrome-500">{{ __('Picked from one list, so one company has one name.') }}</p>
                            </div>

                            {{-- One amount, to the company. It starts empty:
                                 nothing is filled in for another company's car. --}}
                            @include('limousine::partials.assign-pay-answer', [
                                'hook' => 'company',
                                'name' => $assignBox['companyName'] !== '' ? $assignBox['companyName'] : __('the company'),
                                'answerModel' => 'assignOutsideAnswer',
                                'amountModel' => 'assignOutsideCost',
                                'hint' => '',
                            ])

                            <div>
                                <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Car, colour and plate') }}</label>
                                <input type="text" wire:model="assignOutsideCar" maxlength="150" class="o-input w-full" placeholder="{{ __('e.g. GMC Yukon, black, 45213') }}">
                                @error('assignOutsideCar') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>

                            {{-- Their driver, or one of ours. Their car with
                                 their driver is one amount, to the company. --}}
                            <div data-who-drives>
                                <p class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Who drives?') }}</p>
                                <div class="flex gap-2">
                                    @foreach (['theirs' => __('Their driver'), 'ours' => __('Our driver')] as $val => $label)
                                        {{-- `relative` anchors the sr-only input here; without it, focusing
                                             the hidden radio scrolls the page — worse inside a modal. --}}
                                        <label class="relative flex-1 cursor-pointer" wire:key="who-drives-{{ $val }}">
                                            <input type="radio" name="assign-their-driver" wire:model.live="assignTheirDriver" value="{{ $val }}" class="peer sr-only">
                                            <span class="block rounded-lg border border-chrome-200 px-3 py-1.5 text-center text-sm text-chrome-600 transition hover:bg-chrome-50 peer-checked:border-primary-500 peer-checked:bg-primary-50 peer-checked:font-medium peer-checked:text-primary-700">{{ $label }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                @error('assignTheirDriver') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                @if ($assignTheirDriver === 'theirs')
                                    <p class="mt-1 text-xs text-chrome-500">{{ __('Pick him from the drivers list below. If he is not on it, add him under Manage drivers.') }}</p>
                                @endif
                            </div>
                        </div>
                        @error('assignCar') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    @else
                        <div wire:key="assign-own">
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Car') }}</label>
                            <x-searchable-select wire:model.live="assignCar" class="o-input w-full"
                                :options="$carOptions"
                                :empty="__('No cars available')"
                                :search-placeholder="__('Search plate or model…')" />
                            @error('assignCar') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif

                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Driver') }}</label>
                        <x-searchable-select wire:model.live="assignDriver" class="o-input w-full"
                            :options="$driverOptions"
                            :empty="__('No drivers available')"
                            :search-placeholder="__('Search driver…')" />
                        @error('assignDriver') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        {{-- A driver who is not asked about: say why. --}}
                        @if (! $assignBox['askDriver'] && $assignBox['driverHint'] !== '')
                            <p class="mt-1 text-xs text-chrome-500" data-driver-note>{{ $assignBox['driverHint'] }}</p>
                        @endif
                        {{-- An amount already on the trip for its driver that
                             this save would clear: said before it happens. --}}
                        @if ($assignBox['clearsDriverPay'] !== '')
                            <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200" data-clears-driver-pay>{{ $assignBox['clearsDriverPay'] }}</p>
                        @endif
                        {{-- The time moved or the plan changed: take the driver
                             off. A trip he has not started goes back to the queue
                             and waits there with no driver. Another company's car
                             goes with him, so that is asked in the dialog itself. --}}
                        @if ($assignAskSwitch === 'release')
                            <div class="mt-2">
                                @include('limousine::partials.assign-ask-clear')
                            </div>
                        @elseif ($assigningLeg->driver_id !== null && ! $startAfterAssign)
                            @if ($assignBox['savedCompany'] !== '')
                                <button type="button" wire:click="releaseAssignedDriver" wire:loading.attr="disabled"
                                        class="mt-2 inline-flex items-center gap-1.5 rounded-lg border border-red-200 bg-red-50 px-2.5 py-1 text-xs font-semibold text-red-700 hover:bg-red-100"
                                        data-release-driver>
                                    {{ __('Take the car and driver off') }}
                                </button>
                            @else
                                <button type="button" wire:click="releaseAssignedDriver" wire:loading.attr="disabled"
                                        wire:confirm="{{ __('Take the car and driver off this trip? It goes back to the queue with no car or driver until they are named.') }}"
                                        class="mt-2 inline-flex items-center gap-1.5 rounded-lg border border-red-200 bg-red-50 px-2.5 py-1 text-xs font-semibold text-red-700 hover:bg-red-100"
                                        data-release-driver>
                                    {{ __('Take the car and driver off') }}
                                </button>
                            @endif
                        @endif
                        {{-- Same people drive for both apps, so the list is shared. --}}
                        <p class="mt-1 text-xs text-chrome-500">
                            <a href="{{ url('/app/limousine/driver') }}" class="text-primary-700 hover:underline">{{ __('Manage drivers') }}</a>
                        </p>
                        {{-- A trip that leaves Bahrain: say now if this driver
                             holds no travel authorization for this car. A
                             warning only; the assignment can still be saved. --}}
                        @if ($permitWarning !== null)
                            <div class="mt-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800" role="alert" data-permit-warning>
                                <p class="flex items-start gap-1.5 font-semibold">
                                    <svg class="mt-0.5 size-4 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495ZM10 5a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 10 5Zm0 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd"/></svg>
                                    <span>{{ $permitWarning['message'] }}</span>
                                </p>
                                <a href="{{ url('/app/rental/travel-permit') }}" target="_blank" rel="noopener" class="mt-1 inline-block ps-5 font-semibold underline">{{ __('Make a travel authorization') }}</a>
                            </div>
                        @endif
                    </div>

                    {{-- What we pay the driver for this trip. Only asked for a
                         driver who is paid for it: one the list has as paid per
                         trip, or one said to be ("Our car, outside driver").
                         Never for the other company's own driver. In our car a
                         per-trip driver's usual amount is filled in; in another
                         company's car every amount starts empty. An amount typed
                         for a driver on a salary makes him a driver paid per trip
                         on Save (the owner's rule, TripCrew::makeCommissionDriver). --}}
                    @if ($assignBox['askDriver'])
                        <div data-driver-pay wire:key="assign-driver-pay-{{ $assignDriver }}-{{ $assignWho }}">
                            @include('limousine::partials.assign-pay-answer', [
                                'hook' => 'driver',
                                'name' => $assignBox['driverName'] !== '' ? $assignBox['driverName'] : __('the driver'),
                                'answerModel' => 'assignDriverAnswer',
                                'amountModel' => 'assignDriverPay',
                                'hint' => $assignBox['driverHint'],
                            ])
                        </div>
                    @endif
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeAssign" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveAssign" wire:loading.attr="disabled" class="o-btn-primary text-sm">
                        {{ $startAfterAssign ? __('Start trip') : __('Save') }}
                    </button>
                </div>
            @endif
        </div>
        </div>
    </div>
@endif
