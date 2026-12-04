<div class="mx-auto max-w-4xl p-4 sm:p-6">
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-xl font-bold text-chrome-900">{{ __('Trip record') }} · {{ $leg->reference }}</h1>
            <p class="text-sm text-chrome-500">{{ __('What the driver recorded on his trip link: KM, fuel, time and place at the start and the end.') }}</p>
        </div>
        <a href="{{ url('/app/limousine/booking') }}" wire:navigate class="text-sm font-medium text-primary-700 hover:underline">{{ __('Back to bookings') }}</a>
    </div>

    @if ($leg->legable_type === \Modules\Limousine\Models\LimoBooking::class)
        @livewire(\Modules\Limousine\Livewire\TripCrewPanel::class, ['booking' => (int) $leg->legable_id, 'leg' => (int) $leg->id], key('trip-crew-leg-' . $leg->id))
    @endif

    @if ($link)
        <div class="mb-4 rounded-xl bg-white p-3 text-xs text-chrome-500 shadow-sm ring-1 ring-chrome-900/5">
            {{ __("Driver's trip link") }}: <a href="{{ $link }}" target="_blank" rel="noopener" class="break-all text-primary-700 underline">{{ \Illuminate\Support\Str::limit($link, 90) }}</a>
        </div>
    @endif

    @forelse ($runs as $run)
        <div class="mb-4 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5" data-trip-run>
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="font-semibold text-chrome-900">{{ $drivers[$run->driver_id] ?? __('Driver') . ' #' . $run->driver_id }}</h2>
                @if ($run->isEnded())
                    <span class="rounded bg-emerald-100 px-2 py-0.5 text-[11px] font-semibold uppercase text-emerald-700">{{ __('Finished') }}</span>
                @elseif ($run->isStarted())
                    <span class="rounded bg-sky-100 px-2 py-0.5 text-[11px] font-semibold uppercase text-sky-700">{{ __('On the trip') }}</span>
                @else
                    <span class="rounded bg-chrome-100 px-2 py-0.5 text-[11px] font-semibold uppercase text-chrome-600">{{ __('Not started') }}</span>
                @endif
                @if ($run->distance() !== null)
                    <span class="ms-auto text-sm font-semibold text-chrome-800">{{ number_format($run->distance()) }} km</span>
                @endif
            </div>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                @foreach (['start' => __('Start'), 'end' => __('End')] as $stage => $label)
                    @php
                        $at = $stage === 'start' ? $run->started_at : $run->ended_at;
                        $map = \Modules\Limousine\Models\LimoTripRun::mapUrl($run->getAttribute($stage . '_lat'), $run->getAttribute($stage . '_lng'));
                    @endphp
                    <div class="rounded-xl border border-chrome-200 p-3 text-sm" data-trip-stage="{{ $stage }}">
                        <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ $label }}</p>
                        <dl class="mt-2 space-y-1">
                            <div class="flex justify-between gap-2"><dt class="text-chrome-500">{{ __('Time') }}</dt><dd class="font-medium text-chrome-800">{{ $at?->isoFormat('DD-MMM-YY HH:mm') ?? '—' }}</dd></div>
                            <div class="flex justify-between gap-2"><dt class="text-chrome-500">KM</dt><dd class="font-medium tabular-nums text-chrome-800">{{ $run->getAttribute($stage . '_km') !== null ? number_format((int) $run->getAttribute($stage . '_km')) : '—' }}</dd></div>
                            <div class="flex justify-between gap-2"><dt class="text-chrome-500">{{ __('Fuel') }}</dt><dd class="font-medium text-chrome-800">{{ $at ? __(\Modules\Limousine\Models\LimoTripRun::fuelLabel($run->getAttribute($stage . '_fuel'))) : '—' }}</dd></div>
                            <div class="flex justify-between gap-2"><dt class="text-chrome-500">{{ __('Location') }}</dt>
                                <dd>@if ($map)<a href="{{ $map }}" target="_blank" rel="noopener" class="font-medium text-primary-700 underline">{{ __('Open map') }}</a>@else<span class="text-chrome-400">—</span>@endif</dd></div>
                        </dl>
                        @if ($run->getAttribute($stage . '_photo'))
                            @php $photoAt = $run->getAttribute($stage . '_photo_at'); @endphp
                            @if ($at === null)
                                {{-- The photo is saved before the button: say plainly it was never pressed. --}}
                                <p class="mt-3 rounded-lg bg-amber-50 px-2 py-1.5 text-xs font-medium text-amber-900" data-photo-not-pressed>
                                    {{ $stage === 'end' ? __('Photo taken, End trip not pressed yet.') : __('Photo taken, Start trip not pressed yet.') }}
                                </p>
                            @endif
                            <a href="{{ route('limousine.trip_run.photo', ['run' => $run->id, 'stage' => $stage]) }}" target="_blank" rel="noopener">
                                <img src="{{ route('limousine.trip_run.photo', ['run' => $run->id, 'stage' => $stage]) }}" alt="{{ __('Dashboard photo') }}" class="mt-3 max-h-56 w-full rounded-lg object-cover ring-1 ring-chrome-200" loading="lazy">
                            </a>
                            @if ($photoAt)
                                <p class="mt-1 text-xs text-chrome-500" data-photo-taken-at>{{ __('Photo taken :time', ['time' => $photoAt->isoFormat('DD-MMM-YY HH:mm')]) }}</p>
                            @endif
                            @php $replaced = $run->replacedPhotos($stage); @endphp
                            @if ($replaced !== [])
                                <p class="mt-2 text-xs text-chrome-600" data-photo-retakes>{{ __('Earlier photos (retaken):') }}
                                    @foreach ($replaced as $n => $old)
                                        <a href="{{ route('limousine.trip_run.photo', ['run' => $run->id, 'stage' => $stage, 'old' => $n]) }}" target="_blank" rel="noopener" class="font-medium text-primary-700 underline">{{ $old['at'] ? \Illuminate\Support\Carbon::parse($old['at'])->isoFormat('HH:mm') : '#' . ($loop->iteration) }}</a>@if (! $loop->last), @endif
                                    @endforeach
                                </p>
                            @endif
                        @endif
                    </div>
                @endforeach
            </div>

            @if ($run->ended_by)
                <p class="mt-3 text-sm text-chrome-600" data-ended-by-office>{{ __('Ended by the office: :name', ['name' => $run->ended_by]) }}@if ($run->ended_note) — {{ $run->ended_note }}@endif</p>
            @endif

            {{-- The office's check of the photos, KM and fuel. --}}
            @if ($run->isEnded() && $run->review_state !== 'before_review')
                <div class="mt-3 flex flex-wrap items-center gap-2 text-sm" data-photo-check>
                    @if ($run->review_state === null)
                        <span class="rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">{{ __('Photos not checked yet') }}</span>
                        <a href="{{ route('limousine.trip_photo_checks', ['run' => $run->id]) }}" wire:navigate class="text-xs font-medium text-primary-700 underline">{{ __('Check them') }}</a>
                    @else
                        <span @class([
                            'rounded px-2 py-0.5 text-xs font-semibold',
                            'bg-emerald-100 text-emerald-800' => $run->review_state === 'approved',
                            'bg-sky-100 text-sky-800' => $run->review_state === 'corrected',
                            'bg-red-100 text-red-800' => $run->review_state === 'rejected',
                        ])>{{ __(ucfirst($run->review_state)) }}</span>
                        <span class="text-xs text-chrome-600">{{ $run->reviewed_by }} · {{ $run->reviewed_at?->isoFormat('DD-MMM-YY HH:mm') }}@if ($run->review_note) — <span dir="auto">{{ $run->review_note }}</span>@endif</span>
                    @endif
                </div>
            @endif

            @if ($mayEnd && $run->isRunning())
                <div id="end" class="mt-4 rounded-xl border border-red-200 bg-red-50/60 p-4" data-office-end>
                    <p class="font-semibold text-red-800">{{ __('End trip for the driver') }}</p>
                    <p class="mt-1 text-xs text-red-700">{{ __('Only when the driver forgot to press End trip. Until it is ended he cannot start his next trip.') }}</p>
                    <div class="mt-3 grid gap-3 sm:grid-cols-3">
                        <label class="text-xs font-medium text-chrome-700">{{ __('End KM (if known)') }}
                            <input type="number" min="1" wire:model="endKm" class="o-input mt-1 w-full">
                        </label>
                        <label class="text-xs font-medium text-chrome-700">{{ __('Fuel (if known)') }}
                            <select wire:model="endFuel" class="o-input mt-1 w-full">
                                <option value="">—</option>
                                @foreach (range(0, 8) as $i)<option value="{{ $i }}">{{ __(\Modules\Limousine\Models\LimoTripRun::fuelLabel($i)) }}</option>@endforeach
                            </select>
                        </label>
                        <label class="text-xs font-medium text-chrome-700">{{ __('Reason') }} *
                            <input type="text" wire:model="endNote" maxlength="255" class="o-input mt-1 w-full" placeholder="{{ __('e.g. driver forgot, confirmed by phone') }}">
                        </label>
                    </div>
                    @error('endKm') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
                    @error('endNote') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
                    <button type="button" wire:click="endForDriver({{ $run->id }})" wire:confirm="{{ __('End this trip for the driver?') }}"
                            class="mt-3 rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">{{ __('End trip for the driver') }}</button>
                </div>
            @endif

            @if (! empty($run->flags))
                <div class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" data-trip-flags>
                    <p class="font-semibold">{{ __('Check') }}</p>
                    <ul class="mt-1 list-disc ps-5">
                        @foreach ($run->flags as $flag)<li>{{ $flag }}</li>@endforeach
                    </ul>
                </div>
            @endif
            @if ($run->customer_notified_at)
                <p class="mt-3 text-xs text-chrome-500">{{ __('Customer emailed that the driver is on the way at :time.', ['time' => $run->customer_notified_at->isoFormat('HH:mm')]) }}</p>
            @endif
        </div>
    @empty
        <div class="rounded-2xl bg-white p-8 text-center text-sm text-chrome-500 shadow-sm ring-1 ring-chrome-900/5">
            {{ __('The driver has not opened or started this trip yet.') }}
        </div>
    @endforelse

    {{-- The driver's phone cannot open the camera on the trip page: photo
         uploads are not allowed, so the office starts the trip for him with
         the KM and fuel he reads out on the phone. --}}
    @if ($mayStart)
        <div class="mt-4 rounded-xl border border-sky-200 bg-sky-50/60 p-4" data-office-start>
            <p class="font-semibold text-sky-900">{{ __('Start trip for the driver') }}</p>
            <p class="mt-1 text-xs text-sky-800">{{ __('Only when the camera does not open on his phone. He reads the KM and fuel to you on the phone; the trip is marked as started by the office.') }}</p>
            <div class="mt-3 grid gap-3 sm:grid-cols-3">
                <label class="text-xs font-medium text-chrome-700">{{ __('Start KM') }} *
                    <input type="number" min="1" wire:model="startKm" class="o-input mt-1 w-full" dir="ltr">
                </label>
                <label class="text-xs font-medium text-chrome-700">{{ __('Fuel') }} *
                    <select wire:model="startFuel" class="o-input mt-1 w-full">
                        <option value="">—</option>
                        @foreach (range(0, 8) as $i)<option value="{{ $i }}">{{ __(\Modules\Limousine\Models\LimoTripRun::fuelLabel($i)) }}</option>@endforeach
                    </select>
                </label>
                <label class="text-xs font-medium text-chrome-700">{{ __('Reason') }} *
                    <input type="text" wire:model="startNote" maxlength="255" class="o-input mt-1 w-full" placeholder="{{ __('e.g. camera does not open on his phone') }}">
                </label>
            </div>
            @error('startKm') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
            @error('startFuel') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
            @error('startNote') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
            <button type="button" wire:click="startForDriver" wire:confirm="{{ __('Start this trip for the driver?') }}"
                    class="mt-3 rounded-lg bg-sky-700 px-4 py-2 text-sm font-semibold text-white hover:bg-sky-800">{{ __('Start trip for the driver') }}</button>
        </div>
    @endif
</div>
