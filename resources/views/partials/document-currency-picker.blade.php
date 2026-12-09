{{-- "Currency" for the downloads beside it. Host component uses
     App\Livewire\Concerns\PicksDocumentCurrency. --}}
@php
    $docCurrency = $this->documentCurrencyView();
@endphp
<label class="inline-flex items-center gap-2 text-xs text-chrome-600" data-document-currency>
    <span class="font-medium">{{ __('Currency') }}</span>
    <select wire:model.live="currency" class="o-input py-1 text-xs" aria-label="{{ __('Currency of the downloads') }}">
        <option value="">{{ $docCurrency['base'] }} · {{ __('as issued') }}</option>
        @foreach ($docCurrency['options'] as $code => $label)
            <option value="{{ $code }}">{{ $label }}</option>
        @endforeach
    </select>
</label>
@if ($docCurrency['rate'] !== null)
    <span class="text-xs text-chrome-500" data-document-currency-rate>{{ __("Today's rate: :rate", ['rate' => $docCurrency['rate']]) }}</span>
@elseif ($docCurrency['unavailable'])
    <span class="text-xs text-red-600" data-document-currency-rate>{{ __("Today's rate could not be fetched. Try again in a minute.") }}</span>
@endif
