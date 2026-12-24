{{--
    "Cancel this booking?" on the booking form (2026-12-24).

    It used to ask Yes or No and nothing else. Every trip still to run is
    cancelled by the same rule a single trip is, and the three outcomes differ
    in money, so the box now says what each trip gets back BEFORE the press,
    and asks the one thing the office can choose: money due back as a refund,
    or as a coupon instead. The owner can also give the coupons no last day.

    $cancelBox comes from BookingForm::cancelBox(). On a booking paid in part
    the amounts cannot be known beforehand ($cancelBox['known'] is false): the
    box says so and the answer comes right after the press.

    No close-on-outside-click: a stray tap must not look like an answer.
--}}
@php
    $bd = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $cbRows = $cancelBox['rows'];
    $cbKnown = $cancelBox['known'];
    $cbCouponMade = $cancelBox['couponTrips'] > 0;
    $cbRefund = \Modules\Limousine\Services\TripCancellation::OUTCOME_REFUNDED;
    $cbCoupon = \Modules\Limousine\Services\TripCancellation::OUTCOME_COUPON;
    $cbKept = \Modules\Limousine\Services\TripCancellation::OUTCOME_FORFEITED;
    // Non-breaking hyphens: the date must not be cut in two at the end of a line.
    $cbUntil = str_replace('-', "\u{2011}", $cancelBox['until']->isoFormat('DD-MMM-YYYY'));
@endphp
<div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/40 p-4" wire:key="cancel-booking-box"
     x-data x-on:keydown.escape.window="$wire.closeCancelBox()">
    <div class="flex min-h-full items-start justify-center py-10">
        <div class="w-full max-w-md rounded-2xl bg-white shadow-pop" data-cancel-booking-box>
            <div class="flex items-start justify-between gap-3 border-b border-chrome-200 px-5 py-3">
                <div class="min-w-0">
                    <h3 class="text-base font-bold text-chrome-900">{{ __('Cancel this booking?') }}</h3>
                    <p class="mt-0.5 truncate text-xs text-chrome-500">
                        <bdi>{{ $cancelBox['reference'] }}</bdi>
                        @if ($cancelBox['customer'] !== '') · <bdi data-cancel-booking-customer>{{ $cancelBox['customer'] }}</bdi> @endif
                    </p>
                </div>
                <button type="button" wire:click="closeCancelBox"
                        class="text-lg leading-none text-chrome-400 hover:text-chrome-700" aria-label="{{ __('Close') }}">&times;</button>
            </div>

            <div class="px-5 py-4">
                @if ($cbRows === [])
                    <p class="text-sm text-chrome-700" data-cancel-booking-none>{{ __('No trip of this booking is still to run.') }}</p>
                @else
                    <p class="text-sm text-chrome-700" data-cancel-booking-count>
                        {{ count($cbRows) === 1
                            ? __('This trip will be cancelled:')
                            : __('These :count trips will be cancelled:', ['count' => count($cbRows)]) }}
                    </p>
                    <ul class="mt-2 divide-y divide-chrome-100 rounded-lg ring-1 ring-chrome-200" data-cancel-booking-trips>
                        @foreach ($cbRows as $cbRow)
                            <li class="px-3 py-2.5" wire:key="cancel-booking-trip-{{ $cbRow['reference'] }}" data-cancel-booking-trip="{{ $cbRow['outcome'] }}">
                                <span class="flex items-baseline justify-between gap-3">
                                    <span class="min-w-0 text-sm font-semibold text-chrome-900">
                                        <bdi>{{ $cbRow['reference'] }}</bdi>
                                        @if ($cbRow['when'])
                                            <span class="font-normal text-chrome-500">· <bdi class="whitespace-nowrap">{{ $cbRow['when']->isoFormat('DD-MMM-YYYY') }}</bdi></span>
                                        @endif
                                    </span>
                                    @if ($cbRow['amount'] !== null && $cbRow['amount'] > 0.001)
                                        <bdi class="shrink-0 whitespace-nowrap text-sm font-semibold tabular-nums text-chrome-900">{{ $bd($cbRow['amount']) }}</bdi>
                                    @endif
                                </span>
                                @if ($cancelBox['state'] !== 'none')
                                    <span class="block text-xs text-chrome-500">
                                        @if ($cbRow['outcome'] === $cbRefund)
                                            {{ $cbKnown
                                                ? __('More than :hours hours away: the money is due back.', ['hours' => 48])
                                                : __('More than :hours hours away: what was paid towards it is due back.', ['hours' => 48]) }}
                                        @elseif ($cbRow['outcome'] === $cbCoupon && ! $cbRow['within'])
                                            {{ $cbKnown
                                                ? __('More than :hours hours away: a coupon instead of the refund.', ['hours' => 48])
                                                : __('More than :hours hours away: a coupon for what was paid towards it.', ['hours' => 48]) }}
                                        @elseif ($cbRow['outcome'] === $cbCoupon)
                                            {{ $cbKnown
                                                ? __('Inside :hours hours: no refund, a coupon instead.', ['hours' => 48])
                                                : __('Inside :hours hours: no refund, a coupon for what was paid towards it.', ['hours' => 48]) }}
                                        @elseif ($cbRow['outcome'] === $cbKept)
                                            {{ $cbKnown
                                                ? __('Inside :hours hours: no refund, the payment is kept.', ['hours' => 48])
                                                : __('Inside :hours hours: no refund, what was paid towards it is kept.', ['hours' => 48]) }}
                                        @else
                                            {{ __('Nothing is left on the booking for this trip.') }}
                                        @endif
                                    </span>
                                @endif
                            </li>
                        @endforeach
                    </ul>

                    @if ($cancelBox['state'] === 'none')
                        <p class="mt-3 rounded-lg bg-chrome-50 px-4 py-3 text-sm text-chrome-700 ring-1 ring-chrome-200" data-cancel-booking-money="none">
                            {{ __('Nothing has been paid on this booking, so there is nothing to give back.') }}
                        </p>
                    @elseif (! $cbKnown)
                        {{-- Marked paid by hand with no money written down: "0.00 received"
                             would read as a mistake, so it is said as it is. --}}
                        <p class="mt-3 rounded-lg bg-chrome-50 px-4 py-3 text-sm text-chrome-700 ring-1 ring-chrome-200" data-cancel-booking-money="part">
                            {{ $cancelBox['received'] > 0.0005
                                ? __('This booking is paid in part: :amount received. What each trip gets back is worked out when you press Yes, and shown right after.', ['amount' => $bd($cancelBox['received'])])
                                : __('This booking is marked paid, but no payment is written on it. What each trip gets back is worked out when you press Yes, and shown right after.') }}
                        </p>
                    @else
                        {{-- Money due back, and the one thing the office chooses about
                             it: a refund, or a coupon instead. The tick sits with the
                             amount it is about. --}}
                        @if ($cancelBox['dueBack'] > 0.001)
                            <div class="mt-3 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200" data-cancel-booking-money="refund">
                                <p class="font-semibold">
                                    {{ $cancelBox['asCoupon'] ? __('Coupon instead of the refund') : __('Refund due') }}: <bdi class="whitespace-nowrap">{{ $bd($cancelBox['dueBack']) }}</bdi>
                                </p>
                                @if ($cancelBox['offered'])
                                    <label class="mt-2 flex cursor-pointer items-center gap-2 text-xs font-medium" data-cancel-as-coupon-row>
                                        <input type="checkbox" wire:model.live="cancelRefundsAsCoupon"
                                               class="size-4 rounded border-chrome-300 text-primary-600 focus:ring-primary-500" data-cancel-as-coupon>
                                        {{ __('Give it as a coupon instead of refunding the money') }}
                                    </label>
                                @endif
                            </div>
                        @endif
                        @if ($cancelBox['coupon'] > 0.001)
                            <div class="mt-3 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200" data-cancel-booking-money="coupon">
                                <p class="font-semibold">
                                    @if ($cancelBox['noLimit'])
                                        {{ __('Coupon for the customer: :amount, with no last day.', ['amount' => $bd($cancelBox['coupon'])]) }}
                                    @else
                                        {{ __('Coupon for the customer: :amount, valid until :date.', ['amount' => $bd($cancelBox['coupon']), 'date' => $cbUntil]) }}
                                    @endif
                                </p>
                                {{-- One balance per customer: the coupon joins what they hold. --}}
                                @if ($cancelBox['customer'] !== '')
                                    <p class="mt-0.5 text-xs" data-cancel-booking-balance>
                                        {{ __('The customer\'s coupon balance becomes :after.', ['after' => $bd($cancelBox['balance'] + $cancelBox['coupon'])]) }}
                                    </p>
                                @endif
                            </div>
                        @endif
                    @endif

                    {{-- Paid in part: no amount to put the tick beside, so it stands alone. --}}
                    @if (! $cbKnown && $cancelBox['offered'])
                        <label class="mt-3 flex cursor-pointer items-start gap-2.5 rounded-lg px-3 py-2.5 ring-1 {{ $cancelBox['asCoupon'] ? 'bg-primary-50 ring-primary-300' : 'ring-chrome-200' }}" data-cancel-as-coupon-row>
                            <input type="checkbox" wire:model.live="cancelRefundsAsCoupon" class="mt-0.5 rounded border-chrome-300" data-cancel-as-coupon>
                            <span class="min-w-0 text-sm font-semibold text-chrome-900">{{ __('If money is due back, give it as a coupon instead of refunding it') }}</span>
                        </label>
                    @endif

                    @if (! $cbKnown && $cbCouponMade && ! $cancelBox['outOfDate'])
                        <p class="mt-3 text-xs text-chrome-500" data-cancel-booking-until>
                            {{ $cancelBox['noLimit']
                                ? __('A coupon from this cancellation has no last day.')
                                : __('A coupon from this cancellation is valid until :date.', ['date' => $cbUntil]) }}
                        </p>
                    @endif

                    {{-- No last day: the owner's choice, as in "Give a coupon". --}}
                    @if ($cancelBox['owner'] && $cbCouponMade)
                        @include('limousine::partials.coupon-no-limit-tick', [
                            'noLimitField' => 'cancelNoLimit',
                            'noLimitOn' => $cancelBox['noLimit'],
                            'noLimitMark' => 'cancel',
                            'noLimitFixed' => $cancelBox['mustNoLimit'],
                        ])
                    @endif

                    @if ($cancelBox['outOfDate'])
                        <p class="mt-3 rounded-lg bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900 ring-1 ring-amber-200" data-cancel-booking-out-of-date>
                            {{ __('This booking is more than a year old, so a coupon from it would already be out of date. Only the owner can give a coupon with no last day: let the owner cancel it if the customer is to get one.') }}
                        </p>
                    @endif
                @endif

                @if (app(\App\Erp\Mail\CustomerMailer::class)->enabled())
                    <p class="mt-3 text-xs text-chrome-500" data-cancel-email-note>{{ __('If the customer has an email address, they will be told by email.') }}</p>
                @endif
            </div>

            <div class="flex items-center justify-between gap-3 border-t border-chrome-200 px-5 py-3">
                <button type="button" wire:click="closeCancelBox" class="o-btn-ghost text-sm" data-cancel-no>{{ __('No') }}</button>
                <button type="button" wire:click="cancelBooking" wire:loading.attr="disabled" wire:target="cancelBooking"
                        class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-red-700" data-cancel-yes>{{ __('Yes') }}</button>
            </div>
        </div>
    </div>
</div>
