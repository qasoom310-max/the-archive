<div class="mx-auto max-w-7xl p-4 sm:p-6">
    <x-page-header :title="__('Delivery places')" :subtitle="__('Where a hired car can be delivered or collected, and the fee for each. The website shows the active ones.')" icon="building" accent="primary">
        <x-slot:actions>
            <a href="{{ url('/app/rental/fare_car') }}" wire:navigate class="rounded-lg border border-chrome-200 px-3 py-1.5 text-xs font-medium text-chrome-700 transition hover:bg-chrome-50">{{ __('Rent Car Fares') }}</a>
            @if ($mayCreate)
                <a href="{{ url('/app/rental/delivery_place/new') }}" wire:navigate class="o-btn-primary">{{ __('New') }}</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    <livewire:views.list-view
        :model="\Modules\Rental\Models\DeliveryPlace::class"
        model-key="rental.delivery_place"
        title="Delivery Places"
        :key="'rental-delivery-places'" />
</div>
