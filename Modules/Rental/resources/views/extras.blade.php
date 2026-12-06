<div class="mx-auto max-w-7xl p-4 sm:p-6">
    <x-page-header :title="__('Extras')" :subtitle="__('One list of extras offered with every car on the website. Each car can switch one off, and set its own price where the extra allows it.')" icon="building" accent="primary">
        <x-slot:actions>
            <a href="{{ url('/app/rental/fare_car') }}" wire:navigate class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 transition hover:bg-chrome-50">{{ __('Rent Car Fares') }}</a>
            @if ($mayCreate)
                <a href="{{ url('/app/rental/extra/new') }}" wire:navigate class="o-btn-primary">{{ __('New') }}</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    <livewire:views.list-view
        :model="\Modules\Rental\Models\RentalExtra::class"
        model-key="rental.extra"
        title="Extras"
        :key="'rental-extras'" />
</div>
