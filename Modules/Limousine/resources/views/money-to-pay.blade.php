{{--
    Money to pay: who is waiting for money from us (outside drivers, other
    companies, people who brought a job), longest waiting first. One next-step
    button per line (Pay); everything else sits under the three dots.
    Every tab can be narrowed to one section: Commissions, Drivers, Companies.
    "All names" lists everybody the list knows, with the way into each name's
    history (MoneyHistory).
    Built from MoneyOwed, LimoPayout and StartClean.
--}}
@php
    $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $kinds = [
        'driver' => __('Outside driver'),
        'company' => __('Other company'),
        'agent' => __('Brought the job'),
    ];
    // The sections, in the owner's order (2026-12-20). "Commissions" is the
    // people who brought a job: the word the desk already uses for them.
    $chips = [
        'all' => __('All'),
        'agent' => __('Commissions'),
        'driver' => __('Drivers'),
        'company' => __('Companies'),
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
    $historyUrl = static fn (string $id): string => url('/app/limousine/money_to_pay/history') . '?who=' . rawurlencode($id);
    // Inside an Arabic sentence a date would be read back to front: this keeps it whole.
    $day = static fn (\Illuminate\Support\Carbon $d): string => "\u{2066}" . $d->format('j-M-Y') . "\u{2069}";
@endphp

<div class="mx-auto max-w-5xl p-4 sm:p-6" data-money-to-pay>
    <x-page-header :title="__('Money to pay')" :subtitle="__('Who is waiting for money from us, and for which trips.')" icon="wallet" accent="emerald">
        <x-slot:actions>
            @if ($yourMoneyReady)
                <a href="{{ url('/app/limousine/your_money') }}" wire:navigate class="o-btn-ghost text-sm ring-1 ring-chrome-200" data-open-your-money>{{ __('Your money') }}</a>
            @endif
            @if ($payListReady)
                <a href="{{ url('/app/limousine/money_to_pay/pay-list') }}" wire:navigate class="o-btn-ghost text-sm ring-1 ring-chrome-200" data-open-pay-list>{{ __('Monday\'s pay list') }}</a>
            @endif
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
        <button type="button" wire:click="setTab('names')" class="{{ $tabClass($tab === 'names') }}" data-tab-names>{{ __('All names') }}</button>
    </div>

    {{-- The sections, on every tab. The figure on each is what the open tab lists there: names waiting, payments made, or names. --}}
    <div class="mb-4 flex flex-wrap gap-2" data-kind-chips>
        @foreach ($chips as $value => $label)
            <button type="button" wire:click="setShow('{{ $value }}')" class="{{ $chipClass($show === $value) }}" data-chip="{{ $value }}">
                {{ $label }} <span class="ms-1 {{ $show === $value ? 'text-chrome-900' : 'text-chrome-400' }}" data-chip-count>{{ $counts[$value] ?? 0 }}</span>
            </button>
        @endforeach
    </div>

    @if ($tab === 'waiting')
        {{-- What the chosen section alone is waiting for. --}}
        @if ($show !== 'all' && count($rows) > 0)
            <p class="mb-3 text-sm text-chrome-600" data-section-total>{{ __(':section: :amount waiting', ['section' => $chips[$show], 'amount' => $money($sectionTotal)]) }}</p>
        @endif

        <div class="mb-6 divide-y divide-chrome-100 rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-waiting-list>
            @forelse ($rows as $row)
                <div wire:key="wait-{{ $row['id'] }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-waiting="{{ $row['id'] }}">
                    @php $mark = $marks[$row['id']] ?? null; @endphp
                    <div class="min-w-0 flex-1">
                        <div class="truncate font-semibold text-chrome-900"><bdi>{{ $row['name'] }}</bdi></div>
                        <div class="text-xs text-chrome-500">{{ $kinds[$row['kind']] ?? $row['kind'] }} · {{ $tripsLabel($row['trips']) }}</div>
                        {{-- What Monday's pay list decided about this name. --}}
                        @if ($mark !== null && $mark['until'] !== null)
                            <div class="text-xs text-amber-600" data-mark-wait>{{ __('The owner asked to wait until :day', ['day' => $mark['until']->translatedFormat('D j M')]) }}</div>
                        @elseif ($mark !== null && $mark['yes_at'] !== null)
                            <div class="text-xs text-emerald-600" data-mark-yes>
                                @php $yesDay = $mark['yes_at']->translatedFormat('D j M'); @endphp
                                @if ($mark['in_parts'])
                                    {{ $mark['yes'] < $row['amount']
                                        ? __('The owner said yes to :amount, the first time on :day', ['amount' => $money($mark['yes']), 'day' => $yesDay])
                                        : __('The owner said yes, the first time on :day', ['day' => $yesDay]) }}
                                @else
                                    {{ $mark['yes'] < $row['amount']
                                        ? __('The owner said yes to :amount on :day', ['amount' => $money($mark['yes']), 'day' => $yesDay])
                                        : __('The owner said yes on :day', ['day' => $yesDay]) }}
                                @endif
                            </div>
                        @endif
                    </div>
                    <div class="text-end">
                        <div class="font-bold text-chrome-900" data-amount>{{ $money($row['amount']) }}</div>
                        <div class="text-xs text-chrome-500" data-since>@if ($row['since']){{ __('Waiting since :date', ['date' => $day($row['since'])]) }} · @endif{{ $daysLabel($row['days']) }}</div>
                    </div>
                    <div class="flex items-center gap-2 print:hidden">
                        {{-- A name asked to wait cannot be paid: no Pay button until its day. --}}
                        @if ($mark === null || $mark['until'] === null)
                            <a href="{{ $payUrl($row['id']) }}" wire:navigate class="o-btn-primary px-3 py-1 text-xs" data-pay="{{ $row['id'] }}">{{ __('Pay') }}</a>
                        @endif
                        <x-dots-menu aria-label="{{ __('More for :name', ['name' => $row['name']]) }}">
                            <button type="button" @click="open = false" wire:click="showTrips(@js($row['id']))" class="{{ $menuItem }}" data-see-trips>{{ __('See the trips') }}</button>
                            <a href="{{ $historyUrl($row['id']) }}" wire:navigate @click="open = false" class="{{ $menuItem }}" data-history>{{ __('History') }}</a>
                            @if (isset($cleanable[$row['id']]))
                                <a href="{{ $cleanUrl($row['id']) }}" wire:navigate @click="open = false" class="{{ $menuItem }}" data-clean-name>{{ __('Start clean for this name') }}</a>
                            @endif
                        </x-dots-menu>
                    </div>
                </div>
            @empty
                {{-- An empty section is not an empty list: say which one it is. --}}
                <div class="px-4 py-10 text-center text-sm text-chrome-400" data-nobody>{{ $show !== 'all' && $names > 0 ? __('Nobody in this section is waiting for money.') : __('Nobody is waiting for money right now.') }}</div>
            @endforelse
        </div>

        @if (count($blocked) > 0)
            <h2 class="mb-2 text-base font-semibold text-chrome-900" data-blocked-title>{{ __('Cannot be paid yet') }} <span class="text-chrome-400">· {{ count($blocked) }}</span></h2>
            <div class="mb-3 divide-y divide-chrome-100 rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-blocked-list>
                @foreach ($blocked as $row)
                    <div wire:key="block-{{ $row['id'] }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-blocked="{{ $row['id'] }}">
                        <div class="min-w-0 flex-1">
                            <div class="truncate font-semibold text-chrome-900"><bdi>{{ $row['name'] }}</bdi></div>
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
    @elseif ($tab === 'names')
        {{-- Everybody the list knows, owed something or not. One next step per line: its history. --}}
        <div class="mb-4 divide-y divide-chrome-100 rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-names-list>
            @forelse ($everyone as $row)
                {{-- On a phone the name takes the first line to itself: it is what the line is read by. --}}
                <div wire:key="name-{{ $row['id'] }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-name="{{ $row['id'] }}">
                    <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                        <div class="truncate font-semibold text-chrome-900"><bdi>{{ $row['name'] }}</bdi></div>
                        <div class="text-xs text-chrome-500">{{ $kinds[$row['kind']] ?? $row['kind'] }} · {{ $tripsLabel($row['trips']) }}</div>
                    </div>
                    <div class="min-w-0 flex-1 sm:flex-none sm:text-end">
                        <div class="font-bold {{ $row['owed'] > 0 ? 'text-chrome-900' : 'text-chrome-400' }}" data-name-owed>
                            @if ($row['owed'] > 0)
                                {{ __(':amount owed', ['amount' => $money($row['owed'])]) }}
                            @elseif ($row['ahead'] > 0)
                                {{ __('Paid ahead :amount', ['amount' => $money($row['ahead'])]) }}
                            @else
                                {{ __('Nothing owed') }}
                            @endif
                        </div>
                        <div class="text-xs text-chrome-500" data-name-figures>{{ __('Trips came to :earned · Paid :paid', ['earned' => $money($row['earned']), 'paid' => $money($row['paid'])]) }}</div>
                    </div>
                    <div class="print:hidden">
                        <a href="{{ $historyUrl($row['id']) }}" wire:navigate class="o-btn-ghost px-3 py-1 text-xs ring-1 ring-chrome-200" data-open-history="{{ $row['id'] }}">{{ __('History') }}</a>
                    </div>
                </div>
            @empty
                <div class="px-4 py-10 text-center text-sm text-chrome-400" data-no-names>{{ $show !== 'all' && ($counts['all'] ?? 0) > 0 ? __('No names in this section yet.') : __('No names yet. A name shows here once a driven trip names it with an amount.') }}</div>
            @endforelse
        </div>
        <p class="text-xs text-chrome-500">{{ __('Every name with a driven trip that has an amount, or a payment, whether money is owed now or not. Press History to see its trips day by day and every payment made to it.') }}</p>
    @else
        {{-- Every payment made here, cancelled ones included. --}}
        <div class="mb-4 divide-y divide-chrome-100 rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5" data-payments>
            @forelse ($payments as $p)
                {{-- A cancelled payment keeps its full strength: the reason is what a person comes here to read. --}}
                <div wire:key="paid-{{ $p->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-payment="{{ $p->id }}">
                    <div class="min-w-0 flex-1">
                        <div class="truncate font-semibold text-chrome-900"><bdi>{{ $p->payee_name }}</bdi></div>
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
                            <a href="{{ $historyUrl(\Modules\Limousine\Support\MoneyOwed::id($p->payee_kind, $p->payeeKey())) }}" wire:navigate @click="open = false" class="{{ $menuItem }}" data-payment-history>{{ __('History of this name') }}</a>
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
                <div class="px-4 py-10 text-center text-sm text-chrome-400" data-no-payments>{{ $show !== 'all' && ($counts['all'] ?? 0) > 0 ? __('No payments in this section yet.') : __('No payments yet.') }}</div>
            @endforelse
        </div>
        <div class="mb-4">{{ $payments?->links('vendor.pagination.compact') }}</div>
        <p class="text-xs text-chrome-500">{{ __('A payment is never deleted. A mistake is cancelled with a reason.') }}</p>
    @endif

    {{-- The trips of one name. --}}
    {{-- No Pay at the bottom for a name with no amount, or one the owner asked to wait with. --}}
    @include('limousine::partials.money-trips-panel', ['showPay' => ! $tripsBlocked && ($trips === null || ($marks[$trips['id']]['until'] ?? null) === null)])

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
