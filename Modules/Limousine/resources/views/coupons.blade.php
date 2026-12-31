@php
    $money = fn ($v) => \App\Erp\Views\ValueFormat::money($v);
    $balanceOf = \Modules\Limousine\Support\CouponBalance::class;
    $storyOf = \Modules\Limousine\Support\CouponStory::class;

    // The four states, worded and coloured the same for a customer's line and for one coupon.
    $stateBadge = [
        'active' => 'bg-emerald-100 text-emerald-700',
        'used' => 'bg-chrome-200 text-chrome-700',
        'expired' => 'bg-red-100 text-red-700',
        'void' => 'bg-chrome-200 text-chrome-600',
    ];
    $stateLabel = fn (string $state): string => (string) ($state === 'void' ? __('Taken back') : __(ucfirst($state)));

    // "It must be used by …": the one sentence about the last day, wherever a balance is shown.
    $lastDaySentence = function ($holder) use ($money): string {
        if ($holder->balance() <= 0.001) {
            return '';
        }
        if ($holder->hasNoLimit()) {
            return (string) __('It has no last day.');
        }
        $first = $holder->firstLastDay();
        if ($first === null) {
            return '';
        }

        return (string) ($holder->lastDaysDiffer()
            ? __(':amount of it must be used by :date.', ['amount' => $money($holder->endingFirst()), 'date' => $first->isoFormat('DD-MMM-YYYY')])
            : __('It must be used by :date.', ['date' => $first->isoFormat('DD-MMM-YYYY')]));
    };
@endphp

<div class="mx-auto w-full max-w-6xl p-4 sm:p-6">
    <x-page-header :title="__('Coupons')" :subtitle="__('What each customer holds from cancelled trips, or from the owner, to use on future bookings. One line per customer.')" icon="ticket" accent="indigo">
        <x-slot:actions>
            <a href="{{ url('/app/limousine/booking') }}" wire:navigate class="o-btn-ghost">{{ __('Bookings') }}</a>
            {{-- The owner only: a coupon for a customer of his choice, with no trip behind it. --}}
            @if ($isOwner)
                <button type="button" wire:click="openGive" class="o-btn-primary" data-give-coupon>{{ __('Give a coupon') }}</button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if (session('coupon_status'))
        {{-- pre-line: a trip that could not be done says why on its own line. --}}
        <div class="mb-4 whitespace-pre-line rounded-lg bg-primary-50 px-4 py-2.5 text-sm font-medium text-chrome-800 ring-1 ring-primary-200" data-coupon-status>{{ session('coupon_status') }}</div>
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
               placeholder="{{ __('Customer name, phone, coupon code or trip number…') }}">
    </div>

    {{-- One line per customer: everything they hold is one balance. A coupon
         with nobody on it keeps a line of its own. --}}
    <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
        <table class="w-full divide-y divide-chrome-100 text-sm">
            <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                <tr>
                    <th class="px-3 py-2 text-start">{{ __('Customer') }}</th>
                    <th class="hidden px-3 py-2 text-start md:table-cell">{{ __('Coupons') }}</th>
                    <th class="hidden px-3 py-2 text-end lg:table-cell">{{ __('Issued') }}</th>
                    <th class="hidden px-3 py-2 text-end lg:table-cell">{{ __('Used') }}</th>
                    <th class="hidden px-3 py-2 text-end sm:table-cell">{{ __('Balance') }}</th>
                    <th class="hidden px-3 py-2 text-start sm:table-cell">{{ __('Last day') }}</th>
                    <th class="hidden px-3 py-2 text-start sm:table-cell">{{ __('Status') }}</th>
                    {{-- Pinned to the end, as on the bookings list: on a phone the table
                         slides sideways and the buttons must stay in reach. --}}
                    <th class="sticky end-0 z-20 bg-chrome-50 px-3 py-2 text-end shadow-[-8px_0_8px_-8px_rgba(0,0,0,0.12)]">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-chrome-50">
                @forelse ($rows as $holder)
                    @php
                        $state = $holder->state();
                        $balance = $holder->balance();
                        $hasBalance = $balance > 0.001;
                        $customerId = $holder->customerId();
                        $held = $holder->coupons();
                        // Nobody on it: the line is the coupon itself, with the coupon's own buttons.
                        $sole = $customerId === null ? $held->first() : null;
                        $lastDay = $holder->lastDayText('DD-MMM-YY');
                        $sentAt = $holder->sentAt();
                        $outOfDate = $sentAt !== null && $hasBalance && $holder->changedSinceSent();
                        $leftClass = $hasBalance ? 'text-emerald-700' : 'text-chrome-400';
                        $item = 'flex w-full items-center gap-2 px-3 py-1.5 text-start text-xs font-medium text-chrome-800 hover:bg-chrome-50';
                        $icon = 'size-4 shrink-0 text-chrome-400';
                    @endphp
                    <tr wire:key="holder-{{ $holder->key }}" class="group hover:bg-chrome-50" data-coupon-holder="{{ $holder->key }}">
                        <td class="px-3 py-2 align-top">
                            @if ($customerId !== null)
                                <button type="button" wire:click="openHolder('{{ $holder->key }}')"
                                        class="break-words text-start font-semibold text-chrome-900 hover:text-primary-700 hover:underline"
                                        title="{{ __('Customer\'s coupons') }}" data-holder-name><bdi>{{ $holder->name() !== '' ? $holder->name() : '—' }}</bdi></button>
                                @if ($holder->customer?->phone)
                                    <span class="block text-[11px] text-chrome-500"><bdi dir="ltr">{{ $holder->customer->phone }}</bdi></span>
                                @endif
                            @else
                                <span class="font-semibold text-chrome-500">{{ __('No customer') }}</span>
                                <span class="block whitespace-nowrap text-[11px] font-medium text-chrome-700">{{ $sole?->code }}</span>
                            @endif
                            {{-- On a phone the amount, last day and status columns are folded in
                                 here, so the line reads without sliding the table sideways. --}}
                            <span class="mt-0.5 block text-[11px] font-normal text-chrome-500 sm:hidden" data-coupon-phone>
                                <span class="whitespace-nowrap font-semibold {{ $leftClass }}">{{ $money($balance) }}</span>
                                <span class="whitespace-nowrap">{{ __('left of :issued', ['issued' => $money($holder->issued())]) }}</span>
                            </span>
                            @if ($lastDay !== '')
                                <span class="block text-[11px] text-chrome-500 sm:hidden">{{ __('Last day') }}: <span class="whitespace-nowrap">{{ $lastDay }}</span></span>
                            @endif
                            <span class="mt-0.5 inline-block rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase {{ $stateBadge[$state] ?? 'bg-chrome-100 text-chrome-600' }} sm:hidden">{{ $stateLabel($state) }}</span>
                            @if ($outOfDate)
                                <span class="block text-[11px] font-medium text-amber-700 sm:hidden">{{ __('Changed since it was sent') }}</span>
                            @endif
                        </td>
                        <td class="hidden px-3 py-2 align-top text-chrome-600 md:table-cell">
                            {{-- The newest three; the rest are in "Customer's coupons". --}}
                            @foreach ($held->take(3) as $c)
                                @php $aboutBooking = $stories[$c->id]['trip']['booking_id'] ?? null; @endphp
                                <span class="block text-xs {{ $c->isVoided() ? 'text-chrome-400' : '' }}" wire:key="holder-{{ $holder->key }}-cpn-{{ $c->id }}">
                                    <span class="whitespace-nowrap font-medium {{ $c->isVoided() ? 'line-through' : 'text-chrome-800' }}">{{ $c->code }}</span>
                                    @if ($c->isGift())
                                        {{-- No trip's money behind it. The reason is for staff; the customer's copy does not carry it. --}}
                                        · <span data-coupon-given>{{ __('Given by the owner') }}</span>
                                        {{-- The cancelled trip he gave it for, when he named one. --}}
                                        @if ($c->leg_reference)
                                            ·
                                            @if ($aboutBooking)
                                                <a href="{{ url('/app/limousine/booking/' . $aboutBooking) }}" wire:navigate
                                                   class="underline decoration-dotted hover:text-primary-700"
                                                   title="{{ __('Open the booking') }}" data-coupon-about>{{ __('About trip :trip', ['trip' => $c->leg_reference]) }}</a>
                                            @else
                                                <span data-coupon-about>{{ __('About trip :trip', ['trip' => $c->leg_reference]) }}</span>
                                            @endif
                                        @endif
                                    @elseif ($c->limo_booking_id)
                                        · <a href="{{ url('/app/limousine/booking/' . $c->limo_booking_id) }}" wire:navigate
                                             class="underline decoration-dotted hover:text-primary-700"
                                             title="{{ __('Open the booking') }}" data-coupon-booking>{{ __('Trip :trip', ['trip' => $c->leg_reference ?: '—']) }}</a>
                                    @elseif ($c->leg_reference)
                                        · {{ __('Trip :trip', ['trip' => $c->leg_reference]) }}
                                    @endif
                                    @if ($c->moreTripNumbers() !== [])
                                        · <span data-coupon-more-trips>{{ __('Also trips :trips', ['trips' => implode(', ', $c->moreTripNumbers())]) }}</span>
                                    @endif
                                </span>
                                @if ($c->isGift() && $c->note)
                                    <span class="block max-w-[16rem] truncate text-[11px] text-chrome-400" title="{{ $c->note }}">{{ $c->note }}</span>
                                @endif
                            @endforeach
                            @if ($held->count() > 3)
                                <button type="button" wire:click="openHolder('{{ $holder->key }}')"
                                        class="mt-0.5 text-[11px] font-medium text-primary-700 hover:underline" data-holder-more>{{ __('and :count more', ['count' => $held->count() - 3]) }}</button>
                            @endif
                        </td>
                        <td class="hidden px-3 py-2 text-end align-top tabular-nums text-chrome-700 lg:table-cell">{{ $money($holder->issued()) }}</td>
                        <td class="hidden px-3 py-2 text-end align-top tabular-nums text-chrome-500 lg:table-cell">{{ $money($holder->used()) }}</td>
                        <td class="hidden px-3 py-2 text-end align-top tabular-nums font-bold {{ $leftClass }} sm:table-cell" data-coupon-balance-cell>{{ $money($balance) }}</td>
                        <td class="hidden px-3 py-2 align-top text-chrome-600 sm:table-cell" data-coupon-last-day-cell>
                            @if ($lastDay !== '')
                                <span class="whitespace-nowrap">{{ $lastDay }}</span>
                                {{-- Parts end on different days: this is the first, and how much ends then. --}}
                                @if ($holder->lastDaysDiffer())
                                    <span class="block whitespace-nowrap text-[11px] text-chrome-400">{{ __(':amount of it', ['amount' => $money($holder->endingFirst())]) }}</span>
                                @endif
                            @else
                                —
                            @endif
                        </td>
                        <td class="hidden px-3 py-2 align-top sm:table-cell">
                            <span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase {{ $stateBadge[$state] ?? 'bg-chrome-100 text-chrome-600' }}">{{ $stateLabel($state) }}</span>
                            @if ($outOfDate)
                                {{-- The copy the customer holds shows an old figure. --}}
                                <span class="mt-1 block text-[11px] font-medium text-amber-700"
                                      title="{{ __('Sent to :email on :date', ['email' => $holder->sentTo(), 'date' => $sentAt->isoFormat('DD-MMM-YY HH:mm')]) }}"
                                      data-coupon-out-of-date>{{ __('Changed since it was sent') }}</span>
                            @elseif ($sentAt)
                                <span class="ms-1 text-[11px] text-chrome-400"
                                      title="{{ __('Sent to :email on :date', ['email' => $holder->sentTo(), 'date' => $sentAt->isoFormat('DD-MMM-YY HH:mm')]) }}"
                                      data-coupon-sent>✓ {{ __('sent') }}</span>
                            @endif
                        </td>
                        <td class="sticky end-0 z-10 bg-white px-3 py-2 align-top shadow-[-8px_0_8px_-8px_rgba(0,0,0,0.12)] group-hover:bg-chrome-50">
                            {{-- One button for the next step, the rest under the three dots
                                 (the owner's rule for every list). --}}
                            <div class="flex items-center justify-end gap-1.5">
                                {{-- Spending is only offered while there is something to spend. --}}
                                @if ($canWrite && $hasBalance)
                                    @if ($customerId !== null)
                                        <button type="button" wire:click="openUseBalance('{{ $holder->key }}')"
                                                title="{{ __('Use this customer\'s coupon balance for a booking') }}"
                                                class="rounded-lg bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-200 transition hover:bg-emerald-100"
                                                data-coupon-use>{{ __('Use') }}</button>
                                    @elseif ($sole)
                                        <button type="button" wire:click="openUse({{ $sole->id }})"
                                                title="{{ __('Use this coupon for a booking') }}"
                                                class="rounded-lg bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-200 transition hover:bg-emerald-100"
                                                data-coupon-use>{{ __('Use') }}</button>
                                    @endif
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
                                            @if ($customerId !== null)
                                                <button type="button" @click="open = false" wire:click="openHolder('{{ $holder->key }}')" class="{{ $item }}" data-holder-open>
                                                    <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m11.25 11.25.041-.02a.75.75 0 0 1 1.063.852l-.708 2.836a.75.75 0 0 0 1.063.853l.041-.021M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.008v.008H12V8.25Z"/>
                                                    </svg>
                                                    {{ __('Customer\'s coupons') }}
                                                </button>

                                                {{-- The Send box is its own small component: it opens on this event. --}}
                                                @if ($canWrite)
                                                    <button type="button" @click="open = false; $dispatch('open-coupon-balance-send', { customerId: {{ $customerId }} })" class="{{ $item }}" data-holder-send>
                                                        <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 0 1-2.25 2.25h-15a2.25 2.25 0 0 1-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25m19.5 0v.243a2.25 2.25 0 0 1-1.07 1.916l-7.5 4.615a2.25 2.25 0 0 1-2.36 0L3.32 8.91a2.25 2.25 0 0 1-1.07-1.916V6.75"/>
                                                        </svg>
                                                        {{ $sentAt ? __('Send the balance again') : __('Email the balance to the customer') }}
                                                    </button>
                                                @endif

                                                <a href="{{ url('/app/limousine/coupon/customer/' . $customerId . '/pdf') }}" @click="open = false" class="{{ $item }}" data-holder-pdf>
                                                    <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3"/>
                                                    </svg>
                                                    {{ __('Download the paper (PDF)') }}
                                                </a>

                                                {{-- The owner alone: a new last day, or none, for what can still be used. --}}
                                                @if ($isOwner && $hasBalance)
                                                    <button type="button" @click="open = false" wire:click="openLastDay('{{ $holder->key }}')" class="{{ $item }}" data-holder-last-day>
                                                        <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5"/>
                                                        </svg>
                                                        {{ __('Change the last day') }}
                                                    </button>
                                                @endif

                                                {{-- Via, and whoever the owner ticks: change a coupon, or put a trip number on it. --}}
                                                @if ($canEditCoupons && $held->contains(fn ($c) => ! $c->isVoided()))
                                                    <button type="button" @click="open = false" wire:click="openEditFor('{{ $holder->key }}', 'edit')" class="{{ $item }}" data-holder-edit>
                                                        <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125"/>
                                                        </svg>
                                                        {{ __('Edit') }}
                                                    </button>
                                                    <button type="button" @click="open = false" wire:click="openEditFor('{{ $holder->key }}', 'trip')" class="{{ $item }}" data-holder-trip-number>
                                                        <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M5.25 8.25h15m-16.5 7.5h15m-1.8-13.5-3.9 19.5m-2.1-19.5-3.9 19.5"/>
                                                        </svg>
                                                        {{ __('Add trip number') }}
                                                    </button>
                                                @endif
                                            @elseif ($sole)
                                                <button type="button" @click="open = false" wire:click="openDetails({{ $sole->id }})" class="{{ $item }}" data-coupon-details>
                                                    <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m11.25 11.25.041-.02a.75.75 0 0 1 1.063.852l-.708 2.836a.75.75 0 0 0 1.063.853l.041-.021M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.008v.008H12V8.25Z"/>
                                                    </svg>
                                                    {{ __('Coupon details') }}
                                                </button>

                                                @if ($canWrite)
                                                    <button type="button" @click="open = false" wire:click="openSend({{ $sole->id }})" class="{{ $item }}">
                                                        <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 0 1-2.25 2.25h-15a2.25 2.25 0 0 1-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25m19.5 0v.243a2.25 2.25 0 0 1-1.07 1.916l-7.5 4.615a2.25 2.25 0 0 1-2.36 0L3.32 8.91a2.25 2.25 0 0 1-1.07-1.916V6.75"/>
                                                        </svg>
                                                        {{ $sole->sent_at ? __('Send the coupon again') : __('Email the coupon to the customer') }}
                                                    </button>
                                                @endif

                                                <a href="{{ url('/app/limousine/coupon/' . $sole->id . '/pdf') }}" @click="open = false" class="{{ $item }}" data-coupon-pdf>
                                                    <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3"/>
                                                    </svg>
                                                    {{ __('Download the coupon (PDF)') }}
                                                </a>

                                                {{-- Only a coupon the owner GAVE, and only by the owner. One from a
                                                     cancelled trip is taken back by restoring the trip. --}}
                                                @if ($isOwner && $sole->isGift() && ! $sole->isVoided())
                                                    <button type="button" @click="open = false" wire:click="takeBack({{ $sole->id }})"
                                                            wire:confirm="{{ __('Take coupon :code back? What is left on it (:amount) can no longer be used.', ['code' => $sole->code, 'amount' => $money($balanceOf::leftOf($sole))]) }}"
                                                            class="{{ $item }} text-red-600" data-coupon-take-back>
                                                        <svg class="size-4 shrink-0 text-red-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 15 3 9m0 0 6-6M3 9h12a6 6 0 0 1 0 12h-3"/>
                                                        </svg>
                                                        {{ __('Take it back') }}
                                                    </button>
                                                @endif

                                                @if ($canEditCoupons && ! $sole->isVoided())
                                                    <button type="button" @click="open = false" wire:click="openEdit({{ $sole->id }})" class="{{ $item }}" data-coupon-edit>
                                                        <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125"/>
                                                        </svg>
                                                        {{ __('Edit') }}
                                                    </button>
                                                    <button type="button" @click="open = false" wire:click="openTripNumber({{ $sole->id }})" class="{{ $item }}" data-coupon-trip-number>
                                                        <svg class="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M5.25 8.25h15m-16.5 7.5h15m-1.8-13.5-3.9 19.5m-2.1-19.5-3.9 19.5"/>
                                                        </svg>
                                                        {{ __('Add trip number') }}
                                                    </button>
                                                @endif
                                            @endif
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No coupons here.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $rows->links('vendor.pagination.compact') }}</div>

    {{-- ── Use a customer's balance ──
         Everything they hold, as one amount. Nothing to carry but who they are:
         the new booking opens with the balance in use. --}}
    @if ($usingHolder && $usingHolder->customerId() !== null)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4"
             wire:key="use-balance-{{ $usingHolder->key }}"
             x-data x-on:keydown.escape.window="$wire.closeUse()">
            <div class="flex min-h-full items-center justify-center">
                <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6" x-on:click.outside="$wire.closeUse()" data-coupon-balance-use-box>
                    <h2 class="text-base font-bold text-chrome-900">{{ __('Use the coupon balance') }}</h2>
                    <p class="mt-1 break-words text-sm text-chrome-500">
                        <bdi>{{ $usingHolder->name() }}</bdi> ·
                        <span class="whitespace-nowrap font-semibold text-emerald-700">{{ $money($usingHolder->balance()) }}</span>
                        {{ __('to put towards a booking') }}
                    </p>
                    @if ($lastDaySentence($usingHolder) !== '')
                        <p class="mt-1 text-xs text-chrome-600">{{ $lastDaySentence($usingHolder) }}</p>
                    @endif

                    <p class="mt-4 text-xs font-medium text-chrome-600">{{ __('What is it for?') }}</p>
                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                        <button type="button" wire:click="useBalanceFor('limousine')"
                                class="rounded-xl border border-chrome-200 p-4 text-start transition hover:border-primary-400 hover:bg-primary-50" data-coupon-balance-for="limousine">
                            <span class="block text-sm font-semibold text-chrome-800">{{ __('Limousine trip') }}</span>
                            <span class="mt-0.5 block text-xs text-chrome-500">{{ __('A driver and a car, point to point or by the hour.') }}</span>
                        </button>
                        <button type="button" wire:click="useBalanceFor('rental')"
                                class="rounded-xl border border-chrome-200 p-4 text-start transition hover:border-primary-400 hover:bg-primary-50" data-coupon-balance-for="rental">
                            <span class="block text-sm font-semibold text-chrome-800">{{ __('Rental car') }}</span>
                            <span class="mt-0.5 block text-xs text-chrome-500">{{ __('The customer drives, by the day, week or month.') }}</span>
                        </button>
                    </div>

                    <p class="mt-3 text-[11px] text-chrome-400">
                        {{ __('The new booking opens for this customer with the balance in use. What the booking costs comes off when it is saved, and the rest stays with the customer.') }}
                    </p>

                    <div class="mt-4 flex justify-end">
                        <button type="button" wire:click="closeUse" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- ── Customer's coupons ──
         Everything one customer holds: the figures, the coupons the balance is
         made of (each with where it came from) and where it was used. --}}
    @if ($holderOpen && $holderOpen->customerId() !== null)
        @php
            $h = $holderOpen;
            $hState = $h->state();
            $hBalance = $h->balance();
            $hCustomerId = $h->customerId();
            $hSent = $h->sentAt();
            $hRanOut = $h->ranOut();
        @endphp
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4"
             wire:key="holder-box-{{ $h->key }}"
             x-data x-on:keydown.escape.window="$wire.closeHolder()">
            <div class="flex min-h-full items-center justify-center">
                <div class="w-full max-w-lg rounded-2xl bg-white p-5 shadow-pop sm:p-6" x-on:click.outside="$wire.closeHolder()" data-holder-box>
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="break-words text-base font-bold text-chrome-900">
                                <bdi>{{ $h->name() !== '' ? $h->name() : '—' }}</bdi>
                                <span class="ms-1 rounded px-2 py-0.5 align-middle text-[11px] font-semibold uppercase {{ $stateBadge[$hState] ?? 'bg-chrome-100 text-chrome-600' }}">{{ $stateLabel($hState) }}</span>
                            </h2>
                            <p class="mt-0.5 text-sm text-chrome-600">
                                {{ __('Customer\'s coupons') }}
                                @if ($h->customer?->phone) · <bdi dir="ltr">{{ $h->customer->phone }}</bdi> @endif
                            </p>
                        </div>
                        <button type="button" wire:click="closeHolder"
                                class="text-lg leading-none text-chrome-400 hover:text-chrome-700" aria-label="{{ __('Close') }}">&times;</button>
                    </div>

                    <dl class="mt-4 grid gap-2 text-center {{ $hRanOut > 0.001 ? 'grid-cols-2 sm:grid-cols-4' : 'grid-cols-3' }}" data-holder-figures>
                        <div class="rounded-lg bg-chrome-50 px-2 py-2">
                            <dt class="text-[11px] text-chrome-500">{{ __('Issued') }}</dt>
                            <dd class="text-sm font-semibold tabular-nums text-chrome-800">{{ $money($h->issued()) }}</dd>
                        </div>
                        <div class="rounded-lg bg-chrome-50 px-2 py-2">
                            <dt class="text-[11px] text-chrome-500">{{ __('Used') }}</dt>
                            <dd class="text-sm font-semibold tabular-nums text-chrome-800">{{ $money($h->used()) }}</dd>
                        </div>
                        @if ($hRanOut > 0.001)
                            <div class="rounded-lg bg-red-50 px-2 py-2">
                                <dt class="text-[11px] text-red-600">{{ __('Ran out') }}</dt>
                                <dd class="text-sm font-semibold tabular-nums text-red-700">{{ $money($hRanOut) }}</dd>
                            </div>
                        @endif
                        <div class="rounded-lg bg-emerald-50 px-2 py-2">
                            <dt class="text-[11px] text-emerald-700">{{ __('Balance') }}</dt>
                            <dd class="text-sm font-bold tabular-nums {{ $hBalance > 0.001 ? 'text-emerald-700' : 'text-chrome-400' }}" data-holder-balance>{{ $money($hBalance) }}</dd>
                        </div>
                    </dl>
                    @if ($lastDaySentence($h) !== '')
                        <p class="mt-2 text-xs text-chrome-600" data-holder-last-day-line>{{ $lastDaySentence($h) }}</p>
                    @endif

                    {{-- The paper the customer holds: sent or not, and whether it still shows today's figure. --}}
                    <p class="mt-2 text-xs {{ $hSent && $hBalance > 0.001 && $h->changedSinceSent() ? 'font-medium text-amber-700' : 'text-chrome-500' }}" data-holder-sent>
                        @if (! $hSent)
                            {{ __('The customer has not been sent their coupon balance yet.') }}
                        @elseif ($hBalance > 0.001 && $h->changedSinceSent())
                            {{ __('Sent to :email on :date. The balance has changed since then: send it again.', ['email' => $h->sentTo(), 'date' => $hSent->isoFormat('DD-MMM-YY HH:mm')]) }}
                        @else
                            {{ __('Sent to :email on :date', ['email' => $h->sentTo(), 'date' => $hSent->isoFormat('DD-MMM-YY HH:mm')]) }}
                        @endif
                    </p>

                    <div class="mt-4" data-holder-coupons>
                        <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('What the balance is made of') }}</p>
                        <ul class="mt-2 divide-y divide-chrome-100 rounded-lg ring-1 ring-chrome-200">
                            @foreach ($h->coupons() as $c)
                                @php
                                    $cState = $balanceOf::stateOf($c);
                                    $cLeft = $balanceOf::leftOf($c);
                                    $cStory = $stories[$c->id] ?? null;
                                @endphp
                                <li class="px-3 py-2.5" wire:key="holder-box-cpn-{{ $c->id }}" data-holder-coupon="{{ $c->id }}">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <p class="text-sm font-semibold text-chrome-900">
                                                <span class="whitespace-nowrap">{{ $c->code }}</span>
                                                <span class="ms-1 rounded px-1.5 py-0.5 align-middle text-[10px] font-semibold uppercase {{ $stateBadge[$cState] ?? 'bg-chrome-100 text-chrome-600' }}">{{ $stateLabel($cState) }}</span>
                                            </p>
                                            @if ($cStory)
                                                <p class="mt-0.5 break-words text-xs text-chrome-600">{{ $storyOf::summary($cStory) }}</p>
                                            @endif
                                        </div>
                                        <p class="shrink-0 text-end text-sm font-bold tabular-nums {{ $balanceOf::spendableOf($c) > 0.001 ? 'text-emerald-700' : 'text-chrome-400' }}">
                                            <span class="whitespace-nowrap">{{ $money($cLeft) }}</span>
                                            <span class="block whitespace-nowrap text-[11px] font-normal text-chrome-500">{{ __('left of :issued', ['issued' => $money($c->amount)]) }}</span>
                                        </p>
                                    </div>
                                    <div class="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-chrome-500">
                                        <span>{{ __('Valid until') }}: <span class="whitespace-nowrap font-medium text-chrome-700">{{ $c->expires_at?->isoFormat('DD-MMM-YYYY') ?? __('No limit') }}</span></span>
                                        @if ($c->tripNumbers() !== [])
                                            <span data-holder-coupon-trips>{{ __('Trip numbers') }}: <span dir="ltr" class="font-medium text-chrome-700">{{ implode(', ', $c->tripNumbers()) }}</span></span>
                                        @endif
                                        <button type="button" wire:click="openDetails({{ $c->id }})" class="font-medium text-primary-700 hover:underline" data-coupon-details>{{ __('Coupon details') }}</button>
                                        {{-- Only a coupon the owner GAVE, and only by the owner. One from a
                                             cancelled trip is taken back by restoring the trip. --}}
                                        @if ($isOwner && $c->isGift() && ! $c->isVoided())
                                            <button type="button" wire:click="takeBack({{ $c->id }})"
                                                    wire:confirm="{{ __('Take coupon :code back? What is left on it (:amount) can no longer be used.', ['code' => $c->code, 'amount' => $money($cLeft)]) }}"
                                                    class="font-medium text-red-600 hover:underline" data-coupon-take-back>{{ __('Take it back') }}</button>
                                        @endif
                                        @if ($canEditCoupons && ! $c->isVoided())
                                            <button type="button" wire:click="openEdit({{ $c->id }})" class="font-medium text-primary-700 hover:underline" data-holder-coupon-edit>{{ __('Edit') }}</button>
                                            <button type="button" wire:click="openTripNumber({{ $c->id }})" class="font-medium text-primary-700 hover:underline" data-holder-coupon-trip>{{ __('Add trip number') }}</button>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </div>

                    <div class="mt-4" data-holder-uses>
                        <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Where it was used') }}</p>
                        @forelse ($h->uses() as $use)
                            <p class="mt-1 text-xs text-chrome-700">
                                <bdi class="whitespace-nowrap font-semibold tabular-nums">−{{ $money($use['amount']) }}</bdi>
                                @if ($use['reference'] !== '') · <bdi class="whitespace-nowrap">{{ $use['reference'] }}</bdi> @endif
                                · <bdi class="whitespace-nowrap">{{ $use['on']?->isoFormat('DD-MMM-YYYY') }}</bdi>
                                <span class="text-chrome-400">· <bdi class="whitespace-nowrap">{{ $use['code'] }}</bdi></span>
                            </p>
                        @empty
                            <p class="mt-1 text-xs text-chrome-500">{{ __('Not used yet.') }}</p>
                        @endforelse
                    </div>

                    <div class="mt-5 flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-chrome-100 pt-4 text-xs font-medium">
                        @if ($canWrite)
                            <button type="button" x-on:click="$dispatch('open-coupon-balance-send', { customerId: {{ $hCustomerId }} }); $wire.closeHolder()"
                                    class="text-primary-700 hover:underline" data-holder-box-send>{{ $hSent ? __('Send the balance again') : __('Email the balance to the customer') }}</button>
                        @endif
                        <a href="{{ url('/app/limousine/coupon/customer/' . $hCustomerId . '/pdf') }}" class="text-primary-700 hover:underline" data-holder-box-pdf>{{ __('Download the paper (PDF)') }}</a>
                        @if ($isOwner && $hBalance > 0.001)
                            <button type="button" wire:click="openLastDay('{{ $h->key }}')" class="text-primary-700 hover:underline" data-holder-box-last-day>{{ __('Change the last day') }}</button>
                        @endif
                    </div>

                    <div class="mt-4 flex justify-end gap-2">
                        <button type="button" wire:click="closeHolder" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                        @if ($canWrite && $hBalance > 0.001)
                            <button type="button" wire:click="openUseBalance('{{ $h->key }}')" class="o-btn-primary text-sm" data-holder-box-use>{{ __('Use the balance') }}</button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- ── Edit a coupon (Via, and whoever the owner ticks) ──
         No close-on-outside-click: a stray click must not lose what was typed. --}}
    @if ($editing)
        @php $eUsed = $balanceOf::usedOf($editing); @endphp
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4"
             wire:key="edit-coupon-{{ $editing->id }}"
             x-data x-on:keydown.escape.window="$wire.closeEdit()">
            <div class="flex min-h-full items-center justify-center">
                <form wire:submit.prevent="saveEdit" class="w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6" data-coupon-edit-box>
                    <h2 class="text-base font-bold text-chrome-900">{{ __('Edit coupon :code', ['code' => $editing->code]) }}</h2>
                    <p class="mt-1 break-words text-sm text-chrome-500">
                        <bdi>{{ $editing->customer?->name ?? __('No customer') }}</bdi>
                        @if ($eUsed > 0.001)
                            · {{ __(':used already used', ['used' => $money($eUsed)]) }}
                        @endif
                    </p>

                    <div class="mt-4 space-y-3">
                        <label class="block">
                            <span class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Code') }}</span>
                            <input type="text" wire:model="editCode" dir="ltr" maxlength="40" class="o-input w-full" data-coupon-edit-code>
                            @error('editCode') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }}</span>
                            <input type="number" step="0.001" min="0" wire:model="editAmount" dir="ltr" class="o-input w-full" data-coupon-edit-amount>
                            @error('editAmount') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                        </label>
                        <div>
                            <span class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Valid until') }}</span>
                            @unless ($editNoLimit)
                                <div wire:key="edit-until">
                                    <x-date-field wire:model="editUntil" class="o-input w-full" data-coupon-edit-until />
                                </div>
                            @endunless
                            <label class="mt-1.5 flex items-center gap-2 text-sm text-chrome-700">
                                <input type="checkbox" wire:model.live="editNoLimit" data-coupon-edit-no-limit>
                                {{ __('No limit') }}
                            </label>
                            @error('editUntil') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                        <label class="block">
                            <span class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Note') }}</span>
                            <textarea wire:model="editNote" rows="2" maxlength="500" class="o-input w-full" data-coupon-edit-note></textarea>
                            @error('editNote') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                        </label>

                        {{-- Every trip number the coupon carries. One a cancellation made keeps that trip first; it cannot be changed here. --}}
                        <div data-coupon-edit-trips>
                            <span class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Trip numbers') }}</span>
                            @if ($editing->limo_leg_id !== null && $editing->leg_reference)
                                <div class="mb-1.5 flex items-center gap-2 rounded-lg bg-chrome-50 px-3 py-2 text-sm text-chrome-700 ring-1 ring-chrome-200" data-coupon-edit-trip-fixed>
                                    <span dir="ltr" class="font-medium">{{ $editing->leg_reference }}</span>
                                    <span class="text-xs text-chrome-500">· {{ __('The cancelled trip this coupon came from. It cannot be changed.') }}</span>
                                </div>
                            @endif
                            <div class="space-y-1.5">
                                @foreach ($editTrips as $i => $trip)
                                    <div wire:key="edit-trip-{{ $i }}">
                                        <div class="flex items-center gap-2">
                                            <input type="text" wire:model="editTrips.{{ $i }}" dir="ltr" maxlength="40" class="o-input w-full"
                                                   placeholder="{{ __('Trip number') }}" data-coupon-edit-trip="{{ $i }}">
                                            <button type="button" wire:click="removeEditTrip({{ $i }})" class="shrink-0 rounded-lg p-2 text-chrome-400 hover:bg-red-50 hover:text-red-600"
                                                    title="{{ __('Remove this trip number') }}" aria-label="{{ __('Remove this trip number') }}" data-coupon-edit-trip-remove="{{ $i }}">
                                                <svg class="size-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/>
                                                </svg>
                                            </button>
                                        </div>
                                        @error('editTrips.' . $i) <span class="mt-1 block text-xs text-red-600" data-coupon-edit-trip-error>{{ $message }}</span> @enderror
                                    </div>
                                @endforeach
                            </div>
                            @if (count($editTrips) < \Modules\Limousine\Services\CouponEditor::MAX_TRIPS)
                                <button type="button" wire:click="addEditTrip" class="mt-1.5 inline-flex items-center gap-1 text-sm font-medium text-primary-700 hover:underline" data-coupon-edit-trip-add>
                                    <svg class="size-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/>
                                    </svg>
                                    {{ $editTrips === [] && ! ($editing->limo_leg_id !== null && $editing->leg_reference) ? __('Add a trip number') : __('Add another trip number') }}
                                </button>
                            @endif
                            <p class="mt-1 text-xs text-chrome-500">
                                {{ $editing->customer_id !== null
                                    ? __('Each trip must be one of this customer\'s trips.')
                                    : __('This coupon has no customer yet: it will belong to the trip\'s customer.') }}
                            </p>
                        </div>

                        <label class="block">
                            <span class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Reason for the change') }}</span>
                            <textarea wire:model="editReason" rows="2" maxlength="500" class="o-input w-full"
                                      placeholder="{{ __('Why is this coupon being changed?') }}" data-coupon-edit-reason></textarea>
                            @error('editReason') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                        </label>
                    </div>

                    <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200">
                        {{ __('The change and its reason are kept in the activity log. If the code changes, the customer\'s copy shows the old code until it is sent again.') }}
                    </p>

                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" wire:click="closeEdit" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveEdit" class="o-btn-primary text-sm" data-coupon-edit-save>{{ __('Save') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ── Add a trip number to a coupon ── --}}
    @if ($tripNumbering)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4"
             wire:key="trip-number-{{ $tripNumbering->id }}"
             x-data x-on:keydown.escape.window="$wire.closeTripNumber()">
            <div class="flex min-h-full items-center justify-center">
                <form wire:submit.prevent="saveTripNumber" class="w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6" data-coupon-trip-box>
                    <h2 class="text-base font-bold text-chrome-900">{{ __('Add trip number') }}</h2>
                    <p class="mt-1 break-words text-sm text-chrome-500">
                        {{ $tripNumbering->code }} · <bdi>{{ $tripNumbering->customer?->name ?? __('No customer') }}</bdi>
                    </p>
                    @if ($tripNumbering->tripNumbers() !== [])
                        <p class="mt-2 text-sm text-chrome-600" data-coupon-trip-current>
                            {{ __('It already carries') }}: <span dir="ltr" class="font-medium text-chrome-800">{{ implode(', ', $tripNumbering->tripNumbers()) }}</span>.
                            {{ __('The new number is added to these. To change or remove one, use Edit.') }}
                        </p>
                    @endif

                    <label class="mt-4 block">
                        <span class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Trip number') }}</span>
                        <input type="text" wire:model="tripNumber" dir="ltr" maxlength="40" class="o-input w-full" data-coupon-trip-input>
                        @error('tripNumber') <span class="mt-1 block text-xs text-red-600" data-coupon-trip-error>{{ $message }}</span> @enderror
                    </label>
                    <p class="mt-2 text-xs text-chrome-500">
                        {{ $tripNumbering->customer_id !== null
                            ? __('The trip must be one of this customer\'s trips.')
                            : __('This coupon has no customer yet: it will belong to the trip\'s customer.') }}
                    </p>

                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" wire:click="closeTripNumber" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveTripNumber" class="o-btn-primary text-sm" data-coupon-trip-save>{{ __('Save') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ── Change the last day (the owner only) ──
         A new last day, or none, for everything this customer can still use.
         No close-on-outside-click: a stray click must not lose the choice. --}}
    @if ($lastDayHolder && $isOwner)
        @php $choice = 'flex items-start gap-2.5 rounded-lg px-3 py-2.5 ring-1 cursor-pointer'; @endphp
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4"
             wire:key="last-day-{{ $lastDayHolder->key }}"
             x-data x-on:keydown.escape.window="$wire.closeLastDay()">
            <div class="flex min-h-full items-center justify-center">
                <form wire:submit.prevent="saveLastDay" class="w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6" data-last-day-box>
                    <h2 class="text-base font-bold text-chrome-900">{{ __('Change the last day') }}</h2>
                    <p class="mt-1 break-words text-sm text-chrome-500">
                        <bdi>{{ $lastDayHolder->name() }}</bdi> ·
                        <span class="whitespace-nowrap font-semibold text-emerald-700">{{ $money($lastDayHolder->balance()) }}</span>
                        {{ __('left to use') }}
                    </p>
                    @if ($lastDaySentence($lastDayHolder) !== '')
                        <p class="mt-1 text-xs text-chrome-600" data-last-day-now>{{ __('Today:') }} {{ $lastDaySentence($lastDayHolder) }}</p>
                    @endif

                    <fieldset class="mt-4 space-y-2">
                        <legend class="mb-1.5 block text-sm font-medium text-chrome-700">{{ __('Until when can it be used?') }}</legend>
                        <label class="{{ $choice }} {{ $lastDayMode === \Modules\Limousine\Livewire\Coupons::LAST_DAY_DATE ? 'bg-primary-50 ring-primary-300' : 'ring-chrome-200' }}">
                            <input type="radio" name="lastDayMode" wire:model.live="lastDayMode" value="date" class="mt-0.5" data-last-day-mode-date>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-semibold text-chrome-900">{{ __('Until a date') }}</span>
                                @if ($lastDayMode === \Modules\Limousine\Livewire\Coupons::LAST_DAY_DATE)
                                    <span class="mt-1.5 block" wire:key="last-day-date">
                                        <x-date-field wire:model="lastDayDate" class="o-input w-full" data-last-day-date />
                                    </span>
                                @endif
                            </span>
                        </label>
                        <label class="{{ $choice }} {{ $lastDayMode === \Modules\Limousine\Livewire\Coupons::LAST_DAY_NONE ? 'bg-primary-50 ring-primary-300' : 'ring-chrome-200' }}">
                            <input type="radio" name="lastDayMode" wire:model.live="lastDayMode" value="none" class="mt-0.5" data-last-day-mode-none>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-chrome-900">{{ __('No limit') }}</span>
                                <span class="block text-xs text-chrome-600">{{ __('It has no last day: the customer can use it at any time.') }}</span>
                            </span>
                        </label>
                    </fieldset>
                    @error('lastDayDate') <p class="mt-1 text-xs text-red-600" data-last-day-error>{{ $message }}</p> @enderror
                    @error('lastDayMode') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

                    <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200">
                        {{ __('This changes the last day of everything this customer can still use. Credit that already ran out stays as it is.') }}
                    </p>

                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" wire:click="closeLastDay" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveLastDay" class="o-btn-primary text-sm" data-last-day-save>{{ __('Save') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- ── Spend this credit ──
         The customer's money, so they choose what it buys. Both businesses take
         it, and the code travels to the form rather than being copied by hand. --}}
    @if ($using)
        {{-- The box can be taller than a phone now that it tells the story, so
             the page behind the box scrolls, not the box's edge. --}}
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4"
             wire:key="use-{{ $using->id }}"
             x-on:keydown.escape.window="$wire.closeUse()">
          <div class="flex min-h-full items-center justify-center">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6" x-on:click.outside="$wire.closeUse()" data-coupon-use-box>
                <h2 class="text-base font-bold text-chrome-900">{{ __('Use this coupon') }}</h2>
                <p class="mt-1 text-sm text-chrome-500">
                    {{ $using->code }} ·
                    <span class="font-semibold text-emerald-700">{{ $money($balanceOf::leftOf($using)) }}</span>
                    {{ __('to put towards a booking') }}
                </p>

                {{-- Why the customer holds it, before it is spent. --}}
                @isset($stories[$using->id])
                    <div class="mt-3">
                        @include('limousine::partials.coupon-story', ['story' => $stories[$using->id]])
                    </div>
                @endisset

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
        </div>
    @endif

    {{-- ── Coupon details ──
         The whole of one coupon for whoever is asked about it: what it is
         worth, what is left, where it came from and where it was used. --}}
    @if ($details)
        @php
            $dState = $balanceOf::stateOf($details);
            $dBadge = $stateBadge[$dState] ?? 'bg-chrome-100 text-chrome-600';
            $dSpendable = $balanceOf::spendableOf($details) > 0.001;
            // A customer's coupon is one part of their balance: the way on is
            // back to everything they hold, and it is spent as one.
            $dHolderKey = $details->customer !== null ? $balanceOf::customerKey((int) $details->customer->id) : null;
        @endphp
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4"
             wire:key="details-{{ $details->id }}"
             x-data x-on:keydown.escape.window="$wire.closeDetails()">
            <div class="flex min-h-full items-center justify-center">
                <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6" x-on:click.outside="$wire.closeDetails()" data-coupon-details-box>
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="text-base font-bold text-chrome-900">
                                {{ __('Coupon :code', ['code' => $details->code]) }}
                                <span class="ms-1 rounded px-2 py-0.5 align-middle text-[11px] font-semibold uppercase {{ $dBadge }}">{{ $stateLabel($dState) }}</span>
                            </h2>
                            <p class="mt-0.5 break-words text-sm text-chrome-600">{{ $details->customer?->name ?? __('No customer') }}</p>
                        </div>
                        <button type="button" wire:click="closeDetails"
                                class="text-lg leading-none text-chrome-400 hover:text-chrome-700" aria-label="{{ __('Close') }}">&times;</button>
                    </div>

                    <dl class="mt-4 grid grid-cols-3 gap-2 text-center">
                        <div class="rounded-lg bg-chrome-50 px-2 py-2">
                            <dt class="text-[11px] text-chrome-500">{{ __('Issued') }}</dt>
                            <dd class="text-sm font-semibold tabular-nums text-chrome-800">{{ $money($details->amount) }}</dd>
                        </div>
                        <div class="rounded-lg bg-chrome-50 px-2 py-2">
                            <dt class="text-[11px] text-chrome-500">{{ __('Used') }}</dt>
                            <dd class="text-sm font-semibold tabular-nums text-chrome-800">{{ $money($balanceOf::usedOf($details)) }}</dd>
                        </div>
                        <div class="rounded-lg bg-chrome-50 px-2 py-2">
                            <dt class="text-[11px] text-chrome-500">{{ __('Remaining') }}</dt>
                            <dd class="text-sm font-bold tabular-nums {{ $dSpendable ? 'text-emerald-700' : 'text-chrome-400' }}">{{ $money($balanceOf::leftOf($details)) }}</dd>
                        </div>
                    </dl>
                    <p class="mt-2 text-xs text-chrome-500">
                        {{ __('Valid until') }}: <span class="font-medium text-chrome-700" data-coupon-details-until>{{ $details->expires_at?->isoFormat('DD-MMM-YYYY') ?? __('No limit') }}</span>
                    </p>
                    <p class="mt-1 flex flex-wrap items-baseline gap-x-3 gap-y-1 text-xs text-chrome-500" data-coupon-details-trips>
                        <span><span>{{ count($detailsTrips) > 1 ? __('Trip numbers') : __('Trip number') }}:</span> <span class="font-medium text-chrome-700" dir="ltr" data-coupon-details-trip>
                            @forelse ($detailsTrips as $t)
                                @if ($t['booking_id'])
                                    <a href="{{ url('/app/limousine/booking/' . $t['booking_id']) }}" wire:navigate class="underline decoration-dotted hover:text-primary-700"
                                       title="{{ __('Open the booking') }}">{{ $t['number'] }}</a>{{ $loop->last ? '' : ',' }}
                                @else
                                    {{ $t['number'] }}{{ $loop->last ? '' : ',' }}
                                @endif
                            @empty
                                —
                            @endforelse
                        </span></span>
                        @if ($canEditCoupons && ! $details->isVoided())
                            <button type="button" wire:click="openTripNumber({{ $details->id }})" class="font-medium text-primary-700 hover:underline" data-coupon-details-trip-edit>{{ __('Add trip number') }}</button>
                            @if ($detailsTrips !== [])
                                <button type="button" wire:click="openEdit({{ $details->id }})" class="font-medium text-primary-700 hover:underline" data-coupon-details-trip-change>{{ __('Change trip numbers') }}</button>
                            @endif
                        @endif
                    </p>

                    @isset($stories[$details->id])
                        <div class="mt-4">
                            @include('limousine::partials.coupon-story', ['story' => $stories[$details->id]])
                        </div>
                    @endisset

                    <div class="mt-4" data-coupon-details-uses>
                        <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Where it was used') }}</p>
                        @forelse ($details->redemptions as $r)
                            <p class="mt-1 text-xs text-chrome-700">
                                <bdi class="whitespace-nowrap font-semibold tabular-nums">−{{ $money($r->amount) }}</bdi>
                                @if ($r->booking_reference) · <bdi class="whitespace-nowrap">{{ $r->booking_reference }}</bdi> @endif
                                · <bdi class="whitespace-nowrap">{{ $r->created_at?->isoFormat('DD-MMM-YYYY') }}</bdi>
                            </p>
                        @empty
                            <p class="mt-1 text-xs text-chrome-500">{{ __('Not used yet.') }}</p>
                        @endforelse
                    </div>

                    <div class="mt-5 flex flex-wrap items-center justify-end gap-2">
                        {{-- One box at a time: this is the way back to everything the customer holds. --}}
                        @if ($dHolderKey !== null)
                            <button type="button" wire:click="openHolder('{{ $dHolderKey }}')" class="me-auto text-xs font-medium text-primary-700 hover:underline" data-coupon-details-back>{{ __('All of this customer\'s coupons') }}</button>
                        @endif
                        <button type="button" wire:click="closeDetails" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                        @if ($canWrite && $dSpendable)
                            @if ($dHolderKey !== null)
                                {{-- Spent as one with the rest of what the customer holds. --}}
                                <button type="button" wire:click="openUseBalance('{{ $dHolderKey }}')" class="o-btn-primary text-sm" data-coupon-details-use>{{ __('Use the balance') }}</button>
                            @else
                                <button type="button" wire:click="openUse({{ $details->id }})" class="o-btn-primary text-sm" data-coupon-details-use>{{ __('Use this coupon') }}</button>
                            @endif
                        @endif
                    </div>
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
                    <span class="font-semibold text-emerald-700">{{ $money($balanceOf::leftOf($sending)) }}</span>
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
                            <p class="mt-1 text-xs text-chrome-500">{{ __('Credit for a customer of your choice. Only the owner can give one.') }}</p>
                        </div>
                        <button type="button" wire:click="closeGive"
                                class="text-lg leading-none text-chrome-400 hover:text-chrome-700" aria-label="{{ __('Close') }}">&times;</button>
                    </div>

                    {{-- The cancelled trip the coupon is about. First, because the owner
                         starts from the trip ("I cancelled trip X"); choosing it fills in
                         the customer. Optional: a coupon needs no trip. --}}
                    <div class="mt-4" data-give-trip>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">
                            {{ __('Cancelled trip') }} <span class="font-normal text-chrome-400">({{ __('optional') }})</span>
                        </label>
                        <x-searchable-select wire:model.live="giftTrip" class="o-input w-full"
                            :options="$giftTrips"
                            :placeholder="__('— No trip —')"
                            :empty="__('No cancelled trips to choose from')"
                            :search-placeholder="__('Search trip number, customer or place…')" />
                        @error('giftTrip') <p class="mt-1 text-xs text-red-600" data-give-trip-error>{{ $message }}</p> @enderror
                        <p class="mt-1 text-xs text-chrome-400">
                            @if (! $giftTripFacts && $giftCustomer !== '')
                                {{ __('Only this customer\'s cancelled trips are listed. Clear the customer to see everyone\'s.') }}
                            @elseif ($giftTripsCapped)
                                {{ __('The :count most recently cancelled trips are listed. Choose the customer first to see all of theirs.', ['count' => \Modules\Limousine\Livewire\Coupons::TRIP_LIST_LIMIT]) }}
                            @else
                                {{ __('Choose the trip this coupon is about. Whoever uses the coupon later sees the trip and why it was cancelled.') }}
                            @endif
                        </p>
                    </div>

                    @if ($giftTripFacts)
                        <div class="mt-3 rounded-lg bg-chrome-50 px-3 py-2.5 ring-1 ring-chrome-200" data-give-trip-facts>
                            @include('limousine::partials.coupon-trip-facts', ['trip' => $giftTripFacts])
                        </div>

                        {{-- Said before a second coupon is made for the same trip. --}}
                        @foreach ($giftTripCoupons as $standing)
                            <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900 ring-1 ring-amber-200" data-give-trip-has-coupon>
                                {{ __('This trip already has coupon :code for :amount (:left left). A new one is on top of it.', [
                                    'code' => $standing->code,
                                    'amount' => $money($standing->amount),
                                    'left' => $money($standing->remaining()),
                                ]) }}
                            </p>
                        @endforeach
                    @endif

                    <div class="mt-4">
                        <div class="mb-1 flex items-center justify-between gap-2">
                            <label class="block text-sm font-medium text-chrome-700">{{ __('Customer') }} *</label>
                            {{-- With a trip chosen the customer is the trip's, so there is nobody to add. --}}
                            @unless ($giftCustomerLocked)
                                <button type="button" wire:click="openCustomerModal" data-give-new-customer
                                        class="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs font-medium text-primary-700 hover:bg-primary-50">
                                    <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 5a1 1 0 0 1 1 1v3h3a1 1 0 1 1 0 2h-3v3a1 1 0 1 1-2 0v-3H6a1 1 0 1 1 0-2h3V6a1 1 0 0 1 1-1Z"/></svg>
                                    {{ __('New customer') }}
                                </button>
                            @endunless
                        </div>
                        <x-searchable-select wire:model.live="giftCustomer" class="o-input w-full"
                            :disabled="$giftCustomerLocked"
                            :options="collect($giftCustomers)->map(fn ($c) => [
                                'value' => $c->id,
                                'label' => $c->name . ($c->phone ? ' · ' . $c->phone : ''),
                            ])->all()"
                            :search-placeholder="__('Search name or number…')" />
                        @error('giftCustomer') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        @if ($giftCustomerLocked)
                            <p class="mt-1 text-xs text-chrome-400" data-give-customer-locked>{{ __('Taken from the trip.') }}</p>
                        @endif
                        {{-- One balance per customer: the new coupon joins what they hold. --}}
                        @if ($giftHoldingBalance > 0.001)
                            <p class="mt-1 text-xs font-medium text-emerald-700" data-give-holding>
                                {{ __('This customer already has a coupon balance of :amount. The new coupon is added to it.', ['amount' => $money($giftHoldingBalance)]) }}
                            </p>
                        @endif
                    </div>

                    {{-- A refund is on record for the chosen trip: the one question
                         that decides whether the customer gets the value once or twice. --}}
                    @if ($giftRefund)
                        @php
                            $insteadOn = $giftMode === \Modules\Limousine\Livewire\Coupons::MODE_INSTEAD && $giftInsteadRefusal === null;
                            $refundText = $money($giftTripFacts['amount']);
                            $choice = 'flex items-start gap-2.5 rounded-lg px-3 py-2.5 ring-1';
                        @endphp
                        <fieldset class="mt-4" data-give-mode>
                            <legend class="mb-1.5 block text-sm font-medium text-chrome-700">
                                {{ __('This trip has a refund of :amount on record. What is this coupon?', ['amount' => $refundText]) }}
                            </legend>
                            <div class="space-y-2">
                                <label class="{{ $choice }} {{ $insteadOn ? 'bg-primary-50 ring-primary-300' : 'ring-chrome-200' }} {{ $giftInsteadRefusal !== null ? 'cursor-not-allowed opacity-70' : 'cursor-pointer' }}">
                                    <input type="radio" name="giftMode" wire:model.live="giftMode" value="instead" class="mt-0.5"
                                           @disabled($giftInsteadRefusal !== null) data-give-mode-instead>
                                    <span class="min-w-0">
                                        <span class="block text-sm font-semibold text-chrome-900">{{ __('Instead of the refund') }}</span>
                                        <span class="block text-xs text-chrome-600">{{ __('The customer keeps the :amount as a coupon, and no refund is owed any more.', ['amount' => $refundText]) }}</span>
                                        @if ($giftInsteadRefusal !== null)
                                            <span class="mt-0.5 block text-xs font-medium text-red-600" data-give-instead-refusal>{{ $giftInsteadRefusal }}</span>
                                            @if ($giftInsteadNeedsNoLimit)
                                                <span class="mt-0.5 block text-xs font-medium text-chrome-700" data-give-instead-no-limit-hint>{{ __('Tick "No limit" below and it can be given.') }}</span>
                                            @endif
                                        @endif
                                    </span>
                                </label>
                                <label class="{{ $choice }} cursor-pointer {{ ! $insteadOn ? 'bg-primary-50 ring-primary-300' : 'ring-chrome-200' }}">
                                    <input type="radio" name="giftMode" wire:model.live="giftMode" value="gift" class="mt-0.5" data-give-mode-gift>
                                    <span class="min-w-0">
                                        <span class="block text-sm font-semibold text-chrome-900">{{ __('Extra, on top of the refund') }}</span>
                                        <span class="block text-xs text-chrome-600">{{ __('The refund of :amount stays on record. This coupon is the company\'s gift.', ['amount' => $refundText]) }}</span>
                                    </span>
                                </label>
                            </div>
                        </fieldset>
                    @endif

                    @if ($giftRefund && $giftMode === \Modules\Limousine\Livewire\Coupons::MODE_INSTEAD && $giftInsteadRefusal === null)
                        {{-- The booking lost more than this trip: its other cancelled trips
                             with a refund on record go in the same press (the owner's
                             request, 2026-12-24). Ticked from the start; cleared, only the
                             chosen trip is done. --}}
                        @if ($giftOtherTrips !== [])
                            <label class="mt-4 flex cursor-pointer items-start gap-2.5 rounded-lg px-3 py-2.5 ring-1 {{ $giftAllOn ? 'bg-primary-50 ring-primary-300' : 'ring-chrome-200' }}" data-give-all-trips-row>
                                <input type="checkbox" wire:model.live="giftAllTrips" class="mt-0.5 rounded border-chrome-300" data-give-all-trips>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold text-chrome-900">{{ __('All :count cancelled trips of this booking', ['count' => count($giftOtherTrips) + 1]) }}</span>
                                    <span class="block text-xs text-chrome-600">{{ __('These trips of the same booking have a refund on record too. Ticked, this one press gives a coupon for each of them.') }}</span>
                                    <span class="mt-1.5 block space-y-0.5 text-xs text-chrome-700" data-give-other-trips>
                                        @foreach ($giftOtherTrips as $other)
                                            <span class="flex items-baseline justify-between gap-3">
                                                <span class="min-w-0">
                                                    <bdi class="font-semibold">{{ $other['reference'] }}</bdi>
                                                    @if ($other['when'])
                                                        <span class="text-chrome-500">· <bdi class="whitespace-nowrap">{{ $other['when']->isoFormat('DD-MMM-YYYY') }}</bdi></span>
                                                    @endif
                                                    @if ($other['part'])
                                                        <span class="text-chrome-500">· {{ __('part paid') }}</span>
                                                    @endif
                                                </span>
                                                <bdi class="shrink-0 whitespace-nowrap font-semibold tabular-nums">{{ $money($other['amount']) }}</bdi>
                                            </span>
                                        @endforeach
                                    </span>
                                </span>
                            </label>
                        @endif

                        {{-- The amount and the last day are the refund's and the booking's: nothing to type. --}}
                        <div class="mt-4 rounded-lg bg-emerald-50 px-3 py-2.5 text-sm text-emerald-800 ring-1 ring-emerald-200" data-give-instead>
                            <p class="font-semibold">
                                @if ($giftNoLimit)
                                    {{ __('The customer gets a coupon for :amount instead, with no last day.', ['amount' => $money($giftInsteadTotal)]) }}
                                @else
                                    {{ __('The customer gets a coupon for :amount instead, valid until :date.', [
                                        'amount' => $money($giftInsteadTotal),
                                        'date' => $giftInsteadUntil?->isoFormat('DD-MMM-YYYY') ?? '—',
                                    ]) }}
                                @endif
                            </p>
                            @if ($giftAllOn)
                                <p class="mt-0.5 text-xs" data-give-instead-all>
                                    {{ __('That is the refunds of all :count trips together.', ['count' => count($giftOtherTrips) + 1]) }}
                                </p>
                            @elseif ($giftTripFacts['amount'] + 0.0005 < $giftTripFacts['price'])
                                <p class="mt-0.5 text-xs" data-give-instead-part>
                                    {{ __('That is the part that was paid towards this trip, not its price of :price.', ['price' => $money($giftTripFacts['price'])]) }}
                                </p>
                            @endif
                        </div>
                        @include('limousine::partials.coupon-no-limit-tick')
                        <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900 ring-1 ring-amber-200" data-give-instead-warning>
                            @if ($giftAllOn)
                                {{ __('Do this only if the money has NOT been sent back to the customer for any of these trips. After this, no refund is owed for them.') }}
                            @else
                                {{ __('Do this only if the money has NOT been sent back to the customer. After this, no refund is owed for this trip.') }}
                            @endif
                        </p>
                    @else

                    <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }} ({{ \App\Erp\Money\Currencies::active()->symbol }}) *</label>
                            <input type="text" inputmode="decimal" wire:model="giftAmount" class="o-input w-full" placeholder="0" data-give-amount>
                            @error('giftAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Valid until') }} @unless ($giftNoLimit) * @endunless</label>
                            @if ($giftNoLimit)
                                <input type="text" class="o-input w-full" value="{{ __('No limit') }}" disabled wire:key="give-until-none" aria-label="{{ __('Valid until') }}" data-give-until-none>
                            @else
                                <div wire:key="give-until-date">
                                    <x-date-field wire:model="giftUntil" class="o-input w-full" data-give-until />
                                </div>
                                @error('giftUntil') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            @endif
                        </div>
                    </div>
                    @unless ($giftNoLimit)
                        <p class="mt-1 text-xs text-chrome-400">{{ __('Filled in with one year from today. Change the date if you want.') }}</p>
                    @endunless
                    @include('limousine::partials.coupon-no-limit-tick')

                    <div class="mt-4">
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Reason') }} *</label>
                        <input type="text" wire:model="giftReason" class="o-input w-full" maxlength="500"
                               placeholder="{{ __('e.g. apology for a late car') }}" data-give-reason>
                        @error('giftReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        <p class="mt-1 text-xs text-chrome-400">{{ __('Only staff see the reason. It is not printed on the customer\'s copy.') }}</p>
                    </div>

                    <p class="mt-4 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200" data-give-gift-note>
                        @if ($giftTripFacts && $giftTripFacts['outcome'] === \Modules\Limousine\Models\LimoLeg::REFUND_FORFEITED && $giftTripFacts['amount'] > 0.001)
                            {{-- This customer DID pay for the trip, and the box above says so:
                                 "nobody paid" under it would read as a mistake. --}}
                            @if ($giftNoLimit)
                                {{ __('The :amount paid for this trip stays kept as it is: this coupon does not change the trip\'s money. It is new credit from the company, which the customer can use on a limousine trip or a rental car, in parts, with no last day.', ['amount' => $money($giftTripFacts['amount'])]) }}
                            @else
                                {{ __('The :amount paid for this trip stays kept as it is: this coupon does not change the trip\'s money. It is new credit from the company, which the customer can use on a limousine trip or a rental car, in parts, until the date above.', ['amount' => $money($giftTripFacts['amount'])]) }}
                            @endif
                        @elseif ($giftNoLimit)
                            {{ __('Nobody paid for this credit: it is the company\'s gift. The customer can use it on a limousine trip or a rental car, in parts, with no last day.') }}
                        @else
                            {{ __('Nobody paid for this credit: it is the company\'s gift. The customer can use it on a limousine trip or a rental car, in parts, until the date above.') }}
                        @endif
                    </p>

                    @endif

                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" wire:click="closeGive" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="giveCoupon" class="o-btn-primary text-sm" data-give-save>{{ $giftAllOn ? __('Give the coupons') : __('Give coupon') }}</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- A person who is not a customer yet: the same small box the booking form uses. --}}
        @include('limousine::partials.customer-modal')
    @endif

    {{-- Email a customer their balance: one paper for everything they hold.
         Its own small component, opened by the `open-coupon-balance-send` event. --}}
    @livewire(\Modules\Limousine\Livewire\CouponBalanceSend::class, [], key('coupon-balance-send'))
</div>
