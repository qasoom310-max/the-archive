{{--
    Your money: one figure for the owner ("Yours to spend today"), what is
    missing while there is none, and the five lines the figure is made of.

    Built from YourMoney::picture(). The class returns keys and numbers only;
    every word the owner reads lives here.
--}}
@php
    $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $amount = static fn (int $fils): string => \App\Erp\Views\ValueFormat::money(\Modules\Limousine\Support\MoneyOwed::bd($fils));
    $about = static fn (int $fils): string => __('about :amount', ['amount' => $amount($fils)]);
    $day = static fn (\Illuminate\Support\Carbon $d): string => $d->translatedFormat('D j M');
    $card = 'rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5';
    $link = 'text-xs font-medium text-primary-700 hover:underline';
    $pill = 'shrink-0 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700';

    $bank = $picture['bank'];
    $bankToday = $bank !== null && $bank['today'];
    $waiting = $picture['waiting'];
    $aside = $picture['aside'];
    $ahead = $picture['ahead'];
    $safety = $picture['safety'];
    $missing = $picture['missing'];
    $state = $picture['state'];
    $spend = $picture['spend'];
    $known = $state !== \Modules\Limousine\Support\YourMoney::UNKNOWN && $spend !== null;
    $isAbout = $picture['about'];

    // The one sentence under the figure, and its colour.
    [$tone, $dot, $sentence] = match (true) {
        ! $known => ['text-chrome-500', 'bg-chrome-400', count($missing) === 1 ? __('1 thing is missing.') : __(':count things are missing.', ['count' => count($missing)])],
        $state === \Modules\Limousine\Support\YourMoney::CAN_SPEND => ['text-emerald-600', 'bg-emerald-500', $isAbout
            ? __('You can spend up to about :amount.', ['amount' => $amount($spend)])
            : __('You can spend up to :amount.', ['amount' => $amount($spend)])],
        $state === \Modules\Limousine\Support\YourMoney::NOTHING_FREE => ['text-amber-600', 'bg-amber-500', $picture['short'] > 0
            ? __('Do not take money yet. Everything to pay is covered, but your safety money is :amount short.', ['amount' => $amount($picture['short'])])
            : __('Do not take money yet. Everything to pay is covered, but nothing is left over.')],
        $state === \Modules\Limousine\Support\YourMoney::NOT_COVERED => ['text-amber-600', 'bg-amber-500',
            __('Do not take money. The people waiting can be paid, but :amount is missing for the bills and the trips ahead.', ['amount' => $amount($picture['short'])])],
        default => ['text-red-600', 'bg-red-500', __('You cannot pay everyone who is waiting. :amount is missing.', ['amount' => $amount($picture['short'])])],
    };

    // What is missing, one step each: a question, why, and where to answer it.
    $steps = [];
    foreach ($missing as $what) {
        $steps[] = match ($what) {
            \Modules\Limousine\Support\YourMoney::MISSING_BANK => [
                'key' => $what,
                'title' => __('How much is in the bank?'),
                'text' => $bank === null
                    ? __('Nobody has typed it yet. The system cannot see the bank.')
                    : __('Last typed: :amount on :day. That is not today.', ['amount' => $money($bank['amount']), 'day' => $bank['at'] !== null ? $day($bank['at']) : '—']),
                'action' => 'bank',
            ],
            \Modules\Limousine\Support\YourMoney::MISSING_START_CLEAN => [
                'key' => $what,
                'title' => __('Who is really waiting?'),
                'text' => $waiting['pending'] === 1
                    ? __('1 name is not settled yet. It shows :amount, but part of it may be paid already.', ['amount' => $amount($waiting['pending_fils'])])
                    : __(':count names are not settled yet. They show :amount, but part of it may be paid already.', ['count' => $waiting['pending'], 'amount' => $amount($waiting['pending_fils'])]),
                'action' => 'start_clean',
            ],
            \Modules\Limousine\Support\YourMoney::MISSING_BILLS => [
                'key' => $what,
                'title' => __('What do you pay every month?'),
                'text' => __('Salaries, rent, car payments, insurance. None of them is in the system yet, so they cannot be taken off.'),
                'action' => 'bills',
            ],
            \Modules\Limousine\Support\YourMoney::MISSING_SALARIES => [
                'key' => $what,
                'title' => __('What do you pay in salaries?'),
                'text' => __('The monthly bills are in, but no salary is: no staff on Payroll, and no monthly bill for salaries.'),
                'action' => 'salaries',
            ],
            default => [
                'key' => $what,
                'title' => __('One figure could not be read'),
                'text' => __('Something went wrong while reading it. Open this page again in a minute. If it stays, tell the person who looks after the system.'),
                'action' => '',
            ],
        };
    }

    // The same names Profit & Expenses uses for the same rows.
    $partLabels = [
        'deposits' => __("Customers' deposits to give back"),
        'vat_before' => __('VAT for the period before, if not paid yet'),
        'vat' => __('VAT for the period running now'),
        'monthly_bills' => __("This month's monthly bills not marked paid"),
        'salaries' => __("This month's salaries not paid"),
        'bills_next' => __("Next month's bills that fall due in the next :count days", ['count' => \Modules\Limousine\Support\YourMoney::BILL_DAYS_AHEAD]),
        'petty' => __('Petty cash, one usual week'),
        'car_installments' => __('Car installments not paid yet, up to the end of this month'),
        'car_installments_next' => __("Next month's car installments that fall due in the next :count days", ['count' => \Modules\Limousine\Support\YourMoney::BILL_DAYS_AHEAD]),
    ];

    $waitingAbout = $waiting['blocked_trips'] > 0;
    $blockedCounted = $waiting['blocked_trips'] - $waiting['blocked_unknown'];
    $asideIncomplete = $aside['bills_unknown'] || $aside['salaries_unknown'] || $aside['failed'] !== [];
    // Opened for the reader only where the line holds something no step above says.
    $asideOpen = $aside['failed'] !== [] || $aside['salaries_twice'];
    $aheadAbout = $ahead['guessed_trips'] > 0 || $ahead['unknown_trips'] > 0
        || ($ahead['no_car'] > 0 && $ahead['no_car_fils'] === null) || ($ahead['no_driver'] > 0 && $ahead['no_driver_fils'] === null);

    $row = 'flex w-full items-center gap-3 px-4 py-3 text-start';
    $sign = 'w-3 shrink-0 text-center text-sm text-chrome-400';
    $detail = 'space-y-1.5 px-4 pb-3 ps-10 text-xs text-chrome-500';
    $line = 'flex items-start justify-between gap-3';
    $chevron = '<svg class="size-4 shrink-0 text-chrome-400 transition-transform rtl:rotate-180" :class="open && \'!rotate-90\'" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>';
@endphp

<div class="mx-auto max-w-2xl p-4 sm:p-6" data-your-money>
    <x-form-breadcrumb :parent="__('Money to pay')" :parent-url="url('/app/limousine/money_to_pay')" :current="__('Your money')" />

    <div class="mb-4">
        <h1 class="text-xl font-bold tracking-tight text-chrome-900">{{ __('Your money') }}</h1>
        <p class="mt-1 text-sm text-chrome-600">{{ __('What you can take out of the business today, after everyone and everything else is covered.') }}</p>
    </div>

    @if ($message !== '')
        <p class="mb-4 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-your-money-notice>{{ $message }}</p>
    @endif

    {{-- The figure. --}}
    <div class="{{ $card }} mb-4 p-5" data-figure data-state="{{ $state }}">
        <div class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Yours to spend today') }}</div>
        @if ($known)
            <div class="mt-1 text-3xl font-bold tracking-tight sm:text-4xl {{ $tone }}" data-spend>{{ $isAbout ? $about($spend) : $amount($spend) }}</div>
        @else
            <div class="mt-1 text-3xl font-bold tracking-tight text-chrome-500 sm:text-4xl" data-spend-unknown>{{ __('Not known yet') }}</div>
        @endif

        <p class="mt-2 flex items-start gap-2 text-sm font-medium {{ $known ? 'text-chrome-900' : 'text-chrome-600' }}" data-sentence>
            <span class="mt-1.5 size-2 shrink-0 rounded-full {{ $dot }}"></span>
            <span>{{ $sentence }}</span>
        </p>

        @if ($known && $isAbout)
            <p class="mt-2 text-xs text-amber-600" data-about-note>{{ __('"About": some trips have no amount typed, so they are counted at the usual amount. The lines below show which.') }}</p>
        @endif

        @if (! $known && $picture['so_far'] !== null)
            @php
                $bills = in_array(\Modules\Limousine\Support\YourMoney::MISSING_BILLS, $missing, true);
                $soFar = $picture['so_far'];
            @endphp
            <p class="mt-2 text-xs text-chrome-500" data-so-far>
                @if ($soFar >= 0)
                    {{ $bills
                        ? __('Before the monthly bills are counted, :amount is left. That is too high to act on.', ['amount' => $amount($soFar)])
                        : __('Before the salaries are counted, :amount is left. That is too high to act on.', ['amount' => $amount($soFar)]) }}
                @else
                    {{ $bills
                        ? __('Even before the monthly bills are counted, :amount is missing.', ['amount' => $amount(-$soFar)])
                        : __('Even before the salaries are counted, :amount is missing.', ['amount' => $amount(-$soFar)]) }}
                @endif
            </p>
        @endif

        @if ($bankToday)
            <p class="mt-2 text-xs text-chrome-500" data-bank-line>{{ __('Bank amount typed today at :time by :name.', ['time' => $bank['at']?->format('H:i') ?? '', 'name' => $bank['by'] !== '' ? $bank['by'] : '—']) }}</p>
        @endif
    </div>

    {{-- What is missing: one step each, with the place to answer it. --}}
    @if ($steps !== [])
        <div class="{{ $card }} mb-4 divide-y divide-chrome-100" data-missing>
            @foreach ($steps as $i => $step)
                <div class="flex flex-wrap items-center gap-3 px-4 py-3" data-missing-step="{{ $step['key'] }}">
                    <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-chrome-100 text-xs font-bold text-chrome-700">{{ $i + 1 }}</span>
                    <div class="min-w-0 flex-1">
                        <div class="text-sm font-semibold text-chrome-900">{{ $step['title'] }}</div>
                        <p class="mt-0.5 text-xs text-chrome-500">{{ $step['text'] }}</p>
                    </div>
                    @switch($step['action'])
                        @case('bank')
                            <button type="button" wire:click="openBank" class="o-btn-primary text-sm" data-type-bank>{{ __('Type it now') }}</button>
                            @break
                        @case('start_clean')
                            <a href="{{ url('/app/limousine/money_to_pay/start-clean') }}" wire:navigate class="o-btn-primary text-sm" data-start-clean>{{ __('Start clean') }}</a>
                            @break
                        @case('bills')
                            <a href="{{ url('/reports/profit') }}#monthly-bills" class="o-btn-primary text-sm" data-add-bills>{{ __('Add the monthly bills') }}</a>
                            @break
                        @case('salaries')
                            <a href="{{ url('/hr/payroll') }}" wire:navigate class="o-btn-primary text-sm" data-add-salaries>{{ __('Add the staff') }}</a>
                            @break
                    @endswitch
                </div>
            @endforeach
        </div>
    @endif

    {{-- The five lines behind the figure. Each opens to show what it is made of. --}}
    <h2 class="mb-2 text-base font-semibold text-chrome-900" data-why-title>{{ $known ? __('Why this figure') : __('What is known so far') }}</h2>
    <div class="{{ $card }} mb-4 divide-y divide-chrome-100" data-why>
        {{-- In the bank. --}}
        <div x-data="{ open: false }" data-line="bank">
            <button type="button" @click="open = ! open" :aria-expanded="open" class="{{ $row }}">
                <span class="{{ $sign }}"></span>
                <span class="min-w-0 flex-1 text-sm text-chrome-700">{{ __('In the bank') }}</span>
                @if ($bankToday)
                    <span class="font-semibold text-chrome-900" data-line-amount>{{ $money($bank['now']) }}</span>
                @else
                    <span class="{{ $pill }}" data-bank-missing>{{ __('Not typed today') }}</span>
                @endif
                {!! $chevron !!}
            </button>
            <div x-show="open" x-cloak class="{{ $detail }}" data-line-detail>
                @if ($bankToday)
                    <div class="{{ $line }}">
                        <span>{{ __('Typed by :name at :time.', ['name' => $bank['by'] !== '' ? $bank['by'] : '—', 'time' => $bank['at']?->format('H:i') ?? '']) }}</span>
                        <span class="font-medium text-chrome-700" data-bank-typed>{{ $money($bank['amount']) }}</span>
                    </div>
                    @if ($bank['paid_since'] > 0)
                        <div class="{{ $line }}" data-paid-since>
                            <span>{{ __('Less: paid since it was typed') }}</span>
                            <span class="font-medium text-chrome-700" data-paid-since-amount>{{ $money($bank['paid_since']) }}</span>
                        </div>
                        <p>{{ __('Payments, bills and petty cash written down after :time today. Type the bank amount again to read it fresh.', ['time' => $bank['at']?->format('H:i') ?? '']) }}</p>
                    @endif
                    <p>{{ __('Money that came in after it was typed is not added until it is typed again.') }}</p>
                @elseif ($bank !== null)
                    <p>{{ __('Last typed: :amount on :day. That is not today.', ['amount' => $money($bank['amount']), 'day' => $bank['at'] !== null ? $day($bank['at']) : '—']) }}</p>
                @else
                    <p>{{ __('Nobody has typed it yet. The system cannot see the bank.') }}</p>
                @endif
                <button type="button" wire:click="openBank" class="{{ $link }}" data-type-bank-again>{{ $bankToday ? __('Type it again') : __('Type it') }}</button>
            </div>
        </div>

        {{-- People are waiting. --}}
        <div x-data="{ open: {{ $waiting['blocked_unknown'] > 0 ? 'true' : 'false' }} }" data-line="waiting">
            <button type="button" @click="open = ! open" :aria-expanded="open" class="{{ $row }}">
                <span class="{{ $sign }}">−</span>
                <span class="min-w-0 flex-1 text-sm text-chrome-700">{{ __('People are waiting') }}</span>
                <span class="font-semibold text-chrome-900" data-line-amount>{{ $waitingAbout ? $about($waiting['all']) : $amount($waiting['all']) }}</span>
                {!! $chevron !!}
            </button>
            <div x-show="open" x-cloak class="{{ $detail }}" data-line-detail>
                <div class="{{ $line }}">
                    <span>{{ __('Names on Money to pay: :count', ['count' => $waiting['names']]) }}</span>
                    <span class="font-medium text-chrome-700">{{ $amount($waiting['fils']) }}</span>
                </div>
                @if ($blockedCounted > 0)
                    <div class="{{ $line }}" data-blocked>
                        <span>{{ __('Trips with no amount typed, counted at the usual amount: :count', ['count' => $blockedCounted]) }}</span>
                        <span class="font-medium text-chrome-700">{{ $about($waiting['blocked_fils']) }}</span>
                    </div>
                @endif
                @if ($waiting['blocked_unknown'] > 0)
                    <p class="text-amber-600" data-blocked-unknown>{{ __('Trips with no amount typed that are not counted: :count. There is no usual amount to go by yet. Type their amounts on Money to pay.', ['count' => $waiting['blocked_unknown']]) }}</p>
                @endif
                @if ($waiting['pending'] > 0)
                    <p class="text-amber-600" data-pending>{{ __('Names not settled by Start clean: :count. Part of what they show may be paid already, so this line may be too high.', ['count' => $waiting['pending']]) }}</p>
                @endif
                <a href="{{ url('/app/limousine/money_to_pay') }}" wire:navigate class="{{ $link }}" data-open-money-to-pay>{{ __('Open Money to pay') }}</a>
            </div>
        </div>

        {{-- Put aside for bills. --}}
        <div x-data="{ open: {{ $asideOpen ? 'true' : 'false' }} }" data-line="aside">
            <button type="button" @click="open = ! open" :aria-expanded="open" class="{{ $row }}">
                <span class="{{ $sign }}">−</span>
                <span class="min-w-0 flex-1 text-sm text-chrome-700">{{ __('Put aside for bills') }}</span>
                @if ($asideIncomplete)
                    <span class="{{ $pill }}" data-aside-incomplete>{{ __('Not complete') }}</span>
                @elseif ($aside['salaries_twice'])
                    <span class="{{ $pill }}" data-aside-check>{{ __('Check this') }}</span>
                @endif
                <span class="font-semibold text-chrome-900" data-line-amount>{{ $amount($aside['fils']) }}</span>
                {!! $chevron !!}
            </button>
            <div x-show="open" x-cloak class="{{ $detail }}" data-line-detail>
                @forelse ($aside['parts'] as $part)
                    <div class="{{ $line }}" data-part="{{ $part['key'] }}">
                        <span>{{ $partLabels[$part['key']] ?? $part['key'] }}</span>
                        @if ($part['state'] === \Modules\Limousine\Support\YourMoney::COUNTED && $part['fils'] !== null)
                            <span class="font-medium text-chrome-700">{{ $amount($part['fils']) }}</span>
                        @elseif ($part['state'] === \Modules\Limousine\Support\YourMoney::FAILED)
                            <span class="font-medium text-red-600" data-part-failed>{{ __('Could not be read') }}</span>
                        @else
                            <span class="font-medium text-amber-600" data-part-not-counted>{{ __('Not counted yet') }}</span>
                        @endif
                    </div>
                @empty
                    <p>{{ __('Nothing to put aside is written down yet.') }}</p>
                @endforelse
                @if ($aside['salaries_twice'])
                    <p class="text-amber-600" data-salaries-twice>{{ __('Salaries may be taken off twice: staff are on Payroll, and there is also a monthly bill for salaries. Keep one of the two.') }}</p>
                @endif
                <p>{{ __('Money that is in the bank today and already has a job. A cost the system does not know is never counted as zero.') }}</p>
                <a href="{{ url('/reports/profit') }}" wire:navigate class="{{ $link }}" data-open-profit>{{ __('Open Profit & Expenses') }}</a>
            </div>
        </div>

        {{-- Put aside for trips ahead. --}}
        <div x-data="{ open: {{ $ahead['unknown_trips'] > 0 ? 'true' : 'false' }} }" data-line="ahead">
            <button type="button" @click="open = ! open" :aria-expanded="open" class="{{ $row }}">
                <span class="{{ $sign }}">−</span>
                <span class="min-w-0 flex-1 text-sm text-chrome-700">{{ __('Put aside for trips ahead') }}</span>
                <span class="font-semibold text-chrome-900" data-line-amount>{{ $aheadAbout ? $about($ahead['fils']) : $amount($ahead['fils']) }}</span>
                {!! $chevron !!}
            </button>
            <div x-show="open" x-cloak class="{{ $detail }}" data-line-detail>
                <p>{{ __('Trips booked for the next :days days: :count. What they will cost beyond our own cars and salaried drivers.', ['days' => $ahead['days'], 'count' => $ahead['trips']]) }}</p>
                @if ($ahead['typed_trips'] > 0)
                    <div class="{{ $line }}" data-ahead-typed>
                        <span>{{ __('Trips with an amount typed: :count', ['count' => $ahead['typed_trips']]) }}</span>
                        <span class="font-medium text-chrome-700">{{ $amount($ahead['typed_fils']) }}</span>
                    </div>
                @endif
                @if ($ahead['guessed_trips'] > 0)
                    <div class="{{ $line }}" data-ahead-guessed>
                        <span>{{ __('Trips with no amount typed, counted at the usual amount: :count', ['count' => $ahead['guessed_trips']]) }}</span>
                        <span class="font-medium text-chrome-700">{{ $about($ahead['guessed_fils']) }}</span>
                    </div>
                @endif
                @if ($ahead['unknown_trips'] > 0)
                    <p class="text-amber-600" data-ahead-unknown>{{ __('Trips with no amount typed that are not counted: :count. There is no usual amount to go by yet. Type their amounts on the trips.', ['count' => $ahead['unknown_trips']]) }}</p>
                @endif
                @if ($ahead['no_car'] > 0)
                    <div class="{{ $line }}" data-ahead-no-car>
                        <span>{{ __('Trips with no car yet: :count', ['count' => $ahead['no_car']]) }}</span>
                        @if ($ahead['no_car_fils'] !== null)
                            <span class="font-medium text-chrome-700">{{ $amount($ahead['no_car_fils']) }}</span>
                        @else
                            <span class="font-medium text-amber-600">{{ __('Not counted yet') }}</span>
                        @endif
                    </div>
                @endif
                @if ($ahead['no_driver'] > 0)
                    <div class="{{ $line }}" data-ahead-no-driver>
                        <span>{{ __('Trips with no driver yet: :count', ['count' => $ahead['no_driver']]) }}</span>
                        @if ($ahead['no_driver_fils'] !== null)
                            <span class="font-medium text-chrome-700">{{ $amount($ahead['no_driver_fils']) }}</span>
                        @else
                            <span class="font-medium text-amber-600">{{ __('Not counted yet') }}</span>
                        @endif
                    </div>
                @endif
                @if ($ahead['no_car'] > 0 || $ahead['no_driver'] > 0)
                    <p>{{ __('A trip with no car or no driver yet is counted at what such trips cost in the most expensive of the last :weeks weeks. Most of them stay with our own cars and drivers.', ['weeks' => \Modules\Limousine\Support\UsualTripCosts::WEEKS]) }}</p>
                @endif
                <a href="{{ url('/app/limousine/booking') }}" wire:navigate class="{{ $link }}" data-open-bookings>{{ __('Open the bookings') }}</a>
            </div>
        </div>

        {{-- Safety money. --}}
        <div x-data="{ open: {{ $safety['set'] ? 'false' : 'true' }} }" data-line="safety">
            <button type="button" @click="open = ! open" :aria-expanded="open" class="{{ $row }}">
                <span class="{{ $sign }}">−</span>
                <span class="min-w-0 flex-1 text-sm text-chrome-700">{{ __('Safety money') }}</span>
                @if ($safety['set'])
                    <span class="font-semibold text-chrome-900" data-line-amount>{{ $amount($safety['fils']) }}</span>
                @else
                    <span class="{{ $pill }}" data-safety-not-set>{{ __('Not set') }}</span>
                @endif
                {!! $chevron !!}
            </button>
            <div x-show="open" x-cloak class="{{ $detail }}" data-line-detail>
                <p>{{ __('Money you never count as yours to spend, kept for a bad month. You choose the amount.') }}</p>
                @if ($safety['set'])
                    @if ($safety['at'] !== null)
                        <p data-safety-set-on>{{ __('Set on :day.', ['day' => $day($safety['at'])]) }}</p>
                    @endif
                @else
                    <p class="text-amber-600">{{ __('Not set: every dinar left over is shown as yours to spend.') }}</p>
                @endif
                <button type="button" wire:click="openSafety" class="{{ $link }}" data-set-safety>{{ $safety['set'] ? __('Change the amount') : __('Set the safety money') }}</button>
            </div>
        </div>

        {{-- What is left. --}}
        <div class="{{ $row }}" data-line="spend">
            <span class="{{ $sign }}">=</span>
            <span class="min-w-0 flex-1">
                <span class="block text-sm font-semibold text-chrome-900">{{ __('Yours to spend') }}</span>
                @if ($known && $state === \Modules\Limousine\Support\YourMoney::CAN_SPEND)
                    <span class="block text-xs text-chrome-500" data-rounded-note>{{ __('Rounded down to whole dinars.') }}</span>
                @endif
            </span>
            @if ($known)
                <span class="text-lg font-bold {{ $tone }}" data-line-amount>{{ $isAbout ? $about($spend) : $amount($spend) }}</span>
            @else
                <span class="text-sm font-semibold text-chrome-500" data-line-unknown>{{ __('Not known yet') }}</span>
            @endif
            <span class="size-4 shrink-0"></span>
        </div>
    </div>

    {{-- May I spend ...? Answers for one amount; nothing is saved. --}}
    @if ($known)
        <div class="{{ $card }} mb-4 p-4" data-ask>
            <form wire:submit="ask" data-ask-form>
                <label class="mb-1 block text-sm font-semibold text-chrome-900" for="ask-amount">{{ __('May I spend ...?') }}</label>
                <div class="flex flex-wrap items-center gap-2">
                    <input id="ask-amount" type="text" inputmode="decimal" autocomplete="off" wire:model="askAmount" class="o-input w-40" dir="ltr" placeholder="0.000">
                    <button type="submit" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-ask-button>{{ __('Ask') }}</button>
                    @if ($answer !== null)
                        <button type="button" wire:click="clearAsk" class="o-btn-ghost text-sm" data-clear-ask>{{ __('Clear') }}</button>
                    @endif
                </div>
                @error('askAmount') <p class="mt-1 text-xs text-red-600" data-ask-error>{{ $message }}</p> @enderror
                <p class="mt-1 text-xs text-chrome-500">{{ __('Type an amount in BD. Asking saves nothing and pays nothing.') }}</p>
            </form>

            @if ($answer !== null && $asked !== null)
                @php
                    [$answerTone, $answerText] = match ($answer['answer']) {
                        'yes' => ['border-emerald-400 text-emerald-600', __('Yes. After spending :asked you still have :left to spend.', ['asked' => $amount($asked), 'left' => $amount($answer['left'])])],
                        'safety' => ['border-amber-400 text-amber-600', __('Not from your money. You have :spend. The other :over would come out of your safety money.', ['spend' => $amount($spend), 'over' => $amount($answer['over'])])],
                        'no' => ['border-red-300 text-red-600', __('No. That would use money that belongs to drivers, other companies or bills. The most you can spend is :spend.', ['spend' => $amount($spend)])],
                        default => ['border-red-300 text-red-600', __('No. Nothing is yours to spend today.')],
                    };
                @endphp
                <p class="mt-3 rounded-lg border px-3 py-2 text-sm font-medium {{ $answerTone }}" data-answer="{{ $answer['answer'] }}">{{ $answerText }}</p>
            @endif
        </div>
    @endif

    <p class="text-xs text-chrome-500" data-paying-note>{{ __('Paying someone who is waiting does not lower this figure. That money was already taken off.') }}</p>

    {{-- The second answer: what the work of last week left, after what it cost. --}}
    @php
        $keptKnown = $kept['known'] && $kept['kept'] !== null;
        $keptAbout = $kept['about'];
        $keptRows = array_column($kept['rows'], null, 'key');
        $shown = static fn (int $fils, bool $isAbout): string => $isAbout ? $about($fils) : $amount($fils);
        $counted = \Modules\Limousine\Support\KeptLastWeek::COUNTED;
        $failedRow = \Modules\Limousine\Support\KeptLastWeek::FAILED;
        $companies = $kept['companies'];
        $outside = $kept['drivers'];
        $keptLabels = [
            'companies' => __("Other companies' cars"),
            'drivers' => __('Outside drivers and people who brought jobs'),
            'bills' => __('Fuel, tolls and small bills'),
            'salaries' => __('Salaries, one week'),
            'monthly' => __('Rent, car payments, insurance, one week'),
        ];
        // Opened for the reader only where a trip is not counted at all.
        $keptOpen = [
            'companies' => $companies['unknown'] > 0,
            'drivers' => $outside['unknown'] > 0 || $outside['agent_unknown'] > 0,
            'bills' => false,
            'salaries' => false,
            'monthly' => false,
        ];
    @endphp
    <div class="mt-8" data-kept data-kept-known="{{ $keptKnown ? '1' : '0' }}">
        <h2 class="mb-2 text-base font-semibold text-chrome-900">{{ __('The business kept last week') }}</h2>

        <div class="{{ $card }} mb-4 p-5" data-kept-figure>
            <div class="text-xs font-semibold uppercase tracking-wide text-chrome-500" data-kept-week>{{ __(':from to :to', ['from' => $day($kept['from']), 'to' => $day($kept['to'])]) }}</div>
            @if ($keptKnown)
                @if ($kept['kept'] >= 0)
                    <div class="mt-1 text-3xl font-bold tracking-tight text-chrome-900 sm:text-4xl" data-kept-amount>{{ $shown($kept['kept'], $keptAbout) }}</div>
                    <p class="mt-2 text-sm font-medium text-chrome-900" data-kept-sentence>{{ __('From :income of trips, after all five costs.', ['income' => $amount($kept['income'])]) }}</p>
                @else
                    <div class="mt-1 text-3xl font-bold tracking-tight text-red-600 sm:text-4xl" data-kept-amount>{{ __('A loss of :amount', ['amount' => $shown(-$kept['kept'], $keptAbout)]) }}</div>
                    <p class="mt-2 text-sm font-medium text-red-600" data-kept-sentence>{{ __('The trips brought :income. The work cost more than that.', ['income' => $amount($kept['income'])]) }}</p>
                @endif
                @if ($keptAbout)
                    <p class="mt-2 text-xs text-amber-600" data-kept-about-note>{{ __('"About": some trips have no amount typed. The lines below show which.') }}</p>
                @endif
            @else
                <div class="mt-1 text-3xl font-bold tracking-tight text-chrome-500 sm:text-4xl" data-kept-unknown>{{ __('Not known yet') }}</div>
                <p class="mt-2 text-sm font-medium text-chrome-600" data-kept-counted>{{ __('Costs counted: :counted of :of.', ['counted' => $kept['counted'], 'of' => $kept['of']]) }}</p>
                <p class="mt-2 text-xs text-chrome-500" data-kept-before>
                    {{ $kept['before'] >= 0
                        ? __('Before the costs not counted yet, :amount is left. That is too high to go by.', ['amount' => $amount($kept['before'])])
                        : __('Even before the costs not counted yet, the week is :amount short.', ['amount' => $amount(-$kept['before'])]) }}
                </p>
            @endif
            <p class="mt-2 text-xs text-chrome-500">{{ __('What the trips of that week brought, less what the work cost. Not what is in the bank.') }}</p>
        </div>

        <div class="{{ $card }} mb-2 divide-y divide-chrome-100" data-kept-why>
            {{-- Trips done. --}}
            <div x-data="{ open: false }" data-kept-line="income">
                <button type="button" @click="open = ! open" :aria-expanded="open" class="{{ $row }}">
                    <span class="{{ $sign }}"></span>
                    <span class="min-w-0 flex-1 text-sm text-chrome-700">{{ __('Trips done last week: :count', ['count' => $kept['trips']]) }}</span>
                    <span class="font-semibold text-chrome-900" data-line-amount>{{ $amount($kept['income']) }}</span>
                    {!! $chevron !!}
                </button>
                <div x-show="open" x-cloak class="{{ $detail }}" data-line-detail>
                    <p>{{ __('The price of the trips driven from Sunday to Saturday, paid or not, before VAT. Cancelled trips are left out.') }}</p>
                </div>
            </div>

            {{-- The five costs. Every one is always a line, counted or not. --}}
            @foreach ($keptLabels as $key => $label)
                @php $keptRow = $keptRows[$key]; @endphp
                <div x-data="{ open: {{ $keptOpen[$key] ? 'true' : 'false' }} }" data-kept-line="{{ $key }}" data-kept-state="{{ $keptRow['state'] }}">
                    <button type="button" @click="open = ! open" :aria-expanded="open" class="{{ $row }}">
                        <span class="{{ $sign }}">−</span>
                        <span class="min-w-0 flex-1 text-sm text-chrome-700">{{ $label }}</span>
                        @if ($keptRow['state'] === $counted && $keptRow['fils'] !== null)
                            <span class="font-semibold text-chrome-900" data-line-amount>{{ $shown($keptRow['fils'], $keptRow['about']) }}</span>
                        @elseif ($keptRow['state'] === $failedRow)
                            <span class="{{ $pill }}" data-kept-failed>{{ __('Could not be read') }}</span>
                        @else
                            <span class="{{ $pill }}" data-kept-not-counted>{{ __('Not counted yet') }}</span>
                        @endif
                        {!! $chevron !!}
                    </button>
                    <div x-show="open" x-cloak class="{{ $detail }}" data-line-detail>
                        @if ($key === 'companies')
                            <p>{{ __("Trips in another company's car: :count", ['count' => $companies['trips']]) }}</p>
                            @if ($companies['guessed'] > 0)
                                <p>{{ __('No amount typed, counted at the usual amount: :count', ['count' => $companies['guessed']]) }}</p>
                            @endif
                            @if ($companies['unknown'] > 0)
                                <p class="text-amber-600" data-kept-unknown-trips>{{ __('No amount typed and not counted: :count. There is no usual amount to go by yet.', ['count' => $companies['unknown']]) }}</p>
                            @endif
                            <a href="{{ url('/app/limousine/money_to_pay') }}" wire:navigate class="{{ $link }}">{{ __('Open Money to pay') }}</a>
                        @elseif ($key === 'drivers')
                            <div class="{{ $line }}">
                                <span>{{ __('Drivers paid per trip') }}</span>
                                <span class="font-medium text-chrome-700">{{ $amount($outside['driver_fils']) }}</span>
                            </div>
                            <div class="{{ $line }}">
                                <span>{{ __('People who brought jobs') }}</span>
                                <span class="font-medium text-chrome-700">{{ $amount($outside['agent_fils']) }}</span>
                            </div>
                            @if ($outside['guessed'] > 0)
                                <p>{{ __('No amount typed, counted at the usual amount: :count', ['count' => $outside['guessed']]) }}</p>
                            @endif
                            @if ($outside['unknown'] > 0)
                                <p class="text-amber-600" data-kept-unknown-trips>{{ __('No amount typed and not counted: :count. There is no usual amount to go by yet.', ['count' => $outside['unknown']]) }}</p>
                            @endif
                            @if ($outside['agent_unknown'] > 0)
                                <p class="text-amber-600" data-kept-agent-unknown>{{ __('Jobs brought by someone with no commission typed: :count. Not counted. Type the amount, or 0, on Money to pay.', ['count' => $outside['agent_unknown']]) }}</p>
                            @endif
                            <a href="{{ url('/app/limousine/money_to_pay') }}" wire:navigate class="{{ $link }}">{{ __('Open Money to pay') }}</a>
                        @elseif ($key === 'bills')
                            @if ($keptRow['state'] === $counted)
                                <div class="{{ $line }}">
                                    <span>{{ __('Bills dated in that week') }}</span>
                                    <span class="font-medium text-chrome-700">{{ $amount($kept['bills']['book']) }}</span>
                                </div>
                                @if ($kept['bills']['garage'] > 0)
                                    <div class="{{ $line }}">
                                        <span>{{ __('Garage jobs') }}</span>
                                        <span class="font-medium text-chrome-700">{{ $amount($kept['bills']['garage']) }}</span>
                                    </div>
                                @endif
                                @if ($kept['bills']['left_out'] > 0)
                                    <p data-kept-left-out>{{ __('Left out here, because each has a line of its own (driver pay, commission, salaries, rent, insurance): :amount', ['amount' => $amount($kept['bills']['left_out'])]) }}</p>
                                @endif
                                <p>{{ __('Bills not handed in yet are not here.') }}</p>
                            @else
                                <p class="text-amber-600">{{ __('No bill has ever been written down on the Expenses page, so these costs cannot be taken off.') }}</p>
                            @endif
                            <a href="{{ url('/app/limousine/expense') }}" wire:navigate class="{{ $link }}">{{ __('Open the expenses') }}</a>
                        @elseif ($key === 'salaries')
                            @if ($keptRow['state'] === $counted && $kept['month']['salaries'] !== null)
                                <div class="{{ $line }}">
                                    <span>{{ __('A month of salaries') }}</span>
                                    <span class="font-medium text-chrome-700">{{ $amount($kept['month']['salaries']) }}</span>
                                </div>
                                <p>{{ __("One week's share: the month, times 12, divided by 52.") }}</p>
                            @elseif ($keptRow['state'] === $failedRow)
                                <p class="text-red-600">{{ __('Something went wrong while reading it. Open this page again in a minute. If it stays, tell the person who looks after the system.') }}</p>
                            @else
                                <p class="text-amber-600">{{ __('No staff on Payroll and no monthly bill for salaries, so salaries cannot be taken off.') }}</p>
                                <a href="{{ url('/hr/payroll') }}" wire:navigate class="{{ $link }}">{{ __('Add the staff') }}</a>
                            @endif
                        @else
                            @if ($keptRow['state'] === $counted && $kept['month']['bills'] !== null)
                                <div class="{{ $line }}">
                                    <span>{{ __('A month of these bills') }}</span>
                                    <span class="font-medium text-chrome-700">{{ $amount($kept['month']['bills']) }}</span>
                                </div>
                                <p>{{ __("One week's share: the month, times 12, divided by 52.") }}</p>
                            @else
                                <p class="text-amber-600">{{ __('No monthly bill is in the system yet, so they cannot be taken off.') }}</p>
                                <a href="{{ url('/reports/profit') }}#monthly-bills" class="{{ $link }}">{{ __('Add the monthly bills') }}</a>
                            @endif
                        @endif
                    </div>
                </div>
            @endforeach

            {{-- What is left. --}}
            <div class="{{ $row }}" data-kept-line="kept">
                <span class="{{ $sign }}">=</span>
                <span class="min-w-0 flex-1 text-sm font-semibold text-chrome-900">{{ __('The business kept') }}</span>
                @if ($keptKnown && $kept['kept'] >= 0)
                    <span class="text-lg font-bold text-chrome-900" data-line-amount>{{ $shown($kept['kept'], $keptAbout) }}</span>
                @elseif ($keptKnown)
                    <span class="text-lg font-bold text-red-600" data-line-amount>{{ __('A loss of :amount', ['amount' => $shown(-$kept['kept'], $keptAbout)]) }}</span>
                @else
                    <span class="text-sm font-semibold text-chrome-500" data-line-unknown>{{ __('Not known yet') }}</span>
                @endif
                <span class="size-4 shrink-0"></span>
            </div>
        </div>

        @if ($kept['rental'])
            <p class="text-xs text-chrome-500" data-kept-rental-note>{{ __('Limousine trips only. Rent A Car is not in this figure.') }}</p>
        @endif
    </div>

    {{-- The bank amount (asked from the step above, or from its line). --}}
    @if ($typingBank)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeBank()">
            <form wire:submit="saveBank" class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl" x-on:click.outside="$wire.closeBank()" data-bank-form>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('How much is in the bank?') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ __('Open the bank and copy the balance of the business account. The system cannot see the bank.') }}</p>

                <label class="mt-4 block text-xs font-semibold uppercase tracking-wide text-chrome-500" for="bank-amount">{{ __('What the bank shows now (BD)') }}</label>
                <input id="bank-amount" type="text" inputmode="decimal" autocomplete="off" wire:model="bankAmount" class="o-input mt-1 w-full sm:w-56" dir="ltr" placeholder="0.000" x-data x-init="$nextTick(() => $el.focus())">
                @error('bankAmount') <p class="mt-1 text-xs text-red-600" data-bank-error>{{ $message }}</p> @enderror

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeBank" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="submit" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-save-bank>{{ __('Save') }}</button>
                </div>
            </form>
        </div>
    @endif

    {{-- The safety money. --}}
    @if ($settingSafety)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-chrome-900/50 p-4" x-on:keydown.escape.window="$wire.closeSafety()">
            <form wire:submit="saveSafety" class="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl" x-on:click.outside="$wire.closeSafety()" data-safety-form>
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Safety money') }}</h2>
                <p class="mt-1 text-xs text-chrome-500">{{ __('Money you never count as yours to spend, kept for a bad month. You choose the amount.') }}</p>
                <p class="mt-1 text-xs text-chrome-500">{{ __('A simple start: what one month of salaries and rent costs you. Type 0 to keep none.') }}</p>

                <label class="mt-4 block text-xs font-semibold uppercase tracking-wide text-chrome-500" for="safety-amount">{{ __('Safety money (BD)') }}</label>
                <input id="safety-amount" type="text" inputmode="decimal" autocomplete="off" wire:model="safetyAmount" class="o-input mt-1 w-full sm:w-56" dir="ltr" placeholder="0.000" x-data x-init="$nextTick(() => $el.focus())">
                @error('safetyAmount') <p class="mt-1 text-xs text-red-600" data-safety-error>{{ $message }}</p> @enderror

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeSafety" class="o-btn-ghost text-sm">{{ __('Close') }}</button>
                    <button type="submit" wire:loading.attr="disabled" class="o-btn-primary text-sm" data-save-safety>{{ __('Save') }}</button>
                </div>
            </form>
        </div>
    @endif
</div>
