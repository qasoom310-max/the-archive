{{--
    Commissions: everyone who brought us jobs, what each is owed now, and their
    trips in the period. Built by TripCommissions.
--}}
@php
    $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $statusLabels = [
        'queue' => __('Queue'), 'confirmed' => __('Confirmed'), 'active' => __('Active'),
        'completed' => __('Completed'), 'cancelled' => __('Cancelled'),
    ];
@endphp

<div class="mx-auto max-w-[1400px] px-4 py-6 sm:px-6">

    <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-chrome-900">{{ __('Commissions') }}</h1>
            <p class="mt-1 text-sm text-chrome-500">{{ __('What we owe the people who bring us jobs, trip by trip.') }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2 print:hidden">
            <a href="{{ url('/app/limousine/agent') }}" wire:navigate class="o-btn-ghost text-sm">{{ __('Manage people') }}</a>
            <button type="button" onclick="window.print()" class="o-btn-ghost text-sm">{{ __('Print') }}</button>
        </div>
    </div>

    @if ($message !== '')
        <div class="mb-4 rounded-xl bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800 ring-1 ring-emerald-200" data-commission-message>{{ $message }}</div>
    @endif

    {{-- Period: a month with arrows, or any From/To. --}}
    <div class="mb-5 flex flex-wrap items-end gap-3 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5 print:hidden">
        <div class="flex items-center gap-1">
            <button type="button" wire:click="shiftMonth(-1)" class="rounded-lg px-2 py-1.5 text-chrome-500 hover:bg-chrome-100" aria-label="{{ __('Previous month') }}">
                <svg class="size-4 rtl:rotate-180" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M11.78 5.22a.75.75 0 0 1 0 1.06L8.06 10l3.72 3.72a.75.75 0 1 1-1.06 1.06l-4.25-4.25a.75.75 0 0 1 0-1.06l4.25-4.25a.75.75 0 0 1 1.06 0Z" clip-rule="evenodd"/></svg>
            </button>
            <span class="min-w-32 text-center text-sm font-semibold text-chrome-800" data-period>
                @if ($isMonth)
                    {{ $periodFrom->translatedFormat('F Y') }}
                @else
                    {{ $periodFrom->format('j-M-Y') }} – {{ $periodTo->format('j-M-Y') }}
                @endif
            </span>
            <button type="button" wire:click="shiftMonth(1)" class="rounded-lg px-2 py-1.5 text-chrome-500 hover:bg-chrome-100" aria-label="{{ __('Next month') }}">
                <svg class="size-4 rtl:rotate-180" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M8.22 5.22a.75.75 0 0 1 1.06 0l4.25 4.25a.75.75 0 0 1 0 1.06l-4.25 4.25a.75.75 0 0 1-1.06-1.06L11.94 10 8.22 6.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
            </button>
        </div>
        <div>
            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('From') }}</label>
            <input type="date" wire:model.live="from" class="o-input">
        </div>
        <div>
            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('To') }}</label>
            <input type="date" wire:model.live="to" class="o-input">
        </div>
        <div class="min-w-48 flex-1">
            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Person') }}</label>
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search a name…') }}" class="o-input w-full">
        </div>
    </div>

    <div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
            <div class="text-[11px] font-bold uppercase tracking-wide text-chrome-400">{{ __('Owed now (all months)') }}</div>
            <div class="mt-2 text-2xl font-bold tracking-tight text-chrome-900" data-owed-total>{{ $money($report['owed_now']) }}</div>
        </div>
        <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
            <div class="text-[11px] font-bold uppercase tracking-wide text-chrome-400">{{ __('Earned in this period, not paid') }}</div>
            <div class="mt-2 text-2xl font-bold tracking-tight text-chrome-900">{{ $money($report['due']) }}</div>
        </div>
        <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
            <div class="text-[11px] font-bold uppercase tracking-wide text-chrome-400">{{ __('Upcoming trips') }}</div>
            <div class="mt-2 text-2xl font-bold tracking-tight text-chrome-900">{{ $money($report['upcoming']) }}</div>
            <div class="mt-1 text-xs text-chrome-500">{{ __('Owed once the trip has run.') }}</div>
        </div>
        <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
            <div class="text-[11px] font-bold uppercase tracking-wide text-chrome-400">{{ __('Paid in this period') }}</div>
            <div class="mt-2 text-2xl font-bold tracking-tight text-chrome-900">{{ $money($report['paid']) }}</div>
            @if ($report['missing'] > 0)
                <div class="mt-1 text-xs font-medium text-amber-600">{{ __(':count trips with no amount', ['count' => $report['missing']]) }}</div>
            @endif
        </div>
    </div>

    @forelse ($report['agents'] as $agent)
        <section class="mb-5 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5 print:break-inside-avoid" data-agent="{{ $agent['id'] }}">
            <header class="flex flex-wrap items-center justify-between gap-3 border-b border-chrome-100 px-5 py-4">
                <div class="flex items-center gap-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary-400 text-sm font-bold text-chrome-900">
                        {{ mb_strtoupper(mb_substr($agent['name'], 0, 1)) }}
                    </span>
                    <div>
                        <h2 class="text-base font-semibold text-chrome-900">{{ $agent['name'] }}</h2>
                        <p class="text-xs text-chrome-500">
                            @if ($agent['phone'] !== '') {{ $agent['phone'] }} · @endif
                            {{ __(':count trips in this period', ['count' => count($agent['trips'])]) }}
                        </p>
                    </div>
                </div>
                <div class="text-end">
                    <div class="text-[11px] font-bold uppercase tracking-wide text-chrome-400">{{ __('Owed now') }}</div>
                    <div class="text-lg font-bold text-chrome-900" data-agent-owed>{{ $money($agent['owed_now']) }}</div>
                    @if ($agent['owed_trips'] > 0)
                        <div class="text-xs text-chrome-500">{{ __('for :count trips', ['count' => $agent['owed_trips']]) }}</div>
                    @endif
                    @if ($mayPay && $agent['owed_now'] > 0)
                        <button type="button" wire:click="markPaid({{ $agent['id'] }})"
                            wire:confirm="{{ __('Record :amount as paid to :name? This marks every trip owed to them now as paid and adds it to Expenses under Commission.', ['amount' => $money($agent['owed_now']), 'name' => $agent['name']]) }}"
                            class="mt-1 rounded-lg bg-primary-400 px-2.5 py-1 text-xs font-semibold text-chrome-900 print:hidden" data-mark-paid="{{ $agent['id'] }}">{{ __('Mark paid') }}</button>
                        <button type="button" wire:click="markPaid({{ $agent['id'] }}, true)"
                            wire:confirm="{{ __('Record :amount as paid to :name WITHOUT adding an expense? Use this only when the commission was already typed in Expenses by hand.', ['amount' => $money($agent['owed_now']), 'name' => $agent['name']]) }}"
                            class="mt-1 block text-[11px] text-chrome-500 underline print:hidden" data-mark-paid-by-hand="{{ $agent['id'] }}">{{ __('Already in Expenses') }}</button>
                    @endif
                </div>
            </header>

            @if ($agent['trips'] === [])
                <p class="px-5 py-4 text-sm text-chrome-400">{{ __('No trips in this period.') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                            <tr>
                                <th class="px-4 py-2 text-start">{{ __('Date') }}</th>
                                <th class="px-4 py-2 text-start">{{ __('Trip') }}</th>
                                <th class="px-4 py-2 text-start">{{ __('Customer') }}</th>
                                <th class="px-4 py-2 text-start">{{ __('Route') }}</th>
                                <th class="px-4 py-2 text-start">{{ __('Status') }}</th>
                                <th class="px-4 py-2 text-end">{{ __('Commission') }}</th>
                                <th class="px-4 py-2 text-start">{{ __('Paid') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-chrome-50">
                            @foreach ($agent['trips'] as $trip)
                                <tr wire:key="commission-trip-{{ $trip['id'] }}">
                                    <td class="whitespace-nowrap px-4 py-2 text-chrome-700">{{ $trip['date'] }}</td>
                                    <td class="whitespace-nowrap px-4 py-2">
                                        <div class="font-medium text-chrome-900">{{ $trip['reference'] !== '' ? $trip['reference'] : '—' }}</div>
                                        @if ($trip['booking_id'] !== null)
                                            <a href="{{ url('/app/limousine/booking/'.$trip['booking_id']) }}" wire:navigate class="text-xs text-primary-700 hover:underline">{{ $trip['booking'] }}</a>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-chrome-700">{{ $trip['customer'] !== '' ? $trip['customer'] : '—' }}</td>
                                    <td class="px-4 py-2 text-chrome-700">{{ $trip['route'] }}</td>
                                    <td class="whitespace-nowrap px-4 py-2 text-chrome-700">{{ $statusLabels[$trip['status']] ?? $trip['status'] }}</td>
                                    <td class="whitespace-nowrap px-4 py-2 text-end font-semibold {{ $trip['amount'] === null ? 'text-amber-600' : 'text-chrome-900' }}">
                                        {{ $trip['amount'] !== null ? $money($trip['amount']) : __('Not set') }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-2 text-xs">
                                        @if ($trip['paid'])
                                            <span class="font-medium text-emerald-700">{{ $trip['paid_on'] }}</span>
                                            @if ($mayPay)
                                                <button type="button" wire:click="undoPaid({{ $trip['id'] }})" wire:confirm="{{ __('Put this trip back to owed?') }}" class="ms-2 text-chrome-500 underline print:hidden" data-undo-paid="{{ $trip['id'] }}">{{ __('Undo') }}</button>
                                            @endif
                                        @elseif ($trip['amount'] !== null && $trip['upcoming'])
                                            <span class="text-chrome-500">{{ __('Upcoming') }}</span>
                                        @elseif ($trip['amount'] !== null)
                                            <span class="font-medium text-amber-700">{{ __('Owed') }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @empty
        <div class="rounded-2xl bg-white p-10 text-center text-sm text-chrome-500 shadow-sm ring-1 ring-chrome-900/5">
            {{ __('No commissions in this period. Choose who brought a job under "Commission" on the trip.') }}
        </div>
    @endforelse
</div>
