{{-- The three-dots menu for a row or a page: everything that is not the one
     next-step button goes in here. Items are plain buttons or links; give
     them the class in $menuItem (see below) and @click="open = false". --}}
<div x-data="rowActionsMenu" @click.outside="open = false" @keydown.escape.window="open = false" {{ $attributes->merge(['class' => 'relative inline-block']) }}>
    <button type="button" @click.stop="toggle($event.currentTarget)"
            class="inline-flex size-8 items-center justify-center rounded-lg border border-chrome-200 text-chrome-700 transition hover:bg-chrome-100"
            :aria-expanded="open" aria-haspopup="true" title="{{ __('Actions') }}" aria-label="{{ __('Actions') }}" data-dots-menu>
        <svg class="size-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 3a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Zm0 5.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Zm0 5.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Z"/></svg>
    </button>
    <template x-teleport="body">
        <div x-ref="panel" x-show="open" x-cloak x-transition.opacity.duration.100ms
             :style="(coords.top === null ? 'bottom:' + coords.bottom + 'px;' : 'top:' + coords.top + 'px;') + (coords.rtl ? 'right:' + coords.right + 'px' : 'left:' + coords.left + 'px')"
             class="fixed z-50 max-h-[70vh] w-64 overflow-y-auto overflow-x-hidden rounded-lg border border-chrome-200 bg-white py-1 shadow-pop">
            {{ $slot }}
        </div>
    </template>
</div>
