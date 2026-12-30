{{--
    Where a coupon came from, for whoever is about to spend it. Expects
    `$story` from \Modules\Limousine\Support\CouponStory::for().
--}}
@php $storyOf = \Modules\Limousine\Support\CouponStory::class; @endphp
<div class="rounded-lg bg-chrome-50 px-3 py-2.5 ring-1 ring-chrome-200" data-coupon-story>
    <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Where this coupon came from') }}</p>
    <p class="mt-1 text-sm font-semibold text-chrome-900" data-coupon-story-headline>{{ $storyOf::headline($story) }}</p>

    @if ($story['trip'])
        <div class="mt-2">
            @include('limousine::partials.coupon-trip-facts', ['trip' => $story['trip'], 'given' => $story['kind'] !== $storyOf::KIND_TRIP])
        </div>
    @elseif ($story['trip_reference'] !== '')
        <p class="mt-1 text-xs text-chrome-600">{{ __('The record of trip :trip is no longer on file.', ['trip' => $story['trip_reference']]) }}</p>
    @endif

    {{-- A gift carries the owner's own reason, named apart from the reason the
         trip was cancelled, which sits with the trip above. A coupon made by a
         cancellation carries only the cancellation's: said here when the
         trip's record is gone and nothing above says it. --}}
    @if ($story['reason'] !== '' && $story['kind'] !== $storyOf::KIND_TRIP)
        <p class="mt-2 break-words text-xs text-chrome-700" data-coupon-story-reason>{{ __('Why it was given: :reason', ['reason' => $story['reason']]) }}</p>
    @elseif ($story['reason'] !== '' && ! $story['trip'])
        <p class="mt-2 break-words text-xs text-chrome-700" data-coupon-story-reason>{{ __('Reason: :reason', ['reason' => $story['reason']]) }}</p>
    @endif

    @if ($story['by'] !== '' || $story['on'])
        <p class="mt-2 text-[11px] text-chrome-500" data-coupon-story-by>
            @if ($story['by'] !== '' && $story['on'])
                {{ __('Recorded by :name on :date.', ['name' => $story['by'], 'date' => $story['on']->isoFormat('DD-MMM-YYYY')]) }}
            @elseif ($story['on'])
                {{ __('Recorded on :date.', ['date' => $story['on']->isoFormat('DD-MMM-YYYY')]) }}
            @else
                {{ __('Recorded by :name.', ['name' => $story['by']]) }}
            @endif
        </p>
    @endif
</div>
