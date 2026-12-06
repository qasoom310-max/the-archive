{{-- The documents behind one VAT-return line or attention group. Rows are built by App\Erp\Vat\VatReturn. --}}
<div class="overflow-x-auto">
    <table class="min-w-full text-xs">
        <thead>
            <tr class="text-chrome-500">
                <th class="px-2 py-1 text-start">{{ __('Source') }}</th>
                <th class="px-2 py-1 text-start">{{ __('Document') }}</th>
                <th class="px-2 py-1 text-start">{{ __('Date') }}</th>
                <th class="px-2 py-1 text-start">{{ __('Customer / supplier') }}</th>
                <th class="px-2 py-1 text-end">{{ __('Before VAT') }}</th>
                <th class="px-2 py-1 text-end">{{ __('VAT') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr class="border-t border-chrome-100">
                    <td class="px-2 py-1">{{ $sources[$row['source']] ?? $row['source'] }}@if (! empty($row['adjustment'])) · {{ __('cancelled, reversed') }}@endif</td>
                    <td class="px-2 py-1" dir="ltr">{{ $row['document'] }}@if (! empty($row['route'])) <span class="text-chrome-400">{{ $row['route'] }}</span>@endif</td>
                    <td class="px-2 py-1" dir="ltr">{{ $row['date'] ?? '' }}</td>
                    <td class="px-2 py-1">{{ $row['customer'] }}@if ($row['registered'] ?? false) <span class="text-chrome-400">· {{ __('VAT registered') }}</span>@endif</td>
                    <td class="px-2 py-1 text-end tabular-nums" dir="ltr">{{ $money((float) $row['net']) }}</td>
                    <td class="px-2 py-1 text-end tabular-nums" dir="ltr">{{ $money((float) $row['vat']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
