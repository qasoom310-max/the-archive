{{--
    The quarterly VAT return, shaped like the NBR return form. Everything in BHD.
    Each line opens to the documents behind it; "Needs attention" lists what the
    accountant must check or add by hand before filing.
--}}
@php
    $money = static fn (float $v): string => \App\Erp\Money\Currencies::format($v, 'BHD');
    $th = 'px-3 py-2 text-start text-xs font-semibold uppercase tracking-wide text-chrome-500';
    $thNum = 'px-3 py-2 text-end text-xs font-semibold uppercase tracking-wide text-chrome-500';
    $td = 'px-3 py-2 text-sm text-chrome-700';
    $tdNum = 'px-3 py-2 text-end text-sm tabular-nums text-chrome-800';
    $lines = $report['lines'];
    $totals = $report['totals'];
    $sources = ['rental' => __('Car hire'), 'limousine' => __('Limousine'), 'pos' => __('Shop'), 'expense' => __('Expense')];
    $exportUrl = route('reports.vat_return.export', ['year' => $shownYear, 'quarter' => $shownQuarter, 'corrections' => $correctionsValue, 'carried' => $carriedValue]);
@endphp

<div class="mx-auto max-w-6xl p-4 sm:p-6">
    <x-page-header :title="__('VAT return')" :subtitle="__('The company\'s figures on the lines of the NBR VAT return. All figures in BHD.')" icon="wallet" accent="indigo">
        <x-slot:actions>
            <a href="{{ $exportUrl }}" class="o-btn-ghost print:hidden" data-vat-return-export>{{ __('Excel (CSV)') }}</a>
            <button type="button" onclick="window.print()" class="o-btn-primary print:hidden">{{ __('Print') }}</button>
        </x-slot:actions>
    </x-page-header>

    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden" data-vat-return-quarters>
        <select class="o-input w-auto" wire:change="setQuarter(parseInt($event.target.value), {{ $shownQuarter }})">
            @foreach ($years as $y)<option value="{{ $y }}" @selected($y === $shownYear)>{{ $y }}</option>@endforeach
        </select>
        @foreach ([1 => __('Jan – Mar'), 2 => __('Apr – Jun'), 3 => __('Jul – Sep'), 4 => __('Oct – Dec')] as $q => $label)
            <button type="button" wire:click="setQuarter({{ $shownYear }}, {{ $q }})"
                    class="rounded-full px-3 py-1 text-sm font-medium transition-colors {{ $q === $shownQuarter ? 'bg-primary-400 text-chrome-900' : 'bg-white text-chrome-700 ring-1 ring-chrome-200 hover:bg-chrome-50' }}">{{ $label }}</button>
        @endforeach
    </div>

    <p class="mb-4 text-sm text-chrome-600" data-vat-return-period>
        {{ __('Period') }}: <span class="font-semibold text-chrome-900" dir="ltr">{{ $return->from->format('d/m/Y') }} – {{ $return->to->format('d/m/Y') }}</span>
        · {{ __('File and pay by') }}: <span class="font-semibold text-chrome-900" dir="ltr">{{ $return->dueDate()->format('d/m/Y') }}</span>
    </p>

    <div class="mb-6 grid gap-3 sm:grid-cols-3">
        <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
            <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('VAT on sales') }}</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-chrome-900" dir="ltr">{{ $money($totals['sales_vat']) }}</p>
        </div>
        <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
            <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('VAT on purchases') }}</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-chrome-900" dir="ltr">{{ $money($totals['purchases_vat']) }}</p>
        </div>
        <div class="rounded-2xl bg-white p-4 shadow-sm ring-2 ring-indigo-200" data-vat-return-net>
            <p class="text-xs font-semibold uppercase tracking-wide text-indigo-700">{{ __('Net VAT due (or reclaimed)') }}</p>
            <p class="mt-1 text-2xl font-bold tabular-nums text-chrome-900" dir="ltr">{{ $money($netDue) }}</p>
        </div>
    </div>

    @if ($report['attention'] !== [])
        <p class="mb-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" data-vat-return-attention-note>
            {{ __('Some figures need a look before filing: see "Needs attention" below.') }}
        </p>
    @endif

    @foreach (['sales' => [__('VAT on sales'), \App\Erp\Vat\VatReturn::SALES_LINES], 'purchases' => [__('VAT on purchases'), \App\Erp\Vat\VatReturn::PURCHASE_LINES]] as $part => [$heading, $keys])
        <div class="mb-6 overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-vat-return-{{ $part }}>
            <table class="min-w-full divide-y divide-chrome-100">
                <thead class="bg-chrome-50">
                    <tr>
                        <th class="{{ $th }}">{{ $heading }}</th>
                        <th class="{{ $thNum }}">{{ __('Amount (BHD)') }}</th>
                        <th class="{{ $thNum }}">{{ __('Adjustment (BHD)') }}</th>
                        <th class="{{ $thNum }}">{{ __('VAT amount (BHD)') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-chrome-100">
                    @foreach ($keys as $key)
                        @php $line = $lines[$key]; @endphp
                        <tr data-vat-line="{{ $key }}">
                            <td class="{{ $td }}">
                                <span class="me-1 font-semibold text-chrome-900" dir="ltr">{{ $line['number'] }}</span> {{ __($line['label']) }}
                                @if ($line['manual'])<span class="ms-1 text-xs text-chrome-400">· {{ __('fill in by hand if any') }}</span>@endif
                                @if ($line['rows'] !== [])
                                    <button type="button" wire:click="toggle('{{ $key }}')" class="ms-1 text-xs font-medium text-primary-700 hover:underline print:hidden">{{ $open === $key ? __('Hide documents') : __('Documents (:count)', ['count' => count($line['rows'])]) }}</button>
                                @endif
                            </td>
                            <td class="{{ $tdNum }}" dir="ltr">{{ $money($line['amount']) }}</td>
                            <td class="{{ $tdNum }}" dir="ltr">{{ $money($line['adjustment']) }}</td>
                            <td class="{{ $tdNum }}" dir="ltr">{{ $money($line['vat']) }}</td>
                        </tr>
                        @if ($open === $key)
                            <tr><td colspan="4" class="bg-chrome-50 p-2">@include('livewire.pages.partials.vat-return-rows', ['rows' => $line['rows']])</td></tr>
                        @endif
                    @endforeach
                    <tr class="bg-chrome-50 font-semibold">
                        <td class="{{ $td }}"><span class="me-1" dir="ltr">{{ $part === 'sales' ? '7' : '14' }}</span> {{ $part === 'sales' ? __('Total sales') : __('Total purchases') }}</td>
                        <td class="{{ $tdNum }}" dir="ltr">{{ $money($totals[$part . '_amount']) }}</td>
                        <td class="{{ $tdNum }}" dir="ltr">{{ $money($totals[$part . '_adjustment']) }}</td>
                        <td class="{{ $tdNum }}" dir="ltr">{{ $money($totals[$part . '_vat']) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    @endforeach

    <div class="mb-6 overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-vat-return-net-lines>
        <table class="min-w-full divide-y divide-chrome-100">
            <tbody class="divide-y divide-chrome-100">
                <tr>
                    <td class="{{ $td }}"><span class="me-1 font-semibold" dir="ltr">15</span> {{ __('Total VAT due for current period') }}</td>
                    <td class="{{ $tdNum }}" dir="ltr">{{ $money($totals['vat_due']) }}</td>
                </tr>
                <tr>
                    <td class="{{ $td }}">
                        <span class="me-1 font-semibold" dir="ltr">16</span> {{ __('Corrections from previous period (between BHD ±5,000)') }}
                        @if ($correctionsTooBig)<span class="block text-xs text-red-700">{{ __('Corrections of BHD 5,000 or more need a voluntary disclosure to NBR, not this line.') }}</span>@endif
                    </td>
                    <td class="{{ $tdNum }}"><input type="text" inputmode="decimal" wire:model.live.debounce.500ms="corrections" class="o-input w-32 text-end" dir="ltr" placeholder="0.000" aria-label="{{ __('Corrections from previous period (between BHD ±5,000)') }}"></td>
                </tr>
                <tr>
                    <td class="{{ $td }}"><span class="me-1 font-semibold" dir="ltr">17</span> {{ __('VAT credit carried forward from previous period(s)') }}</td>
                    <td class="{{ $tdNum }}"><input type="text" inputmode="decimal" wire:model.live.debounce.500ms="carriedForward" class="o-input w-32 text-end" dir="ltr" placeholder="0.000" aria-label="{{ __('VAT credit carried forward from previous period(s)') }}"></td>
                </tr>
                <tr class="bg-indigo-50 font-semibold">
                    <td class="{{ $td }}"><span class="me-1" dir="ltr">18</span> {{ __('Net VAT due (or reclaimed)') }}</td>
                    <td class="{{ $tdNum }}" dir="ltr">{{ $money($netDue) }}</td>
                </tr>
            </tbody>
        </table>
        <p class="px-3 py-2 text-xs text-chrome-500">{{ __('Lines 16 and 17 are typed here to work out line 18; they are not saved. The portal numbers its lines 1(a)…19; NBR\'s older guides number them 1…17, so match each figure by its name.') }}</p>
    </div>

    @if ($report['attention'] !== [])
        <h2 class="mb-2 text-sm font-semibold text-chrome-800">{{ __('Needs attention') }}</h2>
        <div class="mb-6 space-y-3" data-vat-return-attention>
            @foreach ($report['attention'] as $group)
                <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-amber-200" data-vat-attention="{{ $group['key'] }}">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="text-sm font-semibold text-chrome-900">{{ __($group['title']) }} <span class="text-chrome-500">({{ count($group['rows']) }})</span></p>
                        <p class="text-sm tabular-nums text-chrome-700" dir="ltr">{{ $money($group['amount']) }} · {{ __('VAT') }} {{ $money($group['vat']) }}</p>
                    </div>
                    <p class="mt-1 text-xs text-chrome-600">{{ __($group['note']) }}</p>
                    <button type="button" wire:click="toggle('attention:{{ $group['key'] }}')" class="mt-1 text-xs font-medium text-primary-700 hover:underline print:hidden">{{ $open === 'attention:' . $group['key'] ? __('Hide documents') : __('Documents (:count)', ['count' => count($group['rows'])]) }}</button>
                    @if ($open === 'attention:' . $group['key'])
                        <div class="mt-2">@include('livewire.pages.partials.vat-return-rows', ['rows' => $group['rows']])</div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    <div class="mb-6 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-indigo-200" data-vat-return-confirm>
        <h2 class="text-sm font-semibold text-chrome-900">{{ __('Accountant to confirm') }}</h2>
        <p class="mt-1 text-xs text-chrome-500">{{ __('How these are treated affects the return. The figures above are not changed for them.') }}</p>
        <ul class="mt-2 list-disc space-y-1 ps-5 text-sm text-chrome-700">
            @foreach (\App\Erp\Vat\VatReturn::TO_CONFIRM as $point)
                <li>{{ __($point) }}</li>
            @endforeach
        </ul>
    </div>

    @if ($report['out_of_scope'] !== [])
        <p class="mb-6 text-xs text-chrome-500" data-vat-return-out-of-scope>
            {{ __('Trips that start outside Bahrain are outside Bahrain VAT and are left off the return: :count, :amount.', ['count' => count($report['out_of_scope']), 'amount' => $money(array_sum(array_column($report['out_of_scope'], 'net')))]) }}
        </p>
    @endif
</div>
