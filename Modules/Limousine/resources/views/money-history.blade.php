{{--
    The history of one name on Money to pay: three figures (what its trips
    came to, what was paid, what is owed now), its trips day by day for a
    period, and every payment made to it. Nothing is changed on this page.
    Built by PayeeHistory, which reads MoneyOwed.
--}}
@php
    use Modules\Limousine\Support\PayeeHistory;

    $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $kinds = [
        'driver' => __('Outside driver'),
        'company' => __('Other company'),
        'agent' => __('Brought the job'),
    ];
    $methodLabels = ['cash' => __('Cash'), 'transfer' => __('Bank transfer'), 'benefit' => __('Benefit'), 'before_start' => __('Before the list started')];
    $tripsLabel = static fn (int $n): string => $n === 1 ? __('1 trip') : __(':count trips', ['count' => $n]);
    $stateClass = [
        PayeeHistory::WAITING => 'text-amber-600',
        PayeeHistory::PART => 'text-amber-600',
        PayeeHistory::PAID => 'text-emerald-600',
        PayeeHistory::AHEAD => 'text-chrome-500',
        PayeeHistory::NO_AMOUNT => 'text-red-600',
        PayeeHistory::NOTHING => 'text-chrome-500',
    ];
    // Inside an Arabic sentence a date or a Latin name would be read back to
    // front. These keep each one whole and the right way round.
    $day = static fn (\Illuminate\Support\Carbon $d): string => "\u{2066}" . $d->format('j-M-Y') . "\u{2069}";
    $whole = static fn (string $text): string => "\u{2068}" . $text . "\u{2069}";
    $box = 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5';
    $boxLabel = 'text-[11px] font-bold uppercase tracking-wide text-chrome-400';
@endphp

<div class="mx-auto max-w-5xl p-4 sm:p-6" data-money-history>
    <x-form-breadcrumb :parent="__('Money to pay')" :parent-url="url('/app/limousine/money_to_pay')" :current="$history !== null ? __('History of :name', ['name' => $whole($history['name'])]) : __('History')" class="print:hidden" />

    @if ($history === null)
        <div class="rounded-2xl bg-white p-6 text-sm text-chrome-600 shadow-sm ring-1 ring-chrome-900/5" data-nobody>
            <p class="font-semibold text-chrome-800">{{ __('Nobody by this name is on Money to pay.') }}</p>
            <p class="mt-1">{{ __('Go back to the list and open the history from there.') }}</p>
            <a href="{{ url('/app/limousine/money_to_pay') }}?tab=names" wire:navigate class="o-btn-primary mt-4 inline-flex text-sm">{{ __('Money to pay') }}</a>
        </div>
    @else
        @php
            $payUrl = url('/app/limousine/money_to_pay/pay') . '?who=' . rawurlencode($history['id']);
            $byDay = collect($history['trips'])->groupBy(static fn (array $trip): string => $trip['at']?->format('Y-m-d') ?? '');
        @endphp

        <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <div class="text-xs text-chrome-500">{{ $kinds[$history['kind']] ?? $history['kind'] }}@if ($history['phone'] !== '') · <span dir="ltr">{{ $history['phone'] }}</span>@endif</div>
                <h1 class="mt-1 text-2xl font-bold tracking-tight text-chrome-900" data-history-name>{{ __('History of :name', ['name' => $whole($history['name'])]) }}</h1>
            </div>
            <div class="flex flex-wrap items-center gap-2 print:hidden">
                <button type="button" onclick="window.print()" class="o-btn-ghost text-sm ring-1 ring-chrome-200">{{ __('Print') }}</button>
                @if ($history['owed'] > 0 && $refusal === null)
                    <a href="{{ $payUrl }}" wire:navigate class="o-btn-primary text-sm" data-pay-now>{{ __('Pay') }}</a>
                @endif
            </div>
        </div>

        {{-- Asked to wait on Monday's pay list: say so where Pay would be. --}}
        @if ($refusal !== null && $history['owed'] > 0)
            <p class="mb-4 rounded-lg border border-amber-400 px-3 py-2 text-sm text-amber-600" data-history-wait>{{ $refusal }}</p>
        @endif

        <div class="mb-2 grid gap-4 sm:grid-cols-3" data-history-figures>
            <div class="{{ $box }}">
                <div class="{{ $boxLabel }}">{{ __('Trips came to') }}</div>
                <div class="mt-2 text-2xl font-bold tracking-tight text-chrome-900" data-earned>{{ $money($history['earned']) }}</div>
                <p class="mt-1 text-xs text-chrome-500">
                    @if ($history['counted_from'] !== null)
                        {{ __(':trips driven since :date', ['trips' => $tripsLabel($history['earned_trips']), 'date' => $day($history['counted_from'])]) }}
                    @else
                        {{ $tripsLabel($history['earned_trips']) }}
                    @endif
                </p>
            </div>
            <div class="{{ $box }}">
                <div class="{{ $boxLabel }}">{{ __('Paid') }}</div>
                <div class="mt-2 text-2xl font-bold tracking-tight text-emerald-600" data-paid>{{ $money($history['paid']) }}</div>
                <p class="mt-1 text-xs text-chrome-500">{{ __('Every payment not cancelled.') }}</p>
            </div>
            <div class="{{ $box }}">
                <div class="{{ $boxLabel }}">{{ __('Owed now') }}</div>
                <div class="mt-2 text-2xl font-bold tracking-tight text-chrome-900" data-owed>{{ $money($history['owed']) }}</div>
                <p class="mt-1 text-xs text-chrome-500" data-owed-note>
                    @if ($history['ahead'] > 0)
                        {{ __('Paid ahead :amount', ['amount' => $money($history['ahead'])]) }}
                    @elseif ($history['owed'] <= 0)
                        {{ __('Nothing is waiting.') }}
                    @elseif ($history['waiting_trips'] > 0 && $history['oldest_waiting'] !== null)
                        {{ __(':trips waiting, the oldest from :date', ['trips' => $tripsLabel($history['waiting_trips']), 'date' => $day($history['oldest_waiting'])]) }}
                    @endif
                </p>
            </div>
        </div>
        @if ($history['rest'] > 0)
            <p class="mb-2 text-xs text-chrome-500" data-rest>{{ __('Of what is owed, :amount is left from before: the trips already paid were worth more than the money paid for them.', ['amount' => $money($history['rest'])]) }}</p>
        @endif
        @if ($history['counted_from'] !== null)
            <p class="mb-6 text-xs text-chrome-500">{{ __('Trips before :date were paid outside the system, so they are not counted.', ['date' => $day($history['counted_from'])]) }}</p>
        @else
            <div class="mb-6"></div>
        @endif

        {{-- Trips, day by day. --}}
        <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="text-base font-semibold text-chrome-900">{{ __('Trips, day by day') }}</h2>
                <p class="text-xs text-chrome-500" data-period>
                    <bdi>{{ $history['from']->format('j-M-Y') }}</bdi> – <bdi>{{ $history['to']->format('j-M-Y') }}</bdi>
                    @if ($chosen) · {{ __('Every trip still waiting is in this period.') }} @endif
                </p>
            </div>
            <div class="flex flex-wrap items-end gap-2 print:hidden">
                <div class="flex items-center gap-1">
                    <button type="button" wire:click="shiftMonth(-1)" class="rounded-lg px-2 py-1.5 text-chrome-500 hover:bg-chrome-100" aria-label="{{ __('Previous month') }}" data-prev-month>
                        <svg class="size-4 rtl:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M11.78 5.22a.75.75 0 0 1 0 1.06L8.06 10l3.72 3.72a.75.75 0 1 1-1.06 1.06l-4.25-4.25a.75.75 0 0 1 0-1.06l4.25-4.25a.75.75 0 0 1 1.06 0Z" clip-rule="evenodd"/></svg>
                    </button>
                    <span class="min-w-28 text-center text-sm font-semibold text-chrome-800">{{ $isMonth ? $history['from']->translatedFormat('F Y') : __('Month') }}</span>
                    <button type="button" wire:click="shiftMonth(1)" class="rounded-lg px-2 py-1.5 text-chrome-500 hover:bg-chrome-100" aria-label="{{ __('Next month') }}" data-next-month>
                        <svg class="size-4 rtl:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8.22 5.22a.75.75 0 0 1 1.06 0l4.25 4.25a.75.75 0 0 1 0 1.06l-4.25 4.25a.75.75 0 0 1-1.06-1.06L11.94 10 8.22 6.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
                    </button>
                </div>
                <div>
                    <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('From') }}</label>
                    <input type="date" wire:model.live="from" class="o-input py-1.5 text-sm">
                </div>
                <div>
                    <label class="mb-1 block text-xs font-medium text-chrome-500">{{ __('To') }}</label>
                    <input type="date" wire:model.live="to" class="o-input py-1.5 text-sm">
                </div>
                @if (! $chosen)
                    <button type="button" wire:click="showWaiting" class="o-btn-ghost text-sm ring-1 ring-chrome-200" data-show-waiting>{{ __('Show the trips still waiting') }}</button>
                @endif
            </div>
        </div>

        {{-- A period too long for one page: say what is shown, never cut in silence. --}}
        @if ($history['cut'])
            <p class="mb-3 rounded-lg border border-amber-400 px-3 py-2 text-sm text-amber-600" data-history-cut>{{ __('This period has more than :count trips. The first :count are shown: choose a shorter period to see the rest.', ['count' => number_format(count($history['trips']))]) }}</p>
        @endif

        <div class="mb-2 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-history-trips>
            @forelse ($byDay as $day => $trips)
                @php
                    $dayTotal = 0.0;
                    foreach ($trips as $t) {
                        if ($t['amount'] !== null && in_array($t['state'], [PayeeHistory::WAITING, PayeeHistory::PART, PayeeHistory::PAID], true)) {
                            $dayTotal += $t['amount'];
                        }
                    }
                    $first = $trips->first();
                @endphp
                <div wire:key="day-{{ $day }}" class="border-b border-chrome-100 last:border-b-0 print:break-inside-avoid" data-day="{{ $day }}">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 bg-chrome-50 px-4 py-2 text-xs font-semibold text-chrome-600">
                        <span><bdi>{{ $first['at']?->translatedFormat('D j M Y') ?? '—' }}</bdi> · {{ $tripsLabel($trips->count()) }}</span>
                        {{-- A day whose trips are all not driven yet, or without an amount, has no figure. --}}
                        <span data-day-total>{{ $dayTotal > 0 ? $money(round($dayTotal, 3)) : '' }}</span>
                    </div>
                    @foreach ($trips as $trip)
                        <div wire:key="htrip-{{ $trip['id'] }}" class="flex flex-wrap items-start gap-x-4 gap-y-1 px-4 py-2 text-sm" data-history-trip="{{ $trip['id'] }}">
                            <div class="w-16 shrink-0 text-xs text-chrome-500"><bdi>{{ $trip['at']?->format('g:i A') ?? '' }}</bdi></div>
                            <div class="min-w-0 flex-1">
                                <div class="text-chrome-800">
                                    @if ($trip['booking_id'] !== null && $trip['reference'] !== '')
                                        <a href="{{ url('/app/limousine/booking/' . $trip['booking_id']) }}" wire:navigate class="font-medium text-primary-700 hover:underline"><bdi>#{{ $trip['reference'] }}</bdi></a> ·
                                    @endif
                                    {{ $trip['route'] }}
                                </div>
                                @if ($trip['customer'] !== '')
                                    <div class="text-xs text-chrome-500">{{ $trip['customer'] }}</div>
                                @endif
                            </div>
                            <div class="text-end">
                                <div class="font-semibold text-chrome-900">{{ $trip['amount'] !== null ? $money($trip['amount']) : '—' }}</div>
                                <div class="text-xs font-medium {{ $stateClass[$trip['state']] ?? 'text-chrome-500' }}" data-state="{{ $trip['state'] }}">
                                    @switch($trip['state'])
                                        @case(PayeeHistory::WAITING) {{ __('Not paid yet') }} @break
                                        @case(PayeeHistory::PART) {{ __('Part paid, :amount left', ['amount' => $money($trip['left'])]) }} @break
                                        @case(PayeeHistory::PAID)
                                            {{ __('Paid') }}@if ($trip['paid_by'] !== '') · <bdi>{{ $trip['paid_by'] }}</bdi>@endif
                                            @break
                                        @case(PayeeHistory::AHEAD) {{ __('Not driven yet') }} @break
                                        @case(PayeeHistory::NO_AMOUNT) {{ __('No amount yet') }} @break
                                        @default {{ __('Nothing to pay') }}
                                    @endswitch
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @empty
                <div class="px-4 py-10 text-center text-sm text-chrome-400" data-no-trips>{{ __('No trips in this period.') }}</div>
            @endforelse
        </div>
        <p class="mb-8 text-xs text-chrome-500" data-period-total>
            {{ $history['cut']
                ? __('The trips shown: :trips, :amount.', ['trips' => $tripsLabel(count($history['trips'])), 'amount' => $money($history['period_total'])])
                : __('In this period: :trips, :amount.', ['trips' => $tripsLabel(count($history['trips'])), 'amount' => $money($history['period_total'])]) }}
            {{ __('A trip not driven yet, or with no amount, is not in the amount.') }}
        </p>

        {{-- Every payment made to this name. --}}
        <h2 class="mb-3 text-base font-semibold text-chrome-900">{{ __('Payments made') }} <span class="text-chrome-400">· {{ count($history['payments']) }}</span></h2>
        <div class="mb-3 divide-y divide-chrome-100 rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-history-payments>
            @forelse ($history['payments'] as $i => $p)
                <div wire:key="hpay-{{ $i }}" class="flex flex-wrap items-start gap-x-4 gap-y-1 px-4 py-3 print:break-inside-avoid" data-history-payment>
                    <div class="min-w-0 flex-1">
                        <div class="text-sm font-medium text-chrome-800">
                            <bdi>{{ $p['at']?->format('j-M-Y') ?? '—' }}</bdi>
                            @if ($p['reference'] !== '') · <bdi>{{ $p['reference'] }}</bdi> @endif
                            @if ($p['before_start'])
                                · {{ __('Before the list started') }}
                            @elseif ($p['method'] !== '')
                                · {{ $methodLabels[$p['method']] ?? $p['method'] }}
                            @endif
                        </div>
                        <div class="text-xs text-chrome-500">
                            @if ($p['source'] === PayeeHistory::SOURCE_DRIVER_PAGE)
                                {{ __('Recorded on Driver payments') }}
                            @elseif ($p['source'] === PayeeHistory::SOURCE_COMMISSION_PAGE)
                                {{ __('Marked paid on Commissions') }}
                            @else
                                {{ __('Paid on Money to pay') }}
                            @endif
                            @if ($p['by'] !== '') · {{ __('by :name', ['name' => $whole($p['by'])]) }} @endif
                            @if ($p['asked_by'] !== '') · {{ __('asked for by :name', ['name' => $whole($p['asked_by'])]) }} @endif
                            @if ($p['trips'] !== null && $p['trips'] > 0) · {{ $tripsLabel($p['trips']) }} @endif
                        </div>
                        @if ($p['before_start'])
                            <div class="text-xs text-chrome-500">{{ __('Paid before the list started, not written down.') }}</div>
                        @elseif ($p['note'] !== '')
                            <div class="text-xs text-chrome-500">{{ $p['note'] }}</div>
                        @endif
                        @if ($p['cancelled'])
                            <div class="text-xs font-semibold text-red-600" data-cancelled>{{ __('Cancelled by :name: :reason', ['name' => $p['cancelled_by'] !== '' ? $p['cancelled_by'] : '—', 'reason' => $p['cancel_reason']]) }}</div>
                        @endif
                    </div>
                    <div class="text-end">
                        <div class="font-bold {{ $p['cancelled'] ? 'text-chrome-600 line-through' : 'text-chrome-900' }}">{{ $money($p['amount']) }}</div>
                        @if ($p['proof'] && $p['payout_id'] !== null)
                            <a href="{{ url('/app/limousine/money_to_pay/payment/' . $p['payout_id'] . '/proof') }}" target="_blank" rel="noopener" class="text-xs font-medium text-primary-700 hover:underline print:hidden" data-see-proof>{{ __('See the proof') }}</a>
                        @endif
                    </div>
                </div>
            @empty
                <div class="px-4 py-10 text-center text-sm text-chrome-400" data-no-payments>{{ __('No payments yet.') }}</div>
            @endforelse
        </div>
        <p class="text-xs text-chrome-500">{{ __('A payment is never deleted. A mistake is cancelled with a reason.') }}</p>
    @endif
</div>
