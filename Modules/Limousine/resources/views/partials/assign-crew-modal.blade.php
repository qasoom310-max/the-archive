{{-- The "Assign car & driver" dialog for ONE trip. Shared by the Bookings
     list and the Car & driver box (TripCrewPanel); the host uses the
     AssignsTripCrew trait and passes its assignDialogData(). --}}
{{-- ── Assign car ──
     ONE leg, one picker. Legs run at different times on different days, so
     each is dispatched on its own — grouping them would make the office
     decide a trip it isn't sending yet. All they share is a receipt. --}}
@if ($assigningLeg !== null)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
         wire:key="assign-{{ $assigningLeg->id }}"
         x-on:keydown.escape.window="$wire.closeAssign()">
        <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeAssign()">
            <h2 class="text-sm font-semibold text-chrome-800">{{ __('Assign car & driver') }}</h2>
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

            {{-- Opened by pressing Start trip: say that the press is still
                 going to happen, so naming the two does not feel like a
                 detour from what was actually asked for. --}}
            @if ($startAfterAssign)
                <p class="mt-3 rounded-lg bg-primary-50 px-3 py-2 text-xs text-primary-800">
                    {{ __('The trip starts as soon as a car and a driver are named.') }}
                </p>
            @endif

            <div class="mt-4 space-y-4">
                {{-- Whose car: one of ours from the fleet, or another
                     company's car that one of our drivers drives. --}}
                <div>
                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Car') }}</label>
                    <div class="mb-2 grid grid-cols-2 gap-1 rounded-lg bg-chrome-100 p-1" role="radiogroup" data-car-source>
                        @foreach (['own' => __('Our car'), 'outside' => __("Another company's car")] as $source => $sourceLabel)
                            <button type="button" role="radio" aria-checked="{{ $assignCarSource === $source ? 'true' : 'false' }}"
                                    wire:click="$set('assignCarSource', '{{ $source }}')"
                                    class="rounded-md px-2 py-1.5 text-sm font-medium transition {{ $assignCarSource === $source ? 'bg-white text-chrome-900 shadow-sm' : 'text-chrome-600 hover:text-chrome-900' }}">
                                {{ $sourceLabel }}
                            </button>
                        @endforeach
                    </div>

                    @if ($assignCarSource === 'outside')
                        <div class="space-y-3 rounded-lg border border-chrome-200 p-3" wire:key="assign-outside" data-outside-car>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Company') }}</label>
                                <input type="text" wire:model="assignOutsideCompany" maxlength="150" class="o-input w-full" placeholder="{{ __('Whose car it is') }}">
                                @error('assignOutsideCompany') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Car, colour and plate') }}</label>
                                <input type="text" wire:model="assignOutsideCar" maxlength="150" class="o-input w-full" placeholder="{{ __('e.g. GMC Yukon, black, 45213') }}">
                                @error('assignOutsideCar') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('What we pay them (BD)') }} <span class="font-normal text-chrome-500">({{ __('optional') }})</span></label>
                                <input type="number" step="any" min="0" inputmode="decimal" wire:model="assignOutsideCost" placeholder="0" class="o-input w-full">
                                @error('assignOutsideCost') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        @error('assignCar') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    @else
                        <div wire:key="assign-own">
                            <x-searchable-select wire:model.live="assignCar" class="o-input w-full"
                                :options="$carOptions"
                                :empty="__('No cars available')"
                                :search-placeholder="__('Search plate or model…')" />
                            @error('assignCar') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Driver') }}</label>
                    <x-searchable-select wire:model.live="assignDriver" class="o-input w-full"
                        :options="$driverOptions"
                        :empty="__('No drivers available')"
                        :search-placeholder="__('Search driver…')" />
                    @error('assignDriver') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    {{-- The time moved or the plan changed: take the driver
                         off. A trip he has not started goes back to the queue
                         and waits there with no driver. --}}
                    @if ($assigningLeg->driver_id !== null && ! $startAfterAssign)
                        <button type="button" wire:click="releaseAssignedDriver" wire:loading.attr="disabled"
                                wire:confirm="{{ __('Take the car and driver off this trip? It goes back to the queue with no car or driver until they are named.') }}"
                                class="mt-2 inline-flex items-center gap-1.5 rounded-lg border border-red-200 bg-red-50 px-2.5 py-1 text-xs font-semibold text-red-700 hover:bg-red-100"
                                data-release-driver>
                            {{ __('Take the car and driver off') }}
                        </button>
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

                {{-- The driver's commission for this trip, always offered and
                     optional. Picking a commission driver fills in their usual
                     amount; picking anyone else empties it, so one driver's
                     figure never rides over to the next. An amount typed for a
                     company driver makes them a commission driver on Save. The
                     picker changes in the browser alone until Save, so this
                     follows it in the browser too. --}}
                <div x-data="{ rates: @js($commissionDrivers), last: @js($assignDriver) }"
                     x-effect="const id = String($wire.assignDriver ?? ''); if (id !== last) { last = id; $wire.assignDriverPay = Object.hasOwn(rates, id) ? rates[id] : '' }"
                     data-driver-pay>
                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Commission (BD)') }} <span class="font-normal text-chrome-500">({{ __('optional') }})</span></label>
                    <input type="number" step="any" min="0" inputmode="decimal" wire:model="assignDriverPay"
                           placeholder="0" class="o-input w-full">
                    <p class="mt-1 text-xs text-chrome-500">{{ __('What the driver is paid for this trip. An amount here makes them a commission driver.') }}</p>
                    @error('assignDriverPay') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="mt-5 flex justify-end gap-2">
                <button type="button" wire:click="closeAssign" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                <button type="button" wire:click="saveAssign" wire:loading.attr="disabled" class="o-btn-primary text-sm">
                    {{ $startAfterAssign ? __('Start trip') : __('Save') }}
                </button>
            </div>
        </div>
    </div>
@endif
