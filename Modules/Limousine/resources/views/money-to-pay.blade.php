{{--
    Money to pay: who is waiting for money from us (outside drivers, other
    companies, people who brought a job), longest waiting first. One next-step
    button per line (Pay); everything else sits under the three dots.
    Built from MoneyOwed, LimoPayout and StartClean.
--}}
@php
    $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $kinds = [
        'driver' => __('Outside driver'),
        'company' => __('Other company'),
        'agent' => __('Brought the job'),
    ];
    $chips = [
        'all' => __('All'),
        'company' => __('Companies'),
        'driver' => __('Drivers'),
        'agent' => __('Brought jobs'),
    ];
    $methodLabels = ['cash' => __('Cash'), 'transfer' => __('Bank transfer'), 'benefit' => __('Benefit')];
    $tripsLabel = static fn (int $n): string => $n === 1 ? __('1 trip') : __(':count trips', ['count' => $n]);
    $daysLabel = static fn (?int $d): string => match (true) {
        $d === null => '',
        $d === 0 => __('Today'),
        $d === 1 => __('1 day'),
        default => __(':count days', ['count' => $d]),
    };
    $menuItem = 'flex w-full items-center gap-2 px-3 py-2 text-start text-xs font-medium text-chrome-800 hover:bg-chrome-50';
    $tabClass = static fn (bool $on): string => '-mb-px border-b-2 px-4 py-2 text-sm font-medium ' . ($on ? 'border-primary-600 text-primary-700' : 'border-transparent text-chrome-500 hover:text-chrome-700');
    $chipClass = static fn (bool $on): string => 'rounded-lg border px-3 py-1.5 text-sm font-medium ' . ($on ? 'border-primary-400 bg-primary-400 text-chrome-900' : 'border-chrome-200 bg-white text-chrome-700 hover:bg-chrome-50');
    $payUrl = static fn (string $id): string => url('/app/limousine/money_to_pay/pay') . '?who=' . rawurlencode($id);
    $cleanUrl = static fn (string $id): string => url('/app/limousine/money_to_pay/start-clean') . '?who=' . rawurlencode($id);
@endphp

<div class="mx-auto max-w-5xl p-4 sm:p-6" data-money-to-pay>
    <x-page-header :title="__('Money to pay')" :subtitle="__('Who is waiting for money from us, and for which trips.')" icon="wallet" accent="emerald">
        <x-slot:actions>
            <x-dots-menu>
                <a href="{{ url('/app/limousine/money_to_pay/start-clean') }}" wire:navigate @click="open = false" class="{{ $menuItem }}" data-open-start-clean>{{ __('Start clean') }}</a>
                <a href="{{ url('/app/limousine/driver-payments') }}" wire:navigate @click="open = false" class="{{ $menuItem }}">{{ __('Driver payments') }}</a>
                <a href="{{ url('/app/limousine/commissions') }}" wire:navigate @click="open = false" class="{{ $menuItem }}">{{ __('Commissions') }}</a>
            </x-dots-menu>
        </x-slot:actions>
    </x-page-header>

    @if (session('toast'))
        <p class="mb-4 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-money-notice>{{ session('toast') }}</p>
    @endif

    {{-- Start clean has names left: say so before the figures are trusted. --}}
    @if ($startCleanLeft > 0)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-400 bg-white p-4" data-start-clean-banner>
            <div class="min-w-0">
                <div class="text-sm font-semibold text-chrome-900">
                    {{ $startCleanLeft === 1 ? __('Start clean: 1 name left to answer') : __('Start clean: :count names left to answer', ['count' => $startCleanLeft]) }}
                </div>
                <p class="mt-0.5 text-xs text-chrome-500">{{ __('Payments made before this page existed were not written down, so part of what is shown here is already paid. Answer once for each name.') }}</p>
            </div>
            <a href="{{ url('/app/limousine/money_to_pay/start-clean') }}" wire:navigate class="o-btn-primary text-sm" data-start-clean>{{ __('Start clean') }}</a>
        </div>
    @endif

    <div class="mb-4 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
        <div class="text-[11px] font-bold uppercase tracking-wide text-chrome-400">{{ __('Waiting now') }}</div>
        <div class="mt-2 flex flex-wrap items-baseline gap-x-3 gap-y-1">
            <span class="text-3xl font-bold tracking-tight text-chrome-900" data-waiting-total>{{ $money($total) }}</span>
            <span class="text-sm font-medium text-chrome-600" data-waiting-names>{{ $names === 1 ? __('1 name') : __(':count names', ['count' => $names]) }}</span>
        </div>
        <p class="mt-1 text-xs text-chrome-500">{{ __('Longest waiting first') }}</p>
    </div>

    <div class="mb-4 flex gap-1 border-b border-chrome-200">
        <button type="button" wire:click="setTab('waiting')" class="{{ $tabClass($tab === 'waiting') }}" data-tab-waiting>{{ __('Waiting now') }}</button>
        <button type="button" wire:click="setTab('paid')" class="{{ $tabClass($tab === 'paid') }}" data-tab-paid>{{ __('Payments made') }}</button>
    </div>

    @if ($tab === 'waiting')
        <div class="mb-4 flex flex-wrap gap-2" data-kind-chips>
            @foreach ($chips as $value => $label)
                <button type="button" wire:click="setShow('{{ $value }}')" class="{{ $chipClass($show === $value) }}" data-chip="{{ $value }}">
                    {{ $label }} <span class="ms-1 {{ $show === $value ? 'text-chrome-900' : 'text-chrome-400' }}">{{ $counts[$value] ?? 0 }}</span>
                </button>
            @endforeach
        </div>

        <div class="mb-6 divide-y divide-chrome-100 rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-waiting-list>
            @forelse ($rows as $row)
                <div wire:key="wait-{{ $row['id'] }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-waiting="{{ $row['id'] }}">
                    <div class="min-w-0 flex-1">
                        <div class="truncate font-semibold text-chrome-900">{{ $row['name'] }}</div>
                        <div class="text-xs text-chrome-500">{{ $kinds[$row['kind']] ?? $row['kind'] }} · {{ $tripsLabel($row['trips']) }}</div>
                    </div>
                    <div class="text-end">
                        <div class="font-bold text-chrome-900" data-amount>{{ $money($row['amount']) }}</div>
                        <div class="text-xs text-chrome-500" data-since>@if ($row['since']){{ __('Waiting since :date', ['date' => $row['since']->format('j-M-Y')]) }} · @endif{{ $daysLabel($row['days']) }}</div>
                    </div>
                    <div class="flex items-center gap-2 print:hidden">
                        <a href="{{ $payUrl($row['id']) }}" wire:navigate class="o-btn-primary px-3 py-1 text-xs" data-pay="{{ $row['id'] }}">{{ __('Pay') }}</a>
                        <x-dots-menu aria-label="{{ __('More for :name', ['name' => $row['name']]) }}">
                            <button type="button" @click="open = false" wire:click="showTrips(@js($row['id']))" class="{{ $menuItem }}" data-see-trips>{{ __('See the trips') }}</button>
                            @if (isset($cleanable[$row['id']]))
                                <a href="{{ $cleanUrl($row['id']) }}" wire:navigate @click="open = false" class="{{ $menuItem }}" data-clean-name>{{ __('Start clean for this name') }}</a>
                            @endif
                        </x-dots-menu>
                    </div>
                </div>
            @empty
                <div class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('Nobody is waiting for money right now.') }}</div>
            @endforelse
        </div>

        @if (count($blocked) > 0)
            <h2 class="mb-2 text-base font-semibold text-chrome-900" data-blocked-title>{{ __('Cannot be paid yet') }} <span class="text-chrome-400">· {{ count($blocked) }}</span></h2>
            <div class="mb-3 divide-y divide-chrome-100 rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-blocked-list>
                @foreach ($blocked as $row)
                    <div wire:key="block-{{ $row['id'] }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-blocked="{{ $row['id'] }}">
                        <div class="min-w-0 flex-1">
                            <div class="truncate font-semibold text-chrome-900">{{ $row['name'] }}</div>
                            <div class="text-xs text-chrome-500">{{ $kinds[$row['kind']] ?? $row['kind'] }} · {{ $tripsLabel($row['trips']) }} · {{ __('no amount typed') }}</div>
                        </div>
                        <div class="text-xs text-chrome-500">{{ $daysLabel($row['days']) }}</div>
                        <button type="button" wire:click="showTrips(@js($row['id']), true)" class="o-btn-ghost px-3 py-1 text-xs ring-1 ring-chrome-200 print:hidden" data-fix="{{ $row['id'] }}">{{ __('Fix') }}</button>
                    </div>
                @endforeach
            </div>
            <p class="mb-6 text-xs text-chrome-500">{{ __('These trips name someone but have no amount, so nobody can be paid for them. Open the trip and press Assign car & driver (on a closed trip: What we pay for this trip), then answer what we pay. An amount moves the name up to the list. Nothing to pay takes the trip out of this group. A driver on a salary leaves this group when his pay type is set to Company on his page.') }}</p>
        @endif

        <p class="text-xs text-chrome-500">{{ __('A name leaves this list when its payment is saved with the proof.') }}</p>
    @else
        {{-- Every payment made here, cancelled ones included. --}}
        <div class="mb-4 divide-y divide-chrome-100 rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-payments>
            @forelse ($payments as $p)
                {{-- A cancelled payment keeps its full strength: the reason is what a person comes here to read. --}}
                <div wire:key="paid-{{ $p->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-payment="{{ $p->id }}">
                    <div class="min-w-0 flex-1">
                        <div class="truncate font-semibold text-chrome-900">{{ $p->payee_name }}</div>
                        <div class="text-xs text-chrome-500">
                            {{ $p->reference }} · {{ $p->paid_on->format('j-M-Y') }} ·
                            {{ $p->isBeforeStart() ? __('Before the list started') : ($methodLabels[$p->method] ?? $p->method) }}
                            · {{ $kinds[$p->payee_kind] ?? $p->payee_kind }}
                            @if ($p->recordedBy) · {{ __('by :name', ['name' => $p->recordedBy->name]) }} @endif
                        </div>
                        @if ($p->isBeforeStart())
                            {{-- The stored note is plain English; the screen says it in the reader's language. --}}
                            <div class="text-xs text-chrome-500">{{ __('Paid before the list started, not written down.') }}</div>
                        @elseif ($p->note)
                            <div class="text-xs text-chrome-500">{{ $p->note }}</div>
                        @endif
                        @if ($p->isCancelled())
                            <div class="text-xs font-semibold text-red-600" data-cancelled>{{ __('Cancelled by :name: :reason', ['name' => $p->cancelledBy?->name ?? '—', 'reason' => $p->cancel_reason]) }}</div>
                        @endif
                    </div>
                    <div class="text-end font-bold {{ $p->isCancelled() ? 'text-chrome-600 line-through' : 'text-chrome-900' }}">{{ $money($p->amount) }}</div>
                    <div class="print:hidden">
                        <x-dots-menu>
                            @if ($p->hasProof())
                                <a href="{{ url('/app/limousine/money_to_pay/payment/' . $p->id . '/proof') }}" target="_blank" rel="noopener" @click="open = false" class="{{ $menuItem }}" data-see-proof>{{ __('See the proof') }}</a>
                            @endif
                            <button type="button" @click="open = false" wire:click="showPayout({{ $p->id }})" class="{{ $menuItem }}" data-payment-trips>{{ __('See the trips') }}</button>
                            @if ($p->isBeforeStart())
                                {{-- A row "Start clean" wrote is changed there, by answering again: its answer stands while it does. --}}
                                @if (! $p->isCancelled() || isset($cleanable[\Modules\Limousine\Support\MoneyOwed::id($p->payee_kind, $p->payeeKey())]))
                                    <a href="{{ $cleanUrl(\Modules\Limousine\Support\MoneyOwed::id($p->payee_kind, $p->payeeKey())) }}" wire:navigate @click="open = false" class="{{ $menuItem }}" data-clean-payment>{{ __('Start clean for this name') }}</a>
                                @endif
                            @elseif ($isOwner && ! $p->isCancelled())
                                <button type="button" @click="open = false" wire:click="openCancel({{ $p->id }})" class="{{ $menuItem }} text-red-600" data-cancel-payment>{{ __('Cancel this payment') }}</button>
                            @endif
                        </x-dots-menu>
                    </div>
                </div>
            @empty
                <div class="px-4 py-10 text-center text-sm text-chrome-400">{{ __('No payments yet.') }}</div>
            @endforelse
        </div>
        <div class="mb-4">{{ $payments?->links('vendor.pagination.compact') }}</div>
        <p class="text-xs text-chrome-500">{{ __('A payment is never deleted. A mistake is cancelled with a reason.') }}</p>
    @endif

    {{-- The trips of one name. --}}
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
                    @if (! $tripsBlocked)
                        <a href="{{ $payUrl($trips['id']) }}" wire:navigate class="o-btn-primary text-sm">{{ __('Pay') }}</a>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- The trips one payment paid. --}}
    @if ($payout !== null)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closePayout()">
            <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-5 shadow-xl sm:p-6" x-on:click.outside="$wire.closePayout()" data-payment-panel>
                <h2 class="text-sm font-semibold text-chrome-800">{{ $payout->reference }} · {{ $payout->payee_name }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ $payout->paid_on->format('j-M-Y') }} · {{ $money($payout->amount) }}</p>

                <div class="mt-4 divide-y divide-chrome-100">
                    @forelse ($payout->trips as $trip)
                        <div class="flex flex-wrap items-start gap-x-4 gap-y-1 py-2 text-sm" wire:key="ptrip-{{ $trip->id }}">
                            <div class="min-w-0 flex-1 text-chrome-800">
                                @if ($trip->leg_id === null)
                                    {{ __('Left from before') }}
                                @elseif ($trip->leg !== null)
                                    <a href="{{ url('/app/limousine/booking/' . $trip->leg->legable_id) }}" wire:navigate class="text-primary-700 hover:underline">{{ $trip->label }}</a>
                                @else
                                    {{ $trip->label }}
                                @endif
                            </div>
                            <div class="font-semibold text-chrome-900">{{ $money($trip->amount) }}</div>
                        </div>
                    @empty
                        <p class="py-4 text-sm text-chrome-500">{{ __('No trips were named. The amount comes off the oldest trips first.') }}</p>
                    @endforelse
                </div>

                <div class="mt-5 flex justify-end">
                    <button type="button" wire:click="closePayout" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Cancel a payment (owner). --}}
    @if ($cancelling !== null)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeCancel()">
            <div class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl" x-on:click.outside="$wire.closeCancel()" data-cancel-form>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Cancel this payment') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ $cancelling->reference }} · {{ $cancelling->payee_name }} · {{ $money($cancelling->amount) }}</p>
                <p class="mt-1 text-xs text-chrome-500">{{ __('It stays in the list, crossed out, and stops counting as paid. Its trips are waiting again.') }}</p>
                <label class="mt-4 block text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Reason') }} <span class="text-red-500">*</span></label>
                <input type="text" wire:model="cancelReason" maxlength="500" class="o-input mt-1 w-full">
                @error('cancelReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeCancel" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="button" wire:click="confirmCancel" wire:loading.attr="disabled" class="rounded-lg bg-red-600 px-3 py-1.5 text-sm font-semibold text-white">{{ __('Cancel payment') }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
