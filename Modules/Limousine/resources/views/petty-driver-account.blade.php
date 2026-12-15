@php
    $m = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $owes = $account['owes'];
    $kinds = [
        'given' => [__('Cash given'), 'border-emerald-400 text-emerald-600'],
        'bill' => [__('Bill'), 'border-chrome-300 text-chrome-600'],
        'paid_back' => [__('Paid back to him'), 'border-sky-400 text-sky-600'],
        'short' => [__('Short'), 'border-red-400 text-red-600'],
    ];
@endphp
<div class="mx-auto max-w-5xl p-4 sm:p-6" data-driver-account>
    <x-form-breadcrumb :parent="__('Petty Cash')" :parent-url="url('/app/limousine/petty_cash')" :current="$driver->name" />

    @if (session('toast'))
        <p class="mb-4 rounded-lg border border-emerald-300 px-3 py-2 text-sm font-medium text-emerald-600">{{ session('toast') }}</p>
    @endif

    {{-- 1. The one figure. --}}
    <div class="mb-4 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5" data-account-owes>
        <div class="text-sm font-semibold text-chrome-500">{{ $driver->name }}</div>
        @if ($owes > 0.0005)
            <div class="mt-1 text-3xl font-black text-chrome-900">{{ __('He owes us :amount', ['amount' => $m($owes)]) }}</div>
            <p class="mt-1 text-sm text-chrome-500">{{ __('Cash he received that no bill covers yet.') }}</p>
        @elseif ($owes < -0.0005)
            <div class="mt-1 text-3xl font-black text-red-600">{{ __('We owe him :amount', ['amount' => $m(-$owes)]) }}</div>
            <p class="mt-1 text-sm text-chrome-500">{{ __('His bills are more than the cash he received.') }}</p>
        @else
            <div class="mt-1 text-3xl font-black text-emerald-600">{{ __('Even: nothing owed either way') }}</div>
        @endif

        <div class="mt-4 grid grid-cols-3 gap-3 text-sm">
            <div><div class="text-xs text-chrome-500">{{ __('Cash given') }}</div><div class="font-bold text-chrome-900">{{ $m($account['given']) }}</div></div>
            <div><div class="text-xs text-chrome-500">{{ __('His bills') }}</div><div class="font-bold text-chrome-900">{{ $m($account['bills']) }}</div></div>
            <div><div class="text-xs text-chrome-500">{{ __('Paid back to him') }}</div><div class="font-bold text-chrome-900">{{ $m($account['paid_back']) }}</div></div>
        </div>

        @if ($account['written_off'] > 0.0005)
            <p class="mt-3 text-xs text-chrome-500">{{ __(':amount of this was already written off as short when settling (not deducted from his salary).', ['amount' => $m($account['written_off'])]) }}</p>
        @endif
        @if ($account['overpaid'] > 0.0005)
            <p class="mt-2 rounded-lg border border-red-300 px-3 py-2 text-xs font-semibold text-red-600" data-account-overpaid>{{ __('His petty cash was settled one by one: :amount was paid back to him on some while he was short on others. Settled together, that :amount would not have been paid.', ['amount' => $m($account['overpaid'])]) }}</p>
        @endif
    </div>

    {{-- 2. The next step, one button. --}}
    <div class="mb-4 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5" data-account-next>
        <div class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Next step') }}</div>
        @if ($open->isEmpty())
            <p class="mt-2 text-sm text-chrome-600">{{ __('He holds no open petty cash. Nothing to do.') }}</p>
        @elseif ($waiting > 0)
            <p class="mt-2 text-sm text-chrome-700">{{ trans_choice('{1} :count bill in Expenses is not on his cash yet (:total)|[2,*] :count bills in Expenses are not on his cash yet (:total)', $waiting, ['count' => $waiting, 'total' => $m($waitingTotal)]) }}</p>
            @if ($canEditCash)
                <button type="button" wire:click="addDriverBills({{ $driver->id }})" wire:loading.attr="disabled"
                        wire:confirm="{{ __('Add all :count bills (:total) to his petty cash, oldest first?', ['count' => $waiting, 'total' => $m($waitingTotal)]) }}"
                        class="o-btn-primary mt-3" data-add-driver-bills>{{ __('1. Add his bills') }}</button>
            @endif
        @elseif ($ready > 0)
            <p class="mt-2 text-sm text-chrome-700">{{ __('All his bills are on his cash. Settle to close it and see the final figure.') }}</p>
            @if ($canSettle)
                <button type="button" wire:click="openSettleAll({{ $driver->id }})" class="o-btn-primary mt-3" data-settle-all>{{ __('2. Settle all') }}</button>
            @else
                <p class="mt-2 text-xs text-chrome-500">{{ __('The accountant settles.') }}</p>
            @endif
        @else
            <p class="mt-2 text-sm text-chrome-700">{{ __('Confirm the hand-over first: open the petty cash below and press Confirm hand-over.') }}</p>
        @endif
        @if ($unconfirmed > 0 && ($waiting > 0 || $ready > 0))
            <p class="mt-2 text-xs text-amber-600">{{ trans_choice('{1} :count petty cash is not confirmed as handed over yet. It stays open.|[2,*] :count petty cash are not confirmed as handed over yet. They stay open.', $unconfirmed, ['count' => $unconfirmed]) }}</p>
        @endif
    </div>

    {{-- 3. His open petty cash. --}}
    @if ($open->isNotEmpty())
        <div class="mb-4 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5">
            <div class="border-b border-chrome-100 px-5 py-3 text-sm font-semibold text-chrome-800">{{ __('Open petty cash') }}</div>
            <table class="w-full text-sm">
                <tbody class="divide-y divide-chrome-50">
                    @foreach ($open as $advance)
                        <tr class="cursor-pointer hover:bg-chrome-50" onclick="window.location='{{ url('/app/limousine/petty_cash/' . $advance->id) }}'" data-account-advance="{{ $advance->id }}">
                            <td class="px-5 py-2.5 font-medium text-chrome-800">{{ $advance->reference }}</td>
                            <td class="px-3 py-2.5 text-chrome-600">{{ $advance->date?->isoFormat('DD-MMM-YYYY') }}</td>
                            <td class="px-3 py-2.5 text-end text-chrome-700">{{ __('Given') }} <span class="font-semibold text-chrome-900">{{ $m((float) $advance->amount) }}</span></td>
                            <td class="px-3 py-2.5 text-end text-chrome-700">{{ __('Bills') }} <span class="font-semibold text-chrome-900">{{ $m((float) ($advance->lines_sum_amount ?? 0)) }}</span></td>
                            <td class="px-5 py-2.5 text-end text-xs font-semibold uppercase text-chrome-500">{{ __(ucfirst($advance->status)) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- 4. Every hand-over and bill, oldest first, with the balance after each. --}}
    <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-chrome-100 px-5 py-3">
            <div class="text-sm font-semibold text-chrome-800">{{ __('Every hand-over and bill') }}</div>
            <a href="{{ url('/app/limousine/petty_cash') }}?tab=driver&driver={{ $driver->id }}&smonth=all" wire:navigate class="text-xs font-medium text-primary-700 hover:underline">{{ __('Statement by month, Excel and PDF') }}</a>
        </div>
        <table class="w-full min-w-[640px] text-sm">
            <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                <tr>
                    <th class="px-5 py-2 text-start">{{ __('Date') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('Movement') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('Details') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('In') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('Out') }}</th>
                    <th class="px-5 py-2 text-end">{{ __('Balance') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-chrome-50">
                @forelse ($statement['rows'] as $r)
                    <tr data-account-row="{{ $r['kind'] }}">
                        <td class="whitespace-nowrap px-5 py-2 text-chrome-600">{{ $r['date'] }}</td>
                        <td class="px-3 py-2"><span class="rounded border px-1.5 py-0.5 text-[11px] font-semibold {{ $kinds[$r['kind']][1] ?? '' }}">{{ $kinds[$r['kind']][0] ?? $r['kind'] }}</span></td>
                        <td class="px-3 py-2 text-chrome-700">
                            @if ($r['advance_id'])<a href="{{ url('/app/limousine/petty_cash/' . $r['advance_id']) }}" wire:navigate class="font-medium text-primary-700 hover:underline">{{ $r['reference'] }}</a> · @endif{{ $r['detail'] }}
                        </td>
                        <td class="px-3 py-2 text-end text-chrome-800">{{ $r['in'] > 0 ? $m($r['in']) : '' }}</td>
                        <td class="px-3 py-2 text-end text-chrome-800">{{ $r['out'] > 0 ? $m($r['out']) : '' }}</td>
                        <td class="px-5 py-2 text-end font-semibold text-chrome-900">{{ $m($r['balance']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-5 py-8 text-center text-sm text-chrome-400">{{ __('No cash or bills for this driver in this period.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @include('limousine::partials.settle-all-dialog')
</div>
