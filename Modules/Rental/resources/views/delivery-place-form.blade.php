<div class="mx-auto max-w-3xl p-4 sm:p-6">
    <x-form-breadcrumb :parent="__('Delivery places')" :parent-url="url('/app/rental/delivery_place')" :current="$record?->name_en ?? __('New delivery place')" />

    <livewire:views.form-view
        :model="\Modules\Rental\Models\DeliveryPlace::class"
        model-key="rental.delivery_place"
        :record-id="$record?->id"
        title="{{ $record ? 'Edit delivery place' : 'New delivery place' }}"
        redirect-to="{{ url('/app/rental/delivery_place') }}"
        :key="'rental-delivery-place-form-'.($record?->id ?? 'new')" />
</div>
