{{-- Car & driver box (TripCrewPanel): each trip with its car, driver and the
     actions the Bookings list keeps in its 3-dot menu, so a trip opened from
     a task can be dispatched and closed right here. Phone first: big buttons
     that wrap, the driver's number a tap away.
     data-redraw-on-return: drawn again when someone comes back to it (Back, or
     the app reopened after a while) — see resources/js/redraw-on-return.js. --}}
<div class="mb-5 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/[0.06] sm:p-5" data-trip-crew-panel data-redraw-on-return>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-sm font-semibold text-chrome-800">{{ __('Car & driver') }}</h2>
        <a href="{{ $listUrl }}" wire:navigate class="text-xs font-medium text-primary-700 hover:underline" data-more-in-list>{{ __('More actions in the Bookings list') }}</a>
    </div>

    @if ($notice !== '')
        <div class="mb-3 flex items-start justify-between gap-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-200" data-crew-notice>
            <span>{{ $notice }}</span>
            <button type="button" wire:click="$set('notice', '')" class="text-emerald-700 hover:text-emerald-900" aria-label="{{ __('Close') }}">✕</button>
        </div>
    @endif

    @php
        $badge = [
            'queue' => 'bg-amber-100 text-amber-700',
            'confirmed' => 'bg-sky-100 text-sky-700',
            'active' => 'bg-indigo-100 text-indigo-700',
            'completed' => 'bg-emerald-100 text-emerald-700',
            'cancelled' => 'bg-red-100 text-red-700',
        ];
        $btn = 'inline-flex items-center justify-center gap-1.5 rounded-lg border border-chrome-200 px-3 py-2 text-sm font-medium text-chrome-800 transition hover:bg-chrome-50';
    @endphp

    <div class="space-y-3">
        @forelse ($trips as $trip)
            @php
                $leg = $trip['leg'];
                $row = $trip['row'];
                $status = (string) $leg->status;
                $hasCar = $leg->hasCar();
                $hasDriver = $trip['driver'] !== '';
            @endphp
            <div wire:key="crew-{{ $leg->id }}" class="rounded-xl border border-chrome-200 p-3" data-crew-trip="{{ $leg->id }}">
                <div class="flex flex-wrap items-center gap-2">
                    @if ($trip['copies'])
                        @include('limousine::partials.trip-copy-button', [
                            'leg' => $leg,
                            'label' => $row['reference'] ?: '—',
                            'class' => 'text-sm font-semibold text-primary-700 hover:underline',
                        ])
                    @else
                        <span class="text-sm font-semibold text-chrome-900">{{ $row['reference'] ?: '—' }}</span>
                    @endif
                    <span class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase {{ $badge[$status] ?? 'bg-chrome-200 text-chrome-700' }}">{{ __(ucfirst($status)) }}</span>
                    @if ($trip['running'])
                        <span class="rounded bg-sky-100 px-2 py-0.5 text-[11px] font-semibold uppercase text-sky-700" data-crew-running>{{ __('On the trip') }}</span>
                    @endif
                    <span class="ms-auto text-xs text-chrome-600">{{ $row['from_date'] ?: '—' }}</span>
                </div>
                <p class="mt-1 text-xs text-chrome-600">{{ $row['pickup'] ?: '—' }}{{ $row['dropoff'] !== '' ? ' → ' . $row['dropoff'] : '' }}</p>

                <div class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2">
                    {{-- Car --}}
                    <div class="rounded-lg bg-chrome-50 px-3 py-2" data-crew-car>
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-chrome-500">{{ __('Car') }}</p>
                        @if ($hasCar)
                            <p class="text-sm font-medium text-chrome-900">{{ $trip['car']['car'] ?? $row['vehicle'] }}</p>
                            @if (($trip['car']['plate'] ?? '') !== '')
                                <p class="text-xs text-chrome-600" dir="ltr">{{ $trip['car']['plate'] }}</p>
                            @endif
                            @if ($row['outside_company'] !== '')
                                <p class="text-[11px] font-medium text-amber-700">{{ __('Other company: :company', ['company' => $row['outside_company']]) }}</p>
                            @endif
                        @else
                            <p class="text-sm font-medium text-red-600">{{ __('Not assigned') }}</p>
                        @endif
                        @if ($row['vehicle_type'] !== '')
                            <p class="text-[11px] text-chrome-500" title="{{ __('The car type asked for') }}">{{ $row['vehicle_type'] }}</p>
                        @endif
                    </div>

                    {{-- Driver --}}
                    <div class="rounded-lg bg-chrome-50 px-3 py-2" data-crew-driver>
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-chrome-500">{{ __('Driver') }}</p>
                        @if ($hasDriver)
                            <p class="text-sm font-medium text-chrome-900">{{ $trip['driver'] }}</p>
                            @if ($trip['notLinked'])
                                {{-- A typed or imported name, not a driver from the register. --}}
                                <p class="mt-1 w-fit rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold text-amber-700" data-driver-not-linked>{{ __('Not linked') }}</p>
                                <p class="mt-1 text-[11px] text-chrome-600">{{ __('A typed name only. Assign the driver so he gets his trip link and bills link.') }}</p>
                            @endif
                            @if ($trip['phone'] !== '')
                                @php $digits = preg_replace('/\D+/', '', $trip['phone']); @endphp
                                <div class="mt-1 flex flex-wrap items-center gap-2">
                                    <a href="tel:{{ $trip['phone'] }}" class="inline-flex items-center gap-1 rounded-md bg-white px-2 py-1 text-xs font-medium text-primary-700 ring-1 ring-chrome-200 hover:bg-primary-50" dir="ltr" data-driver-call>
                                        <svg class="size-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z"/></svg>
                                        {{ $trip['phone'] }}
                                    </a>
                                    @if ($digits !== '')
                                        <a href="https://wa.me/{{ $digits }}" target="_blank" rel="noopener" class="rounded-md bg-white px-2 py-1 text-xs font-medium text-emerald-700 ring-1 ring-chrome-200 hover:bg-emerald-50" data-driver-whatsapp>WhatsApp</a>
                                    @endif
                                </div>
                            @endif
                        @else
                            <p class="text-sm font-medium text-red-600">{{ __('Not assigned') }}</p>
                        @endif
                        @if ($leg->crew_notified_at !== null)
                            <p class="mt-1 text-[11px] text-emerald-700">✓ {{ __('Driver details sent :time', ['time' => $leg->crew_notified_at->format('d-M H:i')]) }}</p>
                        @endif
                    </div>
                </div>

                {{-- Actions --}}
                <div class="mt-3 flex flex-wrap gap-2">
                    @if ($trip['mayAssign'])
                        <button type="button" wire:click="openAssign({{ $leg->id }})" class="{{ $hasCar && $hasDriver ? $btn : 'o-btn-primary text-sm' }}" data-crew-assign>
                            {{ $hasCar && $hasDriver ? __('Change car & driver') : __('Assign car & driver') }}
                        </button>
                    @elseif ($trip['mayCorrectPay'])
                        {{-- A closed trip: the owner and the Accountant can
                             still add or correct what we pay for it. --}}
                        <button type="button" wire:click="openAssign({{ $leg->id }})" class="{{ $btn }}" data-crew-pay>
                            {{ __('What we pay for this trip') }}
                        </button>
                    @endif
                    @if ($trip['next'] !== null)
                        <button type="button" wire:click="advanceLeg({{ $leg->id }}, '{{ $trip['next'][0] }}')" wire:loading.attr="disabled"
                                class="o-btn-primary text-sm" data-crew-next="{{ $trip['next'][0] }}">
                            {{ $trip['next'][1] }}
                        </button>
                    @endif
                    @if ($canWrite && $trip['running'])
                        <a href="{{ url('/app/limousine/trip-record/' . $leg->id) }}#end" wire:navigate
                           class="inline-flex items-center justify-center rounded-lg bg-red-600 px-3 py-2 text-sm font-semibold text-white hover:bg-red-700" data-crew-end-trip>
                            {{ __('End trip for the driver') }}
                        </a>
                    @endif
                    @if ($legId === null)
                        <a href="{{ url('/app/limousine/trip-record/' . $leg->id) }}" wire:navigate class="{{ $btn }}" data-crew-trip-record>{{ __('Trip record (KM & location)') }}</a>
                    @else
                        <a href="{{ url('/app/limousine/booking/' . $leg->legable_id) }}" wire:navigate class="{{ $btn }}" data-crew-open-booking>{{ __('Open full booking') }}</a>
                    @endif
                    <a href="{{ url('/app/limousine/service-order/' . $leg->id) }}" target="_blank" rel="noopener" class="{{ $btn }}">{{ __('Service order (PDF)') }}</a>
                    @if ($canWrite)
                        @if ($leg->isSigned())
                            <span class="inline-flex items-center px-1 text-xs font-medium text-emerald-600">✓ {{ __('Signed') }}</span>
                        @else
                            {{-- Asked in the page, No first then Yes, never with the
                                 browser's own OK / Cancel box (the office's rule). --}}
                            @php
                                $sent = $leg->service_order_sent_at !== null;
                                $question = $sent
                                    ? __('Send this again?')
                                    : ($trip['signable'] ? __('Email the customer a link to sign this service order?') : __('Email the company that the driver has reached their customer?'));
                            @endphp
                            @if ($sent)
                                <span class="inline-flex items-center px-1 text-xs font-medium text-emerald-600">✓ {{ $trip['signable'] ? __('Sent to sign') : __('Company notified') }}</span>
                            @endif
                            <span x-data="{ asking: false }" class="inline-flex flex-wrap items-center gap-2" data-crew-send>
                                <button type="button" x-show="! asking" x-on:click="asking = true" class="{{ $btn }}">
                                    {{ $sent ? __('Resend') : ($trip['signable'] ? __('Send to sign') : __('Notify company')) }}
                                </button>
                                <span x-show="asking" x-cloak class="inline-flex flex-wrap items-center gap-2 rounded-lg bg-chrome-50 px-2 py-1 text-xs text-chrome-700">
                                    {{ $question }}
                                    <button type="button" x-on:click="asking = false" class="o-btn-ghost text-xs">{{ __('No') }}</button>
                                    <button type="button" x-on:click="asking = false" wire:click="sendServiceOrder({{ $leg->id }})" wire:loading.attr="disabled" class="o-btn-primary text-xs">{{ __('Yes') }}</button>
                                </span>
                            </span>
                        @endif
                    @endif
                </div>
            </div>
        @empty
            <p class="text-sm text-chrome-500">{{ __('No trips on this booking yet.') }}</p>
        @endforelse
    </div>

    @include('limousine::partials.assign-crew-modal')
</div>
