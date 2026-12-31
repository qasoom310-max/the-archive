<div class="mx-auto max-w-7xl p-4 sm:p-6">
    <x-form-breadcrumb :parent="__('Customers')" :parent-url="url('/app/limousine/customer')" :current="$customer->name" />

    {{-- Who they are, and how to reach them. A corporate account books on
         behalf of its own guests, so the contact person matters as much as the
         company name. --}}
    <div class="mb-5 flex flex-wrap items-start justify-between gap-4 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06]">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-lg font-semibold text-chrome-900">{{ $customer->flag }} {{ $customer->name }}</h1>
                <span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide {{ $customer->isCompany() ? 'bg-indigo-100 text-indigo-700' : 'bg-chrome-200 text-chrome-700' }}">
                    {{ $customer->isCompany() ? __('Company') : __('Individual') }}
                </span>
                @if (! $customer->active)
                    <span class="rounded bg-chrome-200 px-2 py-0.5 text-[11px] font-semibold uppercase text-chrome-600">{{ __('Inactive') }}</span>
                @endif
                {{-- The account in one word, read the same way as the statement. --}}
                @php
                    $statusTone = [
                        \Modules\Limousine\Services\LimoStatement::STATUS_PAID => 'bg-emerald-100 text-emerald-700',
                        \Modules\Limousine\Services\LimoStatement::STATUS_CREDIT => 'bg-sky-100 text-sky-700',
                        \Modules\Limousine\Services\LimoStatement::STATUS_OVERDUE => 'bg-red-100 text-red-700',
                        \Modules\Limousine\Services\LimoStatement::STATUS_PARTIAL => 'bg-amber-100 text-amber-700',
                    ][$status] ?? 'bg-red-100 text-red-700';
                @endphp
                <span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide {{ $statusTone }}" data-account-status="{{ $status }}">{{ $statusLabel }}</span>
                @if ($needsReconciliation)
                    <span class="rounded bg-amber-100 px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-amber-800" data-needs-reconciliation>{{ __('Needs reconciliation') }}</span>
                @endif
            </div>
            <dl class="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-sm text-chrome-600">
                @if ($customer->phone)<div>{{ $customer->phone }}</div>@endif
                @if ($customer->email)<div>{{ $customer->email }}</div>@endif
                @if ($customer->contact_person)<div>{{ __('Contact') }}: {{ $customer->contact_person }}@if ($customer->contact_phone) · {{ $customer->contact_phone }}@endif</div>@endif
                @if ($customer->cr_number)<div>{{ __('CR') }}: {{ $customer->cr_number }}</div>@endif
            </dl>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ url('/app/limousine/customer/' . $customer->id) }}" wire:navigate class="o-btn-ghost text-sm">{{ __('Edit details') }}</a>
            <a href="{{ url('/app/limousine/booking/new') }}" wire:navigate class="o-btn-ghost text-sm">{{ __('New booking') }}</a>
            {{-- A company settles its account, not a trip — one figure across
                 everything it owes, oldest bill first. Offered even when
                 nothing is owed: money paid in advance is kept as credit. --}}
            @if ($canWrite)
                <button type="button" wire:click="openPay" class="o-btn-primary text-sm">{{ __('Receive payment') }}</button>
            @endif
        </div>
    </div>

    {{-- The account in four figures. Money comes from the invoices, which is
         what the customer owes under — adding up trip fares would re-price
         history every time a job was edited. --}}
    <div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        @php
            $cards = [
                ['label' => __('Trips'), 'value' => $tripCount, 'money' => false, 'tone' => 'text-chrome-800'],
                ['label' => __('Billed'), 'value' => $billed, 'money' => true, 'tone' => 'text-chrome-800'],
                ['label' => __('Received'), 'value' => $received, 'money' => true, 'tone' => 'text-emerald-700'],
                ['label' => __('Outstanding'), 'value' => $outstanding, 'money' => true, 'tone' => $outstanding > 0 ? 'text-red-600' : 'text-emerald-700'],
                // Money held FOR the customer, kept apart from what they owe.
                ['label' => __('Customer credit'), 'value' => $customerCredit, 'money' => true, 'tone' => $customerCredit > 0 ? 'text-sky-700' : 'text-chrome-400'],
            ];
        @endphp
        @foreach ($cards as $c)
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
                <div class="text-sm font-medium text-chrome-600">{{ $c['label'] }}</div>
                <div class="mt-2 text-2xl font-bold {{ $c['tone'] }}">
                    {{ $c['money'] ? \App\Erp\Views\ValueFormat::money($c['value']) : $c['value'] }}
                </div>
                @if ($c['label'] === __('Outstanding') && $overdue > 0)
                    <div class="mt-1 text-xs font-medium text-red-600" data-outstanding-overdue>
                        {{ __('Overdue: :amount', ['amount' => \App\Erp\Views\ValueFormat::money($overdue)]) }}
                    </div>
                @endif
                @if ($c['label'] === __('Customer credit') && $customerCredit > 0)
                    <div class="mt-1 text-xs text-chrome-500">{{ __('Can be applied to their next invoices.') }}</div>
                @endif
                @if ($c['label'] === __('Outstanding') && $paidElsewhere > 0)
                    {{-- A bill can still show a balance for a trip that is already
                         paid (bills brought over from the old system). It is not
                         owed, so it is left out and said here. --}}
                    <div class="mt-1 text-xs text-chrome-500" data-outstanding-paid-elsewhere>
                        {{ __('Not counted: :amount on bills whose trips are already paid.', ['amount' => \App\Erp\Views\ValueFormat::money($paidElsewhere)]) }}
                    </div>
                @endif
                @if ($c['label'] === __('Outstanding') && $uninvoicedOwed > 0)
                    <div class="mt-1 text-xs text-chrome-500" data-outstanding-uninvoiced>
                        {{ __('Includes :amount on :count trips not invoiced yet.', ['amount' => \App\Erp\Views\ValueFormat::money($uninvoicedOwed), 'count' => $uninvoiced->sum(fn ($b) => $b->legs->where('status', '!=', 'cancelled')->count())]) }}
                    </div>
                @endif
            </div>
        @endforeach
    </div>

    {{-- What the customer's accounts department asks for. The range is the
         statement's period, not a filter on this page — a list of unpaid bills
         cannot show that something WAS paid, which is what they reconcile. --}}
    <div class="mb-6 flex flex-wrap items-end gap-3 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06]">
        <div>
            <h2 class="mb-2 text-sm font-semibold text-chrome-800">{{ __('Statement of account') }}</h2>
            <p class="text-xs text-chrome-500">{{ __('Every charge and every payment, with receipt numbers.') }}</p>
        </div>
        <div class="ms-auto flex flex-wrap items-end gap-3">
            <div>
                <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('From') }}</label>
                <x-date-field wire:model.live="from" class="o-input text-sm" />
            </div>
            <div>
                <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('To') }}</label>
                <x-date-field wire:model.live="to" class="o-input text-sm" />
            </div>
            <a href="{{ $statementUrl }}" class="o-btn-ghost text-sm">{{ __('Download statement') }}</a>
            <a href="{{ $statementExcelUrl }}" class="o-btn-ghost text-sm" data-statement-excel>{{ __('Excel') }}</a>
            {{-- Deciding the customer owes MORE than we quoted is a management
                 call, so it is an admin's button. --}}
            @if ($canCharge)
                <button type="button" wire:click="openFee" class="o-btn-ghost text-sm">{{ __('Add late fee') }}</button>
            @endif
        </div>
    </div>

    {{-- Asked for but not yet priced into a bill. The half of an account a
         list of trips cannot show. --}}
    @if ($openQuotes->isNotEmpty())
        <div class="mb-6 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
            <div class="flex items-center justify-between border-b border-chrome-100 px-4 py-3">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Open quotations') }}</h2>
                <a href="{{ url('/app/limousine/quotation') }}" wire:navigate class="text-xs text-primary-700 hover:underline">{{ __('All quotations') }}</a>
            </div>
            <table class="w-full min-w-[560px] divide-y divide-chrome-100 text-sm">
                <tbody class="divide-y divide-chrome-50">
                    @foreach ($openQuotes as $q)
                        <tr wire:key="csq-{{ $q->id }}" class="hover:bg-chrome-50">
                            <td class="px-4 py-2 font-medium text-chrome-800">{{ $q->reference }}</td>
                            <td class="px-4 py-2 text-chrome-600">{{ $q->quote_date?->isoFormat('DD-MMM-YYYY') ?? '—' }}</td>
                            <td class="px-4 py-2 text-chrome-600">{{ __(ucfirst($q->status)) }}</td>
                            <td class="px-4 py-2 text-end font-medium text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($q->fare) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- Trips that owe money and were never invoiced (old trips imported as
         unpaid). Counted in Outstanding; raising the invoice puts them on the
         statement and under Receive payment like any other bill. --}}
    @if ($uninvoiced->isNotEmpty())
        <div class="mb-6 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-amber-300" data-uninvoiced-trips>
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-chrome-100 px-4 py-3">
                <div>
                    <h2 class="text-sm font-semibold text-chrome-800">{{ __('Trips not invoiced yet') }}</h2>
                    <p class="text-xs text-chrome-500">{{ __('Owed, but no invoice was ever raised, so they are not on the statement and Receive payment cannot reach them.') }}</p>
                </div>
                @if ($canInvoice && $uninvoiced->count() > 1)
                    <button type="button" wire:click="invoiceTrips" wire:loading.attr="disabled"
                            wire:confirm="{{ __('Raise an invoice for each of these bookings?') }}"
                            class="o-btn-primary text-sm" data-invoice-all>{{ __('Raise all invoices') }}</button>
                @endif
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[560px] divide-y divide-chrome-100 text-sm">
                    <tbody class="divide-y divide-chrome-50">
                        @foreach ($uninvoiced as $booking)
                            @php
                                $live = $booking->legs->where('status', '!=', 'cancelled');
                                $first = $live->first();
                                $blocked = \Modules\Limousine\Support\UninvoicedBookings::hasMoneyWithoutReceipts($booking);
                            @endphp
                            <tr wire:key="csu-{{ $booking->id }}" class="hover:bg-chrome-50">
                                <td class="px-4 py-2">
                                    <a href="{{ url('/app/limousine/booking/' . $booking->id) }}" wire:navigate class="font-medium text-primary-700 hover:underline">{{ $live->pluck('reference')->filter()->implode(', ') ?: $booking->reference }}</a>
                                    <div class="text-xs text-chrome-500">{{ $booking->reference }}</div>
                                </td>
                                <td class="px-4 py-2 text-chrome-600">{{ $first?->start_at?->isoFormat('DD-MMM-YYYY') ?? '—' }}</td>
                                <td class="px-4 py-2 text-end text-chrome-600">{{ \App\Erp\Views\ValueFormat::money($booking->netAmount()) }}</td>
                                <td class="px-4 py-2 text-end font-semibold text-red-600">{{ \App\Erp\Views\ValueFormat::money($booking->amountOwed()) }}</td>
                                <td class="px-4 py-2 text-end">
                                    @if ($canInvoice && ! $blocked)
                                        <button type="button" wire:click="invoiceTrips({{ $booking->id }})" wire:loading.attr="disabled"
                                                class="o-btn-ghost text-xs" data-invoice-booking="{{ $booking->id }}">{{ __('Raise invoice') }}</button>
                                    @elseif ($canInvoice)
                                        <a href="{{ url('/app/limousine/booking/' . $booking->id) }}" wire:navigate class="text-xs text-chrome-500 hover:underline">{{ __('Part paid without a receipt: invoice it from the booking') }}</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- Bills still owed against. Pressing one hands over the document, the
         same as everywhere else. --}}
    @if (count($openInvoices) > 0)
        <div class="mb-6 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
            <div class="flex items-center justify-between border-b border-chrome-100 px-4 py-3">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Unsettled invoices') }}</h2>
                <a href="{{ url('/app/limousine/invoice') }}" wire:navigate class="text-xs text-primary-700 hover:underline">{{ __('All invoices') }}</a>
            </div>
            <div class="overflow-x-auto">
            <table class="w-full min-w-[640px] divide-y divide-chrome-100 text-sm">
                <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                    <tr>
                        <th class="px-4 py-2 text-start">{{ __('Invoice no.') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Invoice date') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Due date') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Total') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Still owed') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-chrome-50">
                    @foreach ($openInvoices as $row)
                        <tr wire:key="csi-{{ $row['invoice']->id }}" class="hover:bg-chrome-50">
                            <td class="px-4 py-2">
                                <a href="{{ url('/app/limousine/invoice/' . $row['invoice']->id . '/download') }}" class="font-medium text-primary-700 hover:underline">{{ $row['reference'] }}</a>
                                @if ($row['booking'] !== '')<div class="text-xs text-chrome-400">{{ $row['booking'] }}</div>@endif
                            </td>
                            <td class="px-4 py-2 text-chrome-600">{{ $row['issued']?->isoFormat('DD-MMM-YYYY') ?? '—' }}</td>
                            <td class="px-4 py-2 text-chrome-600">
                                {{ $row['due']?->isoFormat('DD-MMM-YYYY') ?? '—' }}
                                @if ($row['overdue'])
                                    <span class="ms-1 rounded bg-red-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-red-700" data-invoice-overdue>{{ __('Overdue :days days', ['days' => $row['days']]) }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-end text-chrome-600">{{ \App\Erp\Views\ValueFormat::money($row['total']) }}</td>
                            <td class="px-4 py-2 text-end font-semibold text-red-600">{{ \App\Erp\Views\ValueFormat::money($row['owed']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        </div>
    @endif

    {{-- Payments that answer no invoice. Until they are matched the account
         cannot read settled, whatever its balance says. --}}
    @if ($loose->isNotEmpty() || count($overpaid) > 0)
        <div class="mb-6 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-sky-300" data-loose-payments>
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-chrome-100 px-4 py-3">
                <div>
                    <h2 class="text-sm font-semibold text-chrome-800">{{ __('Payments not matched to an invoice') }}</h2>
                    <p class="text-xs text-chrome-500">{{ __('Money on account is the customer\'s credit. Apply it to an invoice to settle that invoice.') }}</p>
                </div>
                @if ($canWrite && $loose->contains('canMatch', true))
                    <button type="button" wire:click="matchAll" wire:loading.attr="disabled"
                            wire:confirm="{{ __('Match these payments to the oldest open invoices?') }}"
                            class="o-btn-primary text-sm" data-match-all>{{ __('Match automatically') }}</button>
                @endif
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[640px] divide-y divide-chrome-100 text-sm">
                    <tbody class="divide-y divide-chrome-50">
                        @foreach ($loose as $row)
                            <tr wire:key="csr-{{ $row['receipt']->id }}" class="hover:bg-chrome-50">
                                <td class="px-4 py-2">
                                    <div class="font-medium text-chrome-800">{{ $row['receipt']->reference }}</div>
                                    <div class="text-xs text-chrome-400">
                                        {{ $row['onAccount'] ? __('Money on account') : __('Paid on :trip, no invoice linked', ['trip' => (string) ($row['receipt']->booking->reference ?? '')]) }}
                                    </div>
                                </td>
                                <td class="px-4 py-2 text-chrome-600">{{ $row['receipt']->date?->isoFormat('DD-MMM-YYYY') ?? '—' }}</td>
                                <td class="px-4 py-2 text-chrome-600">{{ \App\Erp\Views\ValueFormat::paymentMethod($row['receipt']->method) }}</td>
                                <td class="px-4 py-2 text-end font-semibold text-sky-700">{{ \App\Erp\Views\ValueFormat::money((float) $row['receipt']->amount) }}</td>
                                <td class="px-4 py-2 text-end">
                                    @if ($canWrite && $row['canMatch'])
                                        <button type="button" wire:click="openMatch({{ $row['receipt']->id }})" class="o-btn-ghost text-xs" data-match-receipt="{{ $row['receipt']->id }}">{{ __('Apply to invoice') }}</button>
                                    @else
                                        <span class="text-xs text-chrome-400">{{ __('No open invoice to apply it to') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        @foreach ($overpaid as $row)
                            <tr wire:key="cso-{{ $row['invoice']->id }}">
                                <td class="px-4 py-2 font-medium text-chrome-800">{{ $row['reference'] }}</td>
                                <td class="px-4 py-2 text-chrome-600" colspan="2">{{ __('Invoice paid more than it charges') }}</td>
                                <td class="px-4 py-2 text-end font-semibold text-sky-700">{{ \App\Erp\Views\ValueFormat::money($row['excess']) }}</td>
                                <td></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- Their trips, newest first — the same unit the queue dispatches, so
         this page and that one agree about what a job is. --}}
    <div class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]">
        <div class="flex items-center justify-between border-b border-chrome-100 px-4 py-3">
            <h2 class="text-sm font-semibold text-chrome-800">{{ __('Recent trips') }}</h2>
            @if ($tripCount > $shown)
                {{-- The queue already searches by customer name, so "all of
                     them" is that list filtered rather than a second one. --}}
                <a href="{{ url('/app/limousine/booking?tab=all&search=' . urlencode($customer->name)) }}" wire:navigate class="text-xs text-primary-700 hover:underline">
                    {{ __('All :count trips', ['count' => $tripCount]) }}
                </a>
            @endif
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[720px] divide-y divide-chrome-100 text-sm">
                <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                    <tr>
                        <th class="px-4 py-2 text-start">{{ __('Reference') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Pick-up') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Route') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('Status') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('Amount') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-chrome-50">
                    @forelse ($legs as $leg)
                        @php
                            $lb = [
                                'queue' => 'bg-amber-100 text-amber-700',
                                'confirmed' => 'bg-sky-100 text-sky-700',
                                'active' => 'bg-indigo-100 text-indigo-700',
                                'completed' => 'bg-emerald-100 text-emerald-700',
                                'cancelled' => 'bg-red-100 text-red-700',
                            ][$leg->status] ?? 'bg-chrome-200 text-chrome-700';
                        @endphp
                        <tr wire:key="csl-{{ $leg->id }}" class="cursor-pointer hover:bg-chrome-50"
                            onclick="window.location='{{ url('/app/limousine/booking/' . $leg->legable_id) }}'">
                            <td class="px-4 py-2">
                                <div class="font-medium text-chrome-800">{{ $leg->reference ?: '—' }}</div>
                                <div class="text-xs text-chrome-400">{{ $leg->legable?->reference }}</div>
                            </td>
                            <td class="px-4 py-2 text-chrome-600">{{ $leg->start_at?->isoFormat('DD-MMM-YY HH:mm') ?? '—' }}</td>
                            <td class="px-4 py-2 text-chrome-700">
                                @if (\Modules\Limousine\Support\TripDetailsLock::hides($leg))
                                    {{-- Held back until a car and a driver are on it. --}}
                                    {{ \Modules\Limousine\Support\TripDetailsLock::placeholder() }}
                                @else
                                    {{ trim(($leg->from_location ?? '') . ' → ' . ($leg->to_location ?? ''), ' →') ?: '—' }}
                                @endif
                            </td>
                            <td class="px-4 py-2"><span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase {{ $lb }}">{{ __(ucfirst($leg->status)) }}</span></td>
                            <td class="px-4 py-2 text-end font-medium text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($leg->net_amount) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No trips yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Pay on account. The allocation is shown before it happens: a payment
         that spreads itself silently is one nobody can check afterwards. --}}
    @if ($paying)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             x-on:keydown.escape.window="$wire.closePay()">
            <div class="w-full max-w-lg rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closePay()">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Receive payment') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">
                    {{ $payManual ? __('Type how much goes on each invoice.') : __('Applied to the oldest unpaid invoice first.') }}
                    {{ __('Anything more than the invoices take is kept as customer credit.') }}
                </p>
                @if (count($payRows) > 1)
                    <label class="mt-2 inline-flex items-center gap-2 text-sm text-chrome-700">
                        <input type="checkbox" wire:model.live="payManual" class="rounded border-chrome-300" data-pay-manual>
                        {{ __('Choose the invoices myself') }}
                    </label>
                @endif

                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }}</label>
                        <input type="number" step="0.001" min="0" wire:model.live.debounce.400ms="payAmount" class="o-input w-full">
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Method') }}</label>
                        <select wire:model="payMethod" class="o-input w-full">
                            <option value="cash">{{ __('Cash') }}</option>
                            <option value="card">{{ __('Card') }}</option>
                            <option value="benefit">{{ __('Benefit') }}</option>
                            <option value="transfer">{{ __('Bank transfer') }}</option>
                            <option value="online">{{ __('Online (Tap)') }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Note') }}</label>
                        <input type="text" wire:model="payNote" class="o-input w-full">
                    </div>
                </div>
                @error('payAmount') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
                @error('payAlloc') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror

                @if ($payManual)
                    <div class="mt-4 rounded-xl ring-1 ring-chrome-900/[0.06]">
                        <ul class="max-h-64 divide-y divide-chrome-100 overflow-y-auto text-sm">
                            @foreach ($payRows as $row)
                                <li wire:key="cspm-{{ $row['invoice']->id }}" class="flex items-center justify-between gap-3 px-3 py-2">
                                    <span class="font-medium text-chrome-800">{{ $row['invoice']->reference }}</span>
                                    <span class="text-xs text-chrome-500">{{ __('Still owed') }} {{ \App\Erp\Views\ValueFormat::money($row['amount']) }}</span>
                                    <input type="number" step="0.001" min="0" max="{{ $row['amount'] }}" wire:model.live.debounce.400ms="payAlloc.{{ $row['invoice']->id }}" class="o-input w-28 text-end text-sm" placeholder="0">
                                </li>
                            @endforeach
                        </ul>
                    </div>
                    @php $typed = round(array_sum(array_map(fn ($v) => (float) $v, $payAlloc)), 3); $left = round((float) $payAmount - $typed, 3); @endphp
                    @if ($left > 0.0005)
                        <p class="mt-2 text-xs text-sky-700" data-pay-credit>{{ __(':amount will be kept as customer credit.', ['amount' => \App\Erp\Views\ValueFormat::money($left)]) }}</p>
                    @endif
                @else
                @php $planned = round(array_sum(array_column($payPlan, 'amount')), 3); $left = round((float) $payAmount - $planned, 3); @endphp

                {{-- Exactly which bills this clears, and which it only dents. --}}
                <div class="mt-4 rounded-xl ring-1 ring-chrome-900/[0.06]">
                    <div class="border-b border-chrome-100 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-chrome-500">
                        {{ __('This payment settles') }}
                    </div>
                    @if (count($payPlan) === 0)
                        <p class="px-3 py-4 text-sm text-chrome-400">{{ __('Enter an amount to see how it is applied.') }}</p>
                    @else
                        <ul class="max-h-56 divide-y divide-chrome-100 overflow-y-auto text-sm">
                            @foreach ($payPlan as $slice)
                                <li wire:key="cspp-{{ $slice['invoice']->id }}" class="flex items-center justify-between gap-3 px-3 py-2">
                                    <span class="font-medium text-chrome-800">{{ $slice['invoice']->reference }}</span>
                                    <span class="text-xs text-chrome-500">{{ $slice['invoice']->issue_date?->isoFormat('DD-MMM-YYYY') }}</span>
                                    <span class="text-xs {{ $slice['settles'] ? 'text-emerald-700' : 'text-amber-700' }}">
                                        {{ $slice['settles'] ? __('Settled in full') : __('Part payment') }}
                                    </span>
                                    <span class="font-semibold text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($slice['amount']) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                @if ($left > 0.0005 && (float) $payAmount > 0)
                    <p class="mt-2 text-xs text-sky-700" data-pay-credit>{{ __(':amount will be kept as customer credit.', ['amount' => \App\Erp\Views\ValueFormat::money($left)]) }}</p>
                @endif
                @endif

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closePay" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="savePay" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Receive payment') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Apply a payment that answers no invoice to one that is still owed. --}}
    @if ($matching !== null)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             x-on:keydown.escape.window="$wire.closeMatch()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeMatch()">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Apply to invoice') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">
                    {{ __(':receipt of :amount. A payment can only be matched once.', ['receipt' => (string) $matching->reference, 'amount' => \App\Erp\Views\ValueFormat::money((float) $matching->amount)]) }}
                </p>

                <div class="mt-4 space-y-4">
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Invoice') }}</label>
                        <select wire:model.live="matchInvoiceId" class="o-input w-full">
                            @foreach ($matchTargets as $target)
                                <option value="{{ $target['invoice']->id }}">{{ $target['invoice']->reference }} — {{ __('up to :amount', ['amount' => \App\Erp\Views\ValueFormat::money($target['amount'])]) }}</option>
                            @endforeach
                        </select>
                        @error('matchInvoiceId') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }}</label>
                        <input type="number" step="0.001" min="0" wire:model="matchAmount" class="o-input w-full">
                        @error('matchAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        @if (\Modules\Limousine\Services\ReceiptAllocation::isOnAccount($matching))
                            <p class="mt-1 text-xs text-chrome-500">{{ __('Whatever is not applied stays as customer credit on a new receipt.') }}</p>
                        @endif
                    </div>
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeMatch" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveMatch" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-save-match>{{ __('Apply') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Late payment charge. Raised as an invoice, so it lands in the account's
         outstanding balance and on the statement like any other debt. --}}
    @if ($charging)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4"
             x-on:keydown.escape.window="$wire.closeFee()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeFee()">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Add late fee') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ __('Charged to the account as an invoice, so it shows on the statement and in what is owed.') }}</p>

                <div class="mt-4 space-y-4">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount') }}</label>
                            <input type="number" step="0.001" min="0" wire:model="feeAmount" class="o-input w-full">
                            @error('feeAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Charge date') }}</label>
                            <x-date-field wire:model="feeDate" class="o-input w-full" />
                            @error('feeDate') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('For which period') }}</label>
                        <input type="text" wire:model="feePeriod" class="o-input w-full" placeholder="{{ __('e.g. June 2026 — July 2026') }}">
                        @error('feePeriod') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Reason') }}</label>
                        <input type="text" wire:model="feeReason" class="o-input w-full" placeholder="{{ __('e.g. payment delayed past agreed terms') }}">
                    </div>
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeFee" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="saveFee" wire:loading.attr="disabled" class="o-btn-primary text-sm">{{ __('Add late fee') }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
