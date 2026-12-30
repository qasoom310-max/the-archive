<div class="mx-auto max-w-7xl p-4 sm:p-6">
    <x-page-header :title="__('Petty Cash')" :subtitle="__('The office cash, and what each driver holds.')" icon="wallet" accent="emerald">
        <x-slot:actions>
            @if ($canManage)
                <button type="button" onclick="document.getElementById('import-petty-cash').classList.toggle('hidden')" class="o-btn-ghost">{{ __('Import') }}</button>
                <button type="button" wire:click="openTopUp" class="o-btn-ghost">{{ __('Top up office cash') }}</button>
                <button type="button" wire:click="openIssue" class="o-btn-primary" data-give-cash>{{ __('Give cash') }}</button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if (session('toast'))
        <p class="mb-4 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-desk-notice>{{ session('toast') }}</p>
    @endif

    {{-- Import petty-cash advances from a CSV (managers). Direct POST —
         Hostinger-safe. The expected columns are the same shape this
         screen's own export prints. A row lands directly at its recorded
         status/totals, never through settle() — no per-receipt lines and no
         expense-ledger rows are created, since the CSV has no line detail. --}}
    @if ($canManage)
        <div id="import-petty-cash" class="mb-4 {{ $errors->any() ? '' : 'hidden' }} rounded-2xl border border-dashed border-chrome-300 bg-white p-4">
            <h3 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Import petty cash (CSV)') }}</h3>
            <p class="mb-3 text-xs text-chrome-500">{{ __('Columns: Reference, Driver, Date, Given, Receipts, Status. Other columns are ignored. The same driver, date and amount seen before is skipped.') }}</p>
            <form method="POST" action="{{ url('/app/limousine/petty_cash/import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
                @csrf
                <input type="file" name="file" accept=".csv,text/csv,text/plain" required class="text-sm">
                <button type="submit" class="o-btn-primary text-sm">{{ __('Import') }}</button>
            </form>
            @error('file')<p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
            @if (session('toast'))
                <p class="mt-2 text-xs font-medium text-emerald-600">{{ session('toast') }}</p>
            @endif
        </div>
    @endif

    {{-- The float in three figures: what is in the drawer, what is out on the
         road, and what still needs the accountant's signature. --}}
    <div class="mb-6 grid gap-4 sm:grid-cols-3">
        <button type="button" wire:click="$set('tab', 'float')" data-float-card
                class="rounded-xl bg-white p-5 text-start shadow-sm ring-1 ring-chrome-900/5 transition hover:ring-primary-400 {{ $tab === 'float' ? 'ring-2 ring-primary-400' : '' }}">
            <div class="flex items-center justify-between text-sm font-medium text-chrome-600">
                {{ __('Office cash') }}
                <span class="text-xs font-medium text-primary-700">{{ __('Full details') }} <span class="rtl:hidden">→</span><span class="hidden rtl:inline">←</span></span>
            </div>
            <div class="mt-2 text-2xl font-bold {{ $balance < 0 ? 'text-red-600' : 'text-chrome-800' }}">{{ \App\Erp\Views\ValueFormat::money($balance) }}</div>
        </button>
        <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
            <div class="text-sm font-medium text-chrome-600">{{ __('Drivers hold now') }}</div>
            <div class="mt-2 text-2xl font-bold text-amber-700">{{ \App\Erp\Views\ValueFormat::money($outstanding) }}</div>
        </div>
        <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5" data-owed-card>
            <div class="text-sm font-medium text-chrome-600">{{ __('We owe drivers') }}</div>
            <div class="mt-2 text-2xl font-bold {{ $owed > 0 ? 'text-red-600' : 'text-chrome-800' }}">{{ \App\Erp\Views\ValueFormat::money($owed) }}</div>
        </div>
    </div>

    @php $tabs = ['open' => __('Drivers'), 'cleared' => __('Every cash given'), 'driver' => __('Driver statement'), 'float' => __('Office cash history'), 'report' => __('Month, all drivers')]; @endphp
    <div class="mb-4 flex flex-wrap items-center gap-1 border-b border-chrome-200">
        @foreach ($tabs as $key => $label)
            <button wire:click="$set('tab', '{{ $key }}')"
                class="-mb-px flex items-center gap-1.5 border-b-2 px-4 py-2 text-sm font-medium {{ $tab === $key ? 'border-primary-600 text-primary-700' : 'border-transparent text-chrome-500 hover:text-chrome-800' }}">
                {{ $label }}
                @if ($key === 'open' && $openCount > 0)
                    <span class="rounded-full bg-chrome-100 px-1.5 text-[11px] text-chrome-500">{{ $openCount }}</span>
                @endif
            </button>
        @endforeach
    </div>

    @if ($tab === 'driver')
        @php
            $m = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
            $kindsD = [
                'given' => [__('Cash given'), 'bg-emerald-100 text-emerald-700'],
                'bill' => [__('Bill'), 'bg-chrome-100 text-chrome-700'],
                'returned' => [__('Cash returned'), 'bg-sky-100 text-sky-700'],
                'written_off' => [__('Not collected'), 'bg-red-100 text-red-700'],
            ];
            $stmtQuery = http_build_query(['driver' => $statementDriver, 'month' => $statementMonth]);
        @endphp
        <div class="mb-4 flex flex-wrap items-end gap-3" data-driver-statement>
            <div>
                <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Driver') }}</label>
                <select wire:model.live="statementDriver" class="o-input w-60 text-sm">
                    <option value="0">{{ __('Choose the driver…') }}</option>
                    @foreach ($statementDrivers as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Month') }}</label>
                <div class="flex items-center gap-1">
                    <button type="button" wire:click="shiftStatementMonth(-1)" class="rounded-lg border border-chrome-200 px-2 py-1.5 text-sm text-chrome-600 hover:bg-chrome-50" aria-label="{{ __('Previous month') }}"><span class="rtl:hidden">‹</span><span class="hidden rtl:inline">›</span></button>
                    <input type="month" wire:model.live="statementMonth" class="o-input text-sm">
                    <button type="button" wire:click="shiftStatementMonth(1)" class="rounded-lg border border-chrome-200 px-2 py-1.5 text-sm text-chrome-600 hover:bg-chrome-50" aria-label="{{ __('Next month') }}"><span class="rtl:hidden">›</span><span class="hidden rtl:inline">‹</span></button>
                </div>
            </div>
            <button type="button" wire:click="$set('statementMonth', 'all')"
                    class="rounded-lg border px-3 py-1.5 text-sm font-medium {{ $statementMonth === 'all' ? 'border-primary-400 bg-primary-400 text-chrome-900' : 'border-chrome-200 text-chrome-600 hover:bg-chrome-50' }}">{{ __('All time') }}</button>
            @if ($driverStatement !== null)
                <a href="{{ url('/app/limousine/petty_cash/driver/' . $statementDriver) }}" wire:navigate class="o-btn-primary text-sm" data-open-account>{{ __('Open his page') }}</a>
                <div class="ms-auto flex flex-wrap gap-2">
                    @foreach (['excel' => __('Excel'), 'pdf' => __('PDF'), 'print' => __('Print')] as $fmt => $label)
                        <a href="{{ url('/app/limousine/petty_cash/driver-statement/' . $fmt) }}?{{ $stmtQuery }}" @if ($fmt === 'print') target="_blank" rel="noopener" @endif
                           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ $label }}</a>
                    @endforeach
                </div>
            @endif
        </div>

        @if ($driverStatement === null)
            <p class="rounded-2xl bg-white px-4 py-10 text-center text-sm text-chrome-400 shadow-sm ring-1 ring-chrome-900/5">{{ __('Choose a driver to see his cash statement.') }}</p>
        @else
            <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5"><div class="text-xs font-medium text-chrome-500">{{ __('Opening balance') }}</div><div class="mt-1 text-lg font-bold text-chrome-800">{{ $m($driverStatement['opening']) }}</div></div>
                <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5"><div class="text-xs font-medium text-chrome-500">{{ __('Cash given') }}</div><div class="mt-1 text-lg font-bold text-emerald-700">+ {{ $m($driverStatement['in']) }}</div></div>
                <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5"><div class="text-xs font-medium text-chrome-500">{{ __('Bills, returned, not collected') }}</div><div class="mt-1 text-lg font-bold text-chrome-800">− {{ $m($driverStatement['out']) }}</div></div>
                <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5" data-statement-closing>
                    <div class="text-xs font-medium text-chrome-500">{{ $driverStatement['closing'] < 0 ? __('We owe him') : __('Holds now') }}</div>
                    <div class="mt-1 text-lg font-bold {{ $driverStatement['closing'] < 0 ? 'text-red-600' : 'text-chrome-900' }}">{{ $m(abs($driverStatement['closing'])) }}</div>
                </div>
            </div>

            <div class="mb-6 overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
                <table class="w-full min-w-[980px] divide-y divide-chrome-100 text-sm">
                    <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                        <tr>
                            <th class="px-3 py-2 text-start">{{ __('Date') }}</th>
                            <th class="px-3 py-2 text-start">{{ __('Movement') }}</th>
                            <th class="px-3 py-2 text-start">{{ __('Petty cash') }}</th>
                            <th class="px-3 py-2 text-start">{{ __('Details') }}</th>
                            <th class="px-3 py-2 text-start">{{ __('Expense') }}</th>
                            <th class="px-3 py-2 text-end">{{ __('VAT') }}</th>
                            <th class="px-3 py-2 text-start">{{ __('Original received') }}</th>
                            <th class="px-3 py-2 text-end">{{ __('In') }}</th>
                            <th class="px-3 py-2 text-end">{{ __('Out') }}</th>
                            <th class="px-3 py-2 text-end">{{ __('Balance') }}</th>
                            @if ($canDeleteCash)<th class="px-3 py-2"></th>@endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-chrome-50">
                        <tr class="bg-chrome-50/60"><td class="px-3 py-2 text-chrome-500" colspan="9">{{ __('Opening balance') }}</td><td class="px-3 py-2 text-end font-semibold">{{ $m($driverStatement['opening']) }}</td>@if ($canDeleteCash)<td></td>@endif</tr>
                        @forelse ($driverStatement['rows'] as $r)
                            @php [$kl, $kc] = $kindsD[$r['kind']]; @endphp
                            <tr data-statement-row="{{ $r['kind'] }}">
                                <td class="whitespace-nowrap px-3 py-2 text-chrome-600">{{ $r['date'] !== '' ? \Illuminate\Support\Carbon::parse($r['date'])->isoFormat('DD-MMM-YYYY') : '' }}</td>
                                <td class="px-3 py-2"><span class="whitespace-nowrap rounded px-2 py-0.5 text-[11px] font-semibold {{ $kc }}">{{ $kl }}</span></td>
                                <td class="px-3 py-2">@if ($r['advance_id'])<a href="{{ url('/app/limousine/petty_cash/' . $r['advance_id']) }}" wire:navigate class="text-primary-700 hover:underline">{{ $r['reference'] }}</a>@endif</td>
                                <td class="max-w-[16rem] truncate px-3 py-2 text-chrome-700" title="{{ $r['detail'] }}">{{ $r['detail'] }}</td>
                                <td class="whitespace-nowrap px-3 py-2">@if ($r['expense_id'])<a href="{{ url('/app/limousine/expense/' . $r['expense_id']) }}" wire:navigate class="text-primary-700 hover:underline">{{ $r['expense'] }}</a>@endif</td>
                                <td class="px-3 py-2 text-end text-chrome-600">{{ $r['vat'] > 0 ? $m($r['vat']) : '' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-xs {{ $r['kind'] === 'bill' && $r['original'] === '' ? 'text-amber-700' : 'text-chrome-600' }}">{{ $r['kind'] === 'bill' ? ($r['original'] !== '' ? $r['original'] : __('Not recorded')) : '' }}</td>
                                <td class="px-3 py-2 text-end font-medium text-emerald-700">{{ $r['in'] > 0 ? $m($r['in']) : '' }}</td>
                                <td class="px-3 py-2 text-end font-medium text-chrome-800">{{ $r['out'] > 0 ? $m($r['out']) : '' }}</td>
                                <td class="px-3 py-2 text-end font-semibold {{ $r['balance'] < 0 ? 'text-red-600' : 'text-chrome-900' }}">{{ $m($r['balance']) }}</td>
                                @if ($canDeleteCash)
                                    {{-- Cash typed in by mistake: the owner or the accountant deletes it from here (it asks why first). --}}
                                    <td class="whitespace-nowrap px-3 py-2 text-end">
                                        @if ($r['kind'] === 'given' && $r['advance_id'])
                                            <a href="{{ url('/app/limousine/petty_cash/' . $r['advance_id']) }}?delete=1" wire:navigate data-statement-delete
                                               class="rounded-lg border border-red-400 px-2.5 py-1 text-xs font-semibold text-red-600 hover:bg-red-50">{{ __('Delete') }}</a>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="11" class="px-3 py-8 text-center text-sm text-chrome-400">{{ __('No cash or bills for this driver in this period.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($driverStatement['rejected'] !== [])
                <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-red-200" data-statement-rejected>
                    <h3 class="mb-2 text-sm font-semibold text-red-800">{{ __('Bills rejected in this period') }}</h3>
                    <ul class="divide-y divide-chrome-50 text-sm">
                        @foreach ($driverStatement['rejected'] as $rj)
                            <li class="py-1.5 text-chrome-700">{{ $rj['date'] }} · {{ __('Trip') }} {{ $rj['trip'] ?: '—' }}: <span class="font-semibold text-red-700">{{ $rj['reason'] }}</span> <span class="text-xs text-chrome-500">· {{ $rj['told'] !== '' ? __('told by :who', ['who' => $rj['told']]) : __('not told yet') }}</span></li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @endif
    @elseif ($tab === 'float')
        @php
            $m = fn ($v) => \App\Erp\Views\ValueFormat::money($v);
            $t = $statement['totals'];
            $kinds = [
                'topup' => [__('Top-up'), 'bg-emerald-100 text-emerald-700'],
                'advance' => [__('Given to driver'), 'bg-amber-100 text-amber-700'],
                'returned' => [__('Returned by driver'), 'bg-sky-100 text-sky-700'],
            ];
        @endphp

        {{-- How the balance adds up, all time: the same three figures
             floatBalance() sums, so this always lands on the card above. --}}
        <div class="mb-6 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06]" data-float-summary>
            <h2 class="mb-3 text-sm font-semibold text-chrome-800">{{ __('How the office cash adds up') }}</h2>
            <ul class="divide-y divide-chrome-100 text-sm">
                <li class="flex items-center justify-between gap-3 py-2">
                    <span class="text-chrome-700">{{ __('Topped up') }} <span class="text-xs text-chrome-400">({{ trans_choice(':count top-up|:count top-ups', $t['topup_count'], ['count' => $t['topup_count']]) }})</span></span>
                    <span class="font-semibold text-emerald-700">+ {{ $m($t['topups']) }}</span>
                </li>
                <li class="flex items-center justify-between gap-3 py-2">
                    <span class="text-chrome-700">{{ __('Given to drivers') }} <span class="text-xs text-chrome-400">({{ trans_choice(':count advance|:count advances', $t['given_count'], ['count' => $t['given_count']]) }})</span></span>
                    <span class="font-semibold text-chrome-800">− {{ $m($t['given']) }}</span>
                </li>
                <li class="flex items-center justify-between gap-3 py-2">
                    <span class="text-chrome-700">{{ __('Cash drivers handed back') }} <span class="text-xs text-chrome-400">({{ $t['returned_count'] }})</span></span>
                    <span class="font-semibold text-emerald-700">+ {{ $m($t['returned']) }}</span>
                </li>
                <li class="flex items-center justify-between gap-3 py-2 text-base font-bold text-chrome-900">
                    <span>{{ __('Office cash') }}</span>
                    <span class="{{ $balance < 0 ? 'text-red-600' : '' }}">{{ $m($balance) }}</span>
                </li>
            </ul>
            <div class="mt-3 grid gap-2 text-xs text-chrome-500 sm:grid-cols-2">
                <p>{{ __('Of the money given, the drivers still hold (their bills already taken off)') }}: <span class="font-semibold text-amber-700">{{ $m($outstanding) }}</span></p>
                <p>{{ __('We owe drivers (shown only, not paid out)') }}: <span class="font-semibold text-chrome-700">{{ $m($owed) }}</span></p>
            </div>
        </div>

        <div class="mb-4 flex flex-wrap items-end gap-2">
            <div>
                <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Month') }}</label>
                <div class="flex items-center gap-1">
                    <button type="button" wire:click="shiftFloatMonth(-1)" class="rounded-lg border border-chrome-200 px-2 py-1.5 text-sm text-chrome-600 hover:bg-chrome-50" aria-label="{{ __('Previous month') }}"><span class="rtl:hidden">‹</span><span class="hidden rtl:inline">›</span></button>
                    <input type="month" wire:model.live="floatMonth" class="o-input text-sm">
                    <button type="button" wire:click="shiftFloatMonth(1)" class="rounded-lg border border-chrome-200 px-2 py-1.5 text-sm text-chrome-600 hover:bg-chrome-50" aria-label="{{ __('Next month') }}"><span class="rtl:hidden">›</span><span class="hidden rtl:inline">‹</span></button>
                </div>
            </div>
            <button type="button" wire:click="$set('floatMonth', 'all')"
                    class="rounded-lg border px-3 py-1.5 text-sm font-medium {{ $statement['allTime'] ? 'border-primary-400 bg-primary-400 text-chrome-900' : 'border-chrome-200 text-chrome-600 hover:bg-chrome-50' }}">{{ __('All time') }}</button>
            <span class="pb-2 text-sm font-semibold text-chrome-800">{{ $statement['label'] }}</span>
        </div>

        <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
                <div class="text-xs font-medium text-chrome-500">{{ __('Opening balance') }}</div>
                <div class="mt-1 text-lg font-bold text-chrome-800">{{ $m($statement['opening']) }}</div>
            </div>
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
                <div class="text-xs font-medium text-chrome-500">{{ __('Money in') }}</div>
                <div class="mt-1 text-lg font-bold text-emerald-700">+ {{ $m($statement['in']) }}</div>
            </div>
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
                <div class="text-xs font-medium text-chrome-500">{{ __('Money out') }}</div>
                <div class="mt-1 text-lg font-bold text-chrome-800">− {{ $m($statement['out']) }}</div>
            </div>
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
                <div class="text-xs font-medium text-chrome-500">{{ __('Closing balance') }}</div>
                <div class="mt-1 text-lg font-bold {{ $statement['closing'] < 0 ? 'text-red-600' : 'text-chrome-800' }}">{{ $m($statement['closing']) }}</div>
            </div>
        </div>


        <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
            <table class="w-full min-w-[860px] divide-y divide-chrome-100 text-sm" id="limo-float-table">
                <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                    <tr>
                        <th class="px-4 py-2 text-start">{{ __('Date') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Movement') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Reference') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Driver') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('By') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Note') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('In') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Out') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Balance') }}</th>
                        @if ($canDeleteCash)<th class="px-4 py-2"></th>@endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-chrome-50">
                    @unless ($statement['allTime'])
                        <tr class="bg-chrome-50/60">
                            <td class="px-4 py-2 text-chrome-500" colspan="8">{{ __('Opening balance') }}</td>
                            <td class="px-4 py-2 text-end font-semibold text-chrome-800">{{ $m($statement['opening']) }}</td>
                            @if ($canDeleteCash)<td></td>@endif
                        </tr>
                    @endunless
                    @forelse ($statement['rows'] as $row)
                        @php [$kindLabel, $kindClass] = $kinds[$row['kind']]; @endphp
                        <tr data-float-row="{{ $row['kind'] }}">
                            <td class="whitespace-nowrap px-4 py-2 text-chrome-600">{{ \Illuminate\Support\Carbon::parse($row['date'])->isoFormat('DD-MMM-YYYY') }}</td>
                            <td class="px-4 py-2"><span class="whitespace-nowrap rounded px-2 py-0.5 text-[11px] font-semibold {{ $kindClass }}">{{ $kindLabel }}</span></td>
                            <td class="px-4 py-2">
                                @if ($row['advance_id'] !== null)
                                    <a href="{{ url('/app/limousine/petty_cash/' . $row['advance_id']) }}" wire:navigate class="font-medium text-primary-700 hover:underline">{{ $row['reference'] }}</a>
                                @else
                                    <span class="text-chrome-300">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-chrome-700">{{ $row['driver'] ?? '—' }}</td>
                            <td class="px-4 py-2 text-chrome-500">{{ $row['by'] ?: '—' }}</td>
                            <td class="max-w-[16rem] truncate px-4 py-2 text-chrome-500" title="{{ $row['notes'] }}">{{ $row['notes'] ?: '' }}</td>
                            <td class="px-4 py-2 text-end font-medium text-emerald-700">{{ $row['in'] > 0 ? $m($row['in']) : '' }}</td>
                            <td class="px-4 py-2 text-end font-medium text-chrome-800">{{ $row['out'] > 0 ? $m($row['out']) : '' }}</td>
                            <td class="px-4 py-2 text-end font-semibold {{ $row['balance'] < 0 ? 'text-red-600' : 'text-chrome-900' }}">{{ $m($row['balance']) }}</td>
                            @if ($canDeleteCash)
                                {{-- A top-up typed in by mistake: the owner or the accountant deletes it from here (it asks why first). --}}
                                <td class="whitespace-nowrap px-4 py-2 text-end">
                                    @if ($row['kind'] === 'topup' && $row['topup_id'])
                                        <button type="button" wire:click="openDeleteTopUp({{ $row['topup_id'] }})" data-topup-delete
                                                class="rounded-lg border border-red-400 px-2.5 py-1 text-xs font-semibold text-red-600 hover:bg-red-50">{{ __('Delete') }}</button>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $canDeleteCash ? 10 : 9 }}" class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No money moved in or out of the float in this period.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @elseif ($tab === 'report')
        @php
            $m = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
            $dash = static fn (float $v): string => abs($v) < 0.0005 ? '—' : \App\Erp\Views\ValueFormat::money($v);
            $t = $report['totals'];
        @endphp
        <div class="mb-3 flex flex-wrap items-end gap-3">
            <div>
                <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Month') }}</label>
                <input type="month" wire:model.live="month" class="o-input text-sm">
            </div>
            <p class="pb-2 text-xs text-chrome-500">{{ __('Every driver for this month, by the date of the cash or bill. Press a name for his lines with the EXP numbers.') }}</p>
        </div>

        <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]" data-month-by-driver>
            <table class="w-full min-w-[860px] divide-y divide-chrome-100 text-sm">
                <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                    <tr>
                        <th class="px-4 py-2 text-start">{{ __('Driver') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Carried from before') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Cash given') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('His bills') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Cash returned') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Not collected') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Holds at month end') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-chrome-50">
                    @forelse ($report['rows'] as $row)
                        <tr class="hover:bg-chrome-50" data-month-row="{{ $row['driver_id'] }}">
                            <td class="px-4 py-2">
                                <a href="{{ url('/app/limousine/petty_cash') }}?tab=driver&driver={{ $row['driver_id'] }}&smonth={{ $report['month'] }}" wire:navigate class="font-medium text-primary-700 hover:underline">{{ $row['name'] }}</a>
                            </td>
                            <td class="px-4 py-2 text-end text-chrome-600" dir="ltr">{{ $dash($row['opening']) }}</td>
                            <td class="px-4 py-2 text-end font-medium text-chrome-800" dir="ltr">{{ $dash($row['given']) }}@if ($row['given_count'] > 0)<span class="ms-1 text-[11px] font-normal text-chrome-400">×{{ $row['given_count'] }}</span>@endif</td>
                            <td class="px-4 py-2 text-end text-chrome-700" dir="ltr">{{ $dash($row['bills']) }}@if ($row['bills_count'] > 0)<span class="ms-1 text-[11px] text-chrome-400">×{{ $row['bills_count'] }}</span>@endif</td>
                            <td class="px-4 py-2 text-end text-chrome-700" dir="ltr">{{ $dash($row['returned']) }}</td>
                            <td class="px-4 py-2 text-end text-chrome-700" dir="ltr">{{ $dash($row['written_off']) }}</td>
                            <td class="px-4 py-2 text-end font-semibold {{ $row['closing'] < -0.0005 ? 'text-red-600' : 'text-chrome-900' }}" dir="ltr">
                                {{ $row['closing'] < -0.0005 ? __('We owe him :amount', ['amount' => $m(abs($row['closing']))]) : $m($row['closing']) }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No petty cash in this month.') }}</td></tr>
                    @endforelse
                </tbody>
                @if ($report['rows'] !== [])
                    <tfoot class="border-t-2 border-chrome-200 text-sm font-bold text-chrome-900">
                        <tr data-month-total>
                            <td class="px-4 py-2">{{ __('Total') }}</td>
                            <td class="px-4 py-2 text-end" dir="ltr">{{ $m($t['opening']) }}</td>
                            <td class="px-4 py-2 text-end" dir="ltr">{{ $m($t['given']) }}</td>
                            <td class="px-4 py-2 text-end" dir="ltr">{{ $m($t['bills']) }}</td>
                            <td class="px-4 py-2 text-end" dir="ltr">{{ $m($t['returned']) }}</td>
                            <td class="px-4 py-2 text-end" dir="ltr">{{ $m($t['written_off']) }}</td>
                            <td class="px-4 py-2 text-end" dir="ltr">{{ $m($t['closing']) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        @if ($report['by_category'] !== [])
            <div class="mt-6 max-w-md rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06]">
                <h2 class="mb-3 text-sm font-semibold text-chrome-800">{{ __('Bills of the month by category') }}</h2>
                <ul class="divide-y divide-chrome-100 text-sm">
                    @foreach ($report['by_category'] as $cat => $sum)
                        <li class="flex items-center justify-between py-2">
                            <span class="text-chrome-700">{{ $cat }}</span>
                            <span class="font-semibold text-chrome-800" dir="ltr">{{ $m($sum) }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    @elseif ($tab === 'open')
        @php
            $m = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
            $menuItem = 'flex w-full items-center gap-2 px-3 py-2 text-start text-xs font-medium text-chrome-800 hover:bg-chrome-50';
        @endphp
        {{-- One row per driver with a petty cash account: the one figure, and
             one button. Everything else for him is on his page. --}}
        <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]" data-petty-drivers>
            <table class="w-full min-w-[720px] divide-y divide-chrome-100 text-sm">
                <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                    <tr>
                        <th class="px-4 py-2 text-start">{{ __('Driver') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Holds now') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('May hold') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Bills to decide') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Last closing') }}</th>
                        <th class="px-4 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-chrome-50">
                    @forelse ($groups as $g)
                        <tr wire:key="pdrv-{{ $g['key'] }}" class="cursor-pointer hover:bg-chrome-50" onclick="window.location='{{ url('/app/limousine/petty_cash/driver/' . $g['key']) }}'" data-petty-driver="{{ $g['key'] }}">
                            <td class="px-4 py-2.5 font-semibold text-chrome-800">{{ $g['name'] }}</td>
                            <td class="px-4 py-2.5 text-end" data-holds-now="{{ $g['key'] }}">
                                @if ($g['holds'] < -0.0005)
                                    <span class="text-xs text-chrome-500">{{ __('We owe him') }}</span> <span class="font-semibold text-red-600">{{ $m(-$g['holds']) }}</span>
                                @elseif ($g['holds'] > 0.0005)
                                    <span class="font-semibold {{ $g['holds'] > $g['limit'] + 0.0005 ? 'text-amber-600' : 'text-chrome-900' }}">{{ $m($g['holds']) }}</span>
                                @else
                                    <span class="text-xs font-semibold text-emerald-600">{{ __('Clear') }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-end text-chrome-600">{{ $m($g['limit']) }}</td>
                            <td class="px-4 py-2.5 text-xs {{ $g['waiting'] > 0 ? 'font-semibold text-amber-600' : 'text-chrome-400' }}">{{ $g['waiting'] > 0 ? $g['waiting'] . ' · ' . $m($g['waitingTotal']) : '—' }}</td>
                            <td class="px-4 py-2.5 text-xs text-chrome-600">{{ $g['closed'] ?? __('Never') }}</td>
                            <td class="px-4 py-2.5 text-end" onclick="event.stopPropagation()">
                                <a href="{{ url('/app/limousine/petty_cash/driver/' . $g['key']) }}" wire:navigate class="o-btn-primary text-xs" data-driver-account-link>{{ __('Open') }}</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No petty cash yet. Top up the office cash, then give cash to a driver.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @else
    @php
        $exportQuery = http_build_query([
            'tab' => 'all',
            'title' => __('Petty Cash'),
        ]);
    @endphp
    <div class="mb-3 flex flex-wrap items-center gap-2">
        <a href="{{ url('/app/limousine/petty_cash/export/csv') }}?{{ $exportQuery }}"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('CSV') }}</a>
        <a href="{{ url('/app/limousine/petty_cash/export/excel') }}?{{ $exportQuery }}"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('Excel') }}</a>
        <a href="{{ url('/app/limousine/petty_cash/export/pdf') }}?{{ $exportQuery }}"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('PDF') }}</a>
        <a href="{{ url('/app/limousine/petty_cash/export/print') }}?{{ $exportQuery }}" target="_blank" rel="noopener"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('Print') }}</a>
    </div>

        <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
            <table class="w-full min-w-[720px] divide-y divide-chrome-100 text-sm" id="limo-petty-cash-table">
                <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                    <tr>
                        <th class="px-4 py-2 text-start">{{ __('Reference') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Driver') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Date') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Given') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Receipts') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-chrome-50">
                    @forelse ($advances as $advance)
                        @php
                            $sb = $advance->isCleared() ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700';
                            $receipts = $advance->isCleared() ? $advance->receipts_total : (float) ($advance->lines_sum_amount ?? 0);
                        @endphp
                        <tr wire:key="padv-{{ $advance->id }}" class="cursor-pointer hover:bg-chrome-50"
                            onclick="window.location='{{ url('/app/limousine/petty_cash/' . $advance->id) }}'">
                            <td class="px-4 py-2 font-medium text-chrome-800">{{ $advance->reference }}</td>
                            <td class="px-4 py-2 text-chrome-700">{{ $advance->driver?->name ?? '—' }}</td>
                            <td class="px-4 py-2 text-chrome-600">{{ $advance->date?->isoFormat('DD-MMM-YYYY') }}</td>
                            <td class="px-4 py-2 text-end font-medium text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($advance->amount) }}</td>
                            <td class="px-4 py-2 text-end text-chrome-700">{{ \App\Erp\Views\ValueFormat::money($receipts) }}</td>
                            <td class="px-4 py-2">
                                <span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase {{ $sb }}">{{ $advance->isCleared() ? __('Closed') : __('Open') }}</span>
                                @if ($advance->isCleared() && $advance->shortfall > 0)
                                    <span class="ms-1 text-[11px] font-semibold text-red-600">− {{ \App\Erp\Views\ValueFormat::money($advance->shortfall) }} {{ __('short') }}</span>
                                @elseif ($advance->isCleared() && $advance->excess > 0)
                                    <span class="ms-1 text-[11px] font-semibold text-emerald-700">+ {{ \App\Erp\Views\ValueFormat::money($advance->excess) }} {{ __('over') }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No petty cash yet. Top up the office cash, then give cash to a driver.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($advances !== null)
            <div class="mt-4">{{ $advances->links('vendor.pagination.compact') }}</div>
        @endif
    @endif

    {{-- Top up --}}
    @if ($toppingUp)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeTopUp()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeTopUp()">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Top up office cash') }}</h2>
                <div class="mt-4 space-y-4">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }}</label>
                            <input type="number" step="0.001" min="0" wire:model="topAmount" class="o-input w-full">
                            @error('topAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Date') }}</label>
                            <x-date-field wire:model="topDate" class="o-input w-full" />
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Bank reference') }}</label>
                        <input type="text" wire:model="topNotes" class="o-input w-full" maxlength="255" data-topup-reference>
                        @error('topNotes')
                            <p class="mt-1 text-xs font-semibold text-red-600" data-topup-reference-error>{{ $message }}</p>
                        @else
                            <p class="mt-1 text-xs text-chrome-500">{{ __('The same reference cannot be added twice.') }}</p>
                        @enderror
                    </div>
                </div>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeTopUp" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveTopUp" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Top up office cash') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Delete a top-up: the owner or the accountant, with a reason. --}}
    @if ($deletingTopUp)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeDeleteTopUp()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeDeleteTopUp()" data-delete-topup-dialog>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Delete this top-up') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">
                    {{ $deletingTopUp->date?->isoFormat('DD-MMM-YYYY') }} ·
                    <span class="font-semibold" dir="ltr">{{ \App\Erp\Views\ValueFormat::money((float) $deletingTopUp->amount) }}</span>
                    @if (trim((string) $deletingTopUp->notes) !== '') · <span dir="ltr">{{ $deletingTopUp->notes }}</span>@endif
                    @if ($deletingTopUp->added_by) · {{ $deletingTopUp->added_by }}@endif
                </p>
                <p class="mt-2 rounded-lg border border-red-300 px-3 py-2 text-xs text-red-600">{{ __('Only for a top-up entered by mistake. The office cash goes down by this amount. It cannot be brought back; what was deleted and why is kept in the activity log.') }}</p>

                {{-- Said before he presses: is this one really the repeat? --}}
                @if ($deletingTopUpTwin)
                    <p class="mt-2 rounded-lg border border-amber-400 px-3 py-2 text-xs text-amber-600" data-delete-topup-twin>{{ __('Another top-up has the same reference: :date, :amount. That one stays.', ['date' => $deletingTopUpTwin->date?->isoFormat('DD-MMM-YYYY') ?? '', 'amount' => \App\Erp\Views\ValueFormat::money((float) $deletingTopUpTwin->amount)]) }}</p>
                @elseif (trim((string) $deletingTopUp->notes) !== '')
                    <p class="mt-2 rounded-lg border border-chrome-300 px-3 py-2 text-xs text-chrome-600" data-delete-topup-alone>{{ __('No other top-up has this reference. Check the bank statement before you delete it.') }}</p>
                @endif

                <div class="mt-4">
                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Reason') }} *</label>
                    <input type="text" wire:model="topDeleteReason" class="o-input w-full" maxlength="200" data-delete-topup-reason>
                    @error('topDeleteReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeDeleteTopUp" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="deleteTopUp" wire:loading.attr="disabled" class="rounded-lg border border-red-400 px-3 py-1.5 text-sm font-semibold text-red-600 hover:bg-chrome-50" data-delete-topup-confirm>{{ __('Delete') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Send to driver --}}
    @if ($issuing)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeIssue()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeIssue()">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Give cash to a driver') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ __('Office cash') }}: <span class="font-semibold">{{ \App\Erp\Views\ValueFormat::money($balance) }}</span></p>
                <div class="mt-4 space-y-4">
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Driver') }}</label>
                        <x-searchable-select wire:model="issueDriverId" class="o-input w-full"
                            :options="collect($drivers)->map(fn ($d) => ['value' => $d->id, 'label' => $d->name])->all()" />
                        @error('issueDriverId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }}</label>
                            <input type="number" step="0.001" min="0" wire:model="issueAmount" class="o-input w-full">
                            @error('issueAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Date') }}</label>
                            <x-date-field wire:model="issueDate" class="o-input w-full" />
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Note') }}</label>
                        <input type="text" wire:model="issueNotes" class="o-input w-full">
                    </div>
                </div>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeIssue" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveIssue" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Give cash') }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
