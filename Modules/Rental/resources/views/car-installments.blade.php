{{--
    Car installments: every car the company owns, how it was bought, what is
    still to pay on it, and the Paid button that closes one installment.
    Owner and accountant only.
--}}
@php
    $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $menuItem = 'flex w-full items-center gap-2 px-3 py-2 text-start text-xs font-medium text-chrome-800 hover:bg-chrome-50';
    // Inside an Arabic sentence a date would be read back to front: this keeps it whole.
    $day = static fn (\Illuminate\Support\Carbon $d): string => "\u{2066}" . $d->format('j-M-Y') . "\u{2069}";
    $stamp = static fn (\Illuminate\Support\Carbon $d): string => "\u{2066}" . $d->format('j-M-Y H:i') . "\u{2069}";
    $leftLabel = static fn (int $n): string => $n === 1 ? __('1 payment left') : __(':count payments left', ['count' => $n]);
    $carsLabel = static fn (int $n): string => $n === 1 ? __('1 car') : __(':count cars', ['count' => $n]);
    $card = 'mb-6 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-chrome-900/5';
    $groupHead = 'flex items-center gap-2 border-b border-chrome-100 px-4 py-3';
@endphp

<div class="mx-auto max-w-5xl p-4 sm:p-6" data-car-installments>
    <x-page-header :title="__('Car installments')" :subtitle="__('Every car we own: bought in cash or by installments, and what is still to pay.')" icon="car" accent="emerald" />

    @if (session('car_installments_status'))
        <p class="mb-4 rounded-lg border border-emerald-400 px-3 py-2 text-sm font-medium text-emerald-600" data-installments-notice>{{ session('car_installments_status') }}</p>
    @endif

    {{-- The three figures. --}}
    <div class="mb-6 grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
            <div class="text-[11px] font-bold uppercase tracking-wide text-chrome-400">{{ __('To pay this month') }}</div>
            <div class="mt-1 text-2xl font-bold tracking-tight text-chrome-900" data-due-month>{{ $money($dueThisMonth) }}</div>
            @if ($late > 0)
                <div class="mt-0.5 text-xs font-semibold text-red-600" data-late-count>{{ $late === 1 ? __('1 payment is late') : __(':count payments are late', ['count' => $late]) }}</div>
            @else
                <div class="mt-0.5 text-xs text-chrome-500">{{ __('Not paid yet, late ones included') }}</div>
            @endif
        </div>
        <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
            <div class="text-[11px] font-bold uppercase tracking-wide text-chrome-400">{{ __('Balance on all cars') }}</div>
            <div class="mt-1 text-2xl font-bold tracking-tight text-chrome-900" data-balance-all>{{ $money($balance) }}</div>
            <div class="mt-0.5 text-xs text-chrome-500">{{ __('Everything still to pay until the last payment') }}</div>
        </div>
        <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
            <div class="text-[11px] font-bold uppercase tracking-wide text-chrome-400">{{ __('On installments') }}</div>
            <div class="mt-1 text-2xl font-bold tracking-tight text-chrome-900" data-cars-running>{{ $carsLabel(count($groups['installments'])) }}</div>
            <div class="mt-0.5 text-xs text-chrome-500">{{ __('Cash or finished: :count', ['count' => count($groups['cash']) + count($groups['finished'])]) }}</div>
        </div>
    </div>

    {{-- Not answered yet: nothing is known about these cars. --}}
    @if ($groups['unanswered'] !== [])
        <section class="{{ $card }}" data-group="unanswered">
            <div class="{{ $groupHead }}">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Not answered yet') }}</h2>
                <span class="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-bold text-amber-800">{{ count($groups['unanswered']) }}</span>
            </div>
            <p class="border-b border-chrome-100 px-4 py-2 text-xs text-chrome-500">{{ __('Answer once for each car: was it bought in cash, or is it on installments?') }}</p>
            <div class="divide-y divide-chrome-100">
                @foreach ($groups['unanswered'] as $row)
                    <div wire:key="un-{{ $row['vehicle']->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-car="{{ $row['vehicle']->id }}">
                        <div class="min-w-0 flex-1">
                            <div class="font-semibold text-chrome-900"><bdi>{{ $row['vehicle']->displayName() }}</bdi></div>
                            @unless ($row['vehicle']->active)
                                <div class="text-xs text-chrome-500">{{ __('Switched off') }}</div>
                            @endunless
                        </div>
                        <button type="button" wire:click="openSet({{ $row['vehicle']->id }})" class="o-btn-primary px-3 py-1 text-xs" data-answer="{{ $row['vehicle']->id }}">{{ __('Answer') }}</button>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    {{-- On installments: the next payment first. --}}
    <section class="{{ $card }}" data-group="installments">
        <div class="{{ $groupHead }}">
            <h2 class="text-sm font-semibold text-chrome-800">{{ __('On installments') }}</h2>
            <span class="rounded-full bg-chrome-100 px-2 py-0.5 text-[11px] font-bold text-chrome-600">{{ count($groups['installments']) }}</span>
        </div>
        @if ($groups['installments'] === [])
            <p class="px-4 py-5 text-sm text-chrome-400">{{ __('No car is on installments yet.') }}</p>
        @else
            <div class="divide-y divide-chrome-100">
                @foreach ($groups['installments'] as $row)
                    @php
                        $f = $row['finance'];
                        $next = $row['next'];
                        $isLate = $next['due_on']->lt($today);
                        $isToday = $next['due_on']->equalTo($today);
                    @endphp
                    <div wire:key="in-{{ $f->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-car="{{ $row['vehicle']->id }}">
                        <div class="min-w-0 basis-full sm:flex-1 sm:basis-0">
                            <div class="font-semibold text-chrome-900"><bdi>{{ $row['vehicle']->displayName() }}</bdi></div>
                            <div class="text-xs text-chrome-500">
                                {{ __('Paid to') }} <bdi>{{ $f->payee }}</bdi> · {{ __(':amount a month', ['amount' => $money($f->monthly_amount)]) }}
                            </div>
                            <div class="mt-0.5 text-xs {{ $isLate ? 'font-semibold text-red-600' : ($isToday ? 'font-semibold text-amber-600' : 'text-chrome-600') }}" data-next-due>
                                @if ($isLate)
                                    {{ __('Late: :amount was due on :date', ['amount' => $money($next['amount']), 'date' => $day($next['due_on'])]) }}
                                @elseif ($isToday)
                                    {{ __('Due today: :amount', ['amount' => $money($next['amount'])]) }}
                                @else
                                    {{ __('Next payment: :amount on :date', ['amount' => $money($next['amount']), 'date' => $day($next['due_on'])]) }}
                                @endif
                                @if ($row['late'] > 1)
                                    · {{ __(':count payments are late', ['count' => $row['late']]) }}
                                @endif
                            </div>
                        </div>
                        <div class="min-w-0 flex-1 text-start sm:flex-none sm:text-end">
                            <div class="font-bold text-chrome-900" data-balance>{{ $money($row['balance']) }}</div>
                            <div class="text-xs text-chrome-500" data-left>{{ $leftLabel($row['left']) }} · {{ __('last on :date', ['date' => $day($f->last_due_on)]) }}</div>
                        </div>
                        <div class="flex items-center gap-2">
                            <button type="button" wire:click="openPay({{ $f->id }})" class="o-btn-primary px-3 py-1 text-xs" data-pay="{{ $f->id }}">{{ __('Paid') }}</button>
                            <x-dots-menu aria-label="{{ __('More for :name', ['name' => $row['vehicle']->displayName()]) }}">
                                <button type="button" @click="open = false" wire:click="openStatement({{ $f->id }})" class="{{ $menuItem }}" data-statement="{{ $f->id }}">{{ __('Statement') }}</button>
                                <button type="button" @click="open = false" wire:click="openSet({{ $row['vehicle']->id }})" class="{{ $menuItem }}" data-change="{{ $row['vehicle']->id }}">{{ __('Change the amounts or dates') }}</button>
                            </x-dots-menu>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    {{-- Cash: nothing to pay. --}}
    @if ($groups['cash'] !== [])
        <section class="{{ $card }}" data-group="cash">
            <div class="{{ $groupHead }}">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Cash: nothing to pay') }}</h2>
                <span class="rounded-full bg-chrome-100 px-2 py-0.5 text-[11px] font-bold text-chrome-600">{{ count($groups['cash']) }}</span>
            </div>
            <div class="divide-y divide-chrome-100">
                @foreach ($groups['cash'] as $row)
                    <div wire:key="ca-{{ $row['vehicle']->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-car="{{ $row['vehicle']->id }}">
                        <div class="min-w-0 flex-1 font-semibold text-chrome-900"><bdi>{{ $row['vehicle']->displayName() }}</bdi></div>
                        <button type="button" wire:click="openSet({{ $row['vehicle']->id }})" class="o-btn-ghost px-3 py-1 text-xs ring-1 ring-chrome-200" data-change="{{ $row['vehicle']->id }}">{{ __('Change the answer') }}</button>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Finished: the last installment is paid. --}}
    @if ($groups['finished'] !== [])
        <section class="{{ $card }}" data-group="finished">
            <div class="{{ $groupHead }}">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Finished: every installment is paid') }}</h2>
                <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-bold text-emerald-700">{{ count($groups['finished']) }}</span>
            </div>
            <div class="divide-y divide-chrome-100">
                @foreach ($groups['finished'] as $row)
                    <div wire:key="fi-{{ $row['vehicle']->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-car="{{ $row['vehicle']->id }}">
                        <div class="min-w-0 flex-1">
                            <div class="font-semibold text-chrome-900"><bdi>{{ $row['vehicle']->displayName() }}</bdi></div>
                            <div class="text-xs text-chrome-500">{{ __('Paid to') }} <bdi>{{ $row['finance']->payee }}</bdi></div>
                        </div>
                        <div class="flex items-center gap-2">
                            <button type="button" wire:click="openStatement({{ $row['finance']->id }})" class="o-btn-ghost px-3 py-1 text-xs ring-1 ring-chrome-200" data-statement="{{ $row['finance']->id }}">{{ __('Statement') }}</button>
                            <x-dots-menu>
                                <button type="button" @click="open = false" wire:click="openSet({{ $row['vehicle']->id }})" class="{{ $menuItem }}" data-change="{{ $row['vehicle']->id }}">{{ __('Change the amounts or dates') }}</button>
                            </x-dots-menu>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Cars that are switched off stay out of sight unless money is still owed on them. --}}
    @if ($hiddenOff > 0 || $showOff)
        <label class="mb-6 flex items-center gap-2 text-sm text-chrome-600" data-show-off>
            <input type="checkbox" wire:model.live="showOff" class="rounded border-chrome-300 text-primary-500 focus:ring-primary-500">
            <span>{{ $showOff ? __('Showing the cars that are switched off') : __('Show the :count cars that are switched off', ['count' => $hiddenOff]) }}</span>
        </label>
    @endif

    {{-- The reminder: when it comes, who it reaches, and a test. --}}
    <section class="{{ $card }}" data-reminder-box>
        <div class="{{ $groupHead }}">
            <h2 class="text-sm font-semibold text-chrome-800">{{ __('Reminder') }}</h2>
        </div>
        <div class="space-y-2 px-4 py-3 text-sm text-chrome-700">
            <p>{{ __('On the day a payment is due, and every morning while it is late, one email goes to the owner and the accountant with every car that is to pay. The bell shows it too.') }}</p>
            @if ($reminderPeople['reached'] !== [])
                <p data-reminder-people>{{ __('The email goes to: :names.', ['names' => implode(__(', '), $reminderPeople['reached'])]) }}</p>
            @else
                <p class="font-semibold text-red-600" data-reminder-nobody>{{ __('Nobody gets the email: no owner or accountant has an email address.') }}</p>
            @endif
            @foreach ($reminderPeople['no_email'] as $name)
                <p class="font-medium text-amber-700" data-reminder-no-email>{{ __(':name has no email address and does not get the reminder. Add one on the Users page.', ['name' => $name]) }}</p>
            @endforeach
            @error('reminder')
                <p class="font-medium text-red-600" data-reminder-error>{{ $message }}</p>
            @enderror
            @if (session('car_installments_test'))
                <p class="font-medium text-emerald-600" data-reminder-sent>{{ session('car_installments_test') }}</p>
            @endif
            <div class="pt-1">
                <button type="button" wire:click="sendTestReminder" wire:loading.attr="disabled" wire:target="sendTestReminder" class="o-btn-ghost px-3 py-1.5 text-xs ring-1 ring-chrome-200" data-reminder-test>{{ __('Send me a test email') }}</button>
            </div>
        </div>
    </section>

    {{-- ── Cash or installments? ── --}}
    @if ($setting)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4" wire:key="set-{{ $setting->id }}" x-on:keydown.escape.window="$wire.closeSet()" data-set-box>
            <div class="mx-auto my-6 w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6">
                <h2 class="text-base font-bold text-chrome-900">{{ __('How was this car bought?') }}</h2>
                <p class="mt-1 text-sm text-chrome-500"><bdi>{{ $setting->displayName() }}</bdi></p>

                <div class="mt-4 grid grid-cols-2 gap-2">
                    @foreach ([\Modules\Rental\Models\CarFinance::KIND_CASH => [__('Cash'), __('Nothing to pay on it.')], \Modules\Rental\Models\CarFinance::KIND_INSTALLMENTS => [__('Installments'), __('A payment every month.')]] as $value => [$label, $hint])
                        <label class="cursor-pointer rounded-xl border p-3 text-start transition {{ $kind === $value ? 'border-primary-500 ring-2 ring-primary-400' : 'border-chrome-200 hover:border-chrome-300' }}" data-kind="{{ $value }}">
                            <input type="radio" wire:model.live="kind" value="{{ $value }}" class="sr-only">
                            <span class="block text-sm font-semibold text-chrome-800">{{ $label }}</span>
                            <span class="mt-0.5 block text-xs text-chrome-500">{{ $hint }}</span>
                        </label>
                    @endforeach
                </div>
                @error('kind') <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p> @enderror

                @if ($kind === \Modules\Rental\Models\CarFinance::KIND_INSTALLMENTS)
                    <div class="mt-4 space-y-3">
                        <div>
                            <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Who we pay (the bank or the company)') }}</label>
                            <input type="text" wire:model="payee" class="o-input w-full" maxlength="150" data-payee>
                            @error('payee') <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Monthly payment') }}</label>
                            <input type="text" inputmode="decimal" wire:model="monthly" class="o-input w-full" placeholder="0" data-monthly>
                            @error('monthly') <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-xs font-medium text-chrome-600">{{ $firstLocked ? __('First payment followed here') : __('Next payment on') }}</label>
                                @if ($firstLocked)
                                    <div class="rounded-md bg-chrome-100 px-3 py-2 text-sm text-chrome-700" data-first-locked>{{ $nextDue !== '' ? $day(\Illuminate\Support\Carbon::parse($nextDue)) : '—' }}</div>
                                @else
                                    <x-date-field wire:model="nextDue" class="o-input w-full" data-next-due-input />
                                @endif
                                @error('nextDue') <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Last payment on') }}</label>
                                <x-date-field wire:model="lastDue" class="o-input w-full" data-last-due-input />
                                @error('lastDue') <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        @if ($firstLocked)
                            <p class="text-[11px] text-chrome-400">{{ __('Payments are already marked on this car, so the first date stays as it is.') }}</p>
                        @else
                            <p class="text-[11px] text-chrome-400">{{ __('The payment is due on the same day every month, counted from the next payment.') }}</p>
                        @endif
                        <div>
                            <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Last payment amount, only if it is different') }}</label>
                            <input type="text" inputmode="decimal" wire:model="lastAmount" class="o-input w-full" placeholder="{{ __('Same as the monthly payment') }}" data-last-amount>
                            @error('lastAmount') <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                @endif

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closeSet" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                    <button type="button" wire:click="saveSet" wire:loading.attr="disabled" wire:target="saveSet" class="o-btn-primary text-sm" data-save-set>{{ __('Save') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- ── Paid ── --}}
    @if ($paying && $payingNext)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4" wire:key="pay-{{ $paying->id }}" x-on:keydown.escape.window="$wire.closePay()" data-pay-box>
            <div class="mx-auto my-6 w-full max-w-md rounded-2xl bg-white p-5 shadow-pop sm:p-6">
                <h2 class="text-base font-bold text-chrome-900">{{ __('Mark this installment paid') }}</h2>
                <p class="mt-1 text-sm text-chrome-500">
                    <bdi>{{ $paying->vehicle?->displayName() }}</bdi> ·
                    {{ __('the payment of :date', ['date' => $day($payingNext['due_on'])]) }}
                </p>

                <div class="mt-4 space-y-3">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Amount paid') }}</label>
                        <input type="text" inputmode="decimal" wire:model="payAmount" class="o-input w-full" data-pay-amount>
                        @error('payAmount') <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Paid on') }}</label>
                        <x-date-field wire:model="payDate" class="o-input w-full" data-pay-date />
                        @error('payDate') <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-chrome-600">{{ __('Transaction number from the bank') }}</label>
                        <input type="text" wire:model="payTxn" class="o-input w-full" maxlength="100" dir="ltr" data-pay-txn>
                        @error('payTxn') <p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>
                <p class="mt-3 text-[11px] text-chrome-400">{{ __('Your name and the time you press Paid are saved on the car\'s statement.') }}</p>

                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="closePay" class="o-btn-ghost text-sm">{{ __('Cancel') }}</button>
                    <button type="button" wire:click="savePay" wire:loading.attr="disabled" wire:target="savePay" class="o-btn-primary text-sm" data-save-pay>{{ __('Paid') }}</button>
                </div>
            </div>
        </div>
    @endif

    {{-- ── The statement of one car ── --}}
    @if ($statement)
        @php
            $lines = $statement->installments();
            $paidLines = array_values(array_filter($lines, static fn (array $l): bool => $l['payment'] !== null));
            $paidTotal = array_sum(array_map(static fn (array $l): float => $l['payment']->amount, $paidLines));
            $takenBack = $statement->payments->filter(fn ($p): bool => $p->cancelled_at !== null)->sortByDesc('cancelled_at');
        @endphp
        <div class="fixed inset-0 z-50 overflow-y-auto bg-chrome-900/50 p-4" wire:key="st-{{ $statement->id }}" x-on:keydown.escape.window="$wire.closeStatement()" data-statement-box>
            <div class="mx-auto my-6 w-full max-w-2xl rounded-2xl bg-white p-5 shadow-pop sm:p-6">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="text-base font-bold text-chrome-900">{{ __('Statement') }}</h2>
                        <p class="mt-1 text-sm text-chrome-500"><bdi>{{ $statement->vehicle?->displayName() }}</bdi> · {{ __('Paid to') }} <bdi>{{ $statement->payee }}</bdi></p>
                    </div>
                    <button type="button" wire:click="closeStatement" class="o-btn-ghost text-sm ring-1 ring-chrome-200" data-close-statement>{{ __('Close') }}</button>
                </div>

                <div class="mt-4 grid grid-cols-3 gap-2 text-center">
                    <div class="rounded-xl bg-chrome-50 px-2 py-2">
                        <div class="text-[10px] font-bold uppercase tracking-wide text-chrome-400">{{ __('Paid so far') }}</div>
                        <div class="mt-0.5 text-sm font-bold text-chrome-900" data-statement-paid>{{ $money($paidTotal) }}</div>
                    </div>
                    <div class="rounded-xl bg-chrome-50 px-2 py-2">
                        <div class="text-[10px] font-bold uppercase tracking-wide text-chrome-400">{{ __('Still to pay') }}</div>
                        <div class="mt-0.5 text-sm font-bold text-chrome-900" data-statement-balance>{{ $money($statement->balance()) }}</div>
                    </div>
                    <div class="rounded-xl bg-chrome-50 px-2 py-2">
                        <div class="text-[10px] font-bold uppercase tracking-wide text-chrome-400">{{ __('Payments left') }}</div>
                        <div class="mt-0.5 text-sm font-bold text-chrome-900" data-statement-left>{{ $statement->paymentsLeft() }}</div>
                    </div>
                </div>

                <div class="mt-4 divide-y divide-chrome-100 rounded-xl ring-1 ring-chrome-900/5">
                    @foreach ($lines as $line)
                        @php $p = $line['payment']; @endphp
                        <div class="flex flex-wrap items-start gap-x-3 gap-y-1 px-3 py-2 text-sm" data-line="{{ $line['due_on']->format('Y-m') }}">
                            <div class="w-24 shrink-0 font-medium text-chrome-800">{{ $day($line['due_on']) }}</div>
                            <div class="min-w-0 flex-1">
                                @if ($p)
                                    <div class="font-semibold text-emerald-600">{{ __('Paid :amount on :date', ['amount' => $money($p->amount), 'date' => $day($p->paid_on)]) }}</div>
                                    <div class="text-xs text-chrome-500">
                                        {{ __('Transaction') }} <bdi dir="ltr">{{ $p->transaction_no }}</bdi> ·
                                        {{ __('confirmed by :name on :time', ['name' => $p->confirmedBy?->name ?? '—', 'time' => $stamp($p->confirmed_at)]) }}
                                    </div>
                                @elseif ($line['due_on']->lt($today))
                                    <div class="font-semibold text-red-600">{{ __('Late: :amount', ['amount' => $money($line['amount'])]) }}</div>
                                @else
                                    <div class="text-chrome-600">{{ __('To pay: :amount', ['amount' => $money($line['amount'])]) }}</div>
                                @endif
                            </div>
                            @if ($p && $isOwner)
                                <button type="button" wire:click="cancelPayment({{ $p->id }})"
                                        wire:confirm="{{ __('Take this payment back? The month becomes to pay again. The line stays on the statement as taken back.') }}"
                                        class="text-xs font-medium text-red-600 hover:underline" data-take-back="{{ $p->id }}">{{ __('Take back') }}</button>
                            @endif
                        </div>
                    @endforeach
                </div>

                @if ($takenBack->isNotEmpty())
                    <h3 class="mt-4 text-xs font-bold uppercase tracking-wide text-chrome-400">{{ __('Payments taken back') }}</h3>
                    <div class="mt-2 divide-y divide-chrome-100 rounded-xl ring-1 ring-chrome-900/5" data-taken-back>
                        @foreach ($takenBack as $p)
                            <div class="px-3 py-2 text-xs text-chrome-600">
                                {{ __(':amount for :month, transaction', ['amount' => $money($p->amount), 'month' => $p->due_on->isoFormat('MMM YYYY')]) }} <bdi dir="ltr">{{ $p->transaction_no }}</bdi> ·
                                {{ __('taken back by :name on :time', ['name' => $p->cancelledBy?->name ?? '—', 'time' => $stamp($p->cancelled_at)]) }}
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    @endif
</div>
