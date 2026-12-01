@php
    use App\Erp\Money\Currencies;
    $money = fn ($v) => Currencies::format((float) $v);
    // Split money in by section only when more than shop sales feed it.
    $split = $sources['limo'] || $sources['rental'];
    $parts = array_filter([
        'pos' => $sources['pos'] ? __('Shop sales') : null,
        'limo' => $sources['limo'] ? __('Limousine') : null,
        'rental' => $sources['rental'] ? __('Rent A Car') : null,
    ]);
@endphp

<div class="mx-auto max-w-4xl p-4 sm:p-6">
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-xl font-bold text-chrome-900">{{ __('Daily Summary') }}</h1>
            <p class="text-sm text-chrome-500">{{ $split ? __('Money in (sales and money received) vs money out (purchases) for the day.') : __('Money in (sales) vs money out (purchases) for the day.') }}</p>
            <p class="text-xs text-chrome-400">{{ __('Cash flow, not accounting profit — buying stock shows as money out, not a loss.') }}</p>
        </div>
        <div class="flex items-end gap-3">
            <a href="{{ url('/reports/profit') }}" wire:navigate
                class="mb-1 inline-flex items-center gap-1 text-xs font-medium text-primary-700 hover:underline">
                {{ __('Profit & Expenses') }} →
            </a>
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Date') }}</label>
                <x-date-field wire:model.live="date" class="o-input" />
            </div>
        </div>
    </div>

    <p class="mb-3 text-sm font-medium text-chrome-600">
        {{ $dayLabel }}
        @if ($dayStartsAt > 0)
            <span class="ms-1 text-xs font-normal text-chrome-400">· {{ __('Each day runs :from to :from the next morning.', ['from' => sprintf('%02d:00', $dayStartsAt)]) }}</span>
        @endif
    </p>

    {{-- Headline cards: Sales · Purchases · Net --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
            <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ $split ? __('Money in') : __('Daily Sales') }}</p>
            <p class="mt-1 text-2xl font-bold text-emerald-600">{{ $money($today['sales']) }}</p>
            <p class="mt-1 text-xs text-chrome-400">{{ $split ? __('Sales and money received') : __('Money in') }}</p>
            @if ($split)
                <dl class="mt-3 space-y-1 border-t border-chrome-100 pt-2 text-xs" data-income-split>
                    @foreach ($parts as $key => $label)
                        <div class="flex justify-between gap-2">
                            <dt class="text-chrome-500">{{ $label }}</dt>
                            <dd class="font-medium tabular-nums text-chrome-700">
                                @if ($key === 'pos' || (float) $today[$key] == 0.0)
                                    {{ $money($today[$key]) }}
                                @else
                                    <button type="button" wire:click="showDetail('{{ $key }}', '{{ $date }}')" data-detail="{{ $key }}"
                                        class="tabular-nums text-primary-700 underline decoration-dotted underline-offset-2 hover:text-primary-900">{{ $money($today[$key]) }}</button>
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            @endif
        </div>
        <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
            <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Daily Purchases') }}</p>
            <p class="mt-1 text-2xl font-bold text-chrome-700">{{ $money($today['purchases']) }}</p>
            <p class="mt-1 text-xs text-chrome-400">{{ __('Money out') }}</p>
        </div>
        @php $neg = $today['net'] < 0; @endphp
        <div class="rounded-xl p-5 shadow-sm ring-1 {{ $neg ? 'bg-red-50 ring-red-200' : 'bg-emerald-50 ring-emerald-200' }}">
            <p class="text-xs font-semibold uppercase tracking-wide {{ $neg ? 'text-red-600' : 'text-emerald-700' }}">{{ __('Net Cash Flow') }}</p>
            <p class="mt-1 text-2xl font-bold {{ $neg ? 'text-red-600' : 'text-emerald-700' }}">{{ $money($today['net']) }}</p>
            <p class="mt-1 text-xs {{ $neg ? 'text-red-500' : 'text-emerald-600' }}">
                {{ $neg ? __('In the red — spent more than earned') : __('Cash positive — more in than out') }}
            </p>
            @if ($split)
                <p class="mt-2 text-xs text-chrome-500" data-car-costs-note>{{ __('Car expenses and driver payments are not counted as money out here yet.') }}</p>
            @endif
        </div>
    </div>

    {{-- 7-day trend --}}
    <div class="mt-6 overflow-x-auto rounded-xl bg-white shadow-sm ring-1 ring-chrome-900/5">
        <table class="min-w-full divide-y divide-chrome-200 text-sm">
            <thead class="bg-chrome-50 text-xs uppercase tracking-wide text-chrome-500">
                <tr>
                    <th class="px-4 py-2.5 text-start font-semibold">{{ __('Day') }}</th>
                    @if ($split)
                        @foreach ($parts as $label)
                            <th class="px-4 py-2.5 text-end font-semibold">{{ $label }}</th>
                        @endforeach
                    @endif
                    <th class="px-4 py-2.5 text-end font-semibold">{{ $split ? __('Money in') : __('Daily Sales') }}</th>
                    <th class="px-4 py-2.5 text-end font-semibold">{{ __('Daily Purchases') }}</th>
                    <th class="px-4 py-2.5 text-end font-semibold">{{ __('Net Cash Flow') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-chrome-100">
                @foreach ($history as $row)
                    @php $rowNeg = $row['totals']['net'] < 0; @endphp
                    <tr class="hover:bg-chrome-50">
                        <td class="px-4 py-2.5 text-chrome-700">{{ $row['label'] }}</td>
                        @if ($split)
                            @foreach (array_keys($parts) as $key)
                                <td class="px-4 py-2.5 text-end tabular-nums text-chrome-500">
                                    @if ($key === 'pos' || (float) $row['totals'][$key] == 0.0)
                                        {{ $money($row['totals'][$key]) }}
                                    @else
                                        <button type="button" wire:click="showDetail('{{ $key }}', '{{ $row['date'] }}')" data-detail="{{ $key }}-{{ $row['date'] }}"
                                            title="{{ __('See the payments') }}"
                                            class="tabular-nums text-primary-700 underline decoration-dotted underline-offset-2 hover:text-primary-900">{{ $money($row['totals'][$key]) }}</button>
                                    @endif
                                </td>
                            @endforeach
                        @endif
                        <td class="px-4 py-2.5 text-end tabular-nums text-chrome-700">{{ $money($row['totals']['sales']) }}</td>
                        <td class="px-4 py-2.5 text-end tabular-nums text-chrome-500">{{ $money($row['totals']['purchases']) }}</td>
                        <td class="px-4 py-2.5 text-end font-semibold tabular-nums {{ $rowNeg ? 'text-red-600' : 'text-emerald-700' }}">{{ $money($row['totals']['net']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($detail !== '')
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-chrome-900/40 p-0 sm:items-center sm:p-4"
            wire:click.self="closeDetail" x-data x-on:keydown.escape.window="$wire.closeDetail()" data-detail-modal>
            <div class="flex max-h-[85vh] w-full max-w-3xl flex-col overflow-hidden rounded-t-2xl bg-white shadow-xl sm:rounded-2xl">
                <div class="flex items-start justify-between gap-3 border-b border-chrome-100 px-5 py-4">
                    <div>
                        <h2 class="text-base font-bold text-chrome-900">{{ $detail === 'limo' ? __('Limousine') : __('Rent A Car') }} · {{ __('Money received') }}</h2>
                        <p class="text-xs text-chrome-500">{{ $detailLabel }}</p>
                    </div>
                    <button type="button" wire:click="closeDetail" class="rounded-lg p-1 text-chrome-400 hover:bg-chrome-100 hover:text-chrome-700" aria-label="{{ __('Close') }}">
                        <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"/></svg>
                    </button>
                </div>
                <div class="overflow-y-auto">
                    @if ($detailRows === [])
                        <p class="px-5 py-8 text-center text-sm text-chrome-500">{{ __('No money was received on this day.') }}</p>
                    @else
                        <table class="min-w-full divide-y divide-chrome-100 text-sm">
                            <thead class="bg-chrome-50 text-xs uppercase tracking-wide text-chrome-500">
                                <tr>
                                    <th class="px-4 py-2 text-start font-semibold">{{ __('Receipt') }}</th>
                                    <th class="px-4 py-2 text-start font-semibold">{{ __('Customer') }}</th>
                                    <th class="px-4 py-2 text-start font-semibold">{{ $detail === 'limo' ? __('Booking') : __('Order') }}</th>
                                    <th class="px-4 py-2 text-start font-semibold">{{ __('Method') }}</th>
                                    <th class="px-4 py-2 text-end font-semibold">{{ __('Amount') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-chrome-100">
                                @foreach ($detailRows as $r)
                                    <tr class="hover:bg-chrome-50" data-detail-row>
                                        <td class="px-4 py-2 text-chrome-700">{{ $r['reference'] !== '' ? $r['reference'] : '—' }}</td>
                                        <td class="px-4 py-2 text-chrome-700">{{ $r['customer'] !== '' ? $r['customer'] : '—' }}</td>
                                        <td class="px-4 py-2">
                                            @if ($r['url'] !== null)
                                                <a href="{{ $r['url'] }}" wire:navigate class="font-medium text-primary-700 hover:underline">{{ $r['for'] !== '' ? $r['for'] : __('Open') }}</a>
                                            @else
                                                {{ $r['for'] !== '' ? $r['for'] : '—' }}
                                            @endif
                                        </td>
                                        <td class="px-4 py-2 text-chrome-500">{{ $r['method'] }}</td>
                                        <td class="px-4 py-2 text-end tabular-nums {{ $r['amount'] < 0 ? 'text-red-600' : 'text-chrome-800' }}">{{ $money($r['amount']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot class="bg-chrome-50">
                                <tr>
                                    <td colspan="4" class="px-4 py-2 text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Total') }} · {{ count($detailRows) }}</td>
                                    <td class="px-4 py-2 text-end font-bold tabular-nums text-chrome-900" data-detail-total>{{ $money(array_sum(array_column($detailRows, 'amount'))) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
