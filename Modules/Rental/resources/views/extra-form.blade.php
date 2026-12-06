<div class="mx-auto max-w-3xl p-4 sm:p-6">
    <x-form-breadcrumb :parent="__('Extras')" :parent-url="url('/app/rental/extra')" :current="$record?->name_en ?? __('New extra')" />

    <livewire:views.form-view
        :model="\Modules\Rental\Models\RentalExtra::class"
        model-key="rental.extra"
        :record-id="$record?->id"
        title="{{ $record ? 'Edit extra' : 'New extra' }}"
        redirect-to="{{ url('/app/rental/extra') }}"
        :key="'rental-extra-form-'.($record?->id ?? 'new')" />
</div>
