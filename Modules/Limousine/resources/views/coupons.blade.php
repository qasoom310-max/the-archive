@php $money = fn ($v) => \App\Erp\Views\ValueFormat::money($v); @endphp

<div class="mx-auto w-full max-w-6xl p-4 sm:p-6">
    <x-page-header :title="__('Refund coupons')" :subtitle="__('Credit from cancelled trips, or given by the owner, spendable on future bookings.')" icon="ticket" accent="indigo">
        <x-slot:actions>
            <a href="{{ url('/app/limousine/booking') }}" wire:navigate class="o-btn-ghost">{{ __('Bookings') }}</a>
            {{-- The owner only: a coupon for a customer of his choice, with no trip behind it. --}}
            @if ($isOwner)
                <button type="button" wire:click="openGive" class="o-btn-primary" data-give-coupon>{{ __('Give a coupon') }}</button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if (session('coupon_status'))
        <div class="mb-4 rounded-lg bg-primary-50 px-4 py-2.5 text-sm font-medium text-chrome-800 ring-1 ring-primary-200" data-coupon-status>
            {{ session('coupon_status') }}
        </div>
    @endif

    {{-- The cancellation coupon rule: the owner and the Supervisor accountant only. --}}
    @if ($canManageCouponRule)
        <div class="mb-5 flex flex-wrap items-center justify-between gap-4 rounded-xl bg-white px-5 py-4 shadow-sm ring-1 ring-chrome-200">
            <div class="min-w-0">
                <p class="text-sm font-semibold text-chrome-900">{{ __('Coupon rule') }}
                    <span class="ms-2 rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $couponRuleOn ? 'bg-emerald-50 text-emerald-700' : 'bg-chrome-100 text-chrome-600' }}">
                        {{ $couponRuleOn ? __('On') : __('Off') }}
                    </span>
                </p>
                <p class="mt-0.5 text-xs text-chrome-500">
                    @if ($couponRuleOn)
                        {{ __('A paid trip cancelled within 48 hours gets a coupon for what was paid, valid one year.') }}
                    @else
                        {{ __('No coupons are issued. A paid trip cancelled within 48 hours keeps its payment; earlier cancellations are refunded.') }}
                    @endif
                </p>
            </div>
            <button type="button" wire:click="toggleCouponRule"
                    wire:confirm="{{ $couponRuleOn ? __('Switch the coupon rule off?') : __('Switch the coupon rule on?') }}"
                    role="switch" aria-checked="{{ $couponRuleOn ? 'true' : 'false' }}" aria-label="{{ __('Coupon rule') }}"
                    class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition {{ $couponRuleOn ? 'bg-emerald-500' : 'bg-chrome-300' }}">
                <span class="inline-block size-5 rounded-full bg-white shadow transition {{ $couponRuleOn ? 'translate-x-5 rtl:-translate-x-5' : 'translate-x-0.5 rtl:-translate-x-0.5' }}"></span>
            </button>
        </div>
    @endif

    {{-- The one figure worth leading with: credit the business still owes. --}}
    <div class="mb-5 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5 sm:p-5">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-chrome-500">{{ __('Outstanding credit') }}</p>
        <p class="mt-1 text-2xl font-bold text-amber-600">{{ $money($outstanding) }}</p>
        <p class="mt-0.5 text-xs text-chrome-400">{{ __('Unspent, unexpired coupons — value customers can still put towards a trip.') }}</p>
    </div>

    @php
        $tabs = ['active' => __('Active'), 'used' => __('Used'), 'expired' => __('Expired'), 'all' => __('All')];
    @endphp
    <div class="mb-4 flex flex-wrap items-center gap-1 border-b border-chrome-200">
        @foreach ($tabs as $key => $label)
            <button wire:click="$set('tab', '{{ $key }}')"
                class="-mb-px flex items-center gap-1.5 border-b-2 px-4 py-2 text-sm font-medium {{ $tab === $key ? 'border-primary-600 text-primary-700' : 'border-transparent text-chrome-500 hover:text-chrome-800' }}">
                {{ $label }}
                <span class="rounded-full bg-chrome-100 px-1.5 text-[11px] text-chrome-500">{{ $counts[$key] ?? 0 }}</span>
            </button>
        @endforeach
    </div>

    <div class="mb-4">
        <input type="search" wire:model.live.debounce.300ms="search" class="o-input w-full max-w-md text-sm"
               placeholder="{{ __('Coupon code, customer, or cancelled trip reference…') }}">
    </div>

    <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
        <table class="w-full divide-y divide-chrome-100 text-sm">
            <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                <tr>
                    <th class="px-3 py-2 text-start">{{ __('Code') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('Customer') }}</th>
                    <th class="hidden px-3 py-2 text-start sm:table-cell">{{ __('From trip') }}</th>
                    <th class="hidden px-3 py-2 text-end sm:table-cell">{{ __('Issued') }}</th>
                    <th class="hidden px-3 py-2 text-end md:table-cell">{{ __('Used') }}</th>
                    <th class="hidden px-3 py-2 text-end sm:table-cell">{{ __('Remaining') }}</th>
                    <th class="hidden px-3 py-2 text-start lg:table-cell">{{ __('Expires') }}</th>
                    <th class="hidden px-3 py-2 text-start sm:table-cell">{{ __('Status') }}</th>
                    {{-- Pinned to the end, as on the bookings list: on a phone the table
                         slides sideways and the buttons must stay in reach. --}}
                    <th class="sticky end-0 z-20 bg-chrome-50 px-3 py-2 text-end shadow-[-8px_0_8px_-8px_rgba(0,0,0,0.12)]">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-chrome-50">
                @forelse ($rows as $c)
                    @php
                        $state = $c->state();
                        $badge = [
                            'active' => 'bg-emerald-100 text-emerald-700',
                            'used' => 'bg-chrome-200 text-chrome-700',
                            'expired' => 'bg-red-100 text-red-700',
                            'void' => 'bg-chrome-200 text-chrome-600',
                        ][$state] ?? 'bg-chrome-100 text-chrome-600';
                        $stateLabel = $state === 'void' ? __('Taken back') : __(ucfirst($state));
                        $left = $c->remaining();
                        $leftClass = $left > 0 && ! $c->isExpired() ? 'text-emerald-700' : 'text-chrome-400';
                    @endphp
                    <tr wire:key="cpn-{{ $c->id }}" class="group hover:bg-chrome-50">
                        <td class="px-3 py-2 font-semibold text-chrome-900">
                            <span class="whitespace-nowrap">{{ $c->code }}</span>
                            {{-- On a phone the amount and status columns are folded in here, so
                                 the row reads without sliding the table sideways. The two halves
                                 may sit on two lines; neither breaks in the middle. --}}
                            <span class="block text-[11px] font-normal text-chrome-500 sm:hidden" data-coupon-phone>
                                <span class="whitespace-nowrap font-semibold {{ $leftClass }}">{{ $money($left) }}</span>
                                <span class="whitespace-nowrap">{{ __('left of :issued', ['issued' => $money($c->amount)]) }}</span>
                            </span>
                            <span class="mt-0.5 inline-block rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase {{ $badge }} sm:hidden">{{ $stateLabel }}</span>
                            @if ($c->isGift())
                                <span class="block text-[11px] font-normal text-chrome-500 sm:hidden">{{ __('Given by the owner') }}</span>
                            @endif
                        </td>
                        <td class="px-3 py-2 text-chrome-700">{{ $c->customer?->name ?? '—' }}</td>
                        <td class="hidden px-3 py-2 text-chrome-500 sm:table-cell">
                            @if ($c->isGift())
                                {{-- No trip behind it. The reason is for staff; the customer's copy does not carry it. --}}
                                <span class="font-medium text-chrome-700" data-coupon-given>{{ __('Given by the owner') }}</span>
                                @if ($c->note)
                                    <span class="block max-w-[14rem] truncate text-[11px] text-chrome-400" title="{{ $c->note }}">{{ $c->note }}</span>
                                @endif
                            @elseif ($c->limo_booking_id)
                                <a href="{{ url('/app/limousine/booking/' . $c->limo_booking_id) }}" wire:navigate
                                   class="underline decoration-dotted hover:text-primary-700"
                                   title="{{ __('Open the booking') }}" data-coupon-booking>{{ $c->leg_reference ?: '—' }}</a>
                            @else
                                {{ $c->leg_reference ?: '—' }}
                            @endif
                        </td>
                        <td class="hidden px-3 py-2 text-end tabular-nums text-chrome-700 sm:table-cell">{{ $money($c->amount) }}</td>
                        <td class="hidden px-3 py-2 text-end tabular-nums text-chrome-500 md:table-cell">{{ $money($c->used()) }}</td>
                        <td class="hidden px-3 py-2 text-end tabular-nums font-bold {{ $leftClass }} sm:table-cell">
                            {{ $money($left) }}
                        </td>
                        <td class="hidden px-3 py-2 text-chrome-500 lg:table-cell">{{ $c->expires_at?->isoFormat('DD-MMM-YY') ?? '—' }}</td>
                        <td class="hidden px-3 py-2 sm:table-cell">
                            <span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase {{ $badge }}">{{ $stateLabel }}</span>
                            @if ($c->sent_at)
                                <span class="ms-1 text-[11px] text-chrome-400"
                                      title="{{ __('Sent to :email on :date', ['email' => $c->sent_to, 'date' => $c->sent_at->isoFormat('DD-MMM-YY HH:mm')]) }}">✓ {{ __('sent') }}</span>
                            @endif
                        </td>
                        <td class="sticky end-0 z-10 bg-white px-3 py-2 shadow-[-8px_0_8px_-8px_rgba(0,0,0,0.12)] group-hover:bg-chrome-50">
                            {{-- One button for the next step, the rest under the three dots
                                 (the owner's rule for every list). --}}
                            @php
                                $item = 'flex w-full items-center gap-2 px-3 py-1.5 text-start text-xs font-medium text-chrome-800 hover:bg-chrome-50';
                                $icon = 'size-4 shrink-0 text-chrome-400';
                            @endphp
                            <div class="flex items-center justify-end gap-1.5">
                                {{-- Spending is only offered while there is something to spend: a used,
                                     expired or taken-back coupon has nothing to put towards a trip. --}}
                                @if ($canWrite && $c->isUsable())
                                    <button type="button" wire:click="openUse({{ $c->id }})"
                                            title="{{ __('Use this coupon for a booking') }}"
                                            class="rounded-lg bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-200 transition hover:bg-emerald-100"
                                            data-coupon-use>{{ __('Use') }}</button>
                                @endif

                                <div x-data="rowActionsMenu" @click.outside="open = false"
                                     @keydown.escape.window="open = false" class="relative">
                                    <button type="button" @click="toggle($event.currentTarget)"
                                            class="inline-flex size-7 items-center justify-center rounded-lg text-chrome-700 transition hover:bg-chrome-100"
                                            :aria-expanded="open" aria-haspopup="true"
                                            title="{{ __('Actions') }}" aria-label="{{ __('Actions') }}" data-coupon-menu>
                                        <svg class="size-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                            <path d="M10 3a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Zm0 5.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Zm0 5.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Z"/>
                                        </svg>
                                    </button>

                                    {{-- On <body>, as on the bookings list: inside the table the
                                         sideways-scrolling box cut the panel off. --}}
                                    <template x-teleport="body">
                                        <div x-ref="panel" x-show="open" x-cloak x-transition.opacity.duration.100ms
                                             :style="(coords.top === null ? 'bottom:' + coords.bottom + 'px;' : 'top:' + coords.top + 'px;') + (coords.rtl ? 'right:' + coords.right + 'px' : 'left:' + coords.left + 'px')"
                                             class="fixed z-50 max-h-[70vh] w-64 overflow-y-auto overflow-x-hidden rounded-lg border border-chrome-200 bg-white py-1 shadow-pop"
                                             data-coupon-menu-panel>
                                            @if ($canWrite)
                                                <button type="button" @click="open = false" wire:click="openSend({{ $c->id }})" class="{{ $item }}">
                                                    <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 0 1-2.25 2.25h-15a2.25 2.25 0 0 1-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25m19.5 0v.243a2.25 2.25 0 0 1-1.07 1.916l-7.5 4.615a2.25 2.25 0 0 1-2.36 0L3.32 8.91a2.25 2.25 0 0 1-1.07-1.916V6.75"/>
                                                    </svg>
                                                    {{ $c->sent_at ? __('Send the coupon again') : __('Email the coupon to the customer') }}
                                                </button>
                                            @endif

                                            <a href="{{ url('/app/limousine/coupon/' . $c->id . '/pdf') }}" @click="open = false" class="{{ $item }}" data-coupon-pdf>
                                                <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3"/>
                                                </svg>
                                                {{ __('Download the coupon (PDF)') }}
                                            </a>

                                            {{-- Only a coupon the owner GAVE, and only by the owner. One from a
                                                 cancelled trip is taken back by restoring the trip. --}}
                                            @if ($isOwner && $c->isGift() && ! $c->isVoided())
                                                <button type="button" @click="open = false" wire:click="takeBack({{ $c->id }})"
                                                        wire:confirm="{{ __('Take coupon :code back? What is left on it (:amount) can no longer be used.', ['code' => $c->code, 'amount' => $money($c->remaining())]) }}"
                                                        class="{{ $item }} text-red-600" data-coupon-take-back>
                                                    <svg class="size-4 shrink-0 text-red-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 15 3 9m0 0 6-6M3 9h12a6 6 0 0 1 0 12h-3"/>
                                                    </svg>
                                                    {{ __('Take it back') }}
                                                </button>
                                            @endif
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </td>
                    </tr>
                    {{-- Where the credit went, so a part-spent coupon can be
                         explained to the customer who asks. --}}
                    @if ($c->redemptions->isNotEmpty())
                        <tr wire:key="cpn-r-{{ $c->id }}" class="bg-chrome-50/60">
                            <td colspan="9" class="px-3 pb-2 pt-0 text-[11px] text-chrome-500">
                                @foreach ($c->redemptions as $r)
                                    <span class="me-3 inline-block">
                                        −{{ $money($r->amount) }}
                                        @if ($r->booking_reference) · {{ $r->booking_reference }} @endif
                                        · {{ $r->created_at?->isoFormat('DD-MMM-YY') }}
                                    </span>
                                @endforeach
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="9" class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No coupons here.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $coupons->links('vendor.pagination.compact') }}</div>

    {{-- ── Spend this credit ──
         The customer's money, so they choose what it buys. Both businesses take
         it, and the code travels to the form rather than being copied by hand. --}}
    @if ($using)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             wire:key="use-{{ $using->id }}"
             x-on:keydown.escape.window="$wire.closeUse()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6" x-on:click.outside="$wire.closeUse()">
                <h2 class="text-base font-bold text-chrome-900">{{ __('Use this coupon') }}</h2>
                <p class="mt-1 text-sm text-chrome-500">
                    {{ $using->code }} ·
                    <span class="font-semibold text-emerald-700">{{ $money($using->remaining()) }}</span>
                    {{ __('to put towards a booking') }}
                </p>

                <p class="mt-4 text-xs font-medium text-chrome-600">{{ __('What is it for?') }}</p>
                <div class="mt-2 grid gap-2 sm:grid-cols-2">
                    <button type="button" wire:click="useFor('limousine')"
                            class="rounded-xl border border-chrome-200 p-4 text-start transition hover:border-primary-400 hover:bg-primary-50">
                        <span class="block text-sm font-semibold text-chrome-800">{{ __('Limousine trip') }}</span>
                        <span class="mt-0.5 block text-xs text-chrome-500">{{ __('A driver and a car, point to point or by the hour.') }}</span>
                    </button>
                    <button type="button" wire:click="useFor('rental')"
                            class="rounded-xl border border-chrome-200 p-4 text-start transition hover:border-primary-400 hover:bg-primary-50">
                        <span class="block text-sm font-semibold text-chrome-800">{{ __('Rental car') }}</span>
                        <span class="mt-0.5 block text-xs text-chrome-500">{{ __('The customer drives, by the day, week or month.') }}</span>
                    </button>
                </div>

                <p class="mt-3 text-[11px] text-chrome-400">
                    {{ __('The new booking opens with this coupon on it — the value comes off when the booking is saved.') }}
                </p>

                <div class="mt-4 flex justify-end">
                    <button type="button" wire:click="closeUse" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- ── Send the coupon ──
         The address is offered filled in and stays editable: the one on file is
         often whoever placed the booking rather than whoever paid for it. --}}
    @if ($sending)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             wire:key="send-{{ $sending->id }}"
             x-on:keydown.escape.window="$wire.closeSend()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6" x-on:click.outside="$wire.closeSend()">
                <h2 class="text-base font-bold text-chrome-900">{{ __('Send the coupon') }}</h2>
                <p class="mt-1 text-sm text-chrome-500">
                    {{ $sending->code }} · {{ $sending->customer?->name ?? __('No customer') }} ·
                    <span class="font-semibold text-emerald-700">{{ $money($sending->remaining()) }}</span>
                </p>

                @if ($sending->sent_at)
                    <p class="mt-3 rounded-lg bg-chrome-100 px-3 py-2 text-xs text-chrome-600">
                        {{ __('Already sent to :email on :date.', [
                            'email' => $sending->sent_to,
                            'date' => $sending->sent_at->isoFormat('DD-MMM-YY HH:mm'),
                        ]) }}
                    </p>
                @endif

                <div class="mt-4">
                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Email') }} *</label>
                    <input type="email" wire:model="sendEmail" class="o-input w-full"
                           placeholder="{{ __('name@example.com') }}">
                    @error('sendEmail') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-chrome-400">
                        {{ __('Filled in from the customer — correct it here if the coupon should go elsewhere.') }}
                    </p>
                </div>

                <p class="mt-3 text-[11px] text-chrome-400">
                    {{ __('It goes out as a PDF they can keep, with the code and the balance in the message itself.') }}
                </p>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeSend" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                    <button type="button" wire:click="sendCoupon" wire:loading.attr="disabled" class="o-btn-primary text-sm">
                        {{ $sending->sent_at ? __('Send again') : __('Send') }}
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- ── Give a coupon (the owner only) ──
         A coupon with no cancelled trip behind it: the owner picks who gets it,
         how much, until when, and why. No close-on-outside-click here: a stray
         click must not throw away a form that is half filled in. --}}
    @if ($giving && $isOwner)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4" wire:key="give-coupon"
             x-data x-on:keydown.escape.window="if (! $wire.addingCustomer) { $wire.closeGive() }">
            <div class="flex min-h-full items-start justify-center py-8">
                <form wire:submit.prevent="giveCoupon" class="w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6" data-give-box>
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="text-base font-bold text-chrome-900">{{ __('Give a coupon') }}</h2>
                            <p class="mt-1 text-xs text-chrome-500">{{ __('Credit for any customer, with no cancelled trip behind it. Only the owner can give one.') }}</p>
                        </div>
                        <button type="button" wire:click="closeGive"
                                class="text-lg leading-none text-chrome-400 hover:text-chrome-700" aria-label="{{ __('Close') }}">&times;</button>
                    </div>

                    <div class="mt-4">
                        <div class="mb-1 flex items-center justify-between gap-2">
                            <label class="block text-sm font-medium text-chrome-700">{{ __('Customer') }} *</label>
                            <button type="button" wire:click="openCustomerModal" data-give-new-customer
                                    class="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs font-medium text-primary-700 hover:bg-primary-50">
                                <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 5a1 1 0 0 1 1 1v3h3a1 1 0 1 1 0 2h-3v3a1 1 0 1 1-2 0v-3H6a1 1 0 1 1 0-2h3V6a1 1 0 0 1 1-1Z"/></svg>
                                {{ __('New customer') }}
                            </button>
                        </div>
                        <x-searchable-select wire:model="giftCustomer" class="o-input w-full"
                            :options="collect($giftCustomers)->map(fn ($c) => [
                                'value' => $c->id,
                                'label' => $c->name . ($c->phone ? ' · ' . $c->phone : ''),
                            ])->all()"
                            :search-placeholder="__('Search name or number…')" />
                        @error('giftCustomer') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }} ({{ \App\Erp\Money\Currencies::active()->symbol }}) *</label>
                            <input type="text" inputmode="decimal" wire:model="giftAmount" class="o-input w-full" placeholder="0" data-give-amount>
                            @error('giftAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Valid until') }} *</label>
                            <x-date-field wire:model="giftUntil" class="o-input w-full" data-give-until />
                            @error('giftUntil') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <p class="mt-1 text-xs text-chrome-400">{{ __('Filled in with one year from today. Change the date if you want.') }}</p>

                    <div class="mt-4">
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Reason') }} *</label>
                        <input type="text" wire:model="giftReason" class="o-input w-full" maxlength="500"
                               placeholder="{{ __('e.g. apology for a late car') }}" data-give-reason>
                        @error('giftReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        <p class="mt-1 text-xs text-chrome-400">{{ __('Only staff see the reason. It is not printed on the customer\'s copy.') }}</p>
                    </div>

                    <p class="mt-4 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200">
                        {{ __('Nobody paid for this credit: it is the company\'s gift. The customer can use it on a limousine trip or a rental car, in parts, until the date above.') }}
                    </p>

                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" wire:click="closeGive" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="giveCoupon" class="o-btn-primary text-sm" data-give-save>{{ __('Give coupon') }}</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- A person who is not a customer yet: the same small box the booking form uses. --}}
        @include('limousine::partials.customer-modal')
    @endif
</div>
