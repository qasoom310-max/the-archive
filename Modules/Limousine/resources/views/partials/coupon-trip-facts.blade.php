{{--
    One cancelled trip, as the coupon screens tell it: its number, when it was,
    from where to where, its price, when and why it was cancelled, and what
    happened to the money. Expects `$trip` from
    \Modules\Limousine\Support\CouponStory::trip().
--}}
@php
    $tripStory = \Modules\Limousine\Support\CouponStory::class;
    $tripRoute = $tripStory::route($trip);
    $tripKey = 'shrink-0 text-chrome-500';
@endphp
<dl class="space-y-1 text-xs text-chrome-700" data-coupon-trip-facts>
    <div class="flex gap-2">
        <dt class="{{ $tripKey }}">{{ __('Trip') }}</dt>
        <dd class="min-w-0 font-semibold text-chrome-900">
            @if ($trip['booking_id'])
                <a href="{{ url('/app/limousine/booking/' . $trip['booking_id']) }}" wire:navigate
                   class="underline decoration-dotted hover:text-primary-700"
                   title="{{ __('Open the booking') }}" data-coupon-trip-link>{{ $trip['reference'] }}</a>
            @else
                {{ $trip['reference'] }}
            @endif
            @if ($trip['when'])
                <span class="font-normal text-chrome-600">· <span class="whitespace-nowrap">{{ $trip['when']->isoFormat('DD-MMM-YYYY hh:mm A') }}</span></span>
            @endif
        </dd>
    </div>
    @if ($tripRoute !== '')
        <div class="flex gap-2">
            <dt class="{{ $tripKey }}">{{ __('Route') }}</dt>
            <dd class="min-w-0 break-words">{{ $tripRoute }}</dd>
        </div>
    @endif
    <div class="flex gap-2">
        <dt class="{{ $tripKey }}">{{ __('Price') }}</dt>
        <dd class="whitespace-nowrap">{{ \App\Erp\Views\ValueFormat::money($trip['price']) }}</dd>
    </div>
    @if ($trip['cancelled'])
        <div class="flex gap-2">
            <dt class="{{ $tripKey }}">{{ __('Cancelled') }}</dt>
            <dd class="min-w-0 break-words">
                @if ($trip['cancelled_at'])
                    <span class="whitespace-nowrap">{{ $trip['cancelled_at']->isoFormat('DD-MMM-YYYY') }}</span>
                @endif
                @if ($trip['reason'] !== '')
                    <span>{{ $trip['cancelled_at'] ? '·' : '' }} {{ __('Reason: :reason', ['reason' => $trip['reason']]) }}</span>
                @elseif (! $trip['cancelled_at'])
                    —
                @endif
            </dd>
        </div>
    @endif
    <div class="pt-0.5 font-medium text-chrome-800" data-coupon-trip-money>{{ $tripStory::moneyLine($trip, $given ?? false) }}</div>
</dl>
