{{-- Asked in the dialog, No first then Yes (never the browser's own OK /
     Cancel box): taking another company's car off a trip that was SAVED with
     it clears the company and what we pay them. Nothing is cleared before
     the Yes, and what is cleared is written in the activity log. --}}
@php $cleared = ['company' => $assignBox['savedCompany'], 'paid' => $assignBox['savedPaid']]; @endphp
<div class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200" role="alert"
     data-ask-switch="{{ $assignAskSwitch }}" wire:key="assign-ask-{{ $assignAskSwitch }}">
    <p class="font-semibold">
        {{ $assignAskSwitch === 'release'
            ? __('Take the car and driver off this trip? It goes back to the queue with no car or driver until they are named.')
            : __('Take :company off this trip?', ['company' => $assignBox['savedCompany']]) }}
    </p>
    <p class="mt-0.5 text-xs">
        {{ $assignAskSwitch === 'release'
            ? __(':company and what we pay them (:paid) are cleared too. It is written in the activity log.', $cleared)
            : __(':company and what we pay them (:paid) will be cleared when you save. It is written in the activity log.', $cleared) }}
    </p>
    <div class="mt-2 flex flex-wrap justify-end gap-2">
        <button type="button" wire:click="cancelSwitch" class="o-btn-ghost text-xs" data-ask-no>{{ __('No') }}</button>
        <button type="button" wire:click="confirmSwitch" wire:loading.attr="disabled" class="o-btn-primary text-xs" data-ask-yes>{{ __('Yes') }}</button>
    </div>
</div>
