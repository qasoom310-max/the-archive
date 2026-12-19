{{--
    Pay one name from the Money to pay list. Tick the trips being paid, say
    how and when, add the photo or file of the transfer, save.

    The proof is posted straight to PaymentProofController (not through
    Livewire's temporary uploads) and comes back as a token.
--}}
@php
    $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $lbl = 'mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500';
    $kinds = [
        'driver' => __('Outside driver'),
        'company' => __('Other company'),
        'agent' => __('Brought the job'),
    ];
    $methodLabels = ['transfer' => __('Bank transfer'), 'benefit' => __('Benefit'), 'cash' => __('Cash')];
    $tripsLabel = static fn (int $n): string => $n === 1 ? __('1 trip') : __(':count trips', ['count' => $n]);
@endphp

<div class="mx-auto max-w-2xl p-4 sm:p-6" data-money-pay
     x-data="{
        busy: false, error: '',
        async send(e) {
            const file = e.target.files[0];
            if (!file) return;
            this.busy = true; this.error = '';
            const data = new FormData();
            data.append('file', file);
            try {
                const r = await fetch(@js(url('/app/limousine/money_to_pay/proof')), {
                    method: 'POST', body: data, credentials: 'same-origin',
                    headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Accept': 'application/json' },
                });
                const j = await r.json().catch(() => ({}));
                if (!r.ok) {
                    this.error = (j.errors && Object.values(j.errors)[0][0]) || j.message || @js(__('Upload failed.'));
                    return;
                }
                await $wire.attachProof(j.token);
            } catch (err) {
                this.error = err.message || @js(__('Upload failed.'));
            } finally {
                this.busy = false; e.target.value = '';
            }
        },
     }">
    <x-form-breadcrumb :parent="__('Money to pay')" :parent-url="url('/app/limousine/money_to_pay')" :current="$payee !== null ? __('Pay :name', ['name' => $payee['name']]) : __('Pay')" />

    @if ($payee === null)
        <div class="rounded-2xl bg-white p-6 text-sm text-chrome-600 shadow-sm ring-1 ring-chrome-900/5" data-nothing-waiting>
            <p class="font-semibold text-chrome-800">{{ __('Nothing is waiting for this name.') }}</p>
            <p class="mt-1">{{ __('It may have been paid a moment ago. Go back to the list to see who is waiting.') }}</p>
            <a href="{{ url('/app/limousine/money_to_pay') }}" wire:navigate class="o-btn-primary mt-4 inline-flex text-sm">{{ __('Money to pay') }}</a>
        </div>
    @else
        <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5 sm:p-6">
            <div class="text-xs text-chrome-500">{{ $kinds[$payee['kind']] ?? $payee['kind'] }}@if ($payee['phone'] !== '') · <span dir="ltr">{{ $payee['phone'] }}</span>@endif</div>
            <h1 class="mt-1 text-xl font-bold tracking-tight text-chrome-900">{{ __('Pay :name', ['name' => $payee['name']]) }}</h1>
            <div class="mt-3 flex flex-wrap items-baseline gap-x-3">
                <span class="text-3xl font-bold tracking-tight text-chrome-900" data-pay-total>{{ $money($total) }}</span>
                <span class="text-sm font-medium text-chrome-600" data-pay-count>{{ $tripsLabel($count) }}</span>
            </div>

            {{-- What Monday's pay list decided about this name. --}}
            @if ($wait !== null)
                <div class="mt-3 rounded-lg border border-amber-400 px-3 py-2 text-sm text-amber-600" data-pay-wait>
                    <p class="font-semibold">{{ __('The owner asked to wait with this name until :day.', ['day' => $wait->until->translatedFormat('D j M')]) }}</p>
                    <p class="mt-0.5 text-xs">{{ __('Reason: :reason', ['reason' => $wait->reason]) }}</p>
                    <p class="mt-0.5 text-xs">{{ __('It cannot be paid until then. The owner can end the wait on Monday\'s pay list.') }}</p>
                </div>
            @elseif ($yes !== null)
                <p class="mt-3 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-pay-yes>
                    @if ($yes['at'] === null)
                        {{ __('The owner said yes to :amount.', ['amount' => $money($yes['amount'])]) }}
                    @elseif ($yes['in_parts'])
                        {{ __('The owner said yes to :amount. The first yes was on :day.', ['amount' => $money($yes['amount']), 'day' => $yes['at']->translatedFormat('D j M')]) }}
                    @else
                        {{ __('The owner said yes to :amount on :day.', ['amount' => $money($yes['amount']), 'day' => $yes['at']->translatedFormat('D j M')]) }}
                    @endif
                </p>
            @elseif ($noYesYet)
                <p class="mt-3 rounded-lg border border-amber-400 px-3 py-2 text-sm text-amber-600" data-pay-no-yes>{{ __('The owner has not said yes to this name yet. It is waiting on Monday\'s pay list.') }}</p>
            @endif

            {{-- The trips: all ticked to begin with. --}}
            <div class="mt-4 divide-y divide-chrome-100 rounded-xl ring-1 ring-chrome-200" data-pay-lines>
                @foreach ($payee['lines'] as $line)
                    <label class="flex cursor-pointer items-start gap-3 px-3 py-2.5 text-sm" wire:key="line-{{ $line['id'] }}" data-line="{{ $line['id'] }}">
                        <input type="checkbox" wire:model.live="ticked.{{ $line['id'] }}" class="mt-0.5 size-4 rounded border-chrome-300 text-primary-600">
                        <span class="min-w-0 flex-1">
                            <span class="block text-chrome-800">
                                @if ($line['date'] !== '') <span class="font-medium">{{ $line['date'] }}</span> · @endif
                                @if ($line['reference'] !== '') #{{ $line['reference'] }} · @endif
                                {{ $line['route'] }}
                            </span>
                            @if ($line['customer'] !== '')
                                <span class="block text-xs text-chrome-500">{{ $line['customer'] }}</span>
                            @endif
                            @if ($line['part'])
                                <span class="block text-xs text-chrome-500">{{ __('Part of this trip is already paid. The trip is :amount in all.', ['amount' => $money($line['full'])]) }}</span>
                            @endif
                            @if ($line['note'] !== '')
                                <span class="block text-xs text-amber-600">{{ $line['note'] }}</span>
                            @endif
                            {{-- With a yes standing: say which trips it did not see. --}}
                            @if ($yes !== null && ! isset($yes['lines'][$line['id']]))
                                <span class="block text-xs text-amber-600" data-after-yes>{{ __('Came after the owner\'s yes. It waits for the next list.') }}</span>
                            @elseif ($yes !== null && $yes['lines'][$line['id']] < $line['amount'])
                                <span class="block text-xs text-amber-600" data-over-yes>{{ __('The owner\'s yes covers :amount of this. The amount went up after it.', ['amount' => $money($yes['lines'][$line['id']])]) }}</span>
                            @endif
                        </span>
                        <span class="font-semibold text-chrome-900">{{ $money($line['amount']) }}</span>
                    </label>
                @endforeach
            </div>
            <p class="mt-2 text-xs text-chrome-500">{{ __('Untick a trip to pay only part. The rest stays on the list.') }}</p>
            @error('ticked') <p class="mt-2 rounded-lg border border-red-300 px-3 py-2 text-xs font-medium text-red-600" data-pay-error>{{ $message }}</p> @enderror

            <div class="mt-5 space-y-5">
                <div>
                    <span class="{{ $lbl }}">{{ __('Paid how?') }}</span>
                    <div class="flex flex-wrap gap-2" data-pay-methods>
                        @foreach ($methods as $m)
                            <label class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm font-medium {{ $method === $m ? 'border-primary-400 bg-primary-400 text-chrome-900' : 'border-chrome-200 bg-white text-chrome-700 hover:bg-chrome-50' }}">
                                <input type="radio" wire:model.live="method" value="{{ $m }}" class="size-4 border-chrome-300 text-primary-600">
                                {{ $methodLabels[$m] ?? $m }}
                            </label>
                        @endforeach
                    </div>
                    @if ($method === 'cash')
                        <p class="mt-2 text-xs text-chrome-500">{{ __('Cash is only noted here as the way it was paid. The petty cash is not changed.') }}</p>
                    @endif
                    @error('method') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="{{ $lbl }}" for="pay-paid-on">{{ __('Paid on') }}</label>
                    <input id="pay-paid-on" type="date" wire:model="paidOn" max="{{ now()->toDateString() }}" class="o-input w-full sm:w-56">
                    @error('paidOn') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                <div data-pay-proof>
                    <span class="{{ $lbl }}">{{ __('Proof') }} <span class="text-red-500">*</span></span>
                    @if ($proofToken !== '')
                        <div class="flex flex-wrap items-center gap-2 rounded-lg border border-emerald-400 px-3 py-2 text-sm">
                            <span class="min-w-0 flex-1 truncate font-medium text-emerald-600" data-proof-name>{{ __('Added: :name', ['name' => $proofName]) }}</span>
                            <label class="o-btn-ghost cursor-pointer px-2 py-1 text-xs ring-1 ring-chrome-200">
                                {{ __('Replace') }}
                                <input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" class="hidden" x-on:change="send($event)" :disabled="busy">
                            </label>
                            <button type="button" wire:click="removeProof" class="text-xs font-medium text-red-600 hover:underline">{{ __('Remove') }}</button>
                        </div>
                    @else
                        <label class="flex cursor-pointer items-center justify-center gap-2 rounded-lg border border-dashed border-chrome-300 px-3 py-4 text-sm font-medium text-chrome-700 hover:bg-chrome-50" :class="busy && 'opacity-60'">
                            <span x-show="!busy">{{ __('Add a photo of the transfer') }}</span>
                            <span x-show="busy" x-cloak>{{ __('Sending…') }}</span>
                            <input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" class="hidden" x-on:change="send($event)" :disabled="busy" data-proof-input>
                        </label>
                    @endif
                    <p class="mt-1 text-xs text-chrome-500">{{ __('Needed to save. No proof, no payment. A photo or the PDF from the bank. For cash, a photo of the paper he signed.') }}</p>
                    <p class="mt-1 text-xs text-red-600" x-show="error" x-text="error" x-cloak></p>
                    @error('proof') <p class="mt-1 text-xs text-red-600" data-proof-error>{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="{{ $lbl }}" for="pay-note">{{ __('Note') }}</label>
                    <input id="pay-note" type="text" wire:model="note" maxlength="500" class="o-input w-full">
                    @error('note') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                <a href="{{ url('/app/limousine/money_to_pay') }}" wire:navigate class="o-btn-ghost text-sm">{{ __('Back') }}</a>
                <button type="button" wire:click="save" wire:loading.attr="disabled" @disabled($count === 0 || $wait !== null) class="o-btn-primary text-sm disabled:opacity-50" data-save-payment>
                    {{ __('Save payment') }} · {{ $money($total) }}
                </button>
            </div>
        </div>

        <p class="mt-3 text-xs text-chrome-500">{{ __('A payment is never deleted. A mistake is cancelled with a reason.') }}</p>
    @endif
</div>
