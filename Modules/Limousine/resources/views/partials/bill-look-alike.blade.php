{{--
    One bill that may be the same paper as the one in hand: its number, what it
    is, and whether it was for the same purpose. Wraps on a phone.

    $bill  a LookAlike row of \Modules\Limousine\Services\BillLookAlikes
--}}
<li class="rounded-lg bg-white px-3 py-2 text-sm text-chrome-800 ring-1 ring-chrome-900/5" data-look-alike="{{ $bill['key'] }}">
    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
        @if ($bill['reference'] !== '')
            <a href="{{ $bill['url'] }}" target="_blank" rel="noopener" class="font-bold text-chrome-900 underline"><span dir="ltr">{{ $bill['reference'] }}</span></a>
        @endif
        <span class="font-semibold" dir="ltr">{{ \App\Erp\Money\Currencies::format($bill['amount'], 'BHD') }}</span>
        <span class="text-chrome-600" dir="ltr">{{ $bill['date'] }}</span>
    </div>
    <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
        <span class="font-medium">{{ $bill['purpose'] }}</span>
        @if ($bill['same_purpose'])
            <span class="rounded-full px-2 py-0.5 font-bold text-amber-700 ring-1 ring-amber-400" data-same-purpose>{{ __('Same purpose') }}</span>
        @else
            <span class="rounded-full px-2 py-0.5 font-medium text-chrome-600 ring-1 ring-chrome-200" data-different-purpose>{{ __('Different purpose') }}</span>
        @endif
        @if ($bill['details'] !== '')
            <span class="min-w-0 break-words text-chrome-700">{{ $bill['details'] }}</span>
        @endif
        @if ($bill['cash'] !== '')
            <span class="text-chrome-500">{{ $bill['cash'] }}</span>
        @endif
    </div>
    @if ($bill['reason'] !== '')
        <p class="mt-1 text-xs text-chrome-500">{{ $bill['reason'] }}</p>
    @endif
</li>
