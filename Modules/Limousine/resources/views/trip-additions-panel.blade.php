{{-- "Added after the trip" (TripAdditionsPanel): operations add what the
     customer took once the trip had ended; customer service marks it seen
     (for knowledge only) and sends the updated invoice. --}}
<div>
@if ($ready && ($addable !== [] || $additions->isNotEmpty()))
<div class="mb-5 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/[0.06] sm:p-5" data-trip-additions>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Added after the trip') }}</h2>
        @if ($mayWrite && $unsent && $additions->isNotEmpty())
            <button type="button" wire:click="sendInvoice" wire:loading.attr="disabled"
                    wire:confirm="{{ __('Email the customer the updated invoice now?') }}"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-800 hover:bg-chrome-50" data-send-updated-invoice>
                {{ __('Send updated invoice') }}
            </button>
        @endif
    </div>

    @if ($notice !== '')
        <div class="mb-3 flex items-start justify-between gap-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-200" data-additions-notice>
            <span>{{ $notice }}</span>
            <button type="button" wire:click="$set('notice', '')" class="text-emerald-700 hover:text-emerald-900" aria-label="{{ __('Close') }}">✕</button>
        </div>
    @endif

    @if ($additions->isNotEmpty())
        <ul class="mb-3 divide-y divide-chrome-100 rounded-xl border border-chrome-200">
            @foreach ($additions as $a)
                <li wire:key="addition-{{ $a->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-sm" data-addition="{{ $a->id }}">
                    <span class="font-medium text-chrome-900">{{ $a->description }}</span>
                    <span class="text-chrome-600">{{ \App\Erp\Money\Currencies::format((float) $a->amount) }}</span>
                    @if ($a->driver_extra !== null)
                        <span class="text-xs text-chrome-500">{{ __('Driver +:amount', ['amount' => \App\Erp\Money\Currencies::format((float) $a->driver_extra)]) }}</span>
                    @endif
                    <span class="text-xs text-chrome-500">{{ __('Trip :ref', ['ref' => (string) ($a->leg->reference ?? '')]) }} · {{ __('by :name', ['name' => (string) $a->added_by]) }} · {{ $a->created_at?->format('d-M-y H:i') }}</span>
                    @if ($a->note !== null)
                        <span class="w-full text-xs text-chrome-600">{{ $a->note }}</span>
                    @endif
                    @if (! ($onBill[$a->id] ?? true))
                        <span class="w-full text-xs font-semibold text-red-600" data-addition-off-bill>{{ __('No longer on the bill: it was removed or its trip was cancelled.') }}@if ($a->driver_extra !== null) {{ __('Check the driver pay.') }}@endif</span>
                    @endif
                    <span class="ms-auto flex items-center gap-2">
                        @if ($a->seen_at !== null)
                            <span class="rounded bg-emerald-100 px-2 py-0.5 text-[11px] font-semibold text-emerald-700" data-addition-seen>{{ __('Seen by :name', ['name' => (string) $a->seen_by]) }}</span>
                        @elseif ($mayWrite && $a->added_by_id !== $userId)
                            <button type="button" wire:click="markSeen({{ $a->id }})" class="rounded-lg bg-primary-400 px-3 py-1 text-xs font-semibold text-chrome-900 hover:bg-primary-500" data-mark-seen>{{ __('Seen') }}</button>
                        @else
                            <span class="rounded bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-700">{{ __('Waiting for customer service') }}</span>
                        @endif
                        @if ($a->invoice_sent_at !== null)
                            <span class="text-[11px] text-chrome-500">{{ __('Invoice sent') }}</span>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($mayWrite)
        <div class="flex flex-wrap gap-2">
            @foreach ($addable as $row)
                @if ($row['refusal'] === null)
                    <button type="button" wire:click="openAdd({{ $row['leg']->id }})"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-chrome-200 px-3 py-2 text-sm font-medium text-chrome-800 hover:bg-chrome-50" data-add-after="{{ $row['leg']->id }}">
                        + {{ __('Add to trip :ref', ['ref' => (string) $row['leg']->reference]) }}
                    </button>
                @else
                    <span class="text-xs text-chrome-500" data-add-refused="{{ $row['leg']->id }}">{{ $row['refusal'] }}</span>
                @endif
            @endforeach
        </div>
        @if ($addable !== [])
            <p class="mt-2 text-xs text-chrome-500">{{ __('For what the customer took after the trip ended: a new leg, extra time or an extra. It goes on the bill at once. Within :days days of the trip; after that only the owner.', ['days' => $days]) }}</p>
        @endif
    @endif
</div>
@endif

{{-- The add dialog --}}
@if ($adding !== null)
    @php $lbl = 'mb-1 block text-sm font-medium text-chrome-700'; @endphp
    <div class="fixed inset-0 z-50 flex items-end justify-center bg-chrome-900/40 p-0 sm:items-center sm:p-4" data-add-dialog>
        <div class="max-h-[92vh] w-full max-w-lg overflow-y-auto rounded-t-2xl bg-white p-5 shadow-xl sm:rounded-2xl" wire:keydown.escape="closeAdd">
            <div class="mb-4 flex items-start justify-between gap-3">
                <div>
                    <h3 class="text-base font-semibold text-chrome-900">{{ __('Add after trip :ref', ['ref' => (string) $adding->reference]) }}</h3>
                    <p class="text-xs text-chrome-500">{{ __('It goes on the bill now. Customer service is told.') }}</p>
                </div>
                <button type="button" wire:click="closeAdd" class="text-chrome-500 hover:text-chrome-800" aria-label="{{ __('Close') }}">✕</button>
            </div>

            <div class="mb-4 grid grid-cols-2 gap-2 sm:grid-cols-4">
                @foreach (['leg' => __('New leg'), 'time' => __('Extra time'), 'extra' => __('An extra'), 'other' => __('Something else')] as $value => $label)
                    <button type="button" wire:click="$set('kind', '{{ $value }}')"
                            class="rounded-lg border px-2 py-2 text-sm font-medium {{ $kind === $value ? 'border-primary-500 bg-primary-400 text-chrome-900' : 'border-chrome-200 text-chrome-700 hover:bg-chrome-50' }}" data-kind="{{ $value }}">{{ $label }}</button>
                @endforeach
            </div>

            <div class="space-y-3">
                @if ($kind === 'time')
                    <div>
                        <label class="{{ $lbl }}">{{ __('Hours') }} *</label>
                        <input type="number" step="0.25" min="0" wire:model.live.debounce.400ms="hours" class="o-input w-full">
                        @error('hours') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                @elseif ($kind === 'extra')
                    <div class="grid grid-cols-3 gap-3">
                        <div class="col-span-2">
                            <label class="{{ $lbl }}">{{ __('Extra') }} *</label>
                            <select wire:model.live="extraId" class="o-input w-full">
                                <option value="">{{ __('— Select —') }}</option>
                                @foreach ($extras as $e)<option value="{{ $e->id }}">{{ $e->name }}</option>@endforeach
                            </select>
                            @error('extraId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="{{ $lbl }}">{{ __('Quantity') }}</label>
                            <input type="number" min="1" max="99" wire:model.live.debounce.400ms="quantity" class="o-input w-full">
                            @error('quantity') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                @elseif ($kind === 'other')
                    <div>
                        <label class="{{ $lbl }}">{{ __('What was it?') }} *</label>
                        <input type="text" maxlength="100" wire:model="description" class="o-input w-full" placeholder="{{ __('e.g. Waiting at the hotel') }}">
                        @error('description') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                @else
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (['transfer' => __('Pick & drop'), 'chauffeur' => __('Chauffeur (hours)')] as $value => $label)
                            <button type="button" wire:click="$set('legType', '{{ $value }}')"
                                    class="rounded-lg border px-2 py-1.5 text-sm {{ $legType === $value ? 'border-primary-500 bg-primary-50 font-semibold text-chrome-900' : 'border-chrome-200 text-chrome-700' }}">{{ $label }}</button>
                        @endforeach
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('From') }} *</label>
                        <input type="text" wire:model="legFrom" class="o-input w-full">
                        @error('legFrom') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    @if ($legType === 'transfer')
                        <div>
                            <label class="{{ $lbl }}">{{ __('To') }} *</label>
                            <input type="text" wire:model="legTo" class="o-input w-full">
                            @error('legTo') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="{{ $lbl }}">{{ __('Started at') }} *</label>
                            <input type="datetime-local" wire:model="legStart" class="o-input w-full">
                            @error('legStart') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        @if ($legType === 'chauffeur')
                            <div>
                                <label class="{{ $lbl }}">{{ __('Hours') }} *</label>
                                <input type="number" step="0.25" min="0" wire:model="legHours" class="o-input w-full">
                                @error('legHours') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Car details') }} *</label>
                        <input type="text" maxlength="255" wire:model="legCarDetails" class="o-input w-full">
                        @error('legCarDetails') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="{{ $lbl }}">{{ __('Car') }}</label>
                            <select wire:model="legCar" class="o-input w-full">
                                <option value="">{{ __('— Select —') }}</option>
                                @foreach ($carOptions as $o)<option value="{{ $o['value'] }}">{{ $o['label'] }}</option>@endforeach
                            </select>
                            @error('legCar') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="{{ $lbl }}">{{ __('Driver') }}</label>
                            <select wire:model.live="legDriver" class="o-input w-full">
                                <option value="">{{ __('— Select —') }}</option>
                                @foreach ($driverOptions as $o)<option value="{{ $o['value'] }}">{{ $o['label'] }}</option>@endforeach
                            </select>
                            @error('legDriver') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                @endif

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="{{ $lbl }}">{{ __('Amount') }} (BD) *</label>
                        <input type="number" step="0.001" min="0" wire:model="amount" class="o-input w-full" data-addition-amount>
                        @error('amount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    @if ($kind === 'leg' ? $legDriver !== '' : $adding->driver_id !== null)
                        <div>
                            <label class="{{ $lbl }}">{{ $kind === 'leg' ? __('Driver pay for this trip') : __('Extra for the driver') }}</label>
                            <input type="number" step="0.001" min="0" wire:model="driverExtra" class="o-input w-full" placeholder="0">
                            <p class="mt-1 text-[11px] text-chrome-500">{{ __('Leave empty if the driver gets nothing extra.') }}</p>
                            @error('driverExtra') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif
                </div>

                <div>
                    <label class="{{ $lbl }}">{{ __('Note for customer service') }}</label>
                    <textarea rows="2" maxlength="1000" wire:model="note" class="o-input w-full" placeholder="{{ __('e.g. Customer asked the driver to wait one more hour') }}"></textarea>
                </div>
            </div>

            <div class="mt-5 flex justify-end gap-2">
                <button type="button" wire:click="closeAdd" class="rounded-lg border border-chrome-200 px-4 py-2 text-sm font-medium text-chrome-700 hover:bg-chrome-50">{{ __('Cancel') }}</button>
                <button type="button" wire:click="save" wire:loading.attr="disabled" class="o-btn-primary rounded-lg px-4 py-2 text-sm font-semibold" data-save-addition>{{ __('Add to the bill') }}</button>
            </div>
        </div>
    </div>
@endif
</div>
