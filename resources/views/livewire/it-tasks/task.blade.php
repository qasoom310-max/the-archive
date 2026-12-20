@php
    $statusColours = [
        'new' => 'border-amber-400 text-amber-600',
        'active' => 'border-sky-400 text-sky-600',
        'done' => 'border-emerald-400 text-emerald-600',
        'rejected' => 'border-red-400 text-red-600',
    ];
    $statusClass = $statusColours[$task->status] ?? 'border-chrome-300 text-chrome-600';
    $isMine = $myId > 0 && $task->user_id === $myId;
    $sender = $isMine ? __('You') : ($task->requester?->name ?? __('Removed account'));
    $when = static fn (?\Illuminate\Support\Carbon $at): string => $at !== null ? $at->isoFormat('DD-MMM-YYYY, h:mm A') : '';
    $picture = static fn ($file): string => route('it_tasks.picture', ['file' => $file->id]);
@endphp
<div class="mx-auto max-w-3xl p-4 sm:p-6" x-data="{ zoom: null }" data-it-task="{{ $task->id }}">
    <x-form-breadcrumb :parent="__('IT Department tasks')" :parent-url="route('it_tasks.index')" :current="__('Task :number', ['number' => '#' . $task->id])" />

    @if ($notice !== '')
        <p class="mb-4 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-it-notice>{{ $notice }}</p>
    @endif

    {{-- 1. What was asked, and where it stands. --}}
    <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5 sm:p-5" data-task-card>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <span class="rounded-full border px-2.5 py-0.5 text-xs font-semibold {{ $statusClass }}" data-task-status="{{ $task->status }}">{{ $task->statusLabel() }}</span>
            <p class="min-w-0 flex-1 basis-56 text-xs text-chrome-500">
                {{ __('Sent by :name', ['name' => $sender]) }}
                @if ($showCompany && $task->workspace_name)
                    · <span data-task-company>{{ $task->workspace_name }}</span>
                @endif
                · <bdi class="whitespace-nowrap">{{ $when($task->created_at) }}</bdi>
                @if ($task->handler !== null && $task->status !== 'new')
                    · {{ __('Handled by :name', ['name' => $myId > 0 && $task->handled_by_user_id === $myId ? __('You') : $task->handler->name]) }}
                @endif
            </p>
        </div>

        <p class="mt-3 whitespace-pre-line break-words text-sm text-chrome-900" dir="auto" data-task-text>{{ $task->description }}</p>

        @if ($task->files->isNotEmpty())
            <div class="mt-3 flex flex-wrap gap-2" data-task-pictures>
                @foreach ($task->files as $file)
                    <button type="button" @click="zoom = @js($picture($file))" class="overflow-hidden rounded-lg ring-1 ring-chrome-200 transition hover:ring-primary-400" wire:key="picture-{{ $file->id }}">
                        <img src="{{ $picture($file) }}" alt="{{ __('Picture :number', ['number' => $loop->iteration]) }}" loading="lazy" class="size-24 object-cover sm:size-28">
                    </button>
                @endforeach
            </div>
        @endif

        @if ($task->status === 'rejected' && filled($task->reject_reason))
            <p class="mt-3 rounded-lg border border-red-400 px-3 py-2 text-sm text-red-600" dir="auto" data-reject-reason-shown><span class="font-semibold">{{ __('Rejected:') }}</span> {{ $task->reject_reason }}</p>
        @endif

        @if ($mayAct)
            <div class="mt-4 flex flex-wrap items-center gap-2 border-t border-chrome-100 pt-4" data-task-actions>
                @if ($task->status === 'new')
                    <button type="button" wire:click="start({{ $task->id }})" wire:loading.attr="disabled" wire:target="start" class="o-btn-primary" data-start-task>{{ __('Start (make it Active)') }}</button>
                @endif
                @if ($task->isOpen())
                    <button type="button" wire:click="finish({{ $task->id }})" wire:loading.attr="disabled" wire:target="finish" class="{{ $task->status === 'active' ? 'o-btn-primary' : 'o-btn-ghost' }}" data-finish-task>{{ __('Done') }}</button>
                    <button type="button" wire:click="askReject({{ $task->id }})" class="o-btn-ghost text-red-600" data-reject-task>{{ __('Reject') }}</button>
                @else
                    <button type="button" wire:click="reopen({{ $task->id }})" wire:loading.attr="disabled" wire:target="reopen" class="o-btn-ghost" data-reopen-task>{{ __('Open again') }}</button>
                @endif
                <a href="#reply" class="o-btn-ghost" data-reply-jump>{{ __('Reply') }}</a>
            </div>
        @endif
    </div>

    {{-- 2. Everything that happened since, oldest first. --}}
    @if ($task->messages->isNotEmpty())
        <ol class="mt-4 space-y-3" data-task-history>
            @foreach ($task->messages as $message)
                @php
                    $author = $myId > 0 && $message->user_id === $myId ? __('You') : ($message->author?->name ?? __('Removed account'));
                    // What each change of status reads as in the history.
                    $event = match ($message->status) {
                        'active' => __(':name started it', ['name' => $author]),
                        'done' => __(':name marked it Done', ['name' => $author]),
                        'rejected' => __(':name rejected it', ['name' => $author]),
                        'reopened' => __(':name opened it again', ['name' => $author]),
                        default => $author,
                    };
                @endphp
                @if ($message->kind === 'status')
                    <li class="px-1 text-xs text-chrome-500" wire:key="message-{{ $message->id }}" data-history-status="{{ $message->status }}">
                        <span class="font-medium text-chrome-700">{{ $event }}</span>
                        · <bdi class="whitespace-nowrap">{{ $when($message->created_at) }}</bdi>
                        @if ($message->status === 'rejected' && filled($message->body))
                            <span class="mt-0.5 block text-chrome-600" dir="auto">{{ $message->body }}</span>
                        @endif
                    </li>
                @else
                    <li class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5 {{ $message->user_id === $task->user_id ? '' : 'border-s-4 border-primary-400' }}" wire:key="message-{{ $message->id }}" data-history-reply>
                        <p class="text-xs text-chrome-500"><span class="font-semibold text-chrome-800">{{ $author }}</span> · <bdi class="whitespace-nowrap">{{ $when($message->created_at) }}</bdi></p>
                        @if (filled($message->body))
                            <p class="mt-1.5 whitespace-pre-line break-words text-sm text-chrome-900" dir="auto">{{ $message->body }}</p>
                        @endif
                        @if ($message->files->isNotEmpty())
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach ($message->files as $file)
                                    <button type="button" @click="zoom = @js($picture($file))" class="overflow-hidden rounded-lg ring-1 ring-chrome-200 transition hover:ring-primary-400" wire:key="picture-{{ $file->id }}">
                                        <img src="{{ $picture($file) }}" alt="{{ __('Picture :number', ['number' => $loop->iteration]) }}" loading="lazy" class="size-24 object-cover">
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </li>
                @endif
            @endforeach
        </ol>
    @endif

    {{-- 3. The reply box: the person who asked, IT and the owner. --}}
    <form id="reply" class="mt-4 scroll-mt-24 rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5 sm:p-5"
          x-data="pictureUpload($wire, @js($uploader))" x-on:submit.prevent="submit('sendReply')" x-on:paste="paste($event)"
          x-on:it-pictures-reset.window="reset()"
          x-init="if (window.location.hash === '#reply') $nextTick(() => { $el.scrollIntoView({ block: 'center' }); $el.querySelector('textarea').focus(); })"
          data-reply-form>
        <label class="mb-1 block text-sm font-medium text-chrome-700" for="it-reply">{{ $isMine ? __('Reply to IT') : __('Reply to :name', ['name' => $task->requester?->name ?? __('the person who asked')]) }}</label>
        <textarea id="it-reply" wire:model="reply" rows="3" dir="auto" maxlength="{{ \App\Erp\ItTasks\ItDesk::MAX_TEXT }}" class="o-input w-full" data-reply-text></textarea>
        @error('reply')
            <p class="mt-1 text-xs font-medium text-red-600" data-reply-error>{{ $message }}</p>
        @enderror

        <div class="mt-3">
            @include('livewire.it-tasks.partials.pictures')
        </div>

        <div class="mt-4">
            <button type="submit" class="o-btn-primary" :disabled="busy || sending" data-send-reply>
                <span x-show="!busy">{{ __('Send reply') }}</span>
                <span x-show="busy" x-cloak>{{ __('Wait, the pictures are still going up…') }}</span>
            </button>
        </div>
    </form>

    {{-- A picture, large. Press anywhere to close. --}}
    <div x-show="zoom !== null" x-cloak x-transition.opacity @click="zoom = null" @keydown.escape.window="zoom = null"
         class="fixed inset-0 z-[60] flex flex-col items-center justify-center gap-3 bg-chrome-900/90 p-4" data-picture-zoom>
        <img :src="zoom" alt="" class="max-h-[82vh] max-w-full rounded-lg object-contain">
        <span class="flex items-center gap-4 text-xs font-semibold text-white">
            <a :href="zoom" target="_blank" rel="noopener" @click.stop class="underline">{{ __('Open full size') }}</a>
            <span>{{ __('Press anywhere to close') }}</span>
        </span>
    </div>

    @include('livewire.it-tasks.partials.reject-dialog')
</div>
