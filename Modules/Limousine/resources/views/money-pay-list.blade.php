{{--
    Monday's pay list. The owner reads three figures and gives one yes to the
    names waiting; the accountant then pays each name with its proof.

    Rows follow the list rule: at most one next-step button (Pay, once the yes
    is given), everything else under the three dots. Built from PayList.
--}}
@php
    $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $bd = static fn (int $fils): float => \Modules\Limousine\Support\MoneyOwed::bd($fils);
    $day = static fn (\Illuminate\Support\Carbon $d): string => $d->translatedFormat('D j M');
    $kinds = [
        'driver' => __('Outside driver'),
        'company' => __('Other company'),
        'agent' => __('Brought the job'),
    ];
    $namesLabel = static fn (int $n): string => $n === 1 ? __('1 name') : __(':count names', ['count' => $n]);
    $tripsLabel = static fn (int $n): string => $n === 1 ? __('1 trip') : __(':count trips', ['count' => $n]);
    $waitingLabel = static fn (?int $d): string => match (true) {
        $d === null => '',
        $d === 0 => __('waiting since today'),
        $d === 1 => __('waiting 1 day'),
        default => __('waiting :count days', ['count' => $d]),
    };
    $menuItem = 'flex w-full items-center gap-2 px-3 py-2 text-start text-xs font-medium text-chrome-800 hover:bg-chrome-50';
    $card = 'divide-y divide-chrome-100 rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5';
    $payUrl = static fn (string $id): string => url('/app/limousine/money_to_pay/pay') . '?who=' . rawurlencode($id);

    $bank = $picture['bank'];
    $bankToday = $bank !== null && $bank['today'];
    $payDay = $day($picture['pay_day']);
    $toPayCount = count($picture['to_pay']);
    $toPayTotal = $bd($picture['to_pay_fils']);
    $approvedCount = count($picture['approved']);
    $unansweredCount = count($picture['unanswered']);
    $left = $picture['left'];

    // What the yes button asks before it saves: the figure, and what the page does not know.
    $confirm = $toPayCount === 1
        ? __('Say yes to pay 1 name, :amount?', ['amount' => $money($toPayTotal)])
        : __('Say yes to pay :count names, :amount?', ['count' => $toPayCount, 'amount' => $money($toPayTotal)]);
    if (! $bankToday) {
        $confirm .= '\n\n' . __('The bank amount is not typed today, so this page cannot tell you what is left after paying.');
    } elseif ($left !== null && $left < 0) {
        $confirm .= '\n\n' . __('There is not enough in the bank: paying everything here needs :amount more.', ['amount' => $money(abs($left))]);
    }
@endphp

<div class="mx-auto max-w-2xl p-4 sm:p-6" data-pay-list>
    <x-form-breadcrumb :parent="__('Money to pay')" :parent-url="url('/app/limousine/money_to_pay')" :current="__('Monday\'s pay list')" />

    <div class="mb-4">
        <h1 class="text-xl font-bold tracking-tight text-chrome-900">{{ __('Monday\'s pay list') }}</h1>
        <p class="mt-1 text-sm text-chrome-600" data-pay-day>
            {{ $picture['pay_day_is_today'] ? __('Pay day is today, :day.', ['day' => $payDay]) : __('Next pay day: :day.', ['day' => $payDay]) }}
        </p>
        <p class="text-xs text-chrome-500" data-prepared>
            @if ($bankToday)
                {{ __('Prepared by :name, today at :time.', ['name' => $bank['by'] !== '' ? $bank['by'] : '—', 'time' => $bank['at']?->format('H:i') ?? '']) }}
            @else
                {{ __('Not prepared yet: nobody has typed the bank amount today.') }}
            @endif
        </p>
    </div>

    @if ($message !== '')
        <p class="mb-4 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-pay-list-notice>{{ $message }}</p>
    @endif

    {{-- Names Start clean has not settled are kept out of the yes: say so first. --}}
    @if ($unansweredCount > 0)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-400 bg-white p-4" data-start-clean-first>
            <div class="min-w-0 flex-1">
                <div class="text-sm font-semibold text-chrome-900">
                    {{ $unansweredCount === 1 ? __('1 name is not on this list yet') : __(':count names are not on this list yet', ['count' => $unansweredCount]) }}
                </div>
                <p class="mt-0.5 text-xs text-chrome-500">{{ __('Start clean has no answer for them. They show :amount, but part of it may be paid already, so they are kept out of the yes until someone answers.', ['amount' => $money($bd($picture['unanswered_fils']))]) }}</p>
            </div>
            <a href="{{ url('/app/limousine/money_to_pay/start-clean') }}" wire:navigate class="o-btn-primary text-sm" data-start-clean>{{ __('Start clean') }}</a>
        </div>
    @endif

    {{-- The three figures. --}}
    <div class="{{ $card }} mb-2 px-4" data-figures>
        <div class="py-3" data-bank>
            <div class="flex items-center justify-between gap-3">
                <span class="text-sm text-chrome-600">{{ __('In the bank today') }}</span>
                @if ($bankToday)
                    <span class="font-semibold text-chrome-900" data-bank-amount>{{ $money($bank['amount']) }}</span>
                @else
                    <span class="text-sm font-semibold text-amber-600" data-bank-missing>{{ __('Not typed today') }}</span>
                @endif
            </div>

            @if ($typingBank)
                <form wire:submit="saveBank" class="mt-3" data-bank-form>
                    <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-chrome-500" for="bank-amount">{{ __('What the bank shows now (BD)') }}</label>
                    <div class="flex flex-wrap items-center gap-2">
                        <input id="bank-amount" type="text" inputmode="decimal" autocomplete="off" wire:model="bankAmount" class="o-input w-40" dir="ltr" placeholder="0.000" x-data x-init="$nextTick(() => $el.focus())">
                        <button type="submit" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-save-bank>{{ __('Save') }}</button>
                        <button type="button" wire:click="closeBank" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                    </div>
                    @error('bankAmount') <p class="mt-1 text-xs text-red-600" data-bank-error>{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-chrome-500">{{ __('Open the bank and copy the balance of the business account. The system cannot see the bank.') }}</p>
                </form>
            @else
                <div class="mt-1 flex flex-wrap items-center justify-between gap-2">
                    <span class="text-xs text-chrome-500" data-bank-note>
                        @if ($bankToday)
                            {{ __('Typed by :name at :time.', ['name' => $bank['by'] !== '' ? $bank['by'] : '—', 'time' => $bank['at']?->format('H:i') ?? '']) }}
                        @elseif ($bank !== null)
                            {{ __('Last typed: :amount on :day. That is not today.', ['amount' => $money($bank['amount']), 'day' => $bank['at'] !== null ? $day($bank['at']) : '—']) }}
                        @else
                            {{ __('Nobody has typed it yet. The system cannot see the bank.') }}
                        @endif
                    </span>
                    <button type="button" wire:click="openBank" class="{{ $bankToday ? 'text-xs font-medium text-primary-700 hover:underline' : 'o-btn-primary px-3 py-1 text-xs' }}" data-type-bank>{{ $bankToday ? __('Type it again') : __('Type it') }}</button>
                </div>
            @endif
        </div>

        {{-- A payment saved after the typing has left the bank: it comes off, or paying would make "left" grow. --}}
        @if ($bankToday && $bank['paid_since'] > 0)
            <div class="py-3" data-paid-since>
                <div class="flex items-center justify-between gap-3">
                    <span class="text-sm text-chrome-600">{{ __('Less: paid since it was typed') }}</span>
                    <span class="font-semibold text-chrome-900" data-paid-since-amount>{{ $money($bank['paid_since']) }}</span>
                </div>
                <p class="mt-1 text-xs text-chrome-500">{{ __('Payments, bills and petty cash written down after :time today. Type the bank amount again to read it fresh.', ['time' => $bank['at']?->format('H:i') ?? '']) }}</p>
            </div>
        @endif

        <div class="flex items-center justify-between gap-3 py-3" data-to-pay>
            <span class="text-sm text-chrome-600">{{ $picture['pay_day_is_today'] ? __('To pay today') : __('To pay on :day', ['day' => $payDay]) }} · {{ $namesLabel($toPayCount) }}</span>
            <span class="font-semibold text-chrome-900" data-to-pay-total>{{ $money($toPayTotal) }}</span>
        </div>

        @if ($approvedCount > 0)
            <div class="flex items-center justify-between gap-3 py-3" data-approved-figure>
                <span class="text-sm text-chrome-600">{{ __('Yes given, not paid yet') }} · {{ $namesLabel($approvedCount) }}</span>
                <span class="font-semibold text-chrome-900" data-approved-total>{{ $money($bd($picture['approved_fils'])) }}</span>
            </div>
        @endif

        <div class="flex items-center justify-between gap-3 py-3" data-left>
            <span class="text-sm font-semibold text-chrome-900">{{ __('Left after paying') }}</span>
            @if ($left !== null)
                <span class="text-lg font-bold {{ $left < 0 ? 'text-red-600' : 'text-chrome-900' }}" data-left-amount>{{ $money($left) }}</span>
            @else
                <span class="text-sm font-semibold text-chrome-500" data-left-unknown>{{ __('Not known yet') }}</span>
            @endif
        </div>
    </div>

    @if ($left !== null && $left < 0)
        <p class="mb-2 rounded-lg border border-red-300 px-3 py-2 text-sm font-medium text-red-600" data-short>{{ __('There is not enough in the bank: paying everything here needs :amount more.', ['amount' => $money(abs($left))]) }}</p>
    @endif
    <p class="mb-5 text-xs text-chrome-500" data-scope-note>{{ __('This list holds the names on Money to pay only. Rent, salaries, other monthly bills and the petty cash are not in it, so what is left is not all free to spend.') }}</p>

    {{-- Waiting for the yes. --}}
    <h2 class="mb-2 text-base font-semibold text-chrome-900" data-to-pay-title>{{ $isOwner ? __('Waiting for your yes') : __('Waiting for the owner\'s yes') }} <span class="text-chrome-400">· {{ $toPayCount }}</span></h2>
    <div class="{{ $card }} mb-3" data-to-pay-list>
        @forelse ($picture['to_pay'] as $row)
            <div wire:key="yes-{{ $row['id'] }}" class="flex items-center gap-3 px-4 py-3" data-needs-yes="{{ $row['id'] }}">
                <div class="min-w-0 flex-1">
                    <div class="break-words font-semibold text-chrome-900 sm:truncate">{{ $row['name'] }}</div>
                    <div class="text-xs {{ ($row['days'] ?? 0) >= 7 ? 'text-amber-600' : 'text-chrome-500' }}" data-waiting>{{ $kinds[$row['kind']] ?? $row['kind'] }} · {{ $waitingLabel($row['days']) }}</div>
                    @if ($row['amount'] < $row['full'])
                        <div class="text-xs text-chrome-500" data-more-since>{{ $isOwner ? __('New since your last yes. This name is owed :amount in all.', ['amount' => $money($row['full'])]) : __('New since the owner\'s last yes. This name is owed :amount in all.', ['amount' => $money($row['full'])]) }}</div>
                    @endif
                </div>
                <div class="font-bold text-chrome-900" data-amount>{{ $money($row['amount']) }}</div>
                <x-dots-menu class="print:hidden" aria-label="{{ __('More for :name', ['name' => $row['name']]) }}">
                    <button type="button" @click="open = false" wire:click="showTrips(@js($row['id']), '{{ \Modules\Limousine\Support\PayList::TO_PAY }}')" class="{{ $menuItem }}" data-see-trips>{{ __('See the trips') }}</button>
                    @if ($isOwner)
                        <button type="button" @click="open = false" wire:click="openWait(@js($row['id']))" class="{{ $menuItem }}" data-wait>{{ __('Wait until a day') }}</button>
                    @endif
                </x-dots-menu>
            </div>
        @empty
            <div class="px-4 py-8 text-center text-sm text-chrome-400" data-nobody>{{ __('Nobody is waiting for a yes right now.') }}</div>
        @endforelse
    </div>

    @if ($toPayCount > 0)
        @if ($isOwner)
            {{-- The key follows the question: the button is drawn afresh whenever the figures change, so the question it asks is never an older one. --}}
            <button type="button" wire:key="say-yes-{{ md5($confirm) }}" wire:click="sayYes" wire:confirm="{{ $confirm }}" wire:loading.attr="disabled" class="o-btn-primary w-full justify-center py-3 text-base font-semibold" data-say-yes>
                {{ $toPayCount === 1 ? __('Yes, pay this 1 name') : __('Yes, pay all :count', ['count' => $toPayCount]) }}
            </button>
            @error('yes') <p class="mt-2 rounded-lg border border-red-300 px-3 py-2 text-xs font-medium text-red-600" data-yes-error>{{ $message }}</p> @enderror
            <p class="mt-3 text-xs text-chrome-500">{{ __('To hold one name, open its three dots: "Wait until a day", with a reason.') }}</p>
            <p class="mt-1 text-xs text-chrome-500">{{ __('After your yes, the accountant pays and adds the proof for each name.') }}</p>
        @else
            <p class="rounded-lg border border-chrome-200 px-3 py-2 text-sm text-chrome-600" data-owner-only>{{ __('Only the owner can say yes. After the yes, these names move down to be paid, each with its proof.') }}</p>
        @endif
    @endif

    {{-- Yes given: the accountant's work. --}}
    @if ($approvedCount > 0)
        <h2 class="mb-2 mt-6 text-base font-semibold text-chrome-900" data-approved-title>{{ __('Yes given, not paid yet') }} <span class="text-chrome-400">· {{ $approvedCount }}</span></h2>
        <div class="{{ $card }} mb-2" data-approved-list>
            @foreach ($picture['approved'] as $row)
                @php
                    $yesDays = \Modules\Limousine\Support\MoneyOwed::daysSince($row['yes_at'], now());
                    // The yes came on more than one day: the day shown is the first one.
                    $yesInParts = $row['yes_at'] !== null && $row['yes_last'] !== null && ! $row['yes_at']->isSameDay($row['yes_last']);
                @endphp
                <div wire:key="ok-{{ $row['id'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3" data-approved="{{ $row['id'] }}">
                    <div class="min-w-0 flex-1 basis-full sm:basis-0">
                        <div class="break-words font-semibold text-chrome-900 sm:truncate">{{ $row['name'] }}</div>
                        <div class="text-xs text-chrome-500">{{ $kinds[$row['kind']] ?? $row['kind'] }} · {{ $tripsLabel($row['trips']) }}</div>
                        @if ($row['yes_at'] !== null)
                            <div class="text-xs {{ ($yesDays ?? 0) >= 3 ? 'text-amber-600' : 'text-emerald-600' }}" data-yes-on>
                                @if ($yesInParts)
                                    {{ ($yesDays ?? 0) >= 3 ? __('First yes on :day, not paid for :count days', ['day' => $day($row['yes_at']), 'count' => $yesDays]) : __('First yes on :day', ['day' => $day($row['yes_at'])]) }}
                                @else
                                    {{ ($yesDays ?? 0) >= 3 ? __('Yes on :day, not paid for :count days', ['day' => $day($row['yes_at']), 'count' => $yesDays]) : __('Yes on :day', ['day' => $day($row['yes_at'])]) }}
                                @endif
                            </div>
                        @endif
                    </div>
                    <div class="font-bold text-chrome-900" data-amount>{{ $money($row['amount']) }}</div>
                    <div class="ms-auto flex items-center gap-2 print:hidden">
                        <a href="{{ $payUrl($row['id']) }}" wire:navigate class="o-btn-primary px-3 py-1 text-xs" data-pay="{{ $row['id'] }}">{{ __('Pay') }}</a>
                        <x-dots-menu aria-label="{{ __('More for :name', ['name' => $row['name']]) }}">
                            <button type="button" @click="open = false" wire:click="showTrips(@js($row['id']), '{{ \Modules\Limousine\Support\PayList::APPROVED }}')" class="{{ $menuItem }}" data-see-trips>{{ __('See the trips') }}</button>
                            @if ($isOwner)
                                <button type="button" @click="open = false" wire:click="openWait(@js($row['id']))" class="{{ $menuItem }}" data-wait>{{ __('Wait until a day') }}</button>
                            @endif
                        </x-dots-menu>
                    </div>
                </div>
            @endforeach
        </div>
        <p class="text-xs text-chrome-500">{{ __('A name leaves this group when its payment is saved with the proof.') }}</p>
    @endif

    {{-- Asked to wait. --}}
    @if (count($picture['held']) > 0)
        <h2 class="mb-2 mt-6 text-base font-semibold text-chrome-900" data-held-title>{{ __('Waiting until a day') }} <span class="text-chrome-400">· {{ count($picture['held']) }}</span></h2>
        <div class="{{ $card }} mb-2" data-held-list>
            @foreach ($picture['held'] as $row)
                <div wire:key="held-{{ $row['id'] }}" class="flex items-center gap-3 px-4 py-3" data-held="{{ $row['id'] }}">
                    <div class="min-w-0 flex-1">
                        <div class="break-words font-semibold text-chrome-900 sm:truncate">{{ $row['name'] }}</div>
                        <div class="text-xs text-amber-600" data-until>{{ __('Until :day', ['day' => $day($row['wait']['until'])]) }}@if ($row['wait']['by'] !== '') · {{ __('asked by :name', ['name' => $row['wait']['by']]) }}@endif</div>
                        <div class="text-xs text-chrome-500" data-reason>{{ $row['wait']['reason'] }}</div>
                    </div>
                    <div class="font-bold text-chrome-600" data-amount>{{ $money($row['amount']) }}</div>
                    <x-dots-menu class="print:hidden" aria-label="{{ __('More for :name', ['name' => $row['name']]) }}">
                        <button type="button" @click="open = false" wire:click="showTrips(@js($row['id']), '{{ \Modules\Limousine\Support\PayList::HELD }}')" class="{{ $menuItem }}" data-see-trips>{{ __('See the trips') }}</button>
                        @if ($isOwner)
                            <button type="button" @click="open = false" wire:click="stopWaiting({{ $row['wait']['id'] }})" class="{{ $menuItem }}" data-stop-waiting>{{ __('Stop waiting, put it back on the list') }}</button>
                        @endif
                    </x-dots-menu>
                </div>
            @endforeach
        </div>
        <p class="text-xs text-chrome-500">{{ __('A name here cannot be paid. It is back on the list on its day, waiting for a yes.') }}</p>
    @endif

    @if ($picture['last_yes'] !== null)
        @php $last = $picture['last_yes']; @endphp
        <p class="mt-6 text-xs text-chrome-500" data-last-yes>
            {{ __('Last yes: :day at :time, by :name. :names, :amount.', [
                'day' => $last->created_at !== null ? $day($last->created_at) : '—',
                'time' => $last->created_at?->format('H:i') ?? '',
                'name' => $last->approvedBy->name ?? '—',
                'names' => $namesLabel($last->names),
                'amount' => $money($last->total),
            ]) }}
            @if ($last->bank_amount !== null)
                {{ __('In the bank that day: :amount.', ['amount' => $money($last->bank_amount)]) }}
            @endif
        </p>
    @endif

    {{-- The trips of one name, in the group it was opened from. --}}
    @include('limousine::partials.money-trips-panel', ['tripsBlocked' => false, 'showPay' => $trips !== null && $tripsGroup === \Modules\Limousine\Support\PayList::APPROVED])

    {{-- Wait until a day (owner). --}}
    @if ($waitRow !== null)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeWait()">
            <form wire:submit="saveWait" class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl" x-on:click.outside="$wire.closeWait()" data-wait-form>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Wait until a day') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ $waitRow['name'] }} · {{ $money($waitRow['full']) }}</p>
                <p class="mt-1 text-xs text-chrome-500">{{ __('This name is not paid until that day. On that day it is back on the list, waiting for your yes.') }}</p>

                <label class="mt-4 block text-xs font-semibold uppercase tracking-wide text-chrome-500" for="wait-until">{{ __('Wait until') }} <span class="text-red-500">*</span></label>
                <input id="wait-until" type="date" wire:model.live="waitUntil" min="{{ now()->addDay()->toDateString() }}" max="{{ now()->addDays(\Modules\Limousine\Support\PayList::MAX_WAIT_DAYS)->toDateString() }}" class="o-input mt-1 w-full sm:w-56">
                @if ($waitDay !== null)
                    <p class="mt-1 text-xs text-chrome-500" data-wait-day>{{ __('That is :day.', ['day' => $waitDay]) }}</p>
                @endif
                @error('waitUntil') <p class="mt-1 text-xs text-red-600" data-wait-error>{{ $message }}</p> @enderror

                <label class="mt-4 block text-xs font-semibold uppercase tracking-wide text-chrome-500" for="wait-reason">{{ __('Reason') }} <span class="text-red-500">*</span></label>
                <input id="wait-reason" type="text" wire:model="waitReason" maxlength="500" class="o-input mt-1 w-full">
                @error('waitReason') <p class="mt-1 text-xs text-red-600" data-reason-error>{{ $message }}</p> @enderror

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeWait" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="submit" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-save-wait>{{ __('Wait until that day') }}</button>
                </div>
            </form>
        </div>
    @endif
</div>
