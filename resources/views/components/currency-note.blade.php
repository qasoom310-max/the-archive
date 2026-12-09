{{-- On a document downloaded in another currency: which currency and rate the
     figures above are in, and the document's own figures in the database's
     currency. A tax invoice is issued in that currency (Bahrain's VAT rules
     want the VAT in BHD), so the converted copy states it rather than
     replacing it. Prints nothing on an ordinary download. --}}
@props(['amount' => null, 'amountLabel' => null, 'vat' => null])
@php
    $display = \App\Erp\Money\Currencies::display();
@endphp
@if ($display !== null)
    @php
        $base = $display->from->code;
        $parts = [];
        if ($amount !== null) {
            $parts[] = ($amountLabel ?? __('Total')) . ': ' . \App\Erp\Money\Currencies::format($amount, $base);
        }
        if ($vat !== null && (float) $vat > 0) {
            $parts[] = __('VAT') . ': ' . \App\Erp\Money\Currencies::format($vat, $base);
        }
    @endphp
    <p data-currency-note style="margin-top:8px; padding:6px 8px; border:1px solid #d6d3d1; font-size:9px; line-height:1.45; color:#44403c">
        {{ $display->note() }}
        @if ($parts !== [])
            <br><b>{{ __('In :currency', ['currency' => $base]) }}:</b> {{ implode(' · ', $parts) }}
        @endif
    </p>
@endif
