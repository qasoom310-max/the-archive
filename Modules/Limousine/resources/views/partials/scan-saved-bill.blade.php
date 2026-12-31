{{--
    One saved bill, as "Scan a bill" names it when the paper on screen is
    already in Expenses: the expense number large (it is what gets written on
    the paper and searched for), then what the bill is, then why it matched.

    $bill   array{reference: string, url: string, date: string, payee: string, purpose: string, amount: float}
    $reason string  why it counts as the same bill; empty when there is nothing to add
--}}
<li class="rounded-lg bg-white px-3 py-2 text-chrome-800 ring-1 ring-chrome-900/5" data-scan-saved-as="{{ $bill['reference'] }}">
    <span class="block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Already saved as') }}</span>
    <a href="{{ $bill['url'] }}" target="_blank" rel="noopener" class="block text-2xl font-extrabold leading-tight text-chrome-900 underline"><span dir="ltr">{{ $bill['reference'] }}</span></a>
    <span class="mt-1 block text-xs">
        <span dir="ltr">{{ $bill['date'] }}</span>@if ($bill['payee'] !== '') · {{ $bill['payee'] }}@endif @if (($bill['purpose'] ?? '') !== '') · {{ $bill['purpose'] }}@endif · <span dir="ltr">{{ \App\Erp\Money\Currencies::format($bill['amount'], 'BHD') }}</span>
    </span>
    @if ($reason !== '')
        <span class="block text-xs text-chrome-500">{{ $reason }}</span>
    @endif
    <a href="{{ $bill['url'] }}" target="_blank" rel="noopener" class="mt-1 inline-block text-xs font-semibold text-primary-800 underline">{{ __('Open the saved bill') }}</a>
</li>
