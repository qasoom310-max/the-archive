<div class="mx-auto max-w-7xl p-4 sm:p-6">
    <x-page-header :title="__('Receipts')" :subtitle="__('Payments received.')" icon="receipt" accent="indigo">
        <x-slot:actions>
            <span class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-50 px-3 py-1.5 text-sm font-medium text-emerald-700 ring-1 ring-emerald-100">
                {{ __('Total') }}: <span class="font-bold">{{ \App\Erp\Views\ValueFormat::money($collectedTotal) }}</span>
            </span>
            @if ($canManage)
                <button type="button" onclick="document.getElementById('import-receipts').classList.toggle('hidden')" class="o-btn-ghost">{{ __('Import') }}</button>
            @endif
            {{-- Receipts write themselves when money is taken on a booking, so a
                 hand-made one is a correction, not the normal way in. Kept for
                 whoever may vouch that money arrived — the owner and the
                 Accountant: two receipts for the same payment is a hard mistake
                 to spot afterwards. ReceiptForm enforces the same rule server-side. --}}
            @if ($canCreateManually)
                <a href="{{ url('/app/limousine/receipt/new') }}" wire:navigate class="o-btn-primary">
                    <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 5a1 1 0 0 1 1 1v3h3a1 1 0 1 1 0 2h-3v3a1 1 0 1 1-2 0v-3H6a1 1 0 1 1 0-2h3V6a1 1 0 0 1 1-1Z"/></svg>
                    {{ __('New receipt') }}
                </a>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- Import receipts from a CSV (managers). Direct POST — Hostinger-safe.
         The expected columns are the same shape this screen's own export
         prints. Historical money lands already confirmed — no accountant
         queue for years-old trips. --}}
    @if ($canManage)
        <div id="import-receipts" class="mb-4 {{ $errors->any() ? '' : 'hidden' }} rounded-2xl border border-dashed border-chrome-300 bg-white p-4">
            <h3 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Import receipts (CSV)') }}</h3>
            <p class="mb-3 text-xs text-chrome-500">{{ __('Columns: Reference, Customer, Invoice, Date, Method, Amount. Other columns are ignored. The same customer, date and amount seen before is skipped.') }}</p>
            <form method="POST" action="{{ url('/app/limousine/receipt/import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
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

    {{-- The accountant's desk is the first tab: what was written but not yet
         vouched for. Cash is checked against the drawer; bank methods against
         the company statement. --}}
    @php $tabs = ['to_confirm' => __('To confirm'), 'confirmed' => __('Confirmed'), 'all' => __('All')]; @endphp
    <div class="mb-4 flex flex-wrap items-center gap-1 border-b border-chrome-200">
        @foreach ($tabs as $key => $label)
            <button wire:click="$set('tab', '{{ $key }}')"
                class="-mb-px flex items-center gap-1.5 border-b-2 px-4 py-2 text-sm font-medium {{ $tab === $key ? 'border-primary-600 text-primary-700' : 'border-transparent text-chrome-500 hover:text-chrome-800' }}">
                {{ $label }}
                @if ($key === 'to_confirm' && $pendingCount > 0)
                    <span class="rounded-full bg-amber-100 px-1.5 text-[11px] font-semibold text-amber-700">{{ $pendingCount }}</span>
                @endif
            </button>
        @endforeach
    </div>

    {{-- Two rows: what to look for (search + method), then when and by whom
         (dates + creator). `.o-input` is w-full, so each control carries its
         own width or it would take a whole line. --}}
    <div class="mb-4 space-y-3">
        <div class="flex flex-wrap items-center gap-3">
            <input type="text" wire:model.live.debounce.300ms="search" placeholder="{{ __('Find: receipt, invoice, trip, client ref, customer, note or amount…') }}"
                class="o-input min-w-0 flex-1 text-sm sm:max-w-md">
            <select wire:model.live="method" class="o-input w-full text-sm sm:w-48">
                <option value="">{{ __('All methods') }}</option>
                <option value="cash">{{ __('Cash') }}</option>
                <option value="card">{{ __('Card') }}</option>
                <option value="benefit">{{ __('Benefit') }}</option>
                <option value="transfer">{{ __('Bank transfer') }}</option>
                <option value="online">{{ __('Online (Tap)') }}</option>
            </select>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-56">
                <label class="mb-1 block text-xs font-medium text-chrome-700">{{ __('Receipt date from') }}</label>
                <x-date-field wire:model.live="from" class="o-input text-sm" />
            </div>
            <div class="w-full sm:w-56">
                <label class="mb-1 block text-xs font-medium text-chrome-700">{{ __('Receipt date to') }}</label>
                <x-date-field wire:model.live="to" class="o-input text-sm" />
            </div>
            <select wire:model.live="preparedBy" class="o-input w-full text-sm sm:w-48">
                <option value="">{{ __('Everyone') }}</option>
                @foreach ($preparedByOptions as $name)
                    <option value="{{ $name }}">{{ $name }}</option>
                @endforeach
            </select>
            @if ($from !== '' || $to !== '' || $preparedBy !== '' || $method !== '' || $search !== '')
                {{-- One button clears the whole filter, search included. --}}
                <button wire:click="$set('from', ''); $set('to', ''); $set('preparedBy', ''); $set('method', ''); $set('search', '')"
                        class="pb-2 text-sm text-chrome-500 hover:underline">{{ __('Clear') }}</button>
            @endif
        </div>
    </div>

    @php
        $exportQuery = http_build_query([
            'tab' => $tab, 'method' => $method, 'q' => $search,
            'from' => $from, 'to' => $to, 'prepared_by' => $preparedBy,
            'ids' => $this->selectedIdsParam(),
            'title' => __('Receipts'),
        ]);
    @endphp
    <div class="mb-3 flex flex-wrap items-center gap-2">
        @include('partials.document-currency-picker')
        <a href="{{ url('/app/limousine/receipt/export/csv') }}?{{ $exportQuery }}{{ $this->currencyQuery('&') }}"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('CSV') }}</a>
        <a href="{{ url('/app/limousine/receipt/export/excel') }}?{{ $exportQuery }}{{ $this->currencyQuery('&') }}"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('Excel') }}</a>
        <a href="{{ url('/app/limousine/receipt/export/pdf') }}?{{ $exportQuery }}{{ $this->currencyQuery('&') }}"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('PDF') }}</a>
        <a href="{{ url('/app/limousine/receipt/export/print') }}?{{ $exportQuery }}{{ $this->currencyQuery('&') }}" target="_blank" rel="noopener"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('Print') }}</a>
        @if (count($selected) > 0)
            <span class="ms-1 inline-flex flex-wrap items-center gap-x-5 gap-y-1 rounded-full bg-primary-50 px-3 py-1 text-xs font-medium text-primary-700 ring-1 ring-primary-200">
                {{ __(':count selected', ['count' => count($selected)]) }}
                <button type="button" wire:click="clearSelection" class="font-semibold text-emerald-700 hover:underline">{{ __('Clear selection') }}</button>
                @if ($combineState === 'one')
                    <a href="{{ url('/app/limousine/receipt/export/combined') }}?ids={{ $this->selectedIdsParam() }}{{ $this->currencyQuery('&') }}" data-combined-receipt
                       class="font-semibold hover:underline">{{ __('One receipt for these payments') }}</a>
                @elseif ($combineState === 'many')
                    <span class="text-chrome-500" data-combined-receipt-hint>{{ __('To make one receipt, tick the payments of one customer only.') }}</span>
                @endif
                @if ($this->mayDeleteRecords())
                    <button type="button" wire:click="openDelete" data-delete-selected class="font-semibold text-red-700 hover:underline">{{ __('Delete selected') }}</button>
                @endif
            </span>
        @else
            <span class="ms-1 text-xs text-chrome-400">{{ __('Tick rows to export only those.') }}</span>
        @endif
    </div>

    @include('limousine::partials.delete-records-modal')

    @if ($tab === 'to_confirm')
        {{-- One row per PAYMENT: a bulk settlement shows as its lump, because
             nobody should close a lump sum forty receipts at a time. --}}
        <div class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
            @if ($pending->isEmpty())
                <p class="px-4 py-12 text-center text-sm text-chrome-400">{{ __('Nothing waiting to be confirmed.') }}</p>
            @else
                {{-- Tick the whole queue at once, for a download of everything waiting. --}}
                <label class="flex items-center gap-3 border-b border-chrome-100 bg-chrome-50 px-4 py-2 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                    <input type="checkbox" wire:model.live="selectPage"
                           class="rounded border-chrome-300 text-primary-600 focus:ring-primary-500">
                    {{ __('Select all') }}
                </label>
                <ul class="divide-y divide-chrome-100">
                    @foreach ($pending as $group)
                        @php
                            $first = $group->first();
                            $isBatch = $group->count() > 1;
                            $sum = $group->sum('amount');
                            // A bulk payment is one row holding many receipts: its box
                            // ticks all of them, and reads ticked only when all are.
                            $groupIds = $group->pluck('id')->map(static fn ($id): int => (int) $id)->sort()->values()->all();
                            $groupTicked = array_diff($groupIds, array_map('intval', $selected)) === [];
                        @endphp
                        <li wire:key="pend-{{ $first->batch_id ?? $first->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                            <input type="checkbox" @checked($groupTicked)
                                   wire:click="toggleIds('{{ implode(',', $groupIds) }}')"
                                   class="rounded border-chrome-300 text-primary-600 focus:ring-primary-500"
                                   aria-label="{{ $isBatch ? __('Bulk payment') : $first->reference }}">
                            <div class="min-w-40">
                                <div class="font-medium text-chrome-800">
                                    {{ $isBatch ? __('Bulk payment') : $first->reference }}
                                </div>
                                <div class="text-xs text-chrome-400">
                                    @if ($isBatch)
                                        {{ __(':count receipts', ['count' => $group->count()]) }} ·
                                        {{ $group->pluck('invoice.reference')->filter()->implode(', ') }}
                                    @else
                                        {{ $first->invoice?->reference }}
                                        @if ($first->invoice?->issue_date)
                                            · {{ __('issued :date', ['date' => $first->invoice->issue_date->isoFormat('DD-MMM-YYYY')]) }}
                                        @endif
                                        @if ($first->booking?->reference)
                                            · {{ __('Trip') }} {{ $first->booking->reference }}
                                        @endif
                                    @endif
                                </div>
                                {{-- Who typed it in, and when — not the same as
                                     the day the money changed hands. --}}
                                <div class="text-xs text-chrome-400" data-entered-by>
                                    {{ __('By :name', ['name' => $first->prepared_by ?: '—']) }}
                                    · {{ $first->created_at?->isoFormat('DD-MMM-YYYY HH:mm') }}
                                </div>
                                @if (! $isBatch && trim((string) $first->notes) !== '')
                                    <div class="max-w-xs truncate text-xs text-chrome-400" title="{{ $first->notes }}">{{ \Illuminate\Support\Str::of($first->notes)->replace("\n", ' · ') }}</div>
                                @endif
                            </div>
                            <span class="text-chrome-700">{{ $first->customer?->name ?? '—' }}</span>
                            <span class="text-chrome-500" title="{{ __('Date paid') }}">{{ $first->date?->isoFormat('DD-MMM-YYYY') }}</span>

                            <span class="rounded bg-chrome-100 px-2 py-0.5 text-[11px] font-semibold uppercase text-chrome-600">{{ \App\Erp\Views\ValueFormat::paymentMethod($first->method) }}</span>
                            {{-- Amount and actions travel together: when the row runs out
                                 of room they drop to the next line as one group, never
                                 the Confirm button alone. --}}
                            <div class="ms-auto flex shrink-0 flex-wrap items-center justify-end gap-2">
                            <span class="me-2 font-semibold text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($sum) }}</span>
                            {{-- The receipt itself; a bulk payment downloads all of
                                 its receipts as one PDF, one page each. --}}
                            <a href="{{ $isBatch
                                    ? url('/app/limousine/receipt/export/pdf') . '?ids=' . implode(',', $groupIds) . $this->currencyQuery('&')
                                    : url('/app/limousine/receipt/' . $first->id . '/download') . $this->currencyQuery() }}"
                               data-receipt-download
                               class="inline-flex items-center gap-1 rounded-lg border border-chrome-200 px-2.5 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">
                                <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 3a.75.75 0 0 1 .75.75v6.44l1.72-1.72a.75.75 0 1 1 1.06 1.06l-3 3a.75.75 0 0 1-1.06 0l-3-3a.75.75 0 0 1 1.06-1.06l1.72 1.72V3.75A.75.75 0 0 1 10 3ZM3.75 14a.75.75 0 0 1 .75.75v.75h11v-.75a.75.75 0 0 1 1.5 0v1.5a.75.75 0 0 1-.75.75h-12.5a.75.75 0 0 1-.75-.75v-1.5A.75.75 0 0 1 3.75 14Z"/></svg>
                                {{ __('Download') }}
                            </a>
                            @if ($canConfirm)
                                <button type="button" data-delete-payment
                                        wire:click="deletePayment('{{ $first->batch_id ?? 'r-' . $first->id }}')"
                                        wire:confirm="{{ __('Delete this payment entered by mistake? :count receipts, :total. The trips and invoices go back to unpaid by that amount. This cannot be undone.', ['count' => $group->count(), 'total' => \App\Erp\Views\ValueFormat::money($sum)]) }}"
                                        class="rounded-lg border border-red-200 px-2.5 py-1.5 text-xs font-medium text-red-600 transition hover:bg-red-50">
                                    {{ __('Delete') }}
                                </button>
                                <button type="button"
                                        wire:click="{{ $isBatch ? 'openConfirmBatch(\'' . $first->batch_id . '\')' : 'openConfirm(' . $first->id . ')' }}"
                                        class="o-btn-primary text-sm">
                                    {{ $first->isCash() ? __('Confirm cash received') : __('Confirm — seen on statement') }}
                                </button>
                            @else
                                <span class="text-xs text-chrome-400">{{ __('Awaiting the accountant') }}</span>
                            @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @else
    <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
        <table class="w-full min-w-[1040px] divide-y divide-chrome-100 text-sm" id="limo-receipts-table">
            <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                <tr>
                    <th class="w-10 px-4 py-2" data-copy-skip>
                        <input type="checkbox" wire:model.live="selectPage"
                               class="rounded border-chrome-300 text-primary-600 focus:ring-primary-500"
                               aria-label="{{ __('Select all on this page') }}">
                    </th>
                    <th class="px-4 py-2 text-start">{{ __('Reference') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Customer') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Invoice') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Trip') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Date paid') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Method') }}</th>
                    <th class="px-4 py-2 text-end">{{ __('Amount') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Confirmed') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Created by') }}</th>
                    <th class="px-4 py-2 text-end" data-copy-skip>{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-chrome-50">
                {{-- Emailed / Opened / Link pressed: one query for the page (x-email-seen). --}}
                @php $emailMarks = app(\App\Erp\Mail\EmailTracking::class)->marksFor($receipts); @endphp
                @forelse ($receipts as $receipt)
                    {{-- The row itself is not clickable — a receipt is a record
                         of money already taken, so there is nothing to open it
                         FOR by default. Only the owner/Accountant get an Edit
                         action (see the Actions cell below), for the rare
                         correction: a payment logged under the wrong method,
                         or against the wrong date. --}}
                    <tr wire:key="lrcptrow-{{ $receipt->id }}" class="hover:bg-chrome-50" data-row-selected="{{ $this->isSelected($receipt->id) ? 1 : 0 }}">
                        <td class="px-4 py-2" data-copy-skip>
                            <input type="checkbox" wire:model.live="selected" value="{{ $receipt->id }}"
                                   class="rounded border-chrome-300 text-primary-600 focus:ring-primary-500"
                                   aria-label="{{ $receipt->reference }}">
                        </td>
                        <td class="px-4 py-2">
                            <div class="font-medium text-chrome-800">{{ $receipt->reference }}</div>
                            <x-email-seen :mark="$emailMarks[$receipt->id] ?? null" />
                            @if (trim((string) $receipt->notes) !== '')
                                <div class="max-w-[14rem] truncate text-xs text-chrome-400" title="{{ $receipt->notes }}">{{ \Illuminate\Support\Str::of($receipt->notes)->replace("\n", ' · ') }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-chrome-700">{{ $receipt->customer?->name ?? '—' }}</td>
                        <td class="px-4 py-2 text-chrome-600">
                            @if ($receipt->invoice)
                                <a href="{{ url('/app/limousine/invoice/' . $receipt->invoice->id) }}" wire:navigate class="hover:underline">{{ $receipt->invoice->reference ?: '#' . $receipt->invoice->id }}</a>
                            @else
                                <div>—</div>
                            @endif
                            @if ($receipt->invoice?->issue_date)
                                <div class="whitespace-nowrap text-xs text-chrome-400">{{ __('issued :date', ['date' => $receipt->invoice->issue_date->isoFormat('DD-MMM-YYYY')]) }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-chrome-600">
                            @if ($receipt->booking)
                                <a href="{{ url('/app/limousine/booking/' . $receipt->booking->id) }}" wire:navigate class="hover:underline">{{ $receipt->booking->reference ?: '#' . $receipt->booking->id }}</a>
                                <div class="whitespace-nowrap text-xs text-chrome-400">{{ $receipt->booking->pickup_at?->isoFormat('DD-MMM-YYYY') }}</div>
                                @if (($receipt->booking->company_reference ?? '') !== '')
                                    <div class="whitespace-nowrap text-xs text-chrome-400">{{ __('Client ref') }} {{ $receipt->booking->company_reference }}</div>
                                @endif
                            @else
                                —
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-4 py-2 text-chrome-600">{{ $receipt->date?->isoFormat('DD-MMM-YYYY') ?? '—' }}</td>
                        <td class="px-4 py-2 text-chrome-600">{{ \App\Erp\Views\ValueFormat::paymentMethod($receipt->method) }}</td>
                        <td class="px-4 py-2 text-end font-semibold text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($receipt->amount) }}</td>
                        <td class="px-4 py-2">
                            @if ($receipt->isConfirmed())
                                {{-- Who vouched, and — for a bank method — the
                                     statement day it was found under. --}}
                                <span class="rounded bg-emerald-100 px-2 py-0.5 text-[11px] font-semibold uppercase text-emerald-700"
                                      title="{{ $receipt->confirmed_by }}{{ $receipt->statement_date ? ' · ' . __('Statement') . ' ' . $receipt->statement_date->isoFormat('DD-MMM-YYYY') : '' }}">
                                    {{ __('Confirmed') }}
                                </span>
                                @if ($canConfirm)
                                    <button type="button" wire:click="unconfirm({{ $receipt->id }})"
                                            wire:confirm="{{ __('Take back this confirmation?') }}"
                                            class="ms-1 text-[11px] text-chrome-400 hover:underline">{{ __('Undo') }}</button>
                                @endif
                                <div class="mt-0.5 whitespace-nowrap text-xs text-chrome-400" data-confirmed-detail>{{ $receipt->confirmed_by ?: '—' }} · {{ $receipt->confirmed_at?->isoFormat('DD-MMM-YYYY') }}</div>
                                @if ($receipt->statement_date)
                                    <div class="whitespace-nowrap text-xs text-chrome-400">{{ __('Statement') }} {{ $receipt->statement_date->isoFormat('DD-MMM-YYYY') }}</div>
                                @endif
                            @else
                                <span class="rounded bg-amber-100 px-2 py-0.5 text-[11px] font-semibold uppercase text-amber-700">{{ __('Unconfirmed') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-chrome-600">
                            <div>{{ $receipt->prepared_by ?: '—' }}</div>
                            <div class="whitespace-nowrap text-xs text-chrome-400">{{ $receipt->created_at?->isoFormat('DD-MMM-YYYY HH:mm') }}</div>
                        </td>
                        {{-- The customer's copy. stopPropagation so fetching it
                             doesn't also open the row's edit form. --}}
                        <td class="whitespace-nowrap px-4 py-2 text-end" data-copy-skip onclick="event.stopPropagation()">
                            {{-- Correcting a wrong method/date/amount after the
                                 fact — e.g. a payment logged as Cash that was
                                 actually BenefitPay. Same gate as ReceiptForm
                                 itself (owner + Accountant); everyone else still
                                 has nowhere to click, by design. --}}
                            @if ($canCreateManually)
                                <a href="{{ url('/app/limousine/receipt/' . $receipt->id) }}" wire:navigate
                                   class="inline-flex items-center gap-1 rounded-lg border border-chrome-200 px-2.5 py-1 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">
                                    {{ __('Edit') }}
                                </a>
                            @endif
                            <a href="{{ url('/app/limousine/receipt/' . $receipt->id . '/download') . $this->currencyQuery() }}"
                               class="ms-1 inline-flex items-center gap-1 rounded-lg border border-chrome-200 px-2.5 py-1 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">
                                <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor"><path d="M10 3a.75.75 0 0 1 .75.75v6.44l1.72-1.72a.75.75 0 1 1 1.06 1.06l-3 3a.75.75 0 0 1-1.06 0l-3-3a.75.75 0 0 1 1.06-1.06l1.72 1.72V3.75A.75.75 0 0 1 10 3ZM3.75 14a.75.75 0 0 1 .75.75v.75h11v-.75a.75.75 0 0 1 1.5 0v1.5a.75.75 0 0 1-.75.75h-12.5a.75.75 0 0 1-.75-.75v-1.5A.75.75 0 0 1 3.75 14Z"/></svg>
                                {{ __('Download') }}
                            </a>
                            <button type="button" wire:click="openSend({{ $receipt->id }})"
                                    class="ms-1 inline-flex items-center gap-1 rounded-lg border border-chrome-200 px-2.5 py-1 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">
                                {{ __('Send') }}
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No receipts found.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @endif

    @if ($receipts !== null)
        <div class="mt-4">{{ $receipts->links('vendor.pagination.compact') }}</div>
    @endif

    {{-- The confirmation itself. Cash needs only the vouching; a bank method
         records the statement date it was found under, because "I saw it"
         without saying where is not something anyone can check later. --}}
    @if ($confirmingId !== null || $confirmingBatch !== null)
        @php
            // A lump of cash is vouched for like cash; only bank money asks for
            // the statement date it was found under.
            $isCashConfirm = $confirmingReceipt !== null ? $confirmingReceipt->isCash() : $confirmingBatchIsCash;
        @endphp
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             x-on:keydown.escape.window="$wire.closeConfirm()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeConfirm()">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Confirm payment') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">
                    {{ $isCashConfirm
                        ? __('You are vouching that this cash reached the company.')
                        : __('Confirm only after finding the amount on the company statement.') }}
                </p>

                @unless ($isCashConfirm)
                    <div class="mt-4">
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Statement date') }}</label>
                        <x-date-field wire:model="statementDate" class="o-input w-full" />
                        @error('statementDate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                @endunless

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeConfirm" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveConfirm" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Confirm payment') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Send: the address is shown rather than used silently. The one on file
         belongs to whoever placed the booking, which is often not whoever
         paid — so the office confirms it before it goes. --}}
    @if ($sendingId !== null)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             x-on:keydown.escape.window="$wire.closeSend()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeSend()">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Send receipt') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ __('The receipt goes out as a PDF attachment.') }}</p>

                <div class="mt-4">
                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Email') }}</label>
                    <input type="email" wire:model="sendEmail" class="o-input w-full" placeholder="name@example.com">
                    @error('sendEmail') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeSend" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="sendReceipt" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Send') }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
