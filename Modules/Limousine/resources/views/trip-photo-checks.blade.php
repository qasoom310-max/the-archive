@php
    $fuel = static fn (?int $e): string => __(\Modules\Limousine\Models\LimoTripRun::fuelLabel($e));
    $km = static fn (?int $v): string => $v === null ? '—' : number_format($v);
    $stateBadge = [
        'approved' => ['Approved', 'bg-emerald-100 text-emerald-800'],
        'corrected' => ['Corrected', 'bg-sky-100 text-sky-800'],
        'rejected' => ['Rejected', 'bg-red-100 text-red-800'],
    ];
@endphp
<div class="mx-auto max-w-6xl p-4 sm:p-6" data-trip-photo-checks>
    <div class="mb-4">
        <h1 class="text-xl font-bold text-chrome-900">{{ __('Trip photo checks') }}</h1>
        <p class="text-sm text-chrome-500">{{ __('Check that both dashboard photos are of this car, and that the KM and fuel match the photos. Approve, correct a number, or reject.') }}</p>
    </div>

    <nav class="mb-4 flex gap-2 text-sm" aria-label="{{ __('Show') }}">
        @foreach (['waiting' => __('Waiting'), 'checked' => __('Checked'), 'rejected' => __('Rejected')] as $key => $label)
            <button type="button" wire:click="$set('tab', '{{ $key }}')"
                class="rounded-full px-3 py-1.5 font-medium {{ $tab === $key ? 'bg-chrome-900 text-white' : 'bg-white text-chrome-700 ring-1 ring-chrome-200 hover:bg-chrome-50' }}">
                {{ $label }}@if ($key === 'waiting' && $counts['waiting'] > 0) <span class="ms-1 rounded-full bg-primary-400 px-1.5 text-xs font-bold text-chrome-900" data-waiting-count>{{ $counts['waiting'] }}</span>@endif
            </button>
        @endforeach
    </nav>

    @if ($runs->isEmpty())
        <p class="rounded-xl bg-white p-6 text-center text-sm text-chrome-500 shadow-sm ring-1 ring-chrome-900/5" data-none>
            {{ $tab === 'waiting' ? __('All trips are checked.') : __('Nothing here.') }}
        </p>
    @endif

    <div class="space-y-4">
        @foreach ($runs as $run)
            @php
                $car = $run->car_id !== null ? ($cars[$run->car_id] ?? null) : null;
                $prev = $previous[$run->id] ?? null;
            @endphp
            <article wire:key="run-{{ $run->id }}" data-run="{{ $run->id }}"
                class="rounded-xl bg-white p-4 shadow-sm ring-1 {{ $focus === $run->id ? 'ring-2 ring-primary-400' : 'ring-chrome-900/5' }}">
                <header class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                    <a href="{{ route('limousine.trip_record', ['leg' => $run->leg_id]) }}" wire:navigate class="font-bold text-chrome-900 hover:underline">
                        {{ __('Trip') }} {{ $run->leg?->reference ?? $run->leg_id }}
                    </a>
                    <span class="text-chrome-600">{{ __('Driver') }}: <b dir="auto">{{ $drivers[$run->driver_id] ?? '—' }}</b></span>
                    <span class="text-chrome-600">{{ __('Car') }}: <b dir="auto">{{ $car ? trim($car->name . ' · ' . $car->plate_no, ' ·') : '—' }}</b></span>
                    <span class="text-chrome-600">{{ __("Car's KM before this trip") }}: <b dir="ltr">{{ $km($prev) }}</b></span>
                    @if ($run->review_state !== null && isset($stateBadge[$run->review_state]))
                        <span class="ms-auto rounded-full px-2 py-0.5 text-xs font-semibold {{ $stateBadge[$run->review_state][1] }}">
                            {{ __($stateBadge[$run->review_state][0]) }} · {{ $run->reviewed_by }} · <span dir="ltr">{{ $run->reviewed_at?->isoFormat('DD-MMM HH:mm') }}</span>
                        </span>
                    @endif
                </header>

                <div class="grid gap-4 md:grid-cols-2">
                    @foreach (['start' => __('Start'), 'end' => __('End')] as $stage => $stageLabel)
                        @php
                            $read = $run->getAttribute($stage . '_read') ?? [];
                            $photoAt = $run->getAttribute($stage . '_photo_at');
                            $source = $run->getAttribute($stage . '_photo_source');
                        @endphp
                        <section class="rounded-lg bg-chrome-50 p-3">
                            <h2 class="mb-2 text-sm font-bold text-chrome-800">{{ $stageLabel }}</h2>
                            @if ($run->getAttribute($stage . '_photo') && $source !== 'office')
                                <a href="{{ route('limousine.trip_run.photo', ['run' => $run->id, 'stage' => $stage]) }}" target="_blank" rel="noopener">
                                    <img src="{{ route('limousine.trip_run.photo', ['run' => $run->id, 'stage' => $stage]) }}" alt="{{ __('Dashboard photo') }}" loading="lazy"
                                        class="h-56 w-full rounded-lg bg-black object-contain ring-1 ring-chrome-200">
                                </a>
                                <p class="mt-1 text-xs text-chrome-500">
                                    @if ($photoAt) {{ __('Photo taken :time', ['time' => $photoAt->isoFormat('DD-MMM-YY HH:mm')]) }} @endif
                                    @if ($source === 'camera') · <span class="text-chrome-600">{{ __('Taken on the trip page') }}</span>
                                    @elseif ($source === null) · <span class="font-semibold text-amber-700">{{ __('Old page: could be an upload') }}</span>
                                    @endif
                                </p>
                            @else
                                <p class="flex h-24 items-center justify-center rounded-lg bg-amber-50 px-3 text-center text-sm font-medium text-amber-900" data-no-photo>
                                    {{ $source === 'office' ? __('No photo: done by the office') : __('No photo') }}
                                </p>
                            @endif
                            <dl class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-sm">
                                <dt class="text-chrome-500">{{ __('KM saved') }}</dt>
                                <dd class="text-end font-bold text-chrome-900" dir="ltr">{{ $km($run->getAttribute($stage . '_km')) }}</dd>
                                <dt class="text-chrome-500">{{ __('KM read by AI') }}</dt>
                                <dd class="text-end text-chrome-700" dir="ltr">{{ ($read['readable'] ?? false) && ($read['km'] ?? 0) > 0 ? $km((int) $read['km']) : __('not read') }}</dd>
                                <dt class="text-chrome-500">{{ __('Fuel saved') }}</dt>
                                <dd class="text-end font-bold text-chrome-900">{{ $fuel($run->getAttribute($stage . '_fuel')) }}</dd>
                                <dt class="text-chrome-500">{{ __('Fuel read by AI') }}</dt>
                                <dd class="text-end text-chrome-700">{{ ($read['fuel_readable'] ?? false) ? $fuel((int) $read['fuel_eighths']) : __('not read') }}</dd>
                            </dl>
                        </section>
                    @endforeach
                </div>

                <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                    <span class="text-chrome-600">{{ __('Distance') }}: <b dir="ltr">{{ $run->distance() !== null ? number_format($run->distance()) . ' km' : '—' }}</b></span>
                    @if ($prev !== null && $run->start_km !== null && abs($run->start_km - $prev) > 50)
                        <span class="rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900" data-km-gap>
                            {{ __('Start KM is :diff away from the car\'s KM before this trip', ['diff' => number_format($run->start_km - $prev)]) }}
                        </span>
                    @endif
                </div>

                @if (($run->flags ?? []) !== [])
                    <ul class="mt-2 list-disc space-y-0.5 ps-5 text-xs text-amber-900" data-flags>
                        @foreach ($run->flags as $flag)
                            <li dir="auto">{{ $flag }}</li>
                        @endforeach
                    </ul>
                @endif

                @if ($run->review_note)
                    <p class="mt-2 text-sm text-chrome-700"><b>{{ __('Note') }}:</b> <span dir="auto">{{ $run->review_note }}</span></p>
                @endif
                @if ($run->review_original)
                    <p class="mt-1 text-xs text-chrome-500" data-original>
                        {{ __("The driver's values before the correction") }}:
                        @foreach ($run->review_original as $field => $value)
                            {{ __(str_replace('_', ' ', $field)) }} <span dir="ltr">{{ str_contains($field, 'fuel') ? $fuel($value) : $km($value) }}</span>@if (! $loop->last), @endif
                        @endforeach
                    </p>
                @endif

                @error("card.{$run->id}")
                    <p class="mt-2 text-sm font-medium text-red-600">{{ $message }}</p>
                @enderror

                @if ($mayDecide && $run->review_state === null)
                    <div class="mt-3 flex flex-wrap gap-2 border-t border-chrome-100 pt-3">
                        <button type="button" wire:click="approve({{ $run->id }})" wire:loading.attr="disabled" data-approve
                            class="rounded-md bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">{{ __('Approve') }}</button>
                        <button type="button" wire:click="openForm('fix', {{ $run->id }})"
                            class="rounded-md bg-white px-4 py-2 text-sm font-semibold text-chrome-800 ring-1 ring-chrome-300 hover:bg-chrome-50">{{ __('Correct a number') }}</button>
                        <button type="button" wire:click="openForm('reject', {{ $run->id }})"
                            class="rounded-md bg-white px-4 py-2 text-sm font-semibold text-red-700 ring-1 ring-red-300 hover:bg-red-50">{{ __('Reject') }}</button>
                    </div>

                    @if ($open === 'fix-' . $run->id)
                        <div class="mt-3 rounded-lg bg-sky-50 p-3" data-fix-form>
                            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                @foreach (['start_km' => __('Start KM'), 'end_km' => __('End KM'), 'start_fuel' => __('Start fuel (0-8)'), 'end_fuel' => __('End fuel (0-8)')] as $field => $label)
                                    <label class="text-xs text-chrome-600">{{ $label }}
                                        <input type="number" inputmode="numeric" wire:model="fix.{{ $run->id }}.{{ $field }}" dir="ltr" class="o-input mt-1 w-full">
                                    </label>
                                @endforeach
                            </div>
                            <label class="mt-2 block text-xs text-chrome-600">{{ __('What was wrong') }}
                                <input type="text" wire:model="fix.{{ $run->id }}.note" class="o-input mt-1 w-full" dir="auto">
                            </label>
                            @error("fix.{$run->id}.*") <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                            <button type="button" wire:click="correct({{ $run->id }})" class="mt-2 rounded-md bg-sky-700 px-4 py-2 text-sm font-semibold text-white hover:bg-sky-800">{{ __('Save the correction') }}</button>
                        </div>
                    @endif

                    @if ($open === 'reject-' . $run->id)
                        <div class="mt-3 rounded-lg bg-red-50 p-3" data-reject-form>
                            <label class="block text-xs text-red-900">{{ __('Why is it rejected? (wrong car, photo of a screen, not the dashboard…)') }}
                                <input type="text" wire:model="reason.{{ $run->id }}" class="o-input mt-1 w-full" dir="auto">
                            </label>
                            @error("reason.{$run->id}") <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                            <button type="button" wire:click="reject({{ $run->id }})" class="mt-2 rounded-md bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">{{ __('Reject and tell the owner') }}</button>
                        </div>
                    @endif
                @endif
            </article>
        @endforeach
    </div>
</div>
