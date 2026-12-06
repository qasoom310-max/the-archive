<div class="mx-auto max-w-3xl p-4 sm:p-6">
    <x-form-breadcrumb :parent="__('Car suppliers')" :parent-url="url('/app/rental/supplier')" :current="$record?->company ?? __('New supplier')" />

    <livewire:views.form-view
        :model="\Modules\Rental\Models\RentalSupplier::class"
        model-key="rental.supplier"
        :record-id="$record?->id"
        title="{{ $record ? 'Edit supplier' : 'New supplier' }}"
        redirect-to="{{ url('/app/rental/supplier') }}"
        :key="'rental-supplier-form-'.($record?->id ?? 'new')" />
</div>
