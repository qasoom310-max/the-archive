@php
    $size = static function (int $b): string {
        return $b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : number_format(max(1, $b / 1024), 0) . ' KB';
    };
    $steps = [
        ['now' => true, 'title' => __('Learn from your chats'), 'text' => __('Upload Wanaan\'s WhatsApp chat history below. Abdullah reads it and writes a playbook: the questions customers ask, how the team answers and in what words. Names and phone numbers are left out. You read the playbook and approve it before he uses it.')],
        ['now' => false, 'title' => __('Answer questions on wanaan-bh.com'), 'text' => __('A chat on the website. Prices come only from the ERP (website fares), never from old chats. When he is not sure, he hands the customer to the team.')],
        ['now' => false, 'title' => __('Take booking requests'), 'text' => __('He collects the details and may lower the price only inside the limit you set. The request is emailed to the team, who call the customer and confirm. It is marked as Abdullah\'s sale.')],
        ['now' => false, 'title' => __('Daily review'), 'text' => __('A box in the ERP with his chats. Chats are deleted after 3 days unless you save them. When you mark an answer wrong and write the right one, it becomes a lesson he follows from then on.')],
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
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-bold {{ $step['now'] ? 'bg-primary-400 text-chrome-900' : 'bg-chrome-100 text-chrome-500' }}">{{ $i + 1 }}</span>
                    <div>
                        <p class="text-sm font-semibold {{ $step['now'] ? 'text-chrome-900' : 'text-chrome-500' }}">
                            {{ $step['title'] }}
                            @if ($step['now'])
                                <span class="ms-1 rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-800">{{ __('Now') }}</span>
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
