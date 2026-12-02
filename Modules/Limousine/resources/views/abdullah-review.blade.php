<div class="mx-auto max-w-4xl p-4 sm:p-6">
    <x-page-header :title="__('Abdullah\'s chats')" :subtitle="__('His chats on wanaan-bh.com. Write a comment under a chat and he follows it from then on.')" icon="quote" accent="indigo" />

    {{-- Questions he could not answer. --}}
    <section class="mb-5 rounded-xl bg-white p-6 shadow-sm ring-1 ring-chrome-900/5" data-review-questions>
        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Abdullah\'s questions') }}</h2>
        <p class="mt-0.5 text-xs text-chrome-500">{{ __('Things customers asked that he did not know. Write the right answer and he uses it from then on. Your answers never change prices or your rules.') }}</p>
        @if ($questions->isEmpty())
            <p class="mt-4 text-sm text-chrome-400">{{ __('No questions yet.') }}</p>
        @else
            <ul class="mt-4 space-y-4">
                @foreach ($questions as $q)
                    <li class="rounded-lg p-3 ring-1 {{ $q->answer === null ? 'bg-amber-50 ring-amber-200' : 'ring-chrome-200' }}" data-question="{{ $q->id }}">
                        <p class="text-sm font-medium text-chrome-900">{{ $q->question }}</p>
                        <textarea wire:model="answers.{{ $q->id }}" rows="2" maxlength="1000" dir="auto" class="o-input mt-2 w-full" placeholder="{{ __('The answer Abdullah should give…') }}"></textarea>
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
    </section>

    {{-- The chats, each with a comment box. --}}
    <section class="mb-5 rounded-xl bg-white p-6 shadow-sm ring-1 ring-chrome-900/5" data-review-chats>
        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Website chats') }}</h2>
        <p class="mt-0.5 text-xs text-chrome-500">{{ __('Deleted after :days days unless you save them. A chat you comment on is saved.', ['days' => $keepDays]) }}</p>
        @if ($chats->isEmpty())
            <p class="mt-4 text-sm text-chrome-400">{{ __('No chats yet.') }}</p>
        @else
            <ul class="mt-4 divide-y divide-chrome-100">
                @foreach ($chats as $c)
                    <li class="py-4" data-review-chat="{{ $c->id }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <button type="button" wire:click="showChat({{ $c->id }})" class="min-w-0 text-start">
                                <span class="text-sm font-medium text-chrome-900">{{ $c->customer_name ?: __('Visitor') }}</span>
                                @php($lastAt = $c->messages_max_created_at ? \Illuminate\Support\Carbon::parse($c->messages_max_created_at)->timezone(config('app.timezone')) : $c->created_at)
                                <span class="ms-2 text-xs text-chrome-500" data-last-message>{{ $lastAt?->format('j M, H:i') }} ({{ $lastAt?->diffForHumans() }}) · {{ __(':n messages', ['n' => $c->customer_messages]) }}</span>
                                <span class="ms-2 rounded-full px-2 py-0.5 text-[11px] font-semibold {{ match ($c->status) { 'booked' => 'bg-emerald-100 text-emerald-800', 'handed_over' => 'bg-amber-100 text-amber-800', default => 'bg-chrome-100 text-chrome-600' } }}">{{ match ($c->status) { 'booked' => __('Booked'), 'handed_over' => __('With the team'), default => __('Open') } }}</span>
                                <span class="ms-2 text-xs font-medium text-primary-700">{{ $openChat === $c->id ? __('Hide chat') : __('Read chat') }}</span>
                            </button>
                            <button type="button" wire:click="toggleSaved({{ $c->id }})" class="text-xs font-medium {{ $c->saved ? 'text-primary-700' : 'text-chrome-500' }} hover:underline">{{ $c->saved ? __('Saved ✓') : __('Save') }}</button>
                        </div>
                        @if ($c->status === 'handed_over' && $c->handover_reason)
                            <p class="mt-1 text-xs font-medium text-amber-800">{{ __('Why he handed over: :reason', ['reason' => $c->handover_reason]) }}</p>
                        @endif
                        @if ($c->summary)
                            <p class="mt-1 text-xs text-chrome-600">{{ $c->summary }}</p>
                        @endif

                        @if ($openChat === $c->id)
                            <div class="mt-3 max-h-96 space-y-2 overflow-y-auto rounded-lg bg-chrome-50 p-3" data-review-transcript>
                                @foreach ($transcript as $m)
                                    <div class="flex {{ $m->role === 'customer' ? 'justify-start' : 'justify-end' }}">
                                        <p dir="auto" class="max-w-[85%] whitespace-pre-line rounded-lg px-3 py-2 text-sm {{ $m->role === 'customer' ? 'bg-white text-chrome-800 ring-1 ring-chrome-200' : 'bg-primary-100 text-chrome-900' }}">{{ str_replace('*', '', $m->body) }}@if ($m->link)<br><span class="text-xs text-chrome-500" dir="ltr">{{ $m->link }}</span>@endif</p>
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        @foreach ($chatLessons->get($c->id, collect()) as $l)
                            <p class="mt-2 rounded-md bg-emerald-50 px-2.5 py-1.5 text-xs text-emerald-900 ring-1 ring-emerald-200">✓ {{ $l->lesson }}</p>
                        @endforeach

                        <div class="mt-2 flex items-start gap-2">
                            <textarea wire:model="comments.{{ $c->id }}" rows="1" maxlength="600" dir="auto" class="o-input min-h-[38px] flex-1 resize-y text-sm" placeholder="{{ __('Comment: what should Abdullah do differently?') }}"></textarea>
                            <button type="button" wire:click="comment({{ $c->id }})" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-review-comment>{{ __('Teach Abdullah') }}</button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    {{-- Every lesson, to correct or stop. --}}
    <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-chrome-900/5" data-review-lessons>
        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Lessons') }}</h2>
        <p class="mt-0.5 text-xs text-chrome-500">{{ __('What Abdullah follows in every chat. Lessons never change prices, discounts or your rules.') }}</p>
        @if ($lessonRows->isEmpty())
            <p class="mt-4 text-sm text-chrome-400">{{ __('No lessons yet. Comment on a chat to add one.') }}</p>
        @else
            <ul class="mt-4 space-y-3">
                @foreach ($lessonRows as $l)
                    <li class="rounded-lg p-3 ring-1 {{ $l->active ? 'ring-chrome-200' : 'bg-chrome-50 ring-chrome-100 opacity-70' }}" data-lesson="{{ $l->id }}">
                        <textarea wire:model="lessons.{{ $l->id }}" rows="2" maxlength="600" dir="auto" class="o-input w-full text-sm"></textarea>
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <span class="text-[11px] text-chrome-500">{{ $l->author?->name }} · {{ $l->created_at?->format('d M Y') }}</span>
                            <button type="button" wire:click="saveLesson({{ $l->id }})" class="o-btn-ghost text-xs">{{ __('Save') }}</button>
                            <button type="button" wire:click="toggleLesson({{ $l->id }})" class="o-btn-ghost text-xs">{{ $l->active ? __('Stop using it') : __('Use it again') }}</button>
                            <button type="button" wire:click="deleteLesson({{ $l->id }})" wire:confirm="{{ __('Delete this lesson?') }}" class="o-btn-ghost text-xs text-red-700">{{ __('Delete') }}</button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
