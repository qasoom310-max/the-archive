{{--
    "No limit": the coupon in the "Give a coupon" box has no last day. One tick,
    shown under whichever of the two ways of giving is on screen. Live, so the
    box redraws at once: the date field goes, and a refusal that was only about
    the date is lifted.
--}}
<label class="mt-3 flex cursor-pointer items-start gap-2.5 rounded-lg px-3 py-2.5 ring-1 {{ $giftNoLimit ? 'bg-primary-50 ring-primary-300' : 'ring-chrome-200' }}" data-give-no-limit-row>
    <input type="checkbox" wire:model.live="giftNoLimit" class="mt-0.5 rounded border-chrome-300" data-give-no-limit>
    <span class="min-w-0">
        <span class="block text-sm font-semibold text-chrome-900">{{ __('No limit') }}</span>
        <span class="block text-xs text-chrome-600">{{ __('The coupon has no last day: the customer can use it at any time.') }}</span>
    </span>
</label>
