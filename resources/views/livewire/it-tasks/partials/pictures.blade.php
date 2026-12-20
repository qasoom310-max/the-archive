{{-- The picture adder of a form whose root carries
     x-data="pictureUpload($wire, …)". Kept out of Livewire's redraw
     (wire:ignore): the pictures live in the browser until the form is sent. --}}
<div wire:ignore data-picture-adder>
    <div class="flex flex-wrap gap-2">
        <template x-for="item in items" :key="item.key">
            <div class="relative size-20 overflow-hidden rounded-lg border bg-chrome-50"
                 :class="item.state === 'error' ? 'border-red-400' : 'border-chrome-200'">
                <img :src="item.preview" alt="" class="size-full object-cover" :class="item.state === 'done' ? '' : 'opacity-40'">
                <span x-show="item.state === 'uploading'" class="absolute inset-x-0 bottom-0 bg-white/85 px-1 py-0.5 text-center text-[10px] font-semibold text-chrome-700">{{ __('Going up…') }}</span>
                <span x-show="item.state === 'error'" class="absolute inset-x-0 bottom-0 bg-red-600 px-1 py-0.5 text-center text-[10px] font-semibold text-white">{{ __('Not added') }}</span>
                <button type="button" @click="remove(item.key)"
                        class="absolute end-0.5 top-0.5 flex size-5 items-center justify-center rounded-full bg-chrome-900/70 text-white hover:bg-chrome-900"
                        title="{{ __('Remove this picture') }}" aria-label="{{ __('Remove this picture') }}">
                    <svg class="size-3" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"/></svg>
                </button>
            </div>
        </template>
        <label x-show="!full"
               class="flex size-20 cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border border-dashed border-chrome-300 text-center text-[11px] font-medium text-chrome-600 transition hover:border-primary-400 hover:bg-primary-50/40">
            {{-- Heroicons solid camera --}}
            <svg class="size-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M1 8a2 2 0 0 1 2-2h.93a2 2 0 0 0 1.664-.89l.812-1.22A2 2 0 0 1 8.07 3h3.86a2 2 0 0 1 1.664.89l.812 1.22A2 2 0 0 0 16.07 6H17a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8Zm13.5 3a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM10 14a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" clip-rule="evenodd"/></svg>
            <span>{{ __('Add picture') }}</span>
            <input type="file" accept="image/*" multiple class="sr-only" @change="pick($event)" data-picture-input>
        </label>
    </div>
    <p class="mt-1.5 text-xs text-chrome-500">{{ __('A screenshot or a phone photo, up to :count. On a computer you can also paste a screenshot here (Ctrl+V).', ['count' => $uploader['max']]) }}</p>
    <p x-show="note !== ''" x-cloak x-text="note" class="mt-1 text-xs font-medium text-amber-600"></p>
    <template x-for="item in items.filter((entry) => entry.state === 'error')" :key="'error-' + item.key">
        <p x-text="item.error" class="mt-1 text-xs font-medium text-red-600"></p>
    </template>
</div>
