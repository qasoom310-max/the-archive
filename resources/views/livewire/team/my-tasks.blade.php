<div class="mx-auto max-w-2xl p-4 sm:p-6" wire:poll.60s>
    <div class="mb-5">
        <h1 class="text-xl font-bold text-chrome-900">{{ __('My tasks') }}</h1>
        <p class="text-sm text-chrome-500">{{ __('What is still open from your duties. Each line opens the right page; a line goes away by itself once the work is done.') }}</p>
    </div>

    @if (! $hasDuties)
        <p class="rounded-xl bg-white p-6 text-center text-sm text-chrome-500 shadow-sm ring-1 ring-chrome-900/5">{{ __('No duties are given to you yet.') }}</p>
    @elseif ($items === [])
        <p class="rounded-xl bg-white p-6 text-center text-sm text-emerald-700 shadow-sm ring-1 ring-chrome-900/5" data-all-done>{{ __('All done. Nothing is open.') }}</p>
    @else
        <ol class="space-y-2" data-my-tasks>
            @foreach ($items as $i => $item)
                <li wire:key="task-{{ $item->duty }}-{{ $item->key }}">
                    <a href="{{ $item->url }}" wire:navigate dir="auto"
                       class="flex items-center gap-3 rounded-xl bg-white px-4 py-3 text-sm text-chrome-800 shadow-sm ring-1 ring-chrome-900/5 hover:ring-primary-400">
                        <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary-400 text-xs font-bold text-chrome-900">{{ $i + 1 }}</span>
                        <span class="min-w-0 flex-1">{{ $item->label() }}</span>
                        <span class="shrink-0 text-xs font-semibold text-chrome-500">{{ __('Open') }} <span class="inline-block rtl:rotate-180">→</span></span>
                    </a>
                </li>
            @endforeach
        </ol>
    @endif
</div>
