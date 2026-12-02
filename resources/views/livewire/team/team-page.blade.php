@php
    $lbl = 'mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500';
    $card = 'rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5';
@endphp

<div class="mx-auto max-w-5xl p-4 sm:p-6" data-team-page>
    <div class="mb-5">
        <h1 class="text-xl font-bold text-chrome-900">{{ __('Settings') }}</h1>
        <p class="text-sm text-chrome-500">{{ __('Your team: who does what, what is still open, and how each person did this week. Only you can see this page.') }}</p>
    </div>

    @include('partials.settings-nav', ['active' => 'team'])

    @if (! $ready)
        <p class="{{ $card }} text-sm text-chrome-500">{{ __('The team page is being set up. Try again after the next update.') }}</p>
    @else
        <div class="{{ $card }} mb-5 flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="text-sm font-semibold text-chrome-800">{{ $on ? __('Duty checks are on') : __('Duty checks are off') }}</p>
                <p class="mt-0.5 text-xs text-chrome-500">{{ __('When on, Abdullah gives each person their open work two hours before their day closes, tells their lead an hour after closing, and sends you one list at the end of the day. Sunday morning you get each person\'s score for the week.') }}</p>
            </div>
            <button type="button" wire:click="switchOn({{ $on ? 'false' : 'true' }})" class="{{ $on ? 'rounded-lg bg-white font-semibold text-chrome-700 ring-1 ring-chrome-200 hover:bg-chrome-50' : 'o-btn-primary' }} px-3 py-2 text-sm" data-team-switch>
                {{ $on ? __('Switch off') : __('Switch on') }}
            </button>
        </div>

        @if ($on && ! $timerOn)
            <div class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900 ring-1 ring-amber-200" data-timer-off>
                <p class="font-semibold">{{ __('The server\'s timer is not running, so nothing is checked or sent yet.') }}</p>
                <p class="mt-1 text-xs">{{ __('Staff still see their tasks on My tasks, but this page stays empty and Abdullah sends no reminders, end-of-day list or Sunday score until the timer (the cron job in hPanel) is switched on.') }}</p>
            </div>
        @endif

        <form wire:submit="saveTimes" class="{{ $card }} mb-5 grid gap-4 sm:grid-cols-3 sm:items-end">
            <div>
                <label class="{{ $lbl }}" for="team-owner-time">{{ __('Your end-of-day list at') }}</label>
                <input id="team-owner-time" type="time" wire:model="ownerTime" class="o-input w-full">
                @error('ownerTime') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="{{ $lbl }}" for="team-lead-after">{{ __('Tell the lead, minutes after closing') }}</label>
                <input id="team-lead-after" type="number" min="0" max="720" wire:model="leadAfter" class="o-input w-full">
                @error('leadAfter') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div class="flex items-center gap-3">
                <button type="submit" class="o-btn-primary px-3 py-2 text-sm">{{ __('Save') }}</button>
                @if (session('team-saved')) <span class="text-xs text-emerald-700">{{ session('team-saved') }}</span> @endif
            </div>
        </form>

        {{-- Who really did each duty lately, and work nobody owns. --}}
        @if ($insights !== [])
            <div class="{{ $card }} mb-5" data-team-insights>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Who really did each duty in the last 30 days') }}</h2>
                <p class="mt-0.5 text-xs text-chrome-500">{{ __('From the records and the activity log. Use it to check that each duty is given to the person who actually does it, and that no work is left without an owner.') }}</p>
                <div class="mt-3 divide-y divide-chrome-100">
                    @foreach ($insights as $row)
                        @php
                            $ownerNames = collect($row['owners'])->map(fn ($id) => $names[$id] ?? '')->filter()->all();
                            $doers = $row['doneBy'];
                            $others = $doers === null ? [] : array_diff_key($doers, array_flip($row['owners']));
                            arsort($others);
                            $ownersDid = $doers === null ? 0 : array_sum(array_intersect_key($doers, array_flip($row['owners'])));
                        @endphp
                        <div class="grid gap-1 py-2.5 text-sm sm:grid-cols-[1.4fr_1fr_1.6fr_auto] sm:items-start sm:gap-3" data-insight="{{ $row['duty'] }}">
                            <p class="font-medium text-chrome-800">{{ __(\App\Erp\Team\DutyCatalog::DUTIES[$row['duty']]['name']) }}</p>
                            <p class="text-xs {{ $ownerNames === [] ? ($row['waiting'] > 0 ? 'font-semibold text-red-600' : 'text-chrome-400') : 'text-chrome-600' }}">
                                {{ $ownerNames === [] ? __('Given to nobody') : implode(', ', $ownerNames) }}
                            </p>
                            <p class="text-xs text-chrome-600">
                                @if ($doers === null)
                                    <span class="text-chrome-400">{{ __('The ERP does not record who does this.') }}</span>
                                @elseif ($doers === [])
                                    <span class="text-chrome-400">{{ __('Nobody did it in the last 30 days.') }}</span>
                                @else
                                    @if ($row['owners'] !== [])
                                        <span class="{{ $ownersDid === 0 ? 'font-semibold text-amber-700' : '' }}">{{ __('Their own: :count', ['count' => $ownersDid]) }}</span>
                                    @endif
                                    @if ($others !== [])
                                        <span class="block {{ $row['owners'] !== [] ? 'text-amber-700' : '' }}" data-done-by-others>
                                            {{ __('Done by:') }} {{ collect($others)->take(4)->map(fn ($n, $id) => ($names[$id] ?? '?') . ' (' . $n . ')')->implode(', ') }}
                                        </span>
                                    @endif
                                    @if (in_array($row['duty'], \App\Erp\Team\TeamInsights::ROUGH, true))
                                        <span class="block text-[11px] text-chrome-400">{{ __('Rough: counted from edits to those records.') }}</span>
                                    @endif
                                @endif
                            </p>
                            <p class="text-xs sm:text-end {{ $row['waiting'] > 0 && $ownerNames === [] ? 'font-semibold text-red-600' : 'text-chrome-500' }}">
                                {{ __(':count waiting', ['count' => $row['waiting']]) }}
                            </p>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="space-y-4">
            @forelse ($members as $member)
                @php
                    $mine = $owned[$member->user_id] ?? [];
                    $rows = $open[$member->user_id] ?? collect();
                    $late = $rows->filter(fn ($r) => $r->due_at->lessThan($now));
                    $score = $scores[$member->user_id] ?? ['week' => null, 'last' => null];
                @endphp
                <div class="{{ $card }} {{ $member->active ? '' : 'opacity-60' }}" wire:key="member-{{ $member->id }}" data-team-member="{{ $member->user_id }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="text-base font-semibold text-chrome-900">{{ $member->user?->name }}</p>
                            <p class="mt-0.5 text-xs text-chrome-500">
                                {{ __(':open open, :late past their closing time', ['open' => $rows->count(), 'late' => $late->count()]) }}
                            </p>
                        </div>
                        <div class="flex items-center gap-4 text-sm">
                            <div class="text-end">
                                <p class="text-[11px] uppercase tracking-wide text-chrome-500">{{ __('This week') }}</p>
                                <p class="font-bold text-chrome-900" data-score-week>{{ $score['week'] === null ? '—' : $score['week'] . '%' }}</p>
                            </div>
                            <div class="text-end">
                                <p class="text-[11px] uppercase tracking-wide text-chrome-500">{{ __('Last week') }}</p>
                                <p class="font-semibold text-chrome-600">{{ $score['last'] === null ? '—' : $score['last'] . '%' }}</p>
                            </div>
                            <button type="button" wire:click="toggleActive({{ $member->id }})" class="rounded-lg px-2.5 py-1 text-xs font-semibold ring-1 {{ $member->active ? 'bg-emerald-50 text-emerald-800 ring-emerald-200' : 'bg-chrome-50 text-chrome-600 ring-chrome-200' }}">
                                {{ $member->active ? __('On the team') : __('Not checked') }}
                            </button>
                        </div>
                    </div>

                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="{{ $lbl }}">{{ __('Lead (told when work is left open)') }}</label>
                            <select class="o-input w-full" wire:change="setLead({{ $member->id }}, $event.target.value)">
                                <option value="">{{ __('Nobody, straight to me') }}</option>
                                @foreach ($users as $u)
                                    @if ($u->id !== $member->user_id)
                                        <option value="{{ $u->id }}" @selected($member->lead_user_id === $u->id)>{{ $u->name }}</option>
                                    @endif
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="{{ $lbl }}">{{ __('Their day closes at') }}</label>
                            <input type="time" value="{{ $member->closing_time }}" class="o-input w-full" wire:change="setClosing({{ $member->id }}, $event.target.value)">
                        </div>
                    </div>

                    <p class="{{ $lbl }} mt-4">{{ __('Duties') }}</p>
                    <div class="grid gap-1.5 sm:grid-cols-2">
                        @foreach ($duties as $key => $duty)
                            <label class="flex items-start gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-chrome-50">
                                <input type="checkbox" class="mt-0.5 rounded" @checked(in_array($key, $mine, true)) wire:click="toggleDuty({{ $member->id }}, '{{ $key }}')" data-duty="{{ $key }}">
                                <span>
                                    <span class="text-chrome-800">{{ __($duty['name']) }}</span>
                                    <span class="block text-[11px] text-chrome-400">{{ __($duty['fits']) }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>

                    @php $did = $activity[$member->user_id] ?? []; @endphp
                    <details class="mt-4" data-member-activity>
                        <summary class="cursor-pointer text-sm font-semibold text-chrome-700">{{ __('What they did in the last 30 days') }}</summary>
                        @if ($did === [])
                            <p class="mt-2 text-xs text-chrome-500">{{ __('Nothing in the activity log.') }}</p>
                        @else
                            <ul class="mt-2 space-y-1 text-sm">
                                @foreach ($did as $line)
                                    <li class="flex justify-between gap-3"><span class="text-chrome-700">{{ __($line['what']) }} · {{ __($line['action']) }}</span><span class="text-chrome-500">{{ $line['count'] }}</span></li>
                                @endforeach
                            </ul>
                            <p class="mt-2 text-[11px] text-chrome-400">{{ __('Work here that none of their duties covers may be a duty to add, or work to hand to someone else.') }}</p>
                        @endif
                    </details>

                    @if ($rows->isNotEmpty())
                        <details class="mt-4">
                            <summary class="cursor-pointer text-sm font-semibold text-chrome-700">{{ __('What is open now') }}</summary>
                            <ol class="mt-2 space-y-1 text-sm">
                                @foreach ($rows->take(30) as $i => $row)
                                    <li class="flex items-center gap-2">
                                        <span class="w-6 text-end text-xs text-chrome-400">{{ $i + 1 }}.</span>
                                        <a href="{{ $row->url }}" wire:navigate class="min-w-0 flex-1 text-chrome-800 hover:underline" dir="auto">{{ (new \App\Erp\Team\DutyItem($row->duty_key, $row->item_key, (string) $row->ref, $row->url))->label() }}</a>
                                        <span class="shrink-0 text-xs {{ $row->due_at->lessThan($now) ? 'font-semibold text-red-600' : 'text-chrome-400' }}">
                                            {{ __('open since :when', ['when' => $row->first_seen_at->diffForHumans()]) }}
                                        </span>
                                    </li>
                                @endforeach
                            </ol>
                        </details>
                    @endif
                </div>
            @empty
                <p class="{{ $card }} text-sm text-chrome-500">{{ __('Nobody is on the team page yet. Add your staff below, then tick their duties.') }}</p>
            @endforelse
        </div>

        <form wire:submit="addMember" class="{{ $card }} mt-5 flex flex-wrap items-end gap-3">
            <div class="min-w-[14rem] flex-1">
                <label class="{{ $lbl }}" for="team-new-member">{{ __('Add a person') }}</label>
                <select id="team-new-member" wire:model="newMember" class="o-input w-full">
                    <option value="">—</option>
                    @foreach ($users as $u)
                        @if (! $members->contains('user_id', $u->id))
                            <option value="{{ $u->id }}">{{ $u->name }}</option>
                        @endif
                    @endforeach
                </select>
            </div>
            <button type="submit" class="o-btn-primary px-3 py-2 text-sm">{{ __('Add') }}</button>
        </form>
    @endif
</div>
