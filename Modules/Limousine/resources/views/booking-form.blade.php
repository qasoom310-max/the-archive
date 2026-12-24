<div class="mx-auto max-w-5xl p-4 sm:p-6">
    <x-form-breadcrumb :parent="__('Bookings')" :parent-url="url('/app/limousine/booking')" :current="$isEditing ? ($reference ?: __('Booking')) : __('New booking')" />

    @php
        $statusBadge = [
            'queue' => 'bg-amber-100 text-amber-700',
            'confirmed' => 'bg-sky-100 text-sky-700',
            'active' => 'bg-indigo-100 text-indigo-700',
            'completed' => 'bg-emerald-100 text-emerald-700',
            'cancelled' => 'bg-red-100 text-red-700',
        ][$status] ?? 'bg-chrome-200 text-chrome-700';
        $lbl = 'mb-1 block text-sm font-medium text-chrome-700';
    @endphp

    @if ($isEditing)
        <div x-data="{ askingCancel: false }"
            class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/[0.06]">
            <div class="flex items-center gap-3">
                <span class="text-sm font-semibold text-chrome-800">{{ $reference }}</span>
                <span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide {{ $statusBadge }}">{{ __(ucfirst($status)) }}</span>
                <span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide {{ \Modules\Limousine\Models\LimoBooking::paymentBadgeClass($paymentState) }}" data-payment-state="{{ $paymentState }}">{{ \Modules\Limousine\Models\LimoBooking::paymentLabel($paymentState) }}</span>
                @if ($fromWebsite)
                    <span class="rounded bg-violet-100 px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-violet-700" data-from-website>{{ __('Booked on the website') }}</span>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2">
                {{-- One trip at a time: Start and Complete act on the earliest trip
                     still open and name it, so ending the first trip of a booking
                     never closes the ones still to run. --}}
                @if (($nextStep['action'] ?? null) === 'confirm')
                    <button wire:click="confirm" class="o-btn-primary text-sm">{{ __('Confirm') }}</button>
                @elseif (($nextStep['action'] ?? null) === 'start')
                    <button wire:click="start" class="o-btn-primary text-sm" data-next-step="start">{{ __('Start trip :trip', ['trip' => $nextStep['trip']]) }}</button>
                @elseif (($nextStep['action'] ?? null) === 'complete')
                    <button wire:click="complete" class="o-btn-primary text-sm" data-next-step="complete">{{ __('Complete trip :trip', ['trip' => $nextStep['trip']]) }}</button>
                @endif
                @if ($status !== 'cancelled')
                    <button wire:click="createInvoice" class="o-btn-ghost text-sm">{{ __('Create invoice') }}</button>
                @endif
                {{-- A part-paid booking is settled by taking the rest, not by a flag. --}}
                @if ($paymentState === 'unpaid')
                    <button wire:click="markPaid" class="o-btn-ghost text-sm">{{ __('Mark paid') }}</button>
                @elseif ($paymentState === 'paid')
                    <button wire:click="markUnpaid" class="o-btn-ghost text-sm">{{ __('Mark unpaid') }}</button>
                @endif
                @if (! in_array($status, ['completed', 'cancelled'], true))
                    {{-- Asked in the page rather than through `wire:confirm`, which
                         hands the browser its own dialog: on an action already
                         called "Cancel", the OS buttons read "Cancel" and "OK" —
                         one of which looks like it means "don't cancel". The
                         office asked for a plain Yes / No. Dismiss sits at the
                         start, the action at the end, like every other dialog. --}}
                    <button type="button" x-on:click="askingCancel = true" class="text-sm font-medium text-red-600 hover:underline">{{ __('Cancel') }}</button>
                @endif
                @if ($canEmailCancellation)
                    <button type="button" wire:click="emailCancellation"
                        wire:confirm="{{ __('Send the customer a cancellation email for the cancelled trips of this booking?') }}"
                        wire:loading.attr="disabled" data-email-cancellation
                        class="o-btn-ghost text-sm">{{ __('Email cancellation') }}</button>
                @endif
                @if ($status === 'cancelled')
                    <button type="button" wire:click="restoreBooking"
                        wire:confirm="{{ __('Put this booking back in the queue?') }}"
                        wire:loading.attr="disabled" data-restore-booking
                        class="o-btn-primary text-sm">{{ __('Restore to queue') }}</button>
                @endif
            </div>
            @error('start')
                <p class="w-full text-sm text-red-600" data-start-error>{{ $message }}</p>
            @enderror
            @error('restore')
                <p class="w-full text-sm text-red-600">{{ $message }}</p>
            @enderror

            @if (! in_array($status, ['completed', 'cancelled'], true))
                <div x-cloak x-show="askingCancel" class="fixed inset-0 z-50 flex items-center justify-center p-4"
                    x-on:keydown.escape.window="askingCancel = false">
                    <div class="absolute inset-0 bg-chrome-900/40" x-on:click="askingCancel = false"></div>
                    <div class="relative w-full max-w-sm rounded-xl bg-white p-5 shadow-pop ring-1 ring-chrome-900/5">
                        <h3 class="text-sm font-semibold text-chrome-800">{{ __('Cancel this booking?') }}</h3>
                        @if (app(\App\Erp\Mail\CustomerMailer::class)->enabled())
                            <p class="mt-2 text-xs text-chrome-500" data-cancel-email-note>{{ __('If the customer has an email address, they will be told by email.') }}</p>
                        @endif
                        <div class="mt-5 flex items-center justify-between gap-3">
                            <button type="button" x-on:click="askingCancel = false" class="o-btn-ghost text-sm">{{ __('No') }}</button>
                            <button type="button" x-on:click="askingCancel = false; $wire.cancelBooking()" wire:loading.attr="disabled"
                                class="rounded-lg bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-700">{{ __('Yes') }}</button>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    @endif

    {{-- Who drives and in which car, with the trip's own buttons (assign,
         start, complete, end for the driver): operations open bookings from
         their task list and must be able to finish the job from here. --}}
    @if ($isEditing)
        @livewire(\Modules\Limousine\Livewire\TripCrewPanel::class, ['booking' => $id], key('trip-crew-' . $id))
    @endif

    {{-- What the customer took after a trip ended (operations add it, customer service sees it). --}}
    @if ($isEditing)
        @livewire(\Modules\Limousine\Livewire\TripAdditionsPanel::class, ['booking' => $id], key('trip-additions-' . $id))
    @endif

    @php
        $lockedIds = [...($lock['locked'] ?? []), ...($lock['partial'] ?? [])];
        $hasLock = $lockedIds !== [];
        $frozen = $hasLock && ! ($lock['mayCorrect'] ?? false);
    @endphp
    {{-- Closed trips (completed more than two days ago, or cancelled). An active trip is open (2026-12-17). --}}
    @if ($hasLock)
        <div class="mb-4 flex items-start gap-3 rounded-2xl border px-4 py-3 text-sm {{ $frozen ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-sky-300 bg-sky-50 text-sky-900' }}" data-booking-locked>
            <span class="text-lg">🔒</span>
            <div>
                @if ($frozen)
                    <p class="font-semibold">{{ __('This booking has closed trips (completed more than two days ago, or cancelled), so their details are locked.') }}</p>
                    <p class="mt-0.5">{{ __('You can still write comments, add a new trip and take payments. Only the owner or the accountant can change the locked details.') }}</p>
                @else
                    <p class="font-semibold">{{ __('This booking has closed trips (completed more than two days ago, or cancelled).') }}</p>
                    <p class="mt-0.5">{{ __('You can correct them because you are the owner or the accountant. Write the reason before saving; it is kept in the activity log.') }}</p>
                @endif
            </div>
        </div>
    @endif

    {{-- A completed trip stays open for two days after it ended (the owner's rule, 2026-12-10). --}}
    @foreach ($lock['closing'] ?? [] as $closing)
        <div class="mb-4 flex items-start gap-3 rounded-2xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm text-emerald-900" data-trip-closing>
            <span class="text-lg">⏳</span>
            <p>{{ __('Trip :ref is completed. It can still be changed until :until, then it closes.', ['ref' => $closing['ref'], 'until' => $closing['until']]) }}</p>
        </div>
    @endforeach

    {{-- ── Customer & passenger ── --}}
    <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06] sm:p-6">
        <h2 class="mb-4 text-sm font-semibold text-chrome-800">{{ __('Customer & passenger') }}</h2>
        <fieldset @disabled($frozen) class="grid grid-cols-1 gap-4 sm:grid-cols-2 disabled:opacity-70" data-customer-fields>
            <div>
                <div class="mb-1 flex items-center justify-between gap-2">
                    <label class="block text-sm font-medium text-chrome-700">{{ __('Customer') }} *</label>
                    <button type="button" wire:click="openCustomerModal" class="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs font-medium text-primary-700 hover:bg-primary-50">
                        <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor"><path d="M10 5a1 1 0 0 1 1 1v3h3a1 1 0 1 1 0 2h-3v3a1 1 0 1 1-2 0v-3H6a1 1 0 1 1 0-2h3V6a1 1 0 0 1 1-1Z"/></svg>
                        {{ __('New customer') }}
                    </button>
                </div>
                {{-- .live so picking a customer fills the passenger block straight
                     away. Searchable because this is every customer there has ever
                     been: scrolling to a name you already know is not a way to
                     pick it. --}}
                <x-searchable-select wire:model.live="customer_id" class="o-input w-full"
                    :options="collect($customers)->map(fn ($c) => [
                        'value' => $c->id,
                        'label' => $c->name . ($c->phone ? ' · ' . $c->phone : ''),
                    ])->all()"
                    :search-placeholder="__('Search name or number…')" />
                @error('customer_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="{{ $lbl }}">{{ __('Booking type') }}</label>
                <select wire:model="booking_type" class="o-input w-full">
                    <option value="">{{ __('— Select —') }}</option>
                    @foreach ($bookingTypes as $opt)<option value="{{ $opt['value'] }}">{{ __($opt['label']) }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="{{ $lbl }}">{{ __('Company reference') }}</label>
                <input type="text" wire:model="company_reference" class="o-input w-full">
            </div>
            <div>
                <label class="{{ $lbl }}">{{ __('PAX name') }} *</label>
                <input type="text" wire:model="pax_name" class="o-input w-full">
                @error('pax_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="{{ $lbl }}">{{ __('PAX contact') }}</label>
                <input type="text" wire:model="pax_contact" class="o-input w-full">
            </div>
            <div>
                <label class="{{ $lbl }}">{{ __('Flight number') }}</label>
                <input type="text" wire:model="flight_number" class="o-input w-full">
            </div>
            {{-- Meet & greet: someone waits for the passenger holding a name. The
                 price is added to the booking's total, so the invoice follows. --}}
            <div class="sm:col-span-2" data-meet-greet>
                <label class="inline-flex items-center gap-2 text-sm font-medium text-chrome-800">
                    <input type="checkbox" wire:model.live="meet_greet" class="rounded border-chrome-300 text-primary-600">
                    {{ __('Meet & greet') }}
                </label>
                @if ($meet_greet)
                    <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2" data-meet-greet-fields>
                        <div>
                            <label class="{{ $lbl }}">{{ __('Name to meet') }} *</label>
                            <input type="text" wire:model="meet_greet_name" class="o-input w-full">
                            @error('meet_greet_name') <p class="mt-1 text-xs text-red-600">{{ __('Type the name to meet.') }}</p> @enderror
                        </div>
                        <div>
                            <label class="{{ $lbl }}">{{ __('Meet & greet price (BHD)') }} *</label>
                            <input type="number" step="any" min="0" wire:model.blur="meet_greet_price" class="o-input w-full" dir="ltr">
                            @error('meet_greet_price') <p class="mt-1 text-xs text-red-600">{{ __('Type the price (0 or more).') }}</p> @enderror
                            <p class="mt-1 text-xs text-chrome-500">{{ __('Added to the booking total. You can change it.') }}</p>
                        </div>
                    </div>
                @endif
            </div>
            <div>
                <label class="{{ $lbl }}">{{ __('Email') }}</label>
                <input type="email" wire:model="email" class="o-input w-full">
                @error('email') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="{{ $lbl }}">{{ __('Requested by') }} *</label>
                <input type="text" wire:model="requested_by" class="o-input w-full">
                @error('requested_by') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="{{ $lbl }}">{{ __('Prepared by') }}</label>
                {{-- Stamped from the signed-in user. No wire:model: the property is
                     #[Locked], so binding it would only invite a tampering error. --}}
                <input type="text" value="{{ $prepared_by }}" readonly tabindex="-1"
                       class="o-input w-full cursor-not-allowed opacity-70">
                <p class="mt-1 text-xs text-chrome-500">{{ __('Recorded automatically from your account.') }}</p>
            </div>
            <div>
                <label class="{{ $lbl }}">{{ __('Units') }} *</label>
                <input type="number" min="1" max="100" step="1" wire:model.live.debounce.300ms="units" class="o-input w-full">
                @error('units') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                <p class="mt-1 text-xs text-chrome-500">{{ __('The price of every trip is multiplied by this. 2 cars for the same trip = 2.') }}</p>
            </div>
        </fieldset>
        {{-- Comments stay open on a locked booking. --}}
        <div class="mt-4">
            <label class="{{ $lbl }}">{{ __('Comments') }}</label>
            <textarea wire:model="notes" rows="2" class="o-input w-full"></textarea>
        </div>
    </div>

    {{-- ── Trip legs ── --}}
    <div class="mt-5">
        {{-- No car on the booking sheet at all: the vehicle is unknown when the
             trip is taken and is assigned from the Bookings list (Queue tab).
             Quotations include this partial without the flag and keep theirs. --}}
        @include('limousine::partials.legs', ['showCar' => false, 'calendar' => true])
    </div>

    {{-- Change the time of an active trip the driver has not started yet. --}}
    @if ($retimeLegId !== null)
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" data-retime-dialog
            x-data x-on:keydown.escape.window="$wire.closeRetime()">
            <div class="absolute inset-0 bg-chrome-900/40" wire:click="closeRetime"></div>
            <div class="relative w-full max-w-sm rounded-xl bg-white p-5 shadow-pop ring-1 ring-chrome-900/5">
                <h3 class="text-sm font-semibold text-chrome-800">{{ __('Change date & time') }}</h3>
                <p class="mt-1 text-xs text-chrome-500">{{ __('Only the date and time change, unless you take the car and driver off below. The price stays as it is.') }}</p>
                <div class="mt-4">
                    <label class="{{ $lbl }}">{{ __('Date & time') }}</label>
                    <x-date-field type="datetime-local" calendar wire:model="retimeStartAt" class="o-input w-full" />
                    @error('retimeStartAt') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <label class="mt-4 flex items-start gap-2 rounded-lg border border-chrome-200 p-3 text-sm text-chrome-700" data-retime-release>
                    <input type="checkbox" wire:model.live="retimeReleaseDriver" class="mt-0.5 rounded border-chrome-300">
                    <span>
                        {{ __('Take the car and driver off for now') }}
                        <span class="block text-xs text-chrome-500">{{ __('The trip goes back to the queue with no car or driver, and you name them nearer the time.') }}</span>
                    </span>
                </label>
                <p class="mt-3 text-xs text-amber-700">{{ $retimeReleaseDriver ? __('Tell the driver he is no longer on this trip.') : __('Tell the driver the new time.') }}</p>
                <div class="mt-5 flex items-center justify-between gap-3">
                    <button type="button" wire:click="closeRetime" class="o-btn-ghost text-sm">{{ __('Back') }}</button>
                    <button type="button" wire:click="saveRetime" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-retime-save>{{ __('Save new time') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- ── Payment & total ── --}}
    <div class="mt-5 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06] sm:p-6">
        <h2 class="mb-4 text-sm font-semibold text-chrome-800">{{ __('Payment') }}</h2>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <label class="{{ $lbl }}">{{ __('Advance (BHD)') }}</label>
                <input type="number" step="0.001" min="0" placeholder="0" wire:model.live="advance" class="o-input w-full">
                {{-- Credit from a cancelled trip counts as money already taken, so
                     applying it raises the advance and the balance falls through the
                     same path a cash payment takes. --}}
                {{-- What the customer on this booking holds in coupons, as ONE
                     amount (the owner's decision, 2026-12-24): offered here so
                     nobody has to know it is there or type a code per trip. --}}
                @if ($customerCouponBalance > 0.001)
                    @php $holderName = $customerCoupons?->name() ?: __('This customer'); @endphp
                    @if ($couponBalanceOn)
                        <div class="mt-2 rounded-lg bg-emerald-50 px-3 py-2.5 ring-1 ring-emerald-200" data-coupon-balance="on">
                            <div class="flex items-start justify-between gap-3">
                                <p class="min-w-0 text-sm font-semibold text-emerald-800">
                                    @if ($couponCredit > 0)
                                        {{ __(':amount comes off this booking from the coupon balance.', ['amount' => \App\Erp\Views\ValueFormat::money($couponCredit)]) }}
                                    @else
                                        {{ __('The coupon balance will be used on this booking.') }}
                                    @endif
                                </p>
                                <button type="button" wire:click="dropCouponBalance" class="shrink-0 text-xs font-medium text-chrome-600 underline hover:text-chrome-900" data-coupon-balance-drop>{{ __('Do not use') }}</button>
                            </div>
                            <p class="mt-0.5 text-xs text-emerald-800">
                                @if ($couponCredit > 0)
                                    {{ __('Taken when you save. :left stays with :customer for next time.', [
                                        'left' => \App\Erp\Views\ValueFormat::money(max(0, $customerCouponBalance - $couponCredit)),
                                        'customer' => $holderName,
                                    ]) }}
                                @else
                                    {{ __('Nothing is owed here yet. It comes off as soon as there is a price to pay.') }}
                                @endif
                            </p>
                        </div>
                    @else
                        <div class="mt-2 flex items-center justify-between gap-3 rounded-lg bg-amber-50 px-3 py-2.5 ring-1 ring-amber-200" data-coupon-balance="offer">
                            <div class="min-w-0">
                                <p class="break-words text-sm font-semibold text-amber-900">
                                    {{ __(':customer has a coupon balance of :amount.', ['customer' => $holderName, 'amount' => \App\Erp\Views\ValueFormat::money($customerCouponBalance)]) }}
                                </p>
                                <p class="mt-0.5 text-xs text-amber-900">
                                    @if ($customerCoupons?->hasNoLimit())
                                        {{ __('It has no last day.') }}
                                    @elseif ($customerCoupons?->lastDaysDiffer())
                                        {{ __(':amount of it must be used by :date.', ['amount' => \App\Erp\Views\ValueFormat::money($customerCoupons->endingFirst()), 'date' => $customerCoupons->lastDayText()]) }}
                                    @else
                                        {{ __('It must be used by :date.', ['date' => $customerCoupons?->lastDayText()]) }}
                                    @endif
                                </p>
                            </div>
                            <button type="button" wire:click="useCouponBalance" wire:loading.attr="disabled" wire:target="useCouponBalance"
                                    class="o-btn-primary shrink-0 text-sm" data-coupon-balance-use>{{ __('Use it') }}</button>
                        </div>
                    @endif
                @endif
                {{-- A single coupon by its code: for a coupon with nobody's name on
                     it, or one the customer wants used on someone else's booking.
                     Hidden while the balance is in use: one or the other. --}}
                @unless ($couponBalanceOn)
                    <div class="mt-2 flex gap-2">
                        <input type="text" wire:model="couponCode" wire:keydown.enter.prevent="applyCoupon"
                               class="o-input w-full text-sm"
                               placeholder="{{ $customerCouponBalance > 0.001 ? __('Or one coupon by its code') : __('Refund coupon code') }}">
                        <button type="button" wire:click="applyCoupon" class="o-btn-ghost shrink-0 text-sm">{{ __('Apply') }}</button>
                    </div>
                @endunless
                @error('couponCode') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                {{-- Checked, and showing against the total. It is taken off the
                     coupon when the booking is saved — there is no bill to take
                     it off before then, and an abandoned form must not quietly
                     consume somebody's credit. --}}
                @if ($couponCredit > 0 && ! $couponBalanceOn)
                    <p class="mt-1 text-xs font-medium text-emerald-700">
                        {{ __(':amount comes off this booking. Taken from the coupon when you save.', [
                            'amount' => \App\Erp\Views\ValueFormat::money($couponCredit),
                        ]) }}
                    </p>
                @endif
                {{-- Why the customer holds it, for whoever typed the code here
                     without passing the Coupons page. Shown as soon as the code
                     is accepted: on a form with no price yet nothing comes off,
                     and without this line "Apply" would answer with silence. --}}
                @if ($couponStory !== '')
                    <p class="mt-1 break-words text-xs text-chrome-500" data-coupon-story-line>{{ $couponAccepted }}: {{ $couponStory }}</p>
                @endif
                <p class="mt-1 text-[11px]">
                    <a href="{{ url('/app/limousine/coupon') }}" class="text-primary-700 hover:underline">{{ __('Coupons') }}</a>
                </p>
            </div>
            <div>
                <label class="{{ $lbl }}">{{ __('Payment method') }} *</label>
                <div class="flex flex-wrap gap-2">
                    @foreach ($paymentMethods as $pm)
                        {{-- `relative` matters: the sr-only input is position:absolute, so
                             without a positioned ancestor it anchors to a distant one. Clicking
                             the label focuses that hidden radio, the browser scrolls it into
                             view, and the page jumps. Anchoring it here keeps the scroll still. --}}
                        <label class="relative cursor-pointer" wire:key="pm-{{ $pm['value'] }}">
                            <input type="radio" wire:model.live="payment_method" value="{{ $pm['value'] }}" class="peer sr-only">
                            <span class="block rounded-lg border border-chrome-200 px-3 py-1.5 text-sm text-chrome-600 transition hover:bg-chrome-50 peer-checked:border-primary-500 peer-checked:bg-primary-50 peer-checked:font-medium peer-checked:text-primary-700">{{ __($pm['label']) }}</span>
                        </label>
                    @endforeach
                </div>
                @error('payment_method') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
        </div>

        <dl class="mt-4 space-y-2 border-t border-chrome-100 pt-4 text-sm">
            @if ($this->jobCharges() > 0)
                <div class="flex justify-between" data-meet-greet-total><dt class="text-chrome-500">{{ __('Meet & greet') }}</dt><dd class="text-chrome-600">{{ \App\Erp\Views\ValueFormat::money($this->jobCharges()) }}</dd></div>
            @endif
            <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Grand total') }} <span class="text-chrome-400">· {{ count($legs) }} {{ __('leg(s)') }}</span></dt><dd class="text-lg font-bold text-chrome-900">{{ \App\Erp\Views\ValueFormat::money($grandTotal) }}</dd></div>
            <div class="flex justify-between"><dt class="text-chrome-500">{{ __('Advance') }}</dt><dd class="text-chrome-600">− {{ \App\Erp\Views\ValueFormat::money((float) ($advance === '' ? '0' : $advance)) }}</dd></div>
            @if ($couponCredit > 0)
                <div class="flex justify-between">
                    <dt class="text-chrome-500">
                        @if ($couponBalanceOn)
                            {{ __('Coupon balance') }}
                        @else
                            {{ __('Coupon') }} <span class="text-chrome-400">· {{ $couponAccepted }}</span>
                        @endif
                    </dt>
                    <dd class="font-medium text-emerald-700">− {{ \App\Erp\Views\ValueFormat::money($couponCredit) }}</dd>
                </div>
            @endif
            <div class="flex items-center justify-between rounded-lg bg-primary-50 px-3 py-2"><dt class="font-semibold text-primary-800">{{ __('Balance') }}</dt><dd class="text-base font-bold text-primary-700">{{ \App\Erp\Views\ValueFormat::money($balance) }}</dd></div>
        </dl>

        @if ($hasLock && ! $frozen)
            <div class="mt-4" data-correction-reason>
                <label class="{{ $lbl }}">{{ __('Reason for correcting a locked trip') }}</label>
                <input type="text" wire:model="correctionReason" maxlength="255" class="o-input w-full" placeholder="{{ __('Needed only if you change a locked trip') }}">
            </div>
        @endif
        @error('correctionReason') <p class="mt-2 text-sm text-red-600" data-lock-error>{{ $message }}</p> @enderror
        <button wire:click="save" wire:loading.attr="disabled" wire:target="save" class="o-btn-primary mt-4 w-full justify-center py-2.5 disabled:opacity-60">
            <span wire:loading.remove wire:target="save">{{ $isEditing ? __('Save booking') : __('Add record') }}</span>
            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
        </button>
        <a href="{{ url('/app/limousine/booking') }}" wire:navigate class="mt-2 block text-center text-sm text-chrome-500 hover:text-chrome-700">{{ __('Cancel') }}</a>
    </div>

    @if ($money !== null)
        @include('limousine::partials.booking-money', ['money' => $money])
    @endif

    @include('limousine::partials.customer-modal')
</div>
