<div class="mx-auto max-w-7xl p-4 sm:p-6">
    <x-page-header :title="__('Invoices')" :subtitle="__('Customer bills.')" icon="doc" accent="indigo">
        <x-slot:actions>
            @if ($canManage)
                <button type="button" onclick="document.getElementById('import-invoices').classList.toggle('hidden')" class="o-btn-ghost">{{ __('Import') }}</button>
            @endif
            <a href="{{ url('/app/limousine/invoice/new') }}" wire:navigate class="o-btn-primary">
                <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 5a1 1 0 0 1 1 1v3h3a1 1 0 1 1 0 2h-3v3a1 1 0 1 1-2 0v-3H6a1 1 0 1 1 0-2h3V6a1 1 0 0 1 1-1Z"/></svg>
                {{ __('New invoice') }}
            </a>
        </x-slot:actions>
    </x-page-header>

    @if ($customerCheckCount > 0)
        <a href="{{ url('/app/limousine/invoice/customer-check') }}" wire:navigate data-customer-check-banner
           class="mb-4 flex items-center justify-between gap-3 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200 hover:bg-amber-100">
            <span>{{ __(':count booking(s) have an invoice or receipts that may be under the wrong customer.', ['count' => $customerCheckCount]) }}</span>
            <span class="font-semibold">{{ __('Check them') }} →</span>
        </a>
    @endif

    {{-- Import invoices from a CSV (managers). Direct POST — Hostinger-safe.
         The expected columns are the same shape this screen's own export
         prints. Every row lands as settled history at the figures the old
         system recorded, with no trip behind it. --}}
    @if ($canManage)
        <div id="import-invoices" class="mb-4 {{ $errors->any() ? '' : 'hidden' }} rounded-2xl border border-dashed border-chrome-300 bg-white p-4">
            <h3 class="mb-1 text-sm font-semibold text-chrome-800">{{ __('Import invoices (CSV)') }}</h3>
            <p class="mb-3 text-xs text-chrome-500">{{ __('Columns: Reference, Customer, Issued, Total, Paid, Status. Other columns are ignored. The same customer, issue date and total seen before is skipped.') }}</p>
            <form method="POST" action="{{ url('/app/limousine/invoice/import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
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

    @php $tabs = ['all' => __('All'), 'unpaid' => __('Unpaid'), 'partial' => __('Partial'), 'paid' => __('Paid')]; @endphp
    <div class="mb-4 flex flex-wrap items-center gap-1 border-b border-chrome-200">
        @foreach ($tabs as $key => $label)
            @php $n = $key === 'all' ? $totalCount : (int) $counts->get($key, 0); @endphp
            <button wire:click="$set('tab', '{{ $key }}')"
                class="-mb-px flex items-center gap-1.5 border-b-2 px-4 py-2 text-sm font-medium {{ $tab === $key ? 'border-primary-600 text-primary-700' : 'border-transparent text-chrome-500 hover:text-chrome-800' }}">
                {{ $label }}
                <span class="rounded-full bg-chrome-100 px-1.5 text-[11px] text-chrome-500">{{ $n }}</span>
            </button>
        @endforeach
        {{-- The saved bulk invoices: several bills sent as one document. --}}
        <button wire:click="$set('tab', 'bulk')" data-bulk-tab
            class="-mb-px flex items-center gap-1.5 border-b-2 px-4 py-2 text-sm font-medium {{ $onBulkTab ? 'border-primary-600 text-primary-700' : 'border-transparent text-chrome-500 hover:text-chrome-800' }}">
            {{ __('Bulk invoices') }}
            <span class="rounded-full bg-chrome-100 px-1.5 text-[11px] text-chrome-500">{{ $bulkCount }}</span>
        </button>
    </div>

    @if ($notice !== '')
        <div class="mb-4 rounded-2xl bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800 ring-1 ring-emerald-200" data-bulk-notice>{{ $notice }}</div>
    @endif
    @error('bulk')
        <div class="mb-4 rounded-2xl bg-red-50 px-4 py-3 text-sm font-medium text-red-700 ring-1 ring-red-200" data-bulk-error>{{ $message }}</div>
    @enderror

    {{-- Search and a date window: how "this month's invoices for Dadabhai"
         is actually asked for. --}}
    <div class="mb-4 flex flex-wrap items-end gap-3">
        <div class="min-w-[240px] flex-1">
            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Search') }}</label>
            <input type="search" wire:model.live.debounce.300ms="search" class="o-input w-full text-sm"
                   placeholder="{{ __('Invoice, customer, booking or trip number…') }}">
        </div>
        @unless ($onBulkTab)
        <div>
            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Service from') }}</label>
            <x-date-field wire:model.live="from" class="o-input text-sm" />
        </div>
        <div>
            <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('Service to') }}</label>
            <x-date-field wire:model.live="to" class="o-input text-sm" />
        </div>
        @endunless
    </div>

    @if ($onBulkTab)
        @include('limousine::partials.bulk-invoices')
    @else

    @if ($shownBulk)
        <div class="mb-4 flex flex-wrap items-center gap-3 rounded-2xl bg-chrome-100 px-4 py-2.5 text-sm" data-bulk-filter>
            <span class="font-semibold text-chrome-800">{{ __('Showing the invoices in :reference', ['reference' => $shownBulk->reference]) }}</span>
            <button type="button" wire:click="clearBulkFilter" class="ms-auto text-xs font-semibold text-primary-700 hover:underline">{{ __('Show all invoices') }}</button>
        </div>
    @endif

    {{-- Searched a trip number: which invoice bills it, and why it may not
         be in the list below. --}}
    @foreach ($tripHints as $hint)
        <div class="mb-3 rounded-2xl px-4 py-2.5 text-sm ring-1 {{ collect($hint['invoices'])->contains('listed', true) ? 'bg-chrome-50 text-chrome-700 ring-chrome-200' : 'bg-amber-50 text-amber-800 ring-amber-200' }}" data-trip-hint>
            <span class="font-semibold">{{ __('Trip :trip', ['trip' => $hint['trip']]) }}</span>
            <span class="text-chrome-500">· {{ __('booking :ref', ['ref' => $hint['booking']]) }}</span>
            @if ($hint['cancelled'])
                · {{ __('this trip is cancelled.') }}
            @endif
            @if ($hint['invoices'] === [])
                · {{ __('has no invoice yet.') }}
                <a href="{{ url('/app/limousine/booking/' . $hint['booking_id']) }}" wire:navigate class="font-semibold underline">{{ __('Open the booking to create one') }}</a>
            @else
                @foreach ($hint['invoices'] as $inv)
                    · {{ __('billed on :invoice', ['invoice' => $inv['reference']]) }}
                    @if ($inv['bulk'] !== null)
                        <span class="font-semibold">({{ __('already in bulk invoice :ref, so it can\'t go in another one', ['ref' => $inv['bulk']]) }})</span>
                    @elseif (! $inv['listed'])
                        <span class="font-semibold">({{ __('not shown: it is outside the dates or tab you picked') }})</span>
                    @endif
                @endforeach
            @endif
        </div>
    @endforeach

    {{-- One document for a month of work, instead of forty downloads. The
         selection survives paging and re-filtering, so a quarter can be
         gathered a month at a time. --}}
    @include('limousine::partials.delete-records-modal')

    @if ($selectedCount > 0)
        <div class="mb-4 flex flex-wrap items-center gap-3 rounded-2xl bg-primary-400/15 px-4 py-3 text-sm ring-1 ring-primary-600/20">
            <span class="font-semibold text-chrome-800">
                {{ trans_choice(':count invoice selected|:count invoices selected', $selectedCount, ['count' => $selectedCount]) }}
                @if ($pickedCustomer) · {{ $pickedCustomer }} @endif
            </span>
            @if ($mixedCustomers)
                <span class="text-red-700">{{ __('Pick invoices for one customer — a combined invoice is addressed to one company.') }}</span>
            @elseif ($pickedBulked > 0)
                <span class="text-red-700">{{ __('Already in a bulk invoice: :count of the ticked invoices. An invoice can be in one bulk invoice only.', ['count' => $pickedBulked]) }}</span>
                <button type="button" wire:click="untickBulked" class="o-btn-ghost text-sm">{{ __('Untick them') }}</button>
            @elseif ($combinedUrl)
                {{-- Saved, so it can be followed and paid as one. --}}
                <button type="button" wire:click="createBulk" wire:loading.attr="disabled" data-make-bulk class="o-btn-primary text-sm">{{ __('Make bulk invoice') }}</button>
            @endif
            @if ($this->mayDeleteRecords())
                <button type="button" wire:click="openDelete" data-delete-selected class="ms-auto rounded-lg border border-red-200 px-3 py-1 text-xs font-semibold text-red-700 hover:bg-red-50">{{ __('Delete selected') }}</button>
            @endif
            <button type="button" wire:click="clearSelection" class="ms-auto text-xs text-chrome-500 hover:underline">{{ __('Clear selection') }}</button>
        </div>
    @endif

    @php
        $exportQuery = http_build_query([
            'tab' => $tab, 'from' => $from, 'to' => $to, 'q' => $search,
            'title' => __('Invoices'),
            // Ticked rows narrow every download to just those.
            'ids' => implode(',', $selected),
            // Narrowed to one bulk invoice: its sheet, not every invoice.
            'bulk' => $bulkFilter > 0 ? $bulkFilter : null,
        ]);
    @endphp
    <div class="mb-3 flex flex-wrap items-center gap-2">
        @include('partials.document-currency-picker')
        <a href="{{ url('/app/limousine/invoice/export/csv') }}?{{ $exportQuery }}{{ $this->currencyQuery('&') }}"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('CSV') }}</a>
        <a href="{{ url('/app/limousine/invoice/export/excel') }}?{{ $exportQuery }}{{ $this->currencyQuery('&') }}"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('Excel') }}</a>
        <a href="{{ url('/app/limousine/invoice/export/pdf') }}?{{ $exportQuery }}{{ $this->currencyQuery('&') }}"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('PDF') }}</a>
        <a href="{{ url('/app/limousine/invoice/export/print') }}?{{ $exportQuery }}{{ $this->currencyQuery('&') }}" target="_blank" rel="noopener"
           class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('Print') }}</a>
        @if ($selectedCount === 0)
            <span class="ms-1 text-xs text-chrome-400">{{ __('Tick rows to export only those.') }}</span>
        @endif
    </div>

    <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
        <table class="w-full min-w-[720px] divide-y divide-chrome-100 text-sm" id="limo-invoices-table">
            <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                <tr>
                    <th class="w-10 px-4 py-2" data-copy-skip>
                        <button type="button" wire:click="selectAll" title="{{ __('Select all') }}"
                                class="text-[11px] font-semibold text-primary-700 hover:underline">{{ __('All') }}</button>
                    </th>
                    <th class="px-4 py-2 text-start">{{ __('Reference') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Customer') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Issued') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Service date') }}</th>
                    <th class="px-4 py-2 text-end">{{ __('Total') }}</th>
                    <th class="px-4 py-2 text-end">{{ __('Paid') }}</th>
                    <th class="px-4 py-2 text-end">{{ __('Balance') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('Status') }}</th>
                    <th class="px-4 py-2 text-end">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-chrome-50">
                {{-- Emailed / Opened / Link pressed: one query for the page (x-email-seen). --}}
                @php $emailMarks = app(\App\Erp\Mail\EmailTracking::class)->marksFor($invoices); @endphp
                @forelse ($invoices as $invoice)
                    @php
                        $sb = ['unpaid' => 'bg-amber-100 text-amber-700', 'partial' => 'bg-sky-100 text-sky-700', 'paid' => 'bg-emerald-100 text-emerald-700'][$invoice->status] ?? 'bg-chrome-200 text-chrome-700';
                    @endphp
                    {{-- Not clickable. A bill is a document, not a workspace —
                         the three things anyone does with one are on the row. --}}
                    <tr wire:key="linv-{{ $invoice->id }}" class="hover:bg-chrome-50" data-row-selected="{{ in_array($invoice->id, $selected) ? 1 : 0 }}">
                        <td class="px-4 py-2" data-copy-skip>
                            <input type="checkbox" value="{{ $invoice->id }}" wire:model.live="selected"
                                   class="size-4 rounded border-chrome-300 text-primary-600 focus:ring-primary-500">
                        </td>
                        <td class="px-4 py-2 font-medium text-chrome-800">
                            {{ $invoice->reference }}
                            <x-email-seen :mark="$emailMarks[$invoice->id] ?? null" class="ms-1" />
                            @if ($invoice->bulkInvoice)
                                <span class="ms-1 rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700" title="{{ __('In bulk invoice :reference', ['reference' => $invoice->bulkInvoice->reference]) }}" data-in-bulk>{{ $invoice->bulkInvoice->reference }}</span>
                            @endif
                            @php
                                $tripRefs = $invoice->booking?->legs
                                    ->reject(fn ($l) => $l->status === \Modules\Limousine\Models\LimoLeg::STATUS_CANCELLED)
                                    ->pluck('reference')->filter()->values() ?? collect();
                            @endphp
                            @if ($tripRefs->isNotEmpty())
                                <div class="text-xs font-normal text-chrome-400" data-invoice-trips>{{ trans_choice('Trip :refs|Trips :refs', $tripRefs->count(), ['refs' => $tripRefs->implode(', ')]) }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-chrome-700">{{ $invoice->customer?->name ?? '—' }}</td>
                        <td class="px-4 py-2 text-chrome-600">{{ $invoice->issue_date?->isoFormat('DD-MMM-YYYY') ?? '—' }}</td>
                        <td class="px-4 py-2 text-chrome-600">{{ $invoice->service_date?->isoFormat('DD-MMM-YYYY') ?? '—' }}</td>
                        <td class="px-4 py-2 text-end font-medium text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($invoice->total) }}</td>
                        <td class="px-4 py-2 text-end text-emerald-700">{{ \App\Erp\Views\ValueFormat::money($invoice->amount_paid) }}</td>
                        <td class="px-4 py-2 text-end text-chrome-700">{{ \App\Erp\Views\ValueFormat::money($invoice->balance()) }}</td>
                        <td class="px-4 py-2"><span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase {{ $sb }}">{{ __(ucfirst($invoice->status)) }}</span></td>
                        <td class="whitespace-nowrap px-4 py-2 text-end">
                            {{-- The copy the customer is given. --}}
                            <a href="{{ url('/app/limousine/invoice/' . $invoice->id . '/download') . $this->currencyQuery() }}"
                               title="{{ __('Download invoice') }}" aria-label="{{ __('Download invoice') }}"
                               class="inline-flex items-center justify-center rounded-lg border border-chrome-200 p-1.5 text-chrome-600 transition hover:bg-chrome-50">
                                <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 3a.75.75 0 0 1 .75.75v6.44l1.72-1.72a.75.75 0 1 1 1.06 1.06l-3 3a.75.75 0 0 1-1.06 0l-3-3a.75.75 0 0 1 1.06-1.06l1.72 1.72V3.75A.75.75 0 0 1 10 3ZM3.75 14a.75.75 0 0 1 .75.75v.75h11v-.75a.75.75 0 0 1 1.5 0v1.5a.75.75 0 0 1-.75.75h-12.5a.75.75 0 0 1-.75-.75v-1.5A.75.75 0 0 1 3.75 14Z"/></svg>
                            </a>

                            {{-- Only on a bill raised from a quote and not yet
                                 dispatched: an invoice issued with a booking
                                 already has its trip. --}}
                            @if ($invoice->booking_id === null && $invoice->quotation_id !== null)
                                @php $tripsHere = ($tripsToMake ?? [])[(int) $invoice->quotation_id] ?? 0; @endphp
                                <button type="button" wire:click="createTrip({{ $invoice->id }})"
                                        @if ($tripsHere > 0) wire:confirm="{{ __('This quotation has a leg for more than one car. Each car gets its own trip, so :count trips will be made. Go on?', ['count' => $tripsHere]) }}" @endif
                                        title="{{ __('Create trip') }}" aria-label="{{ __('Create trip') }}"
                                        class="ms-1 inline-flex items-center justify-center rounded-lg border border-chrome-200 p-1.5 text-chrome-600 transition hover:bg-chrome-50">
                                    <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M4 5.75A1.75 1.75 0 0 1 5.75 4h4.5a1.75 1.75 0 0 1 1.66 1.2l.35 1.05h1.36c.6 0 1.15.31 1.47.81l1.2 1.9c.17.28.26.6.26.93v2.86c0 .69-.56 1.25-1.25 1.25h-.79a2.25 2.25 0 0 1-4.42 0H8.16a2.25 2.25 0 0 1-4.42 0h-.49C2.56 14 2 13.44 2 12.75v-3.5C2 8.56 2.56 8 3.25 8H4V5.75ZM5.95 13.5a.95.95 0 1 0 1.9 0 .95.95 0 0 0-1.9 0Zm7.15-.95a.95.95 0 1 0 0 1.9.95.95 0 0 0 0-1.9Z"/></svg>
                                </button>
                            @endif

                            @if ($invoice->balance() > 0)
                                <button type="button" wire:click="openCollect({{ $invoice->id }})"
                                        title="{{ __('Receive payment') }}" aria-label="{{ __('Receive payment') }}"
                                        class="ms-1 inline-flex items-center justify-center rounded-lg border border-chrome-200 p-1.5 text-chrome-600 transition hover:bg-chrome-50">
                                    <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M1 5.75C1 4.784 1.784 4 2.75 4h14.5c.966 0 1.75.784 1.75 1.75v8.5A1.75 1.75 0 0 1 17.25 16H2.75A1.75 1.75 0 0 1 1 14.25v-8.5ZM10 7a3 3 0 1 0 0 6 3 3 0 0 0 0-6ZM4.5 8.5a1 1 0 1 1-2 0 1 1 0 0 1 2 0Zm13 3a1 1 0 1 1-2 0 1 1 0 0 1 2 0Z"/></svg>
                                </button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No invoices found.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $invoices->links('vendor.pagination.compact') }}</div>

    @endif

    {{-- Receive payment. Goes through the same service the bookings queue
         uses, so both doors write one receipt and one truth. --}}
    @if ($collecting)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             x-on:keydown.escape.window="$wire.closeCollect()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeCollect()">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Receive payment') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">
                    {{ $collecting->reference }}@if ($collecting->customer) · <span class="font-medium text-chrome-700" data-collect-customer>{{ $collecting->customer->name }}</span>@endif · {{ __('Balance') }}:
                    <span class="font-semibold">{{ \App\Erp\Views\ValueFormat::money($collectBalance) }}</span>
                </p>

                <div class="mt-4 space-y-4">
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }}</label>
                        <input type="number" step="0.001" min="0" wire:model="collectAmount" class="o-input w-full">
                        @error('collectAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div data-collect-date>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Date received') }}</label>
                        <x-date-field wire:model="collectDate" class="o-input w-full" :max="now()->toDateString()" />
                        <p class="mt-1 text-xs text-chrome-500">{{ __('The day the money was received.') }}</p>
                        @error('collectDate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Method') }}</label>
                        <select wire:model="collectMethod" class="o-input w-full">
                            <option value="cash">{{ __('Cash') }}</option>
                            <option value="card">{{ __('Card') }}</option>
                            <option value="benefit">{{ __('Benefit') }}</option>
                            <option value="transfer">{{ __('Bank transfer') }}</option>
                            <option value="online">{{ __('Online (Tap)') }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Note') }}</label>
                        <input type="text" wire:model="collectNote" class="o-input w-full">
                    </div>
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeCollect" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveCollect" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Receive payment') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- One payment for a whole bulk invoice, shared over its invoices. --}}
    @if ($payingBulk)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             x-on:keydown.escape.window="$wire.closeBulkPay()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeBulkPay()" data-bulk-pay>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Receive payment') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">
                    {{ $payingBulk->reference }} · {{ $payingBulk->customer?->name }} · {{ __('Balance') }}:
                    <span class="font-semibold">{{ \App\Erp\Views\ValueFormat::money($payingBulkBalance) }}</span>
                </p>
                <p class="mt-2 rounded-lg bg-chrome-50 px-3 py-2 text-xs text-chrome-600">{{ __('The money is shared over the invoices in it, the oldest first. Each invoice gets its own receipt.') }}</p>

                <div class="mt-4 space-y-4">
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }}</label>
                        <input type="number" step="0.001" min="0" wire:model="collectAmount" class="o-input w-full">
                        @error('collectAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div data-collect-date>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Date received') }}</label>
                        <x-date-field wire:model="collectDate" class="o-input w-full" :max="now()->toDateString()" />
                        <p class="mt-1 text-xs text-chrome-500">{{ __('The day the money was received.') }}</p>
                        @error('collectDate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Method') }}</label>
                        <select wire:model="collectMethod" class="o-input w-full">
                            <option value="cash">{{ __('Cash') }}</option>
                            <option value="card">{{ __('Card') }}</option>
                            <option value="benefit">{{ __('Benefit') }}</option>
                            <option value="transfer">{{ __('Bank transfer') }}</option>
                            <option value="online">{{ __('Online (Tap)') }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Note') }}</label>
                        <input type="text" wire:model="collectNote" class="o-input w-full">
                    </div>
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeBulkPay" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveBulkPay" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Receive payment') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Put more of the customer's invoices in a bulk invoice. --}}
    @if ($addingBulk)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             x-on:keydown.escape.window="$wire.closeBulkAdd()">
            <div class="w-full max-w-lg rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeBulkAdd()" data-bulk-add>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Add invoices') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ $addingBulk->reference }} · {{ $addingBulk->customer?->name }}</p>
                <p class="mt-2 rounded-lg bg-chrome-50 px-3 py-2 text-xs text-chrome-600">{{ __('These are this customer\'s invoices that are not in any bulk invoice. Tick the ones to add to this bulk invoice.') }}</p>

                <input type="search" wire:model.live.debounce.400ms="addSearch" placeholder="{{ __('Invoice or trip number...') }}" class="o-input mt-4 w-full text-sm" data-bulk-add-search>

                <div class="mt-2 max-h-[40vh] divide-y divide-chrome-100 overflow-y-auto rounded-lg border border-chrome-200">
                    @forelse ($addable as $free)
                        <label wire:key="lbulk-add-{{ $free->id }}" class="flex cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-chrome-50" data-bulk-add-row>
                            <input type="checkbox" wire:model="addPicked" value="{{ $free->id }}" class="rounded border-chrome-300 text-primary-600">
                            <span class="font-medium text-chrome-800">{{ $free->reference }}</span>
                            <span class="text-xs text-chrome-500">{{ ($free->service_date ?? $free->issue_date)?->isoFormat('DD-MMM-YYYY') }}</span>
                            <span class="ms-auto text-end text-xs text-chrome-600" dir="ltr">
                                {{ \App\Erp\Views\ValueFormat::money((float) $free->total) }}
                                @if ((float) $free->amount_paid > 0.0005)
                                    <span class="block text-emerald-700">{{ __('Paid') }} {{ \App\Erp\Views\ValueFormat::money((float) $free->amount_paid) }}</span>
                                @endif
                            </span>
                        </label>
                    @empty
                        <p class="px-3 py-6 text-center text-xs text-chrome-400" data-bulk-add-empty>{{ __('This customer has no other invoices to add.') }}</p>
                    @endforelse
                </div>
                @if ($addable->count() >= 100)
                    <p class="mt-1 text-xs text-chrome-500">{{ __('Showing the newest 100. Search to find an older one.') }}</p>
                @endif
                @error('addPicked') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
                <p class="mt-2 text-xs text-chrome-500">{{ __('If a payment link was already sent for this bulk invoice, press Create payment link again afterwards so it asks for the new amount.') }}</p>

                <div class="mt-5 flex justify-between gap-2">
                    <button type="button" wire:click="closeBulkAdd" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveBulkAdd" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-bulk-add-save>{{ __('Add to bulk invoice') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Take some invoices out of a bulk invoice. --}}
    @if ($removingBulk)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             x-on:keydown.escape.window="$wire.closeBulkRemove()">
            <div class="w-full max-w-lg rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeBulkRemove()" data-bulk-remove>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Remove invoices') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ $removingBulk->reference }} · {{ $removingBulk->customer?->name }}</p>
                <p class="mt-2 rounded-lg bg-chrome-50 px-3 py-2 text-xs text-chrome-600">{{ __('Tick the invoices to take out of this bulk invoice. They are not deleted: they stay in the Invoices list with any money already received, and can go in another bulk invoice.') }}</p>

                <div class="mt-4 max-h-[45vh] divide-y divide-chrome-100 overflow-y-auto rounded-lg border border-chrome-200">
                    @foreach ($removingBulk->invoices as $inside)
                        <label wire:key="lbulk-rm-{{ $inside->id }}" class="flex cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-chrome-50" data-bulk-remove-row>
                            <input type="checkbox" wire:model="removePicked" value="{{ $inside->id }}" class="rounded border-chrome-300 text-primary-600">
                            <span class="font-medium text-chrome-800">{{ $inside->reference }}</span>
                            <span class="text-xs text-chrome-500">{{ ($inside->service_date ?? $inside->issue_date)?->isoFormat('DD-MMM-YYYY') }}</span>
                            <span class="ms-auto text-end text-xs text-chrome-600" dir="ltr">
                                {{ \App\Erp\Views\ValueFormat::money((float) $inside->total) }}
                                @if ((float) $inside->amount_paid > 0.0005)
                                    <span class="block text-emerald-700">{{ __('Paid') }} {{ \App\Erp\Views\ValueFormat::money((float) $inside->amount_paid) }}</span>
                                @endif
                            </span>
                        </label>
                    @endforeach
                </div>
                @error('removePicked') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
                <p class="mt-2 text-xs text-chrome-500">{{ __('If a payment link was already sent for this bulk invoice, press Create payment link again afterwards so it asks for the new amount.') }}</p>

                <div class="mt-5 flex justify-between gap-2">
                    <button type="button" wire:click="closeBulkRemove" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveBulkRemove" wire:loading.attr="disabled" class="rounded-lg bg-red-600 px-3 py-2 text-sm font-semibold text-white transition hover:bg-red-700 disabled:opacity-50" data-bulk-remove-save>{{ __('Remove from bulk invoice') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- The payment link for a whole bulk invoice, ready to copy. --}}
    @if ($bulkLinkUrl !== '')
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             x-on:keydown.escape.window="$wire.closeBulkLink()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeBulkLink()" data-bulk-link>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Payment link') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">
                    {{ $bulkLinkRef }} · {{ __('Amount') }}:
                    <span class="font-semibold" dir="ltr">{{ \App\Erp\Views\ValueFormat::money($bulkLinkAmount) }}</span>
                </p>
                <p class="mt-2 rounded-lg bg-chrome-50 px-3 py-2 text-xs text-chrome-600">{{ __('The customer pays everything left on this bulk invoice with this one link. When it is paid, each invoice gets its receipt by itself.') }}</p>

                <div x-data="{ copied: false }" class="mt-4 flex items-center gap-2">
                    <input type="text" value="{{ $bulkLinkUrl }}" readonly onclick="this.select()" class="o-input w-full text-xs" dir="ltr" data-bulk-link-url>
                    <button type="button"
                            x-on:click="navigator.clipboard.writeText(@js($bulkLinkUrl)); copied = true; setTimeout(() => copied = false, 1500)"
                            class="o-btn-primary shrink-0 text-sm">
                        <span x-show="!copied">{{ __('Copy') }}</span>
                        <span x-show="copied" x-cloak>{{ __('Copied') }}</span>
                    </button>
                </div>

                <div class="mt-5 flex justify-end">
                    <button type="button" wire:click="closeBulkLink" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
