<div class="mx-auto max-w-5xl p-4 sm:p-6">
    <x-page-header :title="__('Check invoice customers')" :subtitle="__('Bookings whose invoice or receipts may be under the wrong customer.')" icon="doc" accent="indigo">
        <x-slot:actions>
            <a href="{{ url('/app/limousine/invoice') }}" wire:navigate class="o-btn-ghost">{{ __('Back to invoices') }}</a>
        </x-slot:actions>
    </x-page-header>

    <p class="mb-4 text-sm text-chrome-600">
        {{ __('For each booking, pick the customer the work really belongs to. The booking, its invoice and its receipts then all go under that customer. If everything is right as it is, press "Correct as it is".') }}
    </p>

    @if ($message !== '')
        <div class="mb-4 rounded-xl bg-emerald-50 px-4 py-2 text-sm text-emerald-800" data-check-message>{{ $message }}</div>
    @endif
    @if ($error !== '')
        <div class="mb-4 rounded-xl bg-red-50 px-4 py-2 text-sm text-red-800" data-check-error>{{ $error }}</div>
    @endif

    @if (! $mayFix)
        <p class="mb-4 rounded-xl bg-amber-50 px-4 py-2 text-sm text-amber-800">{{ __('Only the owner or an accountant can move invoices between customers.') }}</p>
    @endif

    @forelse ($cases as $case)
        @php
            $name = fn (?int $id): string => $id === null ? '—' : ($case['customers'][$id] ?? '#' . $id);
        @endphp
        <div class="mb-3 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/[0.06]" data-check-case="{{ $case['booking_id'] }}" wire:key="case-{{ $case['booking_id'] }}">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <div>
                    <a href="{{ url('/app/limousine/booking/' . $case['booking_id']) }}" wire:navigate class="font-semibold text-chrome-900 hover:underline">{{ $case['booking'] }}</a>
                    @if ($case['trips'] !== '')
                        <span class="ms-2 text-sm text-chrome-500">{{ __('Trips') }} {{ $case['trips'] }}</span>
                    @endif
                </div>
            </div>

            <table class="mt-3 w-full table-fixed text-sm">
                <tbody class="divide-y divide-chrome-100">
                    <tr>
                        <td class="w-36 py-1.5 pe-3 text-chrome-500">{{ __('Booking') }}</td>
                        <td class="py-1.5 font-medium">{{ $name($case['customer_id']) }}</td>
                    </tr>
                    @foreach ($case['invoices'] as $invoice)
                        <tr>
                            <td class="w-36 py-1.5 pe-3 text-chrome-500">
                                <a href="{{ url('/app/limousine/invoice/' . $invoice['id']) }}" wire:navigate class="hover:underline">{{ $invoice['reference'] }}</a>
                            </td>
                            <td class="py-1.5">
                                <span class="font-medium">{{ $name($invoice['customer_id']) }}</span>
                                @if ($invoice['moved_from'] !== null && $invoice['moved_from'] !== $invoice['customer_id'])
                                    <span class="ms-2 rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800" data-moved-from>{{ __('moved on 8 Dec from :customer', ['customer' => $name($invoice['moved_from'])]) }}</span>
                                @endif
                                @if ($invoice['bulk'] !== null)
                                    <span class="ms-2 rounded-full bg-chrome-100 px-2 py-0.5 text-xs text-chrome-700">{{ __('in bulk invoice :ref', ['ref' => $invoice['bulk']]) }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    @foreach ($case['receipts'] as $receipt)
                        <tr>
                            <td class="w-36 py-1.5 pe-3 text-chrome-500">{{ $receipt['reference'] }}</td>
                            <td class="py-1.5"><span class="font-medium">{{ $name($receipt['customer_id']) }}</span> · {{ \App\Erp\Views\ValueFormat::money($receipt['amount']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if ($mayFix)
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    @foreach ($case['customers'] as $customerId => $customerName)
                        <button type="button" wire:click="putUnder({{ $case['booking_id'] }}, {{ $customerId }})"
                                wire:confirm="{{ __('Put this booking, its invoice and its receipts under :customer?', ['customer' => $customerName]) }}"
                                wire:loading.attr="disabled" data-put-under="{{ $customerId }}" class="o-btn-primary text-sm">
                            {{ __('Put all under :customer', ['customer' => $customerName]) }}
                        </button>
                    @endforeach
                    <button type="button" wire:click="keep({{ $case['booking_id'] }})" wire:loading.attr="disabled" data-keep class="o-btn-ghost text-sm">{{ __('Correct as it is') }}</button>
                </div>
            @endif
        </div>
    @empty
        <div class="rounded-2xl bg-white p-6 text-center text-sm text-chrome-500 shadow-sm ring-1 ring-chrome-900/[0.06]" data-check-empty>
            {{ __('Nothing to check: every booking and its invoice and receipts are under the same customer.') }}
        </div>
    @endforelse
</div>
