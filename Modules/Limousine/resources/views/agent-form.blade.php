<div class="mx-auto max-w-3xl p-4 sm:p-6">
    <x-form-breadcrumb :parent="__('Commission agents')" :parent-url="url('/app/limousine/agent')" :current="$agent?->name ?? __('New person')" />

    <livewire:views.form-view
        :model="\Modules\Limousine\Models\LimoAgent::class"
        model-key="limousine.agent"
        :record-id="$agent?->id"
        title="{{ $agent ? 'Edit commission agent' : 'New commission agent' }}"
        redirect-to="{{ url('/app/limousine/agent') }}"
        :key="'limo-agent-form-'.($agent?->id ?? 'new')" />
</div>
