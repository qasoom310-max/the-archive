<div class="mx-auto max-w-xl p-4 sm:p-6">
    <x-page-header :title="__('Welcome paper')"
                   :subtitle="$reference !== '' ? __('Trip :ref — from the booking. Change the text if the paper should say something else.', ['ref' => $reference]) : __('Type the passenger name and the flight number.')"
                   icon="doc" accent="indigo" />

    {{-- A plain GET to the PDF, in a new tab: what is typed is what prints. --}}
    <form method="GET" action="{{ route('limousine.welcome_paper.pdf') }}" target="_blank" class="space-y-4 rounded-2xl border border-chrome-200 bg-white p-5" data-welcome-form>
        <label class="block text-sm font-medium text-chrome-700">{{ __('Passenger name') }}
            <input type="text" name="pax" wire:model="pax" maxlength="80" required autofocus class="o-input mt-1 w-full text-lg font-semibold">
        </label>
        <label class="block text-sm font-medium text-chrome-700">{{ __('Flight number') }}
            <input type="text" name="flight" wire:model="flight" maxlength="20" placeholder="GF 213" class="o-input mt-1 w-full text-lg font-semibold uppercase">
        </label>
        <p class="text-xs text-chrome-500">{{ __('This changes the paper only. If the booking itself is wrong, correct the booking, so the driver gets the right paper from his link.') }}</p>
        <button type="submit" class="o-btn-primary">{{ __('Make the welcome paper (PDF)') }}</button>
    </form>
</div>
