@php
    $menuItem = 'flex w-full items-center gap-2 px-3 py-2 text-start text-xs font-medium text-chrome-800 hover:bg-chrome-50';
    $statusColours = [
        'new' => 'border-amber-400 text-amber-600',
        'active' => 'border-sky-400 text-sky-600',
        'done' => 'border-emerald-400 text-emerald-600',
        'rejected' => 'border-red-400 text-red-600',
    ];
    $tabs = ['open' => __('Still open'), 'done' => __('Done'), 'rejected' => __('Rejected')];
    // Sees other people's tasks: IT and the owner (every company), or a company's top manager (that company).
    $seesOthers = $actsEverywhere || $actsInCompany !== null;
    $sameNames = $people->countBy('name');
    // Nothing is being typed: keep the rows fresh, so a new task shows by itself.
    $quiet = ! $composing && $rejectingId === null && ! $showHandlerBox;
@endphp
<div class="mx-auto max-w-5xl p-4 sm:p-6" data-it-tasks {{ $quiet ? 'wire:poll.30s' : '' }}>
    <div class="mb-4 flex flex-wrap items-start gap-3">
        <div class="min-w-0 flex-1 basis-72">
            <h1 class="text-xl font-bold text-chrome-900">{{ __('IT Department tasks') }}</h1>
            <p class="text-sm text-chrome-500">
                {{ $seesOthers
                    ? __('Everything the team asked IT for. Start a task, answer it, then mark it Done, or reject it with a reason.')
                    : __('Send IT what you need here, with a picture, instead of a private message. You see your own tasks and IT’s answers.') }}
            </p>
        </div>
        @unless ($composing)
            <button type="button" wire:click="compose" class="o-btn-primary shrink-0" data-new-task>{{ __('New task') }}</button>
        @endunless
    </div>

    @if ($notice !== '')
        <p class="mb-4 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-it-notice>{{ $notice }}</p>
    @endif

    {{-- The owner chooses, once, who works as IT. Until then tasks come to the owner. --}}
    @if ($isOwner)
        @if ($showHandlerBox)
            <div class="mb-4 rounded-xl border bg-white p-4 {{ $handlers->isEmpty() ? 'border-amber-400' : 'border-chrome-200' }}" data-it-handlers>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Who handles IT tasks?') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">
                    {{ $handlers->isEmpty()
                        ? __('Nobody is chosen yet, so new tasks come to you. Choose the person who works as IT: they see every task, get the alerts and press the buttons.')
                        : __('These people see every task, get the alerts and may start, finish or reject a task. Everybody else sees only their own tasks.') }}
                </p>
                @if ($handlers->isNotEmpty())
                    <ul class="mt-3 divide-y divide-chrome-100">
                        @foreach ($handlers as $handler)
                            <li class="flex items-center gap-3 py-2 text-sm" wire:key="handler-{{ $handler->id }}" data-handler="{{ $handler->id }}">
                                <span class="min-w-0 flex-1 truncate font-medium text-chrome-900">{{ $handler->name }}</span>
                                <button type="button" wire:click="removeHandler({{ $handler->id }})"
                                        wire:confirm="{{ __('Take :name off IT tasks? They will see only their own tasks again.', ['name' => $handler->name]) }}"
                                        class="text-xs font-semibold text-red-600 hover:underline" data-remove-handler>{{ __('Remove') }}</button>
                            </li>
                        @endforeach
                    </ul>
                @endif
                <div class="mt-3 flex flex-wrap items-end gap-2">
                    <div class="min-w-0 flex-1 basis-56">
                        <label class="mb-1 block text-sm font-medium text-chrome-700" for="it-handler">{{ __('Add a person') }}</label>
                        <select id="it-handler" wire:model="newHandler" class="o-input w-full" data-handler-pick>
                            <option value="">{{ __('Choose a person') }}</option>
                            @foreach ($people as $person)
                                {{-- Two people can share a name: their sign-in tells them apart. --}}
                                <option value="{{ $person->id }}">{{ $person->name }}{{ ($sameNames[$person->name] ?? 1) > 1 && filled($person->email) ? ' (' . $person->email . ')' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="button" wire:click="addHandler" wire:loading.attr="disabled" wire:target="addHandler" class="o-btn-primary" data-add-handler>{{ __('Add') }}</button>
                    @if ($handlers->isNotEmpty())
                        <button type="button" wire:click="$set('choosingHandlers', false)" class="o-btn-ghost" data-close-handlers>{{ __('Close') }}</button>
                    @endif
                </div>
                @error('newHandler')
                    <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>
                @enderror
            </div>
        @else
            <p class="mb-4 text-xs text-chrome-500" data-it-handlers-line>
                {{ __('IT tasks are handled by: :names', ['names' => $handlers->pluck('name')->join(' · ')]) }}
                <button type="button" wire:click="$set('choosingHandlers', true)" class="ms-1 font-semibold text-primary-700 hover:underline" data-change-handlers>{{ __('Change who') }}</button>
            </p>
        @endif
    @endif

    @if ($composing)
        <form class="mb-4 rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5 sm:p-5"
              x-data="pictureUpload($wire, @js($uploader))" x-on:submit.prevent="submit('send')" x-on:paste="paste($event)" data-task-form>
            <h2 class="text-sm font-semibold text-chrome-800">{{ __('New task for IT') }}</h2>

            <label class="mb-1 mt-3 block text-sm font-medium text-chrome-700" for="it-description">{{ __('What do you need?') }}</label>
            <textarea id="it-description" wire:model="description" rows="4" dir="auto" maxlength="{{ \App\Erp\ItTasks\ItDesk::MAX_TEXT }}" class="o-input w-full placeholder:[unicode-bidi:plaintext]"
                      placeholder="{{ __('Example: the printer at the front desk does not print and shows a red light.') }}" data-task-description></textarea>
            @error('description')
                <p class="mt-1 text-xs font-medium text-red-600" data-task-error>{{ $message }}</p>
            @enderror

            <p class="mb-1.5 mt-3 text-sm font-medium text-chrome-700">{{ __('Pictures, if they help') }}</p>
            @include('livewire.it-tasks.partials.pictures')

            <div class="mt-4 flex flex-wrap items-center gap-2">
                <button type="submit" class="o-btn-primary" :disabled="busy || sending" data-send-task>
                    <span x-show="!busy">{{ __('Send to IT') }}</span>
                    <span x-show="busy" x-cloak>{{ __('Wait, the pictures are still going up…') }}</span>
                </button>
                <button type="button" wire:click="cancelCompose" class="o-btn-ghost" data-cancel-task>{{ __('Cancel') }}</button>
            </div>
        </form>
    @endif

    <div class="mb-3 flex flex-wrap gap-2">
        @foreach ($tabs as $key => $label)
            <button type="button" wire:click="show('{{ $key }}')" data-tab="{{ $key }}" aria-pressed="{{ $tab === $key ? 'true' : 'false' }}"
                    class="rounded-full px-3 py-1.5 text-xs font-semibold transition {{ $tab === $key ? 'bg-primary-400 text-chrome-900' : 'bg-white text-chrome-700 ring-1 ring-chrome-200 hover:bg-chrome-100' }}">
                {{ $label }} <span class="ms-1 opacity-70">{{ $counts[$key] }}</span>
            </button>
        @endforeach
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-task-list>
        @forelse ($tasks as $task)
            @php
                $statusClass = $statusColours[$task->status] ?? 'border-chrome-300 text-chrome-600';
                $isMine = $myId > 0 && $task->user_id === $myId;
                $mayAct = $actsEverywhere || ($actsInCompany !== null && $task->workspace_id === $actsInCompany);
                $isNews = in_array($task->id, $news, true);
                $openUrl = route('it_tasks.show', ['task' => $task->id]);
            @endphp
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-chrome-100 px-4 py-3 last:border-b-0" wire:key="it-task-{{ $task->id }}" data-task-row="{{ $task->id }}">
                <a href="{{ $openUrl }}" wire:navigate class="group min-w-0 flex-1 basis-64">
                    <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-chrome-500">
                        <span class="font-semibold text-chrome-700">#{{ $task->id }}</span>
                        @if ($seesOthers)
                            <span class="font-medium text-chrome-700" data-task-sender>{{ $isMine ? __('You') : ($task->requester?->name ?? __('Removed account')) }}</span>
                        @endif
                        {{-- One list for every company: say which one the task came from. --}}
                        @if ($showCompany && $task->workspace_name)
                            <span class="whitespace-nowrap rounded border border-chrome-200 px-1.5 py-0.5 text-[11px] font-medium text-chrome-600" data-task-company>{{ $task->workspace_name }}</span>
                        @endif
                        <bdi class="whitespace-nowrap">{{ $task->created_at?->diffForHumans() }}</bdi>
                        @if ($task->files_count > 0)
                            <span class="whitespace-nowrap">{{ trans_choice('{1} :count picture|[2,*] :count pictures', $task->files_count, ['count' => $task->files_count]) }}</span>
                        @endif
                        @if ($isNews)
                            <span class="rounded-full bg-red-500 px-2 py-0.5 text-[11px] font-semibold text-white" data-task-news>{{ $isMine ? __('New answer') : __('New') }}</span>
                        @endif
                    </span>
                    <span class="mt-1 line-clamp-2 block whitespace-pre-line text-sm text-chrome-900 group-hover:text-primary-700" dir="auto">{{ $task->description }}</span>
                </a>
                <span class="shrink-0 rounded-full border px-2.5 py-0.5 text-xs font-semibold {{ $statusClass }}" data-task-status="{{ $task->status }}">{{ $task->statusLabel() }}</span>
                @if ($mayAct)
                    <div class="flex shrink-0 items-center gap-2">
                        {{-- The one next step. Everything else is under the three dots. --}}
                        @if ($task->status === 'new')
                            <button type="button" wire:click="start({{ $task->id }})" wire:loading.attr="disabled" wire:target="start" class="o-btn-primary text-xs" data-start-task>{{ __('Start task') }}</button>
                        @elseif ($task->status === 'active')
                            <button type="button" wire:click="finish({{ $task->id }})" wire:loading.attr="disabled" wire:target="finish" class="o-btn-primary text-xs" data-finish-task>{{ __('Done') }}</button>
                        @else
                            <a href="{{ $openUrl }}" wire:navigate class="o-btn-ghost text-xs" data-open-task>{{ __('Open') }}</a>
                        @endif
                        <x-dots-menu>
                            <a href="{{ $openUrl }}#reply" wire:navigate @click="open = false" class="{{ $menuItem }}" data-reply-task>{{ __('Reply') }}</a>
                            @if ($task->status === 'new')
                                <button type="button" @click="open = false" wire:click="finish({{ $task->id }})" class="{{ $menuItem }}" data-finish-now>{{ __('Done (it is finished already)') }}</button>
                            @endif
                            @if ($task->isOpen())
                                <button type="button" @click="open = false" wire:click="askReject({{ $task->id }})" class="{{ $menuItem }} text-red-600" data-reject-task>{{ __('Reject') }}</button>
                            @else
                                <button type="button" @click="open = false" wire:click="reopen({{ $task->id }})" class="{{ $menuItem }}" data-reopen-task>{{ __('Open again') }}</button>
                            @endif
                        </x-dots-menu>
                    </div>
                @else
                    <a href="{{ $openUrl }}" wire:navigate class="o-btn-ghost shrink-0 text-xs" data-open-task>{{ __('Open') }}</a>
                @endif
            </div>
        @empty
            <p class="p-6 text-center text-sm text-chrome-500" data-no-tasks>
                @if ($tab === 'open')
                    {{ $seesOthers ? __('Nothing is waiting. A new task from the team shows here by itself.') : __('You have no open task with IT. Press "New task" to send one.') }}
                @elseif ($tab === 'done')
                    {{ __('No finished tasks yet.') }}
                @else
                    {{ __('No rejected tasks.') }}
                @endif
            </p>
        @endforelse
    </div>

    <div class="mt-4">{{ $tasks->links('vendor.pagination.compact') }}</div>

    @include('livewire.it-tasks.partials.reject-dialog')
</div>
