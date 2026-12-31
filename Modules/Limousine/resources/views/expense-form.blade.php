<div class="mx-auto max-w-3xl p-4 sm:p-6">
    <x-form-breadcrumb :parent="__('Expenses')" :parent-url="url('/app/limousine/expense')" :current="$expense?->reference ?? __('New expense')" />

    {{-- The reference, inside the expense as well as in the list. --}}
    <div class="mb-3 flex flex-wrap items-baseline gap-x-2 rounded-lg bg-white px-3 py-2 shadow-sm ring-1 ring-chrome-900/5" data-expense-reference>
        <span class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Reference') }}</span>
        <span class="text-base font-bold text-chrome-900" dir="ltr">{{ $expense?->reference ?? $nextReference }}</span>
        @if ($expense === null)
            <span class="text-xs text-chrome-400">{{ __('Given when you save.') }}</span>
        @endif
    </div>

    {{-- An expense scanned from a bill keeps the photo: one press to compare. --}}
    @if ($expense?->getAttribute('bill_path'))
        <a href="{{ url('/app/limousine/expense/' . $expense->id . '/bill') }}" target="_blank" rel="noopener" data-expense-bill
           class="mb-3 inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-sm font-medium text-primary-800 shadow-sm ring-1 ring-chrome-900/5 hover:bg-chrome-50">
            <svg class="size-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M1 5.25A2.25 2.25 0 0 1 3.25 3h13.5A2.25 2.25 0 0 1 19 5.25v9.5A2.25 2.25 0 0 1 16.75 17H3.25A2.25 2.25 0 0 1 1 14.75v-9.5Zm1.5 5.81v3.69c0 .414.336.75.75.75h13.5a.75.75 0 0 0 .75-.75v-2.69l-2.22-2.219a.75.75 0 0 0-1.06 0l-1.91 1.909.47.47a.75.75 0 1 1-1.06 1.06L6.53 8.091a.75.75 0 0 0-1.06 0l-2.97 2.97ZM12 7a1 1 0 1 1-2 0 1 1 0 0 1 2 0Z" clip-rule="evenodd"/></svg>
            {{ __('View the scanned bill') }}
        </a>
    @endif
    @if ($expense?->getAttribute('bill_no'))
        <p class="mb-3 ms-1 inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-sm text-chrome-700 shadow-sm ring-1 ring-chrome-900/5" data-expense-bill-no>
            {{ __('Bill number') }}: <span class="font-semibold" dir="ltr">{{ $expense->getAttribute('bill_no') }}</span>
        </p>
    @endif

    {{-- The driver's own phone or a scan in the office: never left to guess. --}}
    @php $scan = $expense?->scanSource(); @endphp
    @if ($scan !== null)
        <p class="mb-3 flex flex-wrap items-center gap-x-2 gap-y-1 rounded-lg bg-white px-3 py-2 text-sm text-chrome-700 shadow-sm ring-1 ring-chrome-900/5" data-scan-source="{{ $scan['from'] }}">
            @if ($scan['from'] === \Modules\Limousine\Models\LimoExpense::SCAN_DRIVER)
                <span class="rounded-full px-2 py-0.5 text-xs font-bold text-amber-700 ring-1 ring-amber-400">{{ __('Scanned by the driver') }}</span>
                <span>{{ __('Photographed by :name from his phone on :date.', ['name' => $scan['by'] !== '' ? $scan['by'] : '—', 'date' => $scan['at']?->format('j-M-Y') ?? '—']) }}</span>
                @if ($scan['approved_by'] !== '')
                    <span class="font-semibold text-chrome-900">{{ __('Approved by :name on :date.', ['name' => $scan['approved_by'], 'date' => $scan['approved_at']?->format('j-M-Y') ?? '—']) }}</span>
                @endif
            @else
                <span class="rounded-full px-2 py-0.5 text-xs font-bold text-sky-700 ring-1 ring-sky-400">{{ __('Scanned in the office') }}</span>
                @if ($scan['by'] !== '')
                    <span>{{ __('Scanned by :name on :date.', ['name' => $scan['by'], 'date' => $scan['at']?->format('j-M-Y') ?? '—']) }}</span>
                @endif
            @endif
        </p>
    @endif

    @if ($expense?->original_received_at)
        <p class="mb-3 inline-flex items-center gap-1.5 rounded-lg bg-emerald-50 px-3 py-1.5 text-sm font-medium text-emerald-800 ring-1 ring-emerald-100" data-original-received-line>
            ✓ {{ __('Original paper received by :name on :date', ['name' => $expense->original_received_by ?: '—', 'date' => $expense->original_received_at->format('j-M-Y')]) }}
        </p>
    @endif

    {{-- A bill in another currency: what the paper said, beside the BHD figures below. --}}
    @if ($expense && $expense->bill_currency !== 'BHD' && $expense->bill_amount !== null)
        <p class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" data-expense-bill-currency>
            {{ __('The bill was :amount before VAT, converted at 1 :currency = :rate BHD.', [
                'amount' => \App\Erp\Money\Currencies::format($expense->bill_amount, $expense->bill_currency),
                'currency' => $expense->bill_currency,
                'rate' => rtrim(rtrim(number_format((float) $expense->bill_rate, 6, '.', ''), '0'), '.'),
            ]) }}
        </p>
    @endif

    {{-- Typed by hand, so nothing checked it: said here, right after saving too. --}}
    @if ($lookAlikes !== [])
        <div class="mb-3 rounded-xl border-2 border-amber-400 bg-amber-50 p-3 text-amber-900" role="status" data-expense-look-alikes>
            <p class="text-sm font-bold">{{ __('Check: this bill may be entered twice.') }}</p>
            <ul class="mt-2 space-y-2">
                @foreach ($lookAlikes as $bill)
                    @include('limousine::partials.bill-look-alike', ['bill' => $bill])
                @endforeach
            </ul>
            <p class="mt-2 text-xs font-medium">{{ __('Compare the two papers. If they are the same paper, delete one of them in Expenses.') }}</p>
        </div>
    @endif

    {{-- A new expense opens on its own page once saved (an empty redirect), so
         the hint above is seen; an existing one goes back to the list. --}}
    <livewire:views.form-view
        :model="\Modules\Limousine\Models\LimoExpense::class"
        model-key="limousine.expense"
        :record-id="$expense?->id"
        title="{{ $expense ? 'Edit expense' : 'New expense' }}"
        redirect-to="{{ $expense ? url('/app/limousine/expense') : '' }}"
        :key="'limo-expense-form-'.($expense?->id ?? 'new')" />
</div>
