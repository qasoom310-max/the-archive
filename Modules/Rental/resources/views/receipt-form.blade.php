<div class="mx-auto max-w-3xl p-4 sm:p-6">
    <x-form-breadcrumb :parent="__('Receipts')" :parent-url="url('/app/rental/receipt')" :current="$isEditing ? ($reference ?: __('Receipt')) : __('New receipt')" />

    <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/[0.06]">
        <h2 class="mb-4 text-sm font-semibold text-chrome-800">{{ __('Record payment') }}</h2>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            @unless ($isEditing)
                <div class="sm:col-span-2" data-receipt-mode>
                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('This payment is for') }}</label>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (['invoice' => __('One invoice'), 'customer' => __('A customer (all their orders)')] as $value => $label)
                            <label class="flex cursor-pointer items-center justify-center rounded-lg border px-3 py-2 text-center text-sm font-medium {{ $mode === $value ? 'border-primary-500 bg-primary-400 text-chrome-900' : 'border-chrome-200 bg-white text-chrome-700 hover:bg-chrome-50' }}">
                                <input type="radio" class="sr-only" wire:model.live="mode" value="{{ $value }}">
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>
                </div>
            @endunless

            @if ($forCustomer)
                <div class="sm:col-span-2" wire:key="receipt-customer">
                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Customer') }} *</label>
                    <x-searchable-select wire:model.live="customer_id" class="o-input w-full"
                        :search-placeholder="__('Search customer…')"
                        :options="collect($customersOwing)->map(fn ($c) => [
                            'value' => $c['id'],
                            'label' => $c['name'] . ' · ' . \App\Erp\Views\ValueFormat::money($c['owed']) . ' ' . __('due'),
                        ])->all()" />
                    <p class="mt-1 text-xs text-chrome-500">{{ __('Only customers who owe on an order are listed. The payment is shared over their orders, oldest first.') }}</p>
                    @error('customer_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            @else
                <div class="sm:col-span-2" wire:key="receipt-invoice">
                    <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Invoice') }} *</label>
                    {{-- Searchable: the list grows by the day, so type part of the
                         invoice number or the customer's name to narrow it. --}}
                    <x-searchable-select wire:model.live="invoice_id" class="o-input w-full"
                        :search-placeholder="__('Search invoice number or customer…')"
                        :options="$invoices->map(fn ($inv) => [
                            'value' => $inv->id,
                            'label' => $inv->reference . ' · ' . ($inv->customer?->name ?? __('—')) . ' · ' . \App\Erp\Views\ValueFormat::money($inv->balance()) . ' ' . __('due'),
                        ])->all()" />
                    @error('invoice_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            @endif

            <div>
                <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Date') }} *</label>
                <x-date-field wire:model="date" class="o-input w-full" :max="now()->toDateString()" />
                <p class="mt-1 text-xs text-chrome-500">{{ __('The day the money was received.') }}</p>
                @error('date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Amount (BHD)') }} *</label>
                <input type="number" step="0.001" min="0" wire:model.blur="amount" class="o-input w-full">
                @error('amount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Method') }}</label>
                <select wire:model="method" class="o-input w-full">
                    <option value="cash">{{ __('Cash') }}</option>
                    <option value="card">{{ __('Card') }}</option>
                    <option value="benefit">{{ __('Benefit') }}</option>
                    <option value="transfer">{{ __('Bank transfer') }}</option>
                </select>
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium text-chrome-700">{{ __('Notes') }}</label>
                <input type="text" wire:model="notes" class="o-input w-full">
            </div>
        </div>

        @if ($forCustomer && $customer_id)
            @php
                $states = ['draft' => __('Reservation'), 'active' => __('Active order'), 'closed' => __('Unpaid order')];
                $owedAll = collect($plan)->sum('owes');
                $paysAll = collect($plan)->sum('pays');
            @endphp
            <div class="mt-4 overflow-x-auto rounded-lg bg-chrome-50 p-3 text-sm" data-receipt-plan>
                @if ($plan === [])
                    <p class="text-chrome-600">{{ __('This customer owes nothing on any order.') }}</p>
                @else
                    <table class="w-full">
                        <thead>
                            <tr class="text-xs text-chrome-500">
                                <th class="pb-1 text-start font-medium">{{ __('Order') }}</th>
                                <th class="pb-1 text-start font-medium">{{ __('Type') }}</th>
                                <th class="pb-1 text-end font-medium">{{ __('Owes') }}</th>
                                <th class="pb-1 text-end font-medium">{{ __('This payment') }}</th>
                                <th class="pb-1 text-end font-medium">{{ __('Left') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($plan as $row)
                                <tr class="border-t border-chrome-200" data-plan-order="{{ $row['order']->id }}">
                                    <td class="py-1.5">
                                        <span class="font-medium text-chrome-800">{{ $row['order']->reference }}</span>
                                        <span class="block text-xs text-chrome-500">{{ $row['order']->vehicle?->name }} · {{ $row['order']->start_date?->format('d-M-Y') }}</span>
                                    </td>
                                    <td class="py-1.5 text-chrome-600">{{ $states[$row['order']->state] ?? $row['order']->state }}</td>
                                    <td class="py-1.5 text-end text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($row['owes']) }}</td>
                                    <td class="py-1.5 text-end font-medium {{ $row['pays'] > 0 ? 'text-emerald-700' : 'text-chrome-400' }}">{{ \App\Erp\Views\ValueFormat::money($row['pays']) }}</td>
                                    <td class="py-1.5 text-end text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($row['owes'] - $row['pays']) }}</td>
                                </tr>
                            @endforeach
                            <tr class="border-t border-chrome-300 font-bold text-chrome-900">
                                <td class="pt-1.5" colspan="2">{{ __('Customer balance') }}</td>
                                <td class="pt-1.5 text-end">{{ \App\Erp\Views\ValueFormat::money($owedAll) }}</td>
                                <td class="pt-1.5 text-end">{{ \App\Erp\Views\ValueFormat::money($paysAll) }}</td>
                                <td class="pt-1.5 text-end" data-plan-left>{{ \App\Erp\Views\ValueFormat::money($owedAll - $paysAll) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    @if (is_numeric($amount) && (float) $amount > $owedAll + 0.0005)
                        <p class="mt-2 text-xs text-red-600">{{ __('This is more than the customer owes. Enter the balance or less.') }}</p>
                    @endif
                @endif
            </div>
        @endif

        @if (! $forCustomer && $selectedInvoice)
            <div class="mt-4 rounded-lg bg-chrome-50 p-3 text-sm">
                <div class="flex justify-between"><span class="text-chrome-500">{{ __('Invoice total') }}</span><span class="font-medium text-chrome-800">{{ \App\Erp\Views\ValueFormat::money($selectedInvoice->total) }}</span></div>
                <div class="flex justify-between"><span class="text-chrome-500">{{ __('Already paid') }}</span><span class="text-emerald-700">{{ \App\Erp\Views\ValueFormat::money($selectedInvoice->amount_paid) }}</span></div>
                <div class="flex justify-between border-t border-chrome-200 mt-1 pt-1"><span class="font-medium text-chrome-700">{{ __('Balance') }}</span><span class="font-bold text-chrome-900">{{ \App\Erp\Views\ValueFormat::money($selectedInvoice->balance()) }}</span></div>
            </div>
        @endif

        <button wire:click="save" class="o-btn-primary mt-4 w-full justify-center">
            <span wire:loading.remove wire:target="save">{{ __('Save payment') }}</span>
            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
        </button>
    </div>
</div>
