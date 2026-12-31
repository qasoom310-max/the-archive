{{--
    Scan a bill. Step 1: take or choose a photo. Step 2: check what was read,
    with the photo beside it, and save. Built for a phone: one column, large
    buttons, and the camera opens straight from the "Take a photo" button.
--}}
@php
    $lbl = 'mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500';
    $money = static fn (float $v, ?string $code = null): string => \App\Erp\Money\Currencies::format($v, $code);
@endphp

<div class="mx-auto max-w-3xl p-4 sm:p-6"
     x-data="{
        busy: false, error: '', preview: '',
        async send(e) {
            const file = e.target.files[0];
            if (!file) return;
            this.busy = true; this.error = '';
            if (this.preview) URL.revokeObjectURL(this.preview);
            this.preview = URL.createObjectURL(file);
            const data = new FormData();
            data.append('file', file);
            try {
                const r = await fetch(@js(url('/app/limousine/expense/scan')), {
                    method: 'POST', body: data, credentials: 'same-origin',
                    headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Accept': 'application/json' },
                });
                const j = await r.json().catch(() => ({}));
                if (!r.ok) {
                    this.preview = '';
                    // The very same photo is already an expense: show its number large.
                    if (r.status === 409 && j.expense) {
                        await $wire.samePhoto(j.expense);
                        return;
                    }
                    this.error = (j.errors && Object.values(j.errors)[0][0]) || j.message || @js(__('Upload failed.'));
                    return;
                }
                await $wire.review(j.token);
            } catch (err) {
                this.error = err.message || @js(__('Upload failed.'));
                this.preview = '';
            } finally {
                this.busy = false; e.target.value = '';
            }
        },
     }">
    <x-form-breadcrumb :parent="__('Expenses')" :parent-url="url('/app/limousine/expense')" :current="__('Scan a bill')" />

    @if (! $available)
        <div class="rounded-2xl bg-white p-6 text-sm text-chrome-600 shadow-sm ring-1 ring-chrome-900/5" data-scan-unavailable>
            <p class="font-semibold text-chrome-800">{{ __('Bill scanning is not set up yet.') }}</p>
            <p class="mt-1">{{ __('It reads bills with Claude and needs the Claude API key. Add it in WhatsApp → Assistant settings, then come back.') }}</p>
        </div>
    @elseif (! $reviewing)
        <div class="rounded-2xl bg-white p-6 text-center shadow-sm ring-1 ring-chrome-900/5" data-scan-start>
            <h1 class="text-lg font-bold text-chrome-900">{{ __('Scan a bill') }}</h1>
            <p class="mx-auto mt-1 max-w-md text-sm text-chrome-500">{{ __('Take a photo of the bill. The date, supplier, amount and VAT are read for you to check. Arabic and English bills both work.') }}</p>

            {{-- First: whose bills are these. Chosen once, kept for the whole pile. --}}
            @if (! $driverChosen)
                <div class="mx-auto mt-5 max-w-md rounded-xl bg-primary-400/15 p-4 text-start ring-1 ring-primary-600/20" data-scan-driver-pick>
                    <label class="{{ $lbl }}">{{ __('Whose bills are these?') }} <span class="text-red-500">*</span></label>
                    <select wire:model.live="driver" class="o-input w-full">
                        <option value="">{{ __('Choose the driver…') }}</option>
                        @foreach ($drivers as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach
                        <option value="none">{{ __('Office bill, no driver') }}</option>
                    </select>
                    <p class="mt-2 text-xs text-chrome-500">{{ __('Choose once. Every bill you scan after that is saved under this driver until you change it.') }}</p>
                </div>
            @else
                <div class="mx-auto mt-5 flex max-w-md flex-wrap items-center gap-x-3 gap-y-1 rounded-xl bg-chrome-50 px-4 py-3 text-start" data-scan-driver>
                    <div class="min-w-0 flex-1">
                        <div class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Bills of') }}</div>
                        <div class="truncate text-base font-bold text-chrome-900">{{ $driverName }}</div>
                        <div class="text-xs text-chrome-500" data-scan-run>{{ __(':count saved · :total', ['count' => $savedCount, 'total' => $money($savedTotal, 'BHD')]) }}</div>
                    </div>
                    <button type="button" wire:click="changeDriver" class="o-btn-ghost text-sm ring-1 ring-chrome-200" data-scan-next-driver>{{ $savedCount > 0 ? __('Finished, next driver') : __('Change driver') }}</button>
                </div>

            <div class="mt-5 flex flex-col items-center gap-3 sm:flex-row sm:justify-center">
                <label class="o-btn-primary w-full cursor-pointer justify-center py-3 sm:w-auto" :class="busy ? 'pointer-events-none opacity-50' : ''">
                    <svg class="size-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M1 8a2 2 0 0 1 2-2h.93a2 2 0 0 0 1.664-.89l.812-1.22A2 2 0 0 1 8.07 3h3.86a2 2 0 0 1 1.664.89l.812 1.22A2 2 0 0 0 16.07 6H17a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8Zm13.5 3a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM10 14a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" clip-rule="evenodd"/></svg>
                    {{ __('Take a photo') }}
                    <input type="file" accept="image/jpeg,image/png,image/webp" capture="environment" class="hidden" @change="send($event)">
                </label>
                <label class="o-btn-ghost w-full cursor-pointer justify-center py-3 sm:w-auto" :class="busy ? 'pointer-events-none opacity-50' : ''">
                    {{ __('Choose a picture') }}
                    <input type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="send($event)">
                </label>
            </div>

            @endif

            <p x-show="busy" x-cloak class="mt-4 text-sm font-medium text-chrome-600">{{ __('Reading the bill… this takes a few seconds.') }}</p>
            <p x-show="error" x-cloak x-text="error" class="mt-4 text-sm font-medium text-red-600" role="alert"></p>
            @error('scan') <p class="mt-4 text-sm font-medium text-red-600">{{ $message }}</p> @enderror

            {{-- Under the buttons, where the thumb already is on a phone. --}}
            @if ($savedReference !== '')
                <p class="mx-auto mt-4 max-w-md rounded-lg bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-800" role="status" data-scan-saved>
                    {{ __('Saved as :ref. Take the next photo.', ['ref' => $savedReference]) }}
                </p>
            @endif

            {{-- The last scan was a bill already saved: its number, large, to
                 write on the paper before the next photo. --}}
            @if ($alreadyThere !== [])
                <div class="mx-auto mt-4 max-w-md rounded-xl border-2 border-amber-400 bg-amber-50 p-3 text-start text-amber-900" role="status" data-scan-already>
                    <p class="text-base font-bold">{{ __('Not saved: this bill is already in Expenses.') }}</p>
                    <ul class="mt-2 space-y-2">
                        @foreach ($alreadyThere as $a)
                            @include('limousine::partials.scan-saved-bill', ['bill' => $a, 'reason' => ''])
                        @endforeach
                    </ul>
                    <p class="mt-2 text-sm font-semibold">{{ __('Write this number on the paper, then take the next photo.') }}</p>
                </div>
            @endif

            <ul class="mx-auto mt-6 max-w-md space-y-1 text-start text-xs text-chrome-400">
                <li>{{ __('Lay the bill flat, in good light, with the whole bill in the picture.') }}</li>
                <li>{{ __('Nothing is saved until you check the figures and press Save.') }}</li>
            </ul>
        </div>
    @else
        <div class="grid gap-5 md:grid-cols-2" data-scan-review>
            <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
                <h1 class="text-base font-bold text-chrome-900">{{ __('Check what was read') }}</h1>
                <p class="mb-3 text-xs text-chrome-500">{{ __('Compare each box with the bill and correct anything that is wrong.') }}</p>

                {{-- The number a NEW bill gets. Left out when the bill is already
                     saved: the number to read then is the saved one, in the box below. --}}
                @if ($duplicates === [])
                    <p class="mb-3 flex flex-wrap items-baseline gap-x-2 rounded-lg bg-chrome-50 px-3 py-2" data-scan-reference>
                        <span class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Reference') }}</span>
                        <span class="text-base font-bold text-chrome-900" dir="ltr">{{ $nextReference }}</span>
                        <span class="text-xs text-chrome-400">{{ __('Given when you save.') }}</span>
                    </p>
                @endif

                @if ($duplicates !== [])
                    {{-- Already entered: the same photo or bill number cannot be saved
                         again; the same date and total (same supplier, or same driver)
                         needs a person's word; a pile entered again is stopped. --}}
                    <div @class([
                            'mb-3 rounded-xl border-2 p-3 text-sm',
                            'border-red-500 bg-red-50 text-red-900' => $duplicateBlocks,
                            'border-amber-400 bg-amber-50 text-amber-900' => ! $duplicateBlocks,
                         ]) role="alert" data-scan-duplicate="{{ $duplicateBlocks ? 'blocked' : 'confirm' }}">
                        <p class="text-base font-bold">{{ $duplicateBlocks ? __('This bill has already been scanned.') : __('This bill may already have been scanned.') }}</p>
                        <p class="mt-0.5 text-xs">{{ $duplicateBlocks ? __('It cannot be saved a second time.') : __('Open the saved bill and compare before you save.') }}</p>
                        @if ($duplicatePile > 0)
                            <p class="mt-2 text-sm font-semibold" data-scan-pile>{{ __(':count bills saved for this driver today repeat bills that were entered before. This pile of his papers is already in the system: stop, and check his page under Petty Cash. Only the owner can save another one.', ['count' => $duplicatePile]) }}</p>
                        @endif
                        <ul class="mt-2 space-y-2">
                            @foreach ($duplicates as $d)
                                @include('limousine::partials.scan-saved-bill', ['bill' => $d, 'reason' => $d['reason']])
                            @endforeach
                        </ul>
                        <p class="mt-2 text-sm font-semibold">{{ __('If it is the same paper, write this number on it.') }}</p>
                        @if (! $billPhoto)
                            {{-- The usual answer, one press: nothing saved, back to the camera. --}}
                            <button type="button" wire:click="sameBill" wire:loading.attr="disabled" @click="preview = ''" class="o-btn-primary mt-2 w-full justify-center py-2.5" data-scan-same-bill>{{ __('Same bill: take the next photo') }}</button>
                        @endif
                        @if (! $duplicateBlocks)
                            <label class="mt-3 flex items-start gap-2 font-semibold" data-scan-not-duplicate>
                                <input type="checkbox" wire:model="notDuplicate" class="mt-0.5 size-5 rounded border-amber-500 text-amber-600">
                                <span>{{ __('I checked: this is a different bill.') }}</span>
                            </label>
                            @if ($nextReference !== '')
                                <p class="mt-1 text-xs" data-scan-new-number>{{ __('A different bill is saved under a new number:') }} <span class="font-semibold" dir="ltr">{{ $nextReference }}</span></p>
                            @endif
                            @error('notDuplicate') <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p> @enderror
                        @endif
                        @error('duplicate') <p class="mt-1 text-xs font-medium text-red-700">{{ $message }}</p> @enderror
                    </div>
                @endif

                @if ($checkLines !== [])
                    <div class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800" data-scan-check>
                        @foreach ($checkLines as $line)<p>{{ $line }}</p>@endforeach
                    </div>
                @endif

                <div class="space-y-3">
                    <div data-scan-review-driver>
                        <label class="{{ $lbl }}">{{ __('Driver') }} <span class="text-red-500">*</span></label>
                        <select wire:model="driver" class="o-input w-full">
                            <option value="">{{ __('Choose the driver…') }}</option>
                            @foreach ($drivers as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach
                            <option value="none">{{ __('Office bill, no driver') }}</option>
                        </select>
                        @error('driver') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    @if ($openAdvances !== [])
                        <div class="rounded-lg bg-primary-400/15 p-3 ring-1 ring-primary-600/20" data-scan-advance>
                            <label class="{{ $lbl }}">{{ __('Paid from the cash this driver was given?') }} <span class="text-red-500">*</span></label>
                            <select wire:model="advance" class="o-input w-full">
                                <option value="">{{ __('Choose…') }}</option>
                                @foreach ($openAdvances as $a)
                                    <option value="{{ $a['id'] }}">{{ __('Yes, from :reference (given :date, :left left)', ['reference' => $a['reference'], 'date' => $a['date'], 'left' => $money($a['left'], 'BHD')]) }}</option>
                                @endforeach
                                <option value="none">{{ __('No, not from petty cash') }}</option>
                            </select>
                            <p class="mt-1 text-xs text-chrome-500">{{ __('Yes puts this bill on that petty cash, so what the driver still holds goes down.') }}</p>
                            @error('advance') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif
                    <div>
                        <label class="{{ $lbl }}">{{ __('Date') }} <span class="text-red-500">*</span></label>
                        <x-date-field wire:model.live="date" class="o-input w-full" />
                        @error('date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        @if ($dateMissing)
                            {{-- Nothing is filled in for the person: a date the reader was not sure of is typed from the paper. --}}
                            <div class="mt-2 rounded-lg bg-red-50 px-3 py-2.5 text-sm text-red-800 ring-1 ring-red-300" data-scan-date-unread>
                                <p class="font-semibold">{{ __('Type the date from the paper: day, month and year.') }}</p>
                                @if ($dateUnread)
                                    <p class="mt-0.5 text-xs">{{ __('The date on the photo could not be read for sure, so nothing is filled in. The bill cannot be saved without it.') }}</p>
                                @endif
                            </div>
                        @endif
                        @if ($dateProblem !== null)
                            {{-- A year read wrongly, or the day and the month swapped: settled before it is saved. --}}
                            <div class="mt-2 rounded-lg bg-amber-50 px-3 py-2.5 text-sm text-amber-900 ring-1 ring-amber-300" data-scan-date-check="{{ $dateProblem }}">
                                <p class="font-semibold">
                                    @if ($dateProblem === 'future')
                                        {{ __('This date is after today: :date.', ['date' => $dateWords]) }}
                                    @else
                                        {{ __('This date is more than 3 months ago: :date.', ['date' => $dateWords]) }}
                                    @endif
                                </p>
                                <p class="mt-0.5 text-xs">{{ __('Look at the day, the month and the year on the paper.') }}</p>
                                @foreach ($dateFixes as $fix)
                                    <button type="button" wire:click="useDate('{{ $fix['date'] }}')" wire:loading.attr="disabled" class="o-btn-primary mt-2 w-full justify-center py-2.5" data-scan-date-fix="{{ $fix['date'] }}">{{ __('Change it to :date', ['date' => $fix['words']]) }}</button>
                                @endforeach
                                @if ($dateProblem !== 'future')
                                    <label class="mt-3 flex items-start gap-2 font-semibold" data-scan-date-confirm>
                                        <input type="checkbox" wire:model="dateConfirmed" class="mt-0.5 size-5 rounded border-amber-500 text-amber-600">
                                        <span>{{ __('I looked at the paper: :date is right.', ['date' => $dateWords]) }}</span>
                                    </label>
                                    @error('dateConfirmed') <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p> @enderror
                                @endif
                            </div>
                        @endif
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Category') }}</label>
                        <select wire:model="category" class="o-input w-full">
                            @foreach ($categories as $option)<option value="{{ $option['value'] }}">{{ __($option['label']) }}</option>@endforeach
                        </select>
                        @error('category') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Paid to') }}</label>
                        <input type="text" wire:model.blur="payee" class="o-input w-full">
                        @error('payee') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div data-scan-bill-no>
                        <label class="{{ $lbl }}">{{ __('Bill number') }}</label>
                        <input type="text" wire:model.blur="bill_no" maxlength="60" dir="ltr" class="o-input w-full">
                        <p class="mt-1 text-xs text-chrome-500">{{ __('The invoice or receipt number printed on the bill. It stops the same bill being entered twice.') }}</p>
                        @error('bill_no') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-3" data-scan-currency>
                        <div>
                            <label class="{{ $lbl }}">{{ __('Currency') }}</label>
                            <select wire:model.live="currency" class="o-input w-full">
                                @foreach ($currencies as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach
                            </select>
                            @error('currency') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        @if ($foreign)
                            <div>
                                <label class="{{ $lbl }}">{{ __('1 :currency in BHD', ['currency' => $shownCurrency]) }}</label>
                                <input type="number" step="any" min="0" inputmode="decimal" wire:model.live.debounce.300ms="exchange_rate" class="o-input w-full">
                                @error('exchange_rate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="{{ $lbl }}">{{ __('Amount before VAT') }}@if ($foreign) ({{ $shownCurrency }})@endif <span class="text-red-500">*</span></label>
                            <input type="number" step="any" min="0" inputmode="decimal" wire:model.live.debounce.300ms="net_amount" class="o-input w-full">
                            @error('net_amount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="{{ $lbl }}">{{ __('VAT') }}</label>
                            <select wire:model.live="vat_rate" class="o-input w-full">
                                @foreach ($vatOptions as $option)<option value="{{ $option['value'] }}">{{ __($option['label']) }}</option>@endforeach
                            </select>
                            @error('vat_rate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <dl class="rounded-lg bg-chrome-50 px-3 py-2 text-sm" data-scan-totals>
                        @if ($foreign)
                            <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Total on the bill') }}</dt><dd class="tabular-nums text-chrome-700" dir="ltr">{{ $money($total, $shownCurrency) }}</dd></div>
                            <p class="mb-1 mt-2 border-t border-chrome-200 pt-2 text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Saved in BHD') }}</p>
                            <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Amount before VAT') }}</dt><dd class="tabular-nums text-chrome-700" dir="ltr">{{ $money($bhdNet, 'BHD') }}</dd></div>
                        @endif
                        <div class="flex justify-between"><dt class="text-chrome-500">{{ __('VAT amount') }}</dt><dd class="tabular-nums text-chrome-700" dir="ltr">{{ $money($bhdVat, 'BHD') }}</dd></div>
                        <div class="mt-1 flex justify-between font-bold"><dt class="text-chrome-800">{{ __('Total') }}</dt><dd class="tabular-nums text-chrome-900" dir="ltr">{{ $money($bhdTotal, 'BHD') }}</dd></div>
                    </dl>
                    <div>
                        <label class="{{ $lbl }}">{{ __('Notes') }}</label>
                        <textarea wire:model="notes" rows="2" class="o-input w-full"></textarea>
                        @error('notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>

                @if ($billPhoto)
                    {{-- A driver only sent a photo: the paper must be here before it counts. --}}
                    <label class="mt-4 flex items-start gap-3 rounded-xl border-2 border-amber-400 bg-amber-50 p-3 text-sm font-semibold text-amber-900" data-original-received>
                        <input type="checkbox" wire:model="originalReceived" class="mt-0.5 size-5 rounded border-amber-500 text-amber-600">
                        <span>{{ __('I have the ORIGINAL paper bill. It is needed for the VAT authority.') }}</span>
                    </label>
                    @error('originalReceived') <p class="mt-1 text-sm font-medium text-red-600">{{ $message }}</p> @enderror
                @endif

                @error('scan') <p class="mt-3 text-sm font-medium text-red-600">{{ $message }}</p> @enderror

                {{-- Stays at the bottom of a phone screen while the boxes scroll,
                     so saving never needs a scroll back up or down. --}}
                @if ($billPhoto)
                    <div x-ref="rejectBox" hidden class="mt-4 rounded-xl border border-red-200 bg-red-50 p-3" data-reject-box>
                        <label class="{{ $lbl }}">{{ __('Why is it rejected? You tell the driver in person.') }}</label>
                        <input type="text" wire:model="rejectReason" maxlength="500" class="o-input w-full">
                        @error('rejectReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        <button type="button" wire:click="rejectBill" class="mt-2 rounded-lg bg-red-600 px-3 py-1.5 text-sm font-semibold text-white">{{ __('Reject') }}</button>
                    </div>
                @endif

                <div class="sticky bottom-0 z-10 -mx-5 -mb-5 mt-4 space-y-2 rounded-b-2xl border-t border-chrome-100 bg-white p-3 md:static md:mx-0 md:mb-0 md:border-0 md:p-0" data-scan-actions>
                    <button type="button" wire:click="saveAndNext" wire:loading.attr="disabled" wire:target="save,saveAndNext" @disabled($duplicateBlocks) class="o-btn-primary w-full justify-center py-3 disabled:opacity-40">{{ __('Save and scan next') }}</button>
                    <div class="flex gap-2">
                        <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save,saveAndNext" @disabled($duplicateBlocks) class="o-btn-ghost flex-1 justify-center py-2.5 ring-1 ring-chrome-200 disabled:opacity-40">{{ __('Save and open it') }}</button>
                        @if ($billPhoto)
                            <button type="button" x-on:click="$refs.rejectBox.hidden = ! $refs.rejectBox.hidden" class="o-btn-ghost text-red-600" data-reject-toggle>{{ __('Reject') }}</button>
                        @else
                            <button type="button" wire:click="discard" wire:confirm="{{ __('Throw this scan away without saving it?') }}" @click="preview = ''" class="o-btn-ghost">{{ __('Discard') }}</button>
                        @endif
                    </div>
                </div>
            </div>

            <div class="rounded-2xl bg-white p-3 shadow-sm ring-1 ring-chrome-900/5">
                <p class="mb-2 px-2 text-xs font-semibold uppercase tracking-wide text-chrome-400">{{ __('The bill') }}</p>
                @if ($billPhoto)
                    <a href="{{ $billPhoto }}" target="_blank" rel="noopener" data-driver-bill-photo>
                        <img src="{{ $billPhoto }}" alt="{{ __('The bill') }}" class="w-full rounded-lg">
                    </a>
                @endif
                <template x-if="preview">
                    <img :src="preview" alt="{{ __('The bill') }}" class="w-full rounded-lg">
                </template>
                <template x-if="!preview">
                    <p class="px-2 py-6 text-center text-xs text-chrome-400">{{ __('The photo is kept with the expense when you save.') }}</p>
                </template>
            </div>
        </div>
    @endif
</div>
