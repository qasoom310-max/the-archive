{{--
    The saved bulk invoices. Total, paid and balance are read from the
    invoices inside each one, so they always match the main list.
--}}
@php
    $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $badge = [
        'unpaid' => ['bg-amber-100 text-amber-700', __('Unpaid')],
        'partial' => ['bg-sky-100 text-sky-700', __('Partial')],
        'paid' => ['bg-emerald-100 text-emerald-700', __('Paid')],
        'cancelled' => ['bg-chrome-200 text-chrome-600', __('Cancelled')],
    ];
    $menuItem = 'flex w-full items-center gap-2 px-3 py-2 text-start text-xs font-medium text-chrome-800 hover:bg-chrome-50';
    $btn = 'ms-1 inline-flex items-center justify-center rounded-lg border border-chrome-200 p-1.5 text-chrome-600 transition hover:bg-chrome-50';
@endphp

<p class="mb-3 text-xs text-chrome-500">{{ __('To make one: open All, tick the invoices of one customer, then press Make bulk invoice.') }}</p>

<div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/[0.06]" data-bulk-list>
    <table class="w-full min-w-[900px] divide-y divide-chrome-100 text-sm">
        <thead class="bg-chrome-50 text-xs font-semibold uppercase tracking-wide text-chrome-500">
            <tr>
                <th class="px-4 py-2 text-start">{{ __('Reference') }}</th>
                <th class="px-4 py-2 text-start">{{ __('Customer') }}</th>
                <th class="px-4 py-2 text-start">{{ __('Made on') }}</th>
                <th class="px-4 py-2 text-start">{{ __('Invoices') }}</th>
                <th class="px-4 py-2 text-end">{{ __('Total') }}</th>
                <th class="px-4 py-2 text-end">{{ __('Paid') }}</th>
                <th class="px-4 py-2 text-end">{{ __('Balance') }}</th>
                <th class="px-4 py-2 text-start">{{ __('Status') }}</th>
                <th class="px-4 py-2 text-start">{{ __('Sent') }}</th>
                <th class="px-4 py-2 text-end">{{ __('Actions') }}</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-chrome-50">
            @forelse ($bulks as $bulk)
                @php
                    $cancelled = $bulk->isCancelled();
                    [$cls, $label] = $badge[$bulk->status()];
                    $count = $bulk->invoices->count();
                @endphp
                <tr wire:key="lbulk-{{ $bulk->id }}" class="hover:bg-chrome-50 {{ $cancelled ? 'opacity-60' : '' }}" data-bulk-row="{{ $bulk->id }}">
                    <td class="px-4 py-2 font-medium text-chrome-800">{{ $bulk->reference }}</td>
                    <td class="px-4 py-2 text-chrome-700">{{ $bulk->customer?->name ?? '—' }}</td>
                    <td class="whitespace-nowrap px-4 py-2 text-chrome-600">{{ $bulk->issue_date?->isoFormat('DD-MMM-YYYY') ?? '—' }}</td>
                    <td class="px-4 py-2 text-chrome-600">
                        @if ($cancelled)
                            —
                        @else
                            <button type="button" wire:click="showBulk({{ $bulk->id }})" class="font-semibold text-primary-700 hover:underline"
                                    title="{{ $bulk->invoices->pluck('reference')->take(30)->implode(', ') }}">{{ __(':count invoices', ['count' => $count]) }}</button>
                        @endif
                    </td>
                    <td class="px-4 py-2 text-end font-medium text-chrome-800">{{ $cancelled ? '—' : $money($bulk->total()) }}</td>
                    <td class="px-4 py-2 text-end text-emerald-700">{{ $cancelled ? '—' : $money($bulk->paid()) }}</td>
                    <td class="px-4 py-2 text-end text-chrome-700">{{ $cancelled ? '—' : $money($bulk->balance()) }}</td>
                    <td class="px-4 py-2">
                        <span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase {{ $cls }}">{{ $label }}</span>
                        @if (($bulkOverpaid[$bulk->id] ?? 0) > 0.0005)
                            <span class="mt-1 block rounded border border-red-300 px-2 py-0.5 text-[11px] font-semibold text-red-600" data-bulk-overpaid>{{ __('Paid online twice: :amount to give back', ['amount' => $money((float) $bulkOverpaid[$bulk->id])]) }}</span>
                        @endif
                    </td>
                    <td class="px-4 py-2 text-xs">
                        @if ($cancelled)
                            —
                        @elseif ($bulk->sent_at)
                            <button type="button" wire:click="toggleBulkSent({{ $bulk->id }})" wire:confirm="{{ __('Take the Sent mark off this bulk invoice?') }}"
                                    class="font-semibold text-emerald-700 hover:underline">{{ $bulk->sent_at->isoFormat('DD-MMM-YYYY') }}</button>
                        @else
                            <button type="button" wire:click="toggleBulkSent({{ $bulk->id }})" data-mark-sent
                                    class="rounded-lg border border-chrome-200 px-2 py-1 font-medium text-chrome-600 transition hover:bg-chrome-50">{{ __('Mark as sent') }}</button>
                        @endif
                    </td>
                    <td class="whitespace-nowrap px-4 py-2 text-end">
                        @unless ($cancelled)
                            <a href="{{ url('/app/limousine/invoice/bulk/' . $bulk->id . '/download') . $this->currencyQuery() }}"
                               title="{{ __('Download bulk invoice') }}" aria-label="{{ __('Download bulk invoice') }}" class="{{ $btn }}">
                                <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 3a.75.75 0 0 1 .75.75v6.44l1.72-1.72a.75.75 0 1 1 1.06 1.06l-3 3a.75.75 0 0 1-1.06 0l-3-3a.75.75 0 0 1 1.06-1.06l1.72 1.72V3.75A.75.75 0 0 1 10 3ZM3.75 14a.75.75 0 0 1 .75.75v.75h11v-.75a.75.75 0 0 1 1.5 0v1.5a.75.75 0 0 1-.75.75h-12.5a.75.75 0 0 1-.75-.75v-1.5A.75.75 0 0 1 3.75 14Z"/></svg>
                            </a>
                            {{-- The trips as a sheet the customer loads into their own system. --}}
                            <a href="{{ url('/app/limousine/invoice/export/excel') . '?bulk=' . $bulk->id . $this->currencyQuery('&') }}"
                               title="{{ __('Download as Excel') }}" aria-label="{{ __('Download as Excel') }}" class="{{ $btn }}" data-bulk-excel>
                                <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M2 4.75A2.75 2.75 0 0 1 4.75 2h10.5A2.75 2.75 0 0 1 18 4.75v10.5A2.75 2.75 0 0 1 15.25 18H4.75A2.75 2.75 0 0 1 2 15.25V4.75ZM3.5 8v3h5.75V8H3.5Zm7.25 0v3h5.75V8h-5.75Zm5.75 4.5h-5.75v4h4.5c.69 0 1.25-.56 1.25-1.25V12.5Zm-7.25 4v-4H3.5v2.75c0 .69.56 1.25 1.25 1.25h4.5ZM3.5 6.5h13V4.75c0-.69-.56-1.25-1.25-1.25H4.75c-.69 0-1.25.56-1.25 1.25V6.5Z" clip-rule="evenodd"/></svg>
                            </a>
                            {{-- Straight after Download, in view: one link for everything left on this bulk invoice. --}}
                            @if ($portalOn && $bulk->balance() > 0)
                                <button type="button" wire:click="bulkPaymentLink({{ $bulk->id }})" wire:loading.attr="disabled" wire:target="bulkPaymentLink({{ $bulk->id }})"
                                        title="{{ __('Create payment link') }}" aria-label="{{ __('Create payment link') }}" class="{{ $btn }} disabled:opacity-50" data-bulk-link-open>
                                    <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M12.232 4.232a2.5 2.5 0 0 1 3.536 3.536l-1.225 1.224a.75.75 0 0 0 1.061 1.06l1.224-1.224a4 4 0 0 0-5.656-5.656l-3 3a4 4 0 0 0 .225 5.865.75.75 0 0 0 .977-1.138 2.5 2.5 0 0 1-.142-3.667l3-3Z"/><path d="M11.603 7.963a.75.75 0 0 0-.977 1.138 2.5 2.5 0 0 1 .142 3.667l-3 3a2.5 2.5 0 0 1-3.536-3.536l1.225-1.224a.75.75 0 0 0-1.061-1.06l-1.224 1.224a4 4 0 1 0 5.656 5.656l3-3a4 4 0 0 0-.225-5.865Z"/></svg>
                                </button>
                            @endif
                            @if ($bulk->balance() > 0 || $canManage || $canRemove)
                                <x-dots-menu class="ms-1 align-middle">
                                    @if ($bulk->balance() > 0)
                                        <button type="button" @click="open = false" wire:click="openBulkPay({{ $bulk->id }})" class="{{ $menuItem }}" data-bulk-pay-open>{{ __('Receive payment') }}</button>
                                    @endif
                                    @if ($canRemove)
                                        <button type="button" @click="open = false" wire:click="openBulkAdd({{ $bulk->id }})" class="{{ $menuItem }}" data-bulk-add-open>{{ __('Add invoices') }}</button>
                                    @endif
                                    @if ($canRemove && $count > 1)
                                        <button type="button" @click="open = false" wire:click="openBulkRemove({{ $bulk->id }})" class="{{ $menuItem }}" data-bulk-remove-open>{{ __('Remove invoices') }}</button>
                                    @endif
                                    @if ($canManage)
                                        <button type="button" @click="open = false" wire:click="cancelBulk({{ $bulk->id }})"
                                                wire:confirm="{{ __('Cancel this bulk invoice? Its invoices stay as they are and can go in a new bulk invoice.') }}"
                                                class="{{ $menuItem }} text-red-600">{{ __('Cancel bulk invoice') }}</button>
                                    @endif
                                </x-dots-menu>
                            @endif
                        @endunless
                    </td>
                </tr>
            @empty
                <tr><td colspan="10" class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No bulk invoices yet.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="mt-4">{{ $bulks->links('vendor.pagination.compact') }}</div>
