{{--
    "No limit": the coupon has no last day. One tick, live, so the box redraws
    at once: the date goes, and a refusal that was only about the date is
    lifted.

    Drawn in the "Give a coupon" box (the defaults) and in the bookings list's
    "coupon instead of the refund" box, which passes its own:
      $noLimitField  the Livewire field the tick sets
      $noLimitOn     whether it is ticked now
      $noLimitMark   the word in its data- markers (data-<mark>-no-limit)
      $noLimitFixed  the booking is too old for a coupon with a last day, so
                     the tick is on and cannot be cleared
--}}
@php
    $noLimitField = $noLimitField ?? 'giftNoLimit';
    $noLimitOn = $noLimitOn ?? ($giftNoLimit ?? false);
    $noLimitMark = $noLimitMark ?? 'give';
    $noLimitFixed = $noLimitFixed ?? false;
@endphp
<label class="mt-3 flex items-start gap-2.5 rounded-lg px-3 py-2.5 ring-1 {{ $noLimitOn ? 'bg-primary-50 ring-primary-300' : 'ring-chrome-200' }} {{ $noLimitFixed ? '' : 'cursor-pointer' }}" data-{{ $noLimitMark }}-no-limit-row>
    @if ($noLimitFixed)
        <input type="checkbox" checked disabled class="mt-0.5 rounded border-chrome-300" data-{{ $noLimitMark }}-no-limit>
    @else
        <input type="checkbox" wire:model.live="{{ $noLimitField }}" class="mt-0.5 rounded border-chrome-300" data-{{ $noLimitMark }}-no-limit>
    @endif
    <span class="min-w-0">
        <span class="block text-sm font-semibold text-chrome-900">{{ __('No limit') }}</span>
        @if ($noLimitFixed)
            <span class="block text-xs text-chrome-600" data-{{ $noLimitMark }}-no-limit-fixed>{{ __('This booking is more than a year old, so a coupon with a last day would already be out of date. It is given with no last day.') }}</span>
        @else
            <span class="block text-xs text-chrome-600">{{ __('The coupon has no last day: the customer can use it at any time.') }}</span>
        @endif
    </span>
</label>
