@php
    $size = static function (int $b): string {
        return $b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : number_format(max(1, $b / 1024), 0) . ' KB';
    };
    $steps = [
        ['state' => 'done', 'title' => __('Learn from your chats'), 'text' => __('Done: Abdullah\'s playbook was built from 246 real conversations. Prices come only from the ERP, never from old chats.')],
        ['state' => 'done', 'title' => __('Answer customers on wanaan-bh.com'), 'text' => __('He answers in Arabic or English like your team, prices from the fares page, and hands over to WhatsApp when he should.')],
        ['state' => 'done', 'title' => __('Take bookings for approval'), 'text' => __('He registers the booking in Limousine → Bookings as Abdullah\'s sale. The team approves it and the customer gets the Tap link in the chat and by email.')],
        ['state' => 'coming', 'title' => __('Daily review and lessons'), 'text' => __('Comments on his chats that become lessons. For now: answer his questions below and save the chats you want to keep.')],
    ];
@endphp

<div class="mx-auto max-w-4xl p-4 sm:p-6">
    <div class="mb-5">
        <h1 class="text-xl font-bold text-chrome-900">{{ __('Settings') }}</h1>
        <p class="text-sm text-chrome-500">{{ __('Abdullah on the website — he answers customers on wanaan-bh.com the way your team does.') }}</p>
    </div>

    @include('partials.settings-nav', ['active' => 'abdullah'])

    <a href="{{ url('/app/settings/abdullah') }}" wire:navigate class="mb-4 inline-flex items-center gap-1 text-xs font-medium text-primary-700 hover:underline">← {{ __('Abdullah') }}</a>

    {{-- The road: where this is going. --}}
    <div class="mb-5 rounded-xl bg-white p-6 shadow-sm ring-1 ring-chrome-900/5" data-website-steps>
        <h2 class="text-sm font-semibold text-chrome-800">{{ __('The plan') }}</h2>
        <ol class="mt-4 space-y-4">
            @foreach ($steps as $i => $step)
                <li class="flex gap-3">
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-bold {{ $step['state'] === 'done' ? 'bg-primary-400 text-chrome-900' : 'bg-chrome-100 text-chrome-500' }}">{{ $i + 1 }}</span>
                    <div>
                        <p class="text-sm font-semibold {{ $step['state'] === 'done' ? 'text-chrome-900' : 'text-chrome-500' }}">
                            {{ $step['title'] }}
                            @if ($step['state'] === 'done')
                                <span class="ms-1 rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-semibold text-emerald-800">{{ __('Ready') }}</span>
                            @else
                                <span class="ms-1 rounded-full bg-chrome-100 px-2 py-0.5 text-[11px] font-medium text-chrome-500">{{ __('Coming') }}</span>
                            @endif
                        </p>
                        <p class="mt-0.5 text-xs text-chrome-500">{{ $step['text'] }}</p>
                    </div>
                </li>
            @endforeach
        </ol>
    </div>

    @if ($webReady)
        {{-- On / off and where the team is reached. --}}
        <form wire:submit="saveWeb" class="mb-5 rounded-xl bg-white p-6 shadow-sm ring-1 ring-chrome-900/5" data-web-switch>
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="text-sm font-semibold text-chrome-800">{{ __('Abdullah answers on the website') }}</h2>
                    <p class="mt-0.5 text-xs text-chrome-500">{{ __('Off: the chat box on wanaan-bh.com only shows your WhatsApp button.') }}</p>
                </div>
                <label class="inline-flex cursor-pointer items-center gap-2">
                    <input type="checkbox" wire:model="webEnabled" class="peer sr-only">
                    <span class="relative h-6 w-11 rounded-full bg-chrome-200 transition peer-checked:bg-primary-500 after:absolute after:start-0.5 after:top-0.5 after:size-5 after:rounded-full after:bg-white after:transition peer-checked:after:translate-x-5 rtl:peer-checked:after:-translate-x-5"></span>
                </label>
            </div>
            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <label class="block text-xs font-medium text-chrome-700">{{ __('Team email (approvals and hand-overs)') }}
                    <input type="email" wire:model="teamEmail" dir="ltr" class="o-input mt-1 w-full">
                    @error('teamEmail')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                </label>
                <label class="block text-xs font-medium text-chrome-700">{{ __('Office WhatsApp for customers') }}
                    <input type="text" wire:model="whatsapp" dir="ltr" class="o-input mt-1 w-full">
                    @error('whatsapp')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                </label>
            </div>
            <p class="mt-3 text-xs text-chrome-500">{{ __('Each customer gets up to 25 messages, then the team takes over on WhatsApp. A safety limit stops all AI replies for the day if spam ever runs up the cost.') }}</p>
            <div class="mt-4"><button type="submit" class="o-btn-primary">{{ __('Save') }}</button></div>
        </form>

        {{-- Questions Abdullah could not answer. --}}
        <div class="mb-5 rounded-xl bg-white p-6 shadow-sm ring-1 ring-chrome-900/5" data-web-questions>
            <h2 class="text-sm font-semibold text-chrome-800">{{ __('Abdullah\'s questions') }}</h2>
            <p class="mt-0.5 text-xs text-chrome-500">{{ __('Things customers asked that he did not know. Write the right answer and he uses it from then on. Your answers never change prices or your rules.') }}</p>
            @if ($questions->isEmpty())
                <p class="mt-4 text-sm text-chrome-400">{{ __('No questions yet.') }}</p>
            @else
                <ul class="mt-4 space-y-4">
                    @foreach ($questions as $q)
                        <li class="rounded-lg p-3 ring-1 {{ $q->answer === null ? 'bg-amber-50 ring-amber-200' : 'ring-chrome-200' }}" data-question="{{ $q->id }}">
                            <p class="text-sm font-medium text-chrome-900">{{ $q->question }}</p>
                            <textarea wire:model="answers.{{ $q->id }}" rows="2" maxlength="1000" class="o-input mt-2 w-full" placeholder="{{ __('The answer Abdullah should give…') }}"></textarea>
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <button type="button" wire:click="answer({{ $q->id }})" class="o-btn-primary">{{ $q->answer === null ? __('Teach Abdullah') : __('Update answer') }}</button>
                                @if ($q->answer !== null)
                                    <button type="button" wire:click="toggleAnswer({{ $q->id }})" class="o-btn-ghost">{{ $q->active ? __('Stop using it') : __('Use it again') }}</button>
                                @endif
                                <button type="button" wire:click="dropQuestion({{ $q->id }})" wire:confirm="{{ __('Delete this question?') }}" class="o-btn-ghost text-red-700">{{ __('Delete') }}</button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        {{-- The chats themselves. --}}
        <div class="mb-5 rounded-xl bg-white p-6 shadow-sm ring-1 ring-chrome-900/5" data-web-chats>
            <h2 class="text-sm font-semibold text-chrome-800">{{ __('Website chats') }}</h2>
            <p class="mt-0.5 text-xs text-chrome-500">{{ __('Deleted after :days days unless you save them.', ['days' => $keepDays]) }}</p>
            @if ($chats->isEmpty())
                <p class="mt-4 text-sm text-chrome-400">{{ __('No chats yet.') }}</p>
            @else
                <ul class="mt-4 divide-y divide-chrome-100">
                    @foreach ($chats as $c)
                        <li class="py-3" data-web-chat="{{ $c->id }}">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <button type="button" wire:click="showChat({{ $c->id }})" class="min-w-0 text-start">
                                    <span class="text-sm font-medium text-chrome-900">{{ $c->customer_name ?: __('Visitor') }}</span>
                                    <span class="ms-2 text-xs text-chrome-500">{{ $c->updated_at?->diffForHumans() }} · {{ __(':n messages', ['n' => $c->customer_messages]) }}</span>
                                    <span class="ms-2 rounded-full px-2 py-0.5 text-[11px] font-semibold {{ match ($c->status) { 'booked' => 'bg-emerald-100 text-emerald-800', 'handed_over' => 'bg-amber-100 text-amber-800', default => 'bg-chrome-100 text-chrome-600' } }}">{{ match ($c->status) { 'booked' => __('Booked'), 'handed_over' => __('With the team'), default => __('Open') } }}</span>
                                </button>
                                <button type="button" wire:click="toggleSaved({{ $c->id }})" class="text-xs font-medium {{ $c->saved ? 'text-primary-700' : 'text-chrome-500' }} hover:underline">{{ $c->saved ? __('Saved ✓') : __('Save') }}</button>
                            </div>
                            @if ($c->status === 'handed_over' && $c->handover_reason)
                                <p class="mt-1 text-xs font-medium text-amber-800" data-handover-reason>{{ __('Why he handed over: :reason', ['reason' => $c->handover_reason]) }}</p>
                            @endif
                            @if ($c->summary)
                                <p class="mt-1 text-xs text-chrome-600">{{ $c->summary }}</p>
                            @endif
                            @if ($openChat === $c->id)
                                <div class="mt-3 space-y-2 rounded-lg bg-chrome-50 p-3" data-web-transcript>
                                    @foreach ($transcript as $m)
                                        <div class="flex {{ $m->role === 'customer' ? 'justify-start' : 'justify-end' }}">
                                            <p class="max-w-[85%] whitespace-pre-line rounded-lg px-3 py-2 text-sm {{ $m->role === 'customer' ? 'bg-white text-chrome-800 ring-1 ring-chrome-200' : 'bg-primary-100 text-chrome-900' }}">{{ $m->body }}@if ($m->link)<br><span class="text-xs text-chrome-500" dir="ltr">{{ $m->link }}</span>@endif</p>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    {{-- Step 1: the chat history. --}}
    <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-chrome-900/5" data-chat-history
        x-data="{
            busy: false, progress: 0, error: '', done: '',
            async send(file) {
                this.error = ''; this.done = '';
                const ext = file.name.split('.').pop().toLowerCase();
                if (! ['json', 'txt', 'zip', 'csv'].includes(ext)) { this.error = @js(__('Only a chat export (.json, .txt, .zip or .csv) can be uploaded.')); return; }
                if (file.size > {{ $maxBytes }}) { this.error = @js(__('This file is too big. Export the chat without media.')); return; }
                this.busy = true; this.progress = 0;
                const size = {{ $chunkBytes }};
                const total = Math.max(1, Math.ceil(file.size / size));
                const id = crypto.randomUUID();
                const token = document.querySelector('meta[name=csrf-token]').content;
                try {
                    for (let i = 0; i < total; i++) {
                        const body = new FormData();
                        body.append('upload', id); body.append('index', i); body.append('total', total);
                        body.append('name', file.name);
                        body.append('chunk', file.slice(i * size, (i + 1) * size), 'piece');
                        const res = await fetch(@js(route('abdullah.chat-upload')), { method: 'POST', body, headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' } });
                        if (! res.ok) { const j = await res.json().catch(() => ({})); throw new Error(j.message || @js(__('The upload went wrong. Please try again.'))); }
                        this.progress = Math.round(((i + 1) / total) * 100);
                    }
                    this.done = file.name;
                    $wire.$refresh();
                } catch (e) { this.error = e.message; }
                this.busy = false;
            },
            async pick(ev) { for (const f of ev.target.files) { await this.send(f); } ev.target.value = ''; }
        }">
        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Chat history') }}</h2>
        <p class="mt-0.5 text-xs text-chrome-500">{{ __('Upload the chats your team had with customers. You can upload many files, one chat each or a .zip with many.') }}</p>

        <p class="mt-3 rounded-lg bg-emerald-50 p-3 text-xs text-emerald-800 ring-1 ring-emerald-200" data-json-best>{{ __('If your export tool offers JSON, choose JSON: it keeps who wrote each message and when. Excel and HTML are not accepted.') }}</p>

        <div class="mt-3 rounded-lg bg-chrome-50 p-4 text-xs text-chrome-600">
            <p class="font-semibold text-chrome-700">{{ __('How to export a chat from WhatsApp') }}</p>
            <ol class="mt-1 list-decimal space-y-0.5 ps-5">
                <li>{{ __('Open the chat with the customer.') }}</li>
                <li>{{ __('Tap the name at the top (iPhone) or ⋮ then More (Android).') }}</li>
                <li>{{ __('Tap Export chat, then choose Without media.') }}</li>
                <li>{{ __('Save the file, then upload it here.') }}</li>
            </ol>
        </div>

        <div class="mt-3 flex items-start gap-2 rounded-lg bg-amber-50 p-3 text-xs text-amber-800 ring-1 ring-amber-200">
            <span aria-hidden="true">🔒</span>
            <p>{{ __('These files hold customers\' names and numbers. They are kept private: only you can upload or delete them, they are never shown on the website, and Abdullah learns from them without repeating anyone\'s details.') }}</p>
        </div>

        <label class="mt-4 flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-chrome-200 px-4 py-8 text-center hover:border-primary-400 hover:bg-primary-50/40"
            :class="busy && 'pointer-events-none opacity-60'" data-chat-upload>
            <svg class="h-8 w-8 text-chrome-400" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5m-13.5-9L12 3m0 0 4.5 4.5M12 3v13.5"/></svg>
            <span class="mt-2 text-sm font-semibold text-chrome-700">{{ __('Choose chat files') }}</span>
            <span class="text-xs text-chrome-400">{{ __('.json (best), .txt, .zip or .csv, up to :size each', ['size' => $size($maxBytes)]) }}</span>
            <input type="file" class="hidden" accept=".json,.txt,.zip,.csv,application/json,text/plain,text/csv,application/zip" multiple x-on:change="pick($event)">
        </label>

        <div x-show="busy" x-cloak class="mt-3">
            <div class="h-2 overflow-hidden rounded-full bg-chrome-100"><div class="h-full bg-primary-400 transition-all" :style="`width: ${progress}%`"></div></div>
            <p class="mt-1 text-xs text-chrome-500">{{ __('Uploading…') }} <span x-text="progress + '%'"></span></p>
        </div>
        <p x-show="error" x-cloak x-text="error" class="mt-3 text-sm text-red-600"></p>
        <p x-show="done" x-cloak class="mt-3 text-sm text-emerald-700">✓ {{ __('Uploaded:') }} <span x-text="done"></span></p>

        <div class="mt-5">
            @if ($sources->isEmpty())
                <p class="text-sm text-chrome-500" data-no-chats>{{ __('No chat history uploaded yet.') }}</p>
            @else
                <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __(':count files', ['count' => $sources->count()]) }} · {{ $size((int) $sources->sum('size')) }}</p>
                <ul class="divide-y divide-chrome-100 rounded-lg ring-1 ring-chrome-200">
                    @foreach ($sources as $source)
                        <li class="flex items-center justify-between gap-3 px-4 py-2.5" data-chat-source>
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-chrome-800">{{ $source->original_name }}</p>
                                <p class="text-xs text-chrome-500">{{ $size($source->size) }} · {{ $source->created_at?->isoFormat('D MMM YYYY, HH:mm') }}@if ($source->uploader) · {{ $source->uploader->name }}@endif</p>
                            </div>
                            <button type="button" wire:click="remove({{ $source->id }})" wire:confirm="{{ __('Delete this chat file? It cannot be brought back.') }}"
                                class="shrink-0 rounded-lg px-2 py-1 text-xs font-medium text-red-600 hover:bg-red-50">{{ __('Delete') }}</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</div>
