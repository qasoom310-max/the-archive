{{-- Email a customer their coupon balance: one paper for everything they hold.
     Opened with the `open-coupon-balance-send` event from the Coupons page, the
     bookings list and the rental orders list. --}}
<div>
    @if ($holding)
        @php $money = fn ($v) => \App\Erp\Views\ValueFormat::money($v); @endphp
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4"
             wire:key="balance-send-{{ $customerId }}"
             x-data x-on:keydown.escape.window="$wire.close()">
            <div class="flex min-h-full items-center justify-center">
                <div class="w-full max-w-md rounded-2xl bg-white p-5 text-start shadow-pop sm:p-6" data-coupon-balance-send-box>
                    <h2 class="text-base font-bold text-chrome-900">{{ __('Send the coupon balance') }}</h2>
                    <p class="mt-1 break-words text-sm text-chrome-500">
                        <bdi>{{ $holding->name() ?: __('No customer') }}</bdi> ·
                        <span class="font-semibold text-emerald-700">{{ $money($holding->balance()) }}</span>
                        {{ __('left to use') }}
                    </p>

                    @if ($sentTo !== '')
                        <p class="mt-4 rounded-lg bg-emerald-50 px-3 py-2.5 text-sm font-medium text-emerald-800 ring-1 ring-emerald-200" data-coupon-balance-sent>
                            {{ __('Sent to :email.', ['email' => $sentTo]) }}
                        </p>
                        <div class="mt-5 flex justify-end">
                            <button type="button" wire:click="close" class="o-btn-primary text-sm">{{ __('Close') }}</button>
                        </div>
                    @else
                        @if ($holding->sentAt())
                            <p class="mt-3 rounded-lg bg-chrome-100 px-3 py-2 text-xs text-chrome-600">
                                {{ __('Already sent to :email on :date.', [
                                    'email' => $holding->sentTo(),
                                    'date' => $holding->sentAt()->isoFormat('DD-MMM-YY HH:mm'),
                                ]) }}
                                @if ($holding->changedSinceSent())
                                    <span class="font-medium text-amber-800">{{ __('The balance has changed since then.') }}</span>
                                @endif
                            </p>
                        @endif

                        <div class="mt-4">
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Email') }} *</label>
                            <input type="email" wire:model="email" class="o-input w-full" placeholder="{{ __('name@example.com') }}" data-coupon-balance-email>
                            @error('email') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            <p class="mt-1 text-xs text-chrome-400">
                                {{ __('Filled in from the customer — correct it here if the coupon should go elsewhere.') }}
                            </p>
                        </div>

                        <p class="mt-3 text-[11px] text-chrome-400">
                            {{ __('One paper (PDF) goes out with everything this customer holds: the balance left, where it came from and where it was used.') }}
                        </p>

                        <div class="mt-5 flex justify-end gap-2">
                            <button type="button" wire:click="close" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                            <button type="button" wire:click="send" wire:loading.attr="disabled" wire:target="send" class="o-btn-primary text-sm" data-coupon-balance-send>
                                {{ $holding->sentAt() ? __('Send again') : __('Send') }}
                            </button>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
