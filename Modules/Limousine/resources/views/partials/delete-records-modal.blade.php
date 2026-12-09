{{-- Delete ticked records (super admin). Shows everything that goes before anything does. --}}
@if ($deleteNotice !== '')
    <div class="mb-4 flex items-center justify-between gap-3 rounded-2xl bg-emerald-50 px-4 py-2 text-sm text-emerald-800" data-delete-notice>
        <span>{{ $deleteNotice }}</span>
        <button type="button" wire:click="$set('deleteNotice', '')" class="text-xs hover:underline">{{ __('Close') }}</button>
    </div>
@endif

@if ($confirmingDelete)
    @php($preview = $this->deletePreview())
    <div class="fixed inset-0 z-50 flex items-end justify-center bg-chrome-900/50 p-0 sm:items-center sm:p-4" data-delete-modal
         x-data x-on:keydown.escape.window="$wire.closeDelete()">
        <div class="flex max-h-[90vh] w-full max-w-2xl flex-col rounded-t-2xl bg-white shadow-xl sm:rounded-2xl" x-on:click.outside="$wire.closeDelete()">
            <div class="border-b border-chrome-100 px-5 py-4">
                <h2 class="text-base font-semibold text-red-700">{{ __('Delete for good') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ __('A full backup is taken first, so this can be undone by restoring it (Activity log → Backups). Restoring rolls back everything entered since.') }}</p>
            </div>

            <div class="flex-1 space-y-4 overflow-y-auto px-5 py-4 text-sm">
                @if ($preview === null || $preview['records'] === [])
                    <p class="text-chrome-500">{{ __('Nothing to delete: these records are already gone.') }}</p>
                @else
                    <div>
                        <h3 class="mb-1 font-semibold text-chrome-800">{{ __('These will be deleted') }}</h3>
                        <ul class="list-disc space-y-0.5 ps-5" data-delete-records>
                            @foreach ($preview['records'] as $line)
                                <li>{{ $line }}</li>
                            @endforeach
                        </ul>
                    </div>
                    @if ($preview['also'] !== [])
                        <div>
                            <h3 class="mb-1 font-semibold text-chrome-800">{{ __('Deleted with them') }}</h3>
                            <ul class="list-disc space-y-0.5 ps-5 text-chrome-700" data-delete-also>
                                @foreach ($preview['also'] as $line)
                                    <li>{{ $line }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    @foreach ($preview['warnings'] as $warning)
                        <p class="rounded-xl bg-amber-50 px-3 py-2 text-amber-800" data-delete-warning>{{ $warning }}</p>
                    @endforeach
                    <label class="block">
                        <span class="mb-1 block font-medium text-chrome-700">{{ __('Reason (kept in the activity log)') }}</span>
                        <textarea wire:model="deleteReason" rows="2" class="o-input w-full" data-delete-reason></textarea>
                        @error('deleteReason') <span class="mt-1 block text-xs text-red-600">{{ $message }}</span> @enderror
                    </label>
                @endif
            </div>

            <div class="flex items-center justify-between gap-2 border-t border-chrome-100 px-5 py-3">
                <button type="button" wire:click="closeDelete" class="o-btn-ghost">{{ __('Back') }}</button>
                @if ($preview !== null && $preview['records'] !== [])
                    <button type="button" wire:click="confirmDelete" wire:loading.attr="disabled" data-delete-confirm
                            class="rounded-xl bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50">
                        {{ trans_choice('Delete :count record|Delete :count records', count($preview['records']), ['count' => count($preview['records'])]) }}
                    </button>
                @endif
            </div>
        </div>
    </div>
@endif
