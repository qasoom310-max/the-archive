{{--
    The trips of one name, as a panel over the page: Money to pay opens it
    from "See the trips" and "Fix", Monday's pay list from "See the trips".

    Reads from the page that includes it: $trips (the name with its lines),
    $tripsBlocked (the lines have no amount), $showPay (offer Pay at the
    bottom), and the page's own $kinds, $tripsLabel, $money and $payUrl. The
    page's component answers closeTrips().
--}}
@if ($trips !== null)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeTrips()">
        <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closeTrips()" data-trips-panel>
            <h2 class="text-sm font-semibold text-chrome-800">{{ $trips['name'] }}</h2>
            <p class="mt-1 text-xs text-chrome-500">
                {{ $kinds[$trips['kind']] ?? $trips['kind'] }} · {{ $tripsLabel($trips['trips']) }}
                @if (! $tripsBlocked) · {{ $money($trips['amount']) }} @else · {{ __('no amount typed') }} @endif
            </p>
            @if ($tripsBlocked)
                <p class="mt-3 rounded-lg border border-amber-400 px-3 py-2 text-xs text-amber-600">{{ __('Open each booking and type the amount on the trip. Then this name moves up to the list.') }}</p>
            @endif

            <div class="mt-4 divide-y divide-chrome-100">
                @foreach ($trips['lines'] as $line)
                    <div class="flex flex-wrap items-start gap-x-4 gap-y-1 py-2 text-sm" wire:key="trip-{{ $line['id'] }}">
                        <div class="min-w-0 flex-1">
                            <div class="text-chrome-800">
                                @if ($line['date'] !== '') <span class="font-medium">{{ $line['date'] }}</span> · @endif
                                @if ($line['booking_id'] !== null && $line['reference'] !== '')
                                    <a href="{{ url('/app/limousine/booking/' . $line['booking_id']) }}" wire:navigate class="font-medium text-primary-700 hover:underline">#{{ $line['reference'] }}</a> ·
                                @endif
                                {{ $line['route'] }}
                            </div>
                            @if ($line['customer'] !== '')
                                <div class="text-xs text-chrome-500">{{ $line['customer'] }}</div>
                            @endif
                            @if ($line['part'])
                                <div class="text-xs text-chrome-500">{{ __('Part of this trip is already paid. The trip is :amount in all.', ['amount' => $money($line['full'])]) }}</div>
                            @endif
                            @if ($line['note'] !== '')
                                <div class="text-xs text-amber-600">{{ $line['note'] }}</div>
                            @endif
                        </div>
                        @if (! $tripsBlocked)
                            <div class="font-semibold text-chrome-900">{{ $money($line['amount']) }}</div>
                        @elseif ($line['booking_id'] !== null)
                            <a href="{{ url('/app/limousine/booking/' . $line['booking_id']) }}" wire:navigate class="text-xs font-medium text-primary-700 hover:underline">{{ __('Open the booking') }}</a>
                        @endif
                    </div>
                @endforeach
            </div>

            <div class="mt-5 flex justify-end gap-2">
                <button type="button" wire:click="closeTrips" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                @if ($showPay)
                    <a href="{{ $payUrl($trips['id']) }}" wire:navigate class="o-btn-primary text-sm">{{ __('Pay') }}</a>
                @endif
            </div>
        </div>
    </div>
@endif
