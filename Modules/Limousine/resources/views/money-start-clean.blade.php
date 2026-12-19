{{--
    Start clean, done once: for each name the list shows as waiting, say what
    is true today. Nothing is deleted or overwritten; a name can be answered
    again. Built from StartClean, MoneyOwed and LimoStartCleanAnswer.
--}}
@php
    $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $kinds = [
        'driver' => __('Outside driver'),
        'company' => __('Other company'),
        'agent' => __('Brought the job'),
    ];
    $tripsLabel = static fn (int $n): string => $n === 1 ? __('1 trip') : __(':count trips', ['count' => $n]);
    $answerLabel = static fn (\Modules\Limousine\Models\LimoStartCleanAnswer $a): string => match ($a->answer) {
        'all_paid' => __('All paid'),
        'still_waiting' => __('Still waiting :amount', ['amount' => $money((float) $a->still_waiting)]),
        default => __('Not sure, ask him first'),
    };
    $menuItem = 'flex w-full items-center gap-2 px-3 py-2 text-start text-xs font-medium text-chrome-800 hover:bg-chrome-50';
    $option = static fn (bool $on): string => 'flex cursor-pointer flex-wrap items-center gap-3 rounded-xl border px-4 py-3 text-sm font-medium ' . ($on ? 'border-primary-500 bg-primary-50 ring-2 ring-primary-400 text-chrome-900' : 'border-chrome-200 bg-white text-chrome-800 hover:bg-chrome-50');
    $percent = $state['total'] > 0 ? (int) round($state['settled'] / $state['total'] * 100) : 0;
@endphp

<div class="mx-auto max-w-2xl p-4 sm:p-6" data-start-clean-page>
    <x-form-breadcrumb :parent="__('Money to pay')" :parent-url="url('/app/limousine/money_to_pay')" :current="__('Start clean')" />

    <p class="text-xs font-semibold uppercase tracking-wide text-chrome-400">{{ __('One time · you and the accountant') }}</p>
    <h1 class="mt-1 text-2xl font-bold tracking-tight text-chrome-900">{{ __('Start clean') }}</h1>
    <p class="mt-2 text-sm text-chrome-600">
        {{ __('The list shows :amount as waiting. Payments made before this page existed were not written down, so part of it is already paid. Answer once for each name.', ['amount' => $money($waitingTotal)]) }}
    </p>

    @if ($message !== '')
        <p class="mt-4 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-kept>{{ $message }}</p>
    @endif

    @if (! $single)
        <div class="mt-5" data-progress>
            <div class="flex items-baseline justify-between text-sm">
                <span class="font-semibold text-chrome-900" data-position>
                    @if ($state['pending'] !== [])
                        {{ __('Name :n of :total', ['n' => $state['position'], 'total' => $state['total']]) }}
                    @else
                        {{ __('Every name is answered') }}
                    @endif
                </span>
                <span class="text-chrome-500" data-answered>
                    {{ __(':count answered', ['count' => $state['settled']]) }}@if ($state['unsure'] > 0) · {{ __(':count to ask first', ['count' => $state['unsure']]) }}@endif
                </span>
            </div>
            <div class="mt-2 h-2 overflow-hidden rounded-full bg-chrome-100">
                <div class="h-full rounded-full bg-primary-500" style="width: {{ $percent }}%"></div>
            </div>
        </div>
    @else
        <button type="button" wire:click="everyName" class="mt-4 text-sm font-medium text-primary-700 hover:underline" data-every-name>{{ __('Go through every name in turn') }}</button>
    @endif

    {{-- The name being asked. --}}
    @if ($payee !== null && $standing === null)
        <div class="mt-5 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5 sm:p-6" data-asking="{{ $payee['id'] }}">
            <div class="text-xs text-chrome-500">{{ $kinds[$payee['kind']] ?? $payee['kind'] }}</div>
            <div class="mt-1 text-xl font-bold tracking-tight text-chrome-900">{{ $payee['name'] }}</div>
            <p class="mt-2 text-sm text-chrome-700" data-system-says>
                {{ __('The system says we owe :amount for :trips.', ['amount' => $money($payee['amount']), 'trips' => $tripsLabel($payee['trips'])]) }}
            </p>
            @if ($later > 0.0005)
                <p class="mt-1 text-xs text-chrome-500" data-later>
                    {{ __('Another :amount is for trips after the list started. It is not part of this answer: pay it from Money to pay.', ['amount' => $money($later)]) }}
                </p>
            @endif

            <details class="mt-2 text-sm">
                <summary class="cursor-pointer text-xs font-medium text-primary-700">{{ __('See the trips') }}</summary>
                <div class="mt-2 divide-y divide-chrome-100 rounded-xl ring-1 ring-chrome-200">
                    @foreach ($payee['lines'] as $line)
                        <div class="flex items-start gap-3 px-3 py-2">
                            <span class="min-w-0 flex-1 text-chrome-700">
                                @if ($line['date'] !== '') <span class="font-medium">{{ $line['date'] }}</span> · @endif
                                @if ($line['reference'] !== '') #{{ $line['reference'] }} · @endif
                                {{ $line['route'] }}
                            </span>
                            <span class="font-semibold text-chrome-900">{{ $money($line['amount']) }}</span>
                        </div>
                    @endforeach
                </div>
            </details>

            <div class="mt-5 text-sm font-semibold text-chrome-900">{{ __('What is true today?') }}</div>
            <div class="mt-2 space-y-2" data-answers>
                <label class="{{ $option($answer === 'all_paid') }}">
                    <input type="radio" wire:model.live="answer" value="all_paid" class="size-4 border-chrome-300 text-primary-600">
                    {{ __('All paid') }}
                </label>
                <label class="{{ $option($answer === 'still_waiting') }}">
                    <input type="radio" wire:model.live="answer" value="still_waiting" class="size-4 border-chrome-300 text-primary-600">
                    <span>{{ __('Still waiting') }}</span>
                    <span class="flex items-center gap-2">
                        <input type="number" step="0.001" min="0" inputmode="decimal" wire:model="stillWaiting" x-on:focus="$wire.set('answer', 'still_waiting')"
                               class="o-input w-32 py-1" placeholder="0" aria-label="{{ __('Amount still waiting') }}" data-still-waiting>
                        <span class="text-chrome-500">{{ \App\Erp\Money\Currencies::active()->symbol }}</span>
                    </span>
                </label>
                <label class="{{ $option($answer === 'not_sure') }}">
                    <input type="radio" wire:model.live="answer" value="not_sure" class="size-4 border-chrome-300 text-primary-600">
                    {{ __('Not sure, ask him first') }}
                </label>
            </div>
            @error('answer') <p class="mt-2 text-xs text-red-600" data-answer-error>{{ $message }}</p> @enderror
            @error('stillWaiting') <p class="mt-2 text-xs text-red-600" data-waiting-error>{{ $message }}</p> @enderror

            <div class="mt-5 flex justify-end">
                <button type="button" wire:click="save" wire:loading.attr="disabled" @disabled($answer === '') class="o-btn-primary text-sm disabled:opacity-50" data-next-name>
                    {{ $single ? __('Keep this answer') : __('Next name') }}
                </button>
            </div>
        </div>
    @elseif ($standing !== null)
        {{-- One name, already answered: shown with its answer, changed only on purpose. --}}
        <div class="mt-5 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5 sm:p-6" data-standing="{{ $standing->id }}">
            <div class="text-xs text-chrome-500">{{ $kinds[$standing->payee_kind] ?? $standing->payee_kind }}</div>
            <div class="mt-1 text-xl font-bold tracking-tight text-chrome-900">{{ $standing->payee_name }}</div>
            <p class="mt-2 text-sm text-chrome-700">
                {{ __('Answered :answer on :date by :name.', ['answer' => $answerLabel($standing), 'date' => $standing->created_at?->format('j-M-Y') ?? '', 'name' => $standing->answeredBy?->name ?? '—']) }}
            </p>
            @if ($isOwner)
                <p class="mt-1 text-xs text-chrome-500">{{ __('Answering again sets the old answer aside. It stays on file, and the trips it closed are waiting again until the new answer.') }}</p>
                <div class="mt-4 flex justify-end">
                    <button type="button" wire:click="answerAgain({{ $standing->id }})" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-answer-again>{{ __('Answer again') }}</button>
                </div>
            @else
                <p class="mt-1 text-xs text-chrome-500" data-owner-only>{{ __('Only the owner can set this answer aside and answer again.') }}</p>
            @endif
        </div>
    @elseif ($single)
        <div class="mt-5 rounded-2xl bg-white p-6 text-sm text-chrome-600 shadow-sm ring-1 ring-chrome-900/5" data-nothing-to-answer>
            @if ($tooNew)
                {{ __('Everything waiting for this name is from after the list started, so there is nothing to answer. Pay it from Money to pay.') }}
            @else
                {{ __('Nothing is waiting for this name, so there is nothing to answer.') }}
            @endif
        </div>
    @else
        <div class="mt-5 rounded-2xl bg-white p-6 text-sm text-chrome-600 shadow-sm ring-1 ring-chrome-900/5" data-clean-done>
            @if ($state['settled'] > 0)
                <p class="font-semibold text-chrome-800">{{ __('Start clean is finished.') }}</p>
                <p class="mt-1">{{ __('From this day the list of who is waiting is true.') }}</p>
            @else
                <p class="font-semibold text-chrome-800">{{ __('Nobody is waiting for money right now.') }}</p>
                <p class="mt-1">{{ __('There is nothing to answer.') }}</p>
            @endif
            <a href="{{ url('/app/limousine/money_to_pay') }}" wire:navigate class="o-btn-primary mt-4 inline-flex text-sm">{{ __('Money to pay') }}</a>
        </div>
    @endif

    {{-- Answered so far. --}}
    @if ($state['answers']->isNotEmpty())
        <h2 class="mb-2 mt-8 text-base font-semibold text-chrome-900">{{ __('Answered so far') }}</h2>
        <div class="divide-y divide-chrome-100 rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-answered-list>
            @foreach ($state['answers'] as $a)
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3" wire:key="ans-{{ $a->id }}" data-answer="{{ $a->id }}">
                    <div class="min-w-0 flex-1">
                        <div class="truncate font-semibold text-chrome-900">{{ $a->payee_name }}</div>
                        <div class="text-xs text-chrome-500">
                            {{ $kinds[$a->payee_kind] ?? $a->payee_kind }} · {{ $a->created_at?->format('j-M-Y') }}@if ($a->answeredBy) · {{ __('by :name', ['name' => $a->answeredBy->name]) }}@endif
                        </div>
                    </div>
                    <div class="text-sm font-medium {{ $a->answer === 'not_sure' ? 'text-amber-600' : 'text-chrome-800' }}">{{ $answerLabel($a) }}</div>
                    @if ($isOwner)
                        <x-dots-menu>
                            <button type="button" @click="open = false" wire:click="answerAgain({{ $a->id }})" class="{{ $menuItem }}" data-redo>{{ __('Answer again') }}</button>
                        </x-dots-menu>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    <p class="mt-6 text-xs text-chrome-500">{{ __('Nothing is deleted. "All paid" closes the old trips with one note: "Paid before the list started, not written down."') }}</p>
</div>
