{{--
    Money that really moved: the block a limousine / rent a car business reads
    on Profit & Expenses. The numbers come from App\Erp\Reports\MonthlyMoneyMoved;
    every word is here, so it can be translated.

    A line with no amount prints "not counted yet" and never 0: nobody writing
    a cost down is not the same as the cost being nothing.
--}}
@php
    $money = fn ($v) => \App\Erp\Money\Currencies::format((float) $v);
    // An amount inside a sentence: kept in one piece, left to right, in Arabic too.
    $inline = fn ($v) => "\u{2066}" . \App\Erp\Money\Currencies::format((float) $v) . "\u{2069}";
    $day = fn (string $date) => \Illuminate\Support\Carbon::parse($date)->isoFormat('D MMM YYYY');

    $lineLabels = [
        'limousine' => __('Limousine'),
        'rental' => __('Rent A Car'),
        'drivers' => __('Drivers (paid per trip)'),
        'other_companies' => __('Other companies (their cars)'),
        'bills' => __('Bills (fuel, tolls, parts, food, wash and the rest)'),
        'maintenance' => __('Car maintenance (Rent A Car)'),
        'car_installments' => __('Car installments'),
        'salaries' => __('Salaries'),
        'monthly_bills' => __('Monthly bills (rent, electricity and water, and the like)'),
    ];

    // Which book is empty, in one sentence, for a line that is not counted.
    $emptyBook = [
        'limousine' => __('No limousine receipt has ever been recorded here.'),
        'rental' => __('No Rent A Car receipt and no money on an order has ever been recorded here.'),
        'drivers' => __('No payment to a driver has ever been recorded on the Driver payments page.'),
        // "Being built" only until a payment record is plugged in (see OtherCompanyPayments).
        'other_companies' => $moved['other_companies_pending']
            ? __('Payments to other companies are not recorded anywhere yet. The page for them is being built.')
            : __('No payment to another company has ever been recorded here.'),
        'bills' => __('No bill has ever been typed in Limousine Expenses or on a petty cash.'),
        'maintenance' => __('No job in Rent A Car Maintenance has ever been marked in progress or done.'),
        'car_installments' => __('No car is marked on installments yet. Cars we own that still wait for an answer on the Car installments page: :count.', ['count' => $moved['cars_not_answered']]),
        'salaries' => $moved['set_up']['salaries']
            ? __('Staff are set up on Payroll, but no salary has ever been marked paid there.')
            : __('No staff are set up on Payroll.'),
        'monthly_bills' => $moved['set_up']['monthly_bills']
            ? __('Bills are in the list at the bottom of this page, but none has ever been marked paid.')
            : __('No monthly bill is set up in the list at the bottom of this page.'),
    ];

    // Why a line has no figure. A month before the book's first record says
    // so: "nothing ever recorded" would be untrue there.
    $why = static function (string $key) use ($moved, $emptyBook): string {
        $from = $moved['since'][$key] ?? null;
        if ($from !== null && $moved['period'] < $from) {
            return __('The first record here is from :month. Earlier months are not counted.', [
                'month' => \Illuminate\Support\Carbon::parse($from . '-01')->isoFormat('MMMM YYYY'),
            ]);
        }

        return $emptyBook[$key];
    };

    $typeLabels = [
        'fuel' => __('Fuel'),
        'wash' => __('Car wash & cleaning'),
        'parking' => __('Parking'),
        'tolls' => __('Tolls'),
        'insurance' => __('Insurance'),
        'spare_parts' => __('Spare parts'),
        'food' => __('Food'),
        'office' => __('Office expenses'),
        'driver_pay' => __('Driver pay'),
        'maintenance' => __('Maintenance'),
        'salaries' => __('Salaries'),
        'rent' => __('Rent'),
        'fees' => __('Fees'),
        'commission' => __('Commission'),
        'other' => __('Other'),
        'written_off' => __('Petty cash not collected from a driver'),
    ];

    // A cost with no line of its own yet may still be typed as an ordinary
    // bill. That part IS counted, inside Bills, and the page says so, or the
    // reader would take it off twice.
    $billsHold = [];
    foreach (['drivers' => 'driver_pay', 'salaries' => 'salaries', 'monthly_bills' => 'rent'] as $lineKey => $typeKey) {
        foreach ($moved['bill_types'] as $type) {
            if ($type['key'] === $typeKey && $type['amount'] > 0.0005) {
                $billsHold[$lineKey] = ['type' => $typeLabels[$typeKey], 'amount' => $type['amount']];
            }
        }
    }

    $owedLabels = [
        'drivers' => __('Drivers, for trips already driven'),
        'agents' => __('People who brought jobs'),
        'deposits' => __("Customers' deposits to give back"),
        'vat_before' => __('VAT for the period before, if not paid yet'),
        'vat' => __('VAT for the period running now'),
        'monthly_bills' => __("This month's monthly bills not marked paid"),
        'salaries' => __("This month's salaries not paid"),
        'car_installments' => __('Car installments not paid yet, up to the end of this month'),
        'other_companies' => __('Other companies (their cars)'),
    ];

    $owedEmpty = [
        'drivers' => __('No trip has a driver amount typed yet.'),
        'agents' => __('No trip has an amount for the person who brought it.'),
        'deposits' => __('No order has ever carried a deposit.'),
        'monthly_bills' => $emptyBook['monthly_bills'],
        'salaries' => $emptyBook['salaries'],
        'other_companies' => $emptyBook['other_companies'],
    ];

    $missing = [...$moved['missing_in'], ...$moved['missing_out']];
    $leftNegative = $moved['left'] !== null && $moved['left'] < 0;
    $pill = 'shrink-0 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700';
    $card = 'rounded-xl bg-white shadow-sm ring-1 ring-chrome-900/5';
    $link = 'mt-1 inline-block text-xs font-medium text-primary-700 hover:underline';
    // The Car installments page opens for the owner and the accountant only.
    $mayOpenCarInstallments = \Illuminate\Support\Facades\Route::has('rental.car_installments.index')
        && (auth()->user()?->canConfirmPayments() ?? false);
@endphp

<section class="mt-6 space-y-3" data-money-moved>
    <div>
        <p class="text-sm text-chrome-600">
            {{ __('Money that really moved, counted on the day it moved. Not invoices and not the value of trips.') }}
        </p>
        @if ($moved['sections']['shop'])
            <p class="mt-1 text-xs text-chrome-500" data-shop-note>
                {{ __('Shop sales and stock purchases are not inside this part. They are in the cards above.') }}
                {{ __('Salaries and monthly bills are taken off in both parts, so do not add the two results together.') }}
            </p>
        @endif
    </div>

    <div class="grid items-start gap-3 lg:grid-cols-2">
        {{-- Money that came in --}}
        <div class="{{ $card }}" data-money-in>
            <div class="border-b border-chrome-200 px-4 py-3">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Money that came in this month') }}</h2>
            </div>
            <ul class="divide-y divide-chrome-100">
                @foreach ($moved['in'] as $line)
                    <li class="px-4 py-3" data-line="{{ $line['key'] }}">
                        <div class="flex items-start justify-between gap-3">
                            <p class="text-sm font-medium text-chrome-800">{{ $lineLabels[$line['key']] }}</p>
                            @if ($line['amount'] === null)
                                <span class="{{ $pill }}">{{ __('not counted yet') }}</span>
                            @else
                                <span class="shrink-0 text-sm font-semibold tabular-nums text-emerald-600" dir="ltr">{{ $money($line['amount']) }}</span>
                            @endif
                        </div>

                        @if ($line['amount'] === null)
                            <p class="mt-1 text-xs text-chrome-500">{{ $why($line['key']) }}</p>
                        @elseif ($line['key'] === 'limousine')
                            @if ($moved['unconfirmed'] !== null && (abs($line['amount']) > 0.0005 || abs($moved['unconfirmed']) > 0.0005))
                                <p class="mt-1 text-xs text-chrome-500" data-unconfirmed>
                                    {{ __('Of this, not yet confirmed by Accounts: :amount', ['amount' => $inline($moved['unconfirmed'])]) }}
                                </p>
                            @endif
                        @elseif ($line['key'] === 'rental')
                            <p class="mt-1 text-xs text-chrome-500">
                                {{ __('On receipts: :receipts. Typed on orders: :typed.', ['receipts' => $inline($moved['rental_in']['receipts']), 'typed' => $inline($moved['rental_in']['typed'])]) }}
                            </p>
                            @if ($moved['rental_in']['early'])
                                <p class="mt-1 text-xs font-medium text-amber-700" data-early-note>
                                    {{ __('Money typed on orders has a date only since 23 Nov 2026, so this month reads too low.') }}
                                </p>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
            <div class="border-t border-chrome-200 px-4 py-3" data-total-in>
                <div class="flex items-center justify-between gap-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Total that came in') }}</p>
                    @if ($moved['total_in'] === null)
                        <span class="{{ $pill }}">{{ __('not counted yet') }}</span>
                    @else
                        <p class="text-base font-bold tabular-nums text-emerald-600" dir="ltr">{{ $money($moved['total_in']) }}</p>
                    @endif
                </div>
                @if ($moved['total_in'] !== null && count($moved['missing_in']) > 0)
                    <p class="mt-1 text-xs font-medium text-amber-700">{{ __('Without the lines not counted yet.') }}</p>
                @endif
            </div>
        </div>

        {{-- Money that went out --}}
        <div class="{{ $card }}" data-money-out>
            <div class="border-b border-chrome-200 px-4 py-3">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Money that went out this month') }}</h2>
            </div>
            <ul class="divide-y divide-chrome-100">
                @foreach ($moved['out'] as $line)
                    <li class="px-4 py-3" data-line="{{ $line['key'] }}" @if ($line['key'] === 'bills') x-data="{ open: false }" @endif>
                        <div class="flex items-start justify-between gap-3">
                            <p class="text-sm font-medium text-chrome-800">{{ $lineLabels[$line['key']] }}</p>
                            @if ($line['amount'] === null)
                                <span class="{{ $pill }}">{{ __('not counted yet') }}</span>
                            @else
                                <span class="shrink-0 text-sm font-semibold tabular-nums text-chrome-900" dir="ltr">{{ $money($line['amount']) }}</span>
                            @endif
                        </div>

                        @if ($line['amount'] === null)
                            <p class="mt-1 text-xs text-chrome-500">{{ $why($line['key']) }}</p>
                            @isset($billsHold[$line['key']])
                                <p class="mt-1 text-xs font-medium text-chrome-700" data-in-bills="{{ $line['key'] }}">{{ __(':amount typed as a bill under ":type" this month is counted in Bills above.', ['amount' => $inline($billsHold[$line['key']]['amount']), 'type' => $billsHold[$line['key']]['type']]) }}</p>
                            @endisset
                        @endif

                        @switch($line['key'])
                            @case('other_companies')
                                {{-- The figure is what the Money to pay page recorded as paid to
                                     companies. Rent A Car keeps no record of what is paid for a
                                     car rented in, and the line says so. --}}
                                @if ($line['amount'] !== null)
                                    <p class="mt-1 text-xs text-chrome-500" data-other-companies-paid>
                                        {{ __('Payments to other companies recorded on the Money to pay page, by the day each was paid.') }}
                                        {{ __('Do not also type such a payment as a bill, or it is counted twice.') }}
                                        @if ($moved['sections']['rental'])
                                            {{ __('What is paid for a Rent A Car car rented in is not recorded anywhere, so it is not in this figure.') }}
                                        @endif
                                    </p>
                                @endif
                                {{-- What the month's work says, beside whatever was paid. --}}
                                <ul class="mt-1.5 space-y-0.5 text-xs text-chrome-500" data-other-companies>
                                    @if ($moved['sections']['limousine'])
                                        @if ($moved['other_companies']['trips'] === 0)
                                            <li>{{ __("No trip this month ran in another company's car.") }}</li>
                                        @else
                                            <li>{{ __("Trips this month in another company's car: :count", ['count' => $moved['other_companies']['trips']]) }}</li>
                                            <li>{{ __('What we pay them, as typed on the trips: :amount', ['amount' => $inline($moved['other_companies']['cost'])]) }}</li>
                                            <li>{{ __('Trips with no amount typed: :count', ['count' => $moved['other_companies']['no_amount']]) }}</li>
                                        @endif
                                    @endif
                                    @if ($moved['sections']['rental'])
                                        @if ($moved['other_companies']['orders'] === 0 && $moved['other_companies']['orders_no_amount'] === 0)
                                            <li>{{ __('No Rent A Car order this month used a car rented in from another company.') }}</li>
                                        @else
                                            <li>{{ __('Rent A Car orders this month with a cost for a car rented in: :count', ['count' => $moved['other_companies']['orders']]) }}</li>
                                            <li>{{ __('What we pay for them, as typed on the orders: :amount', ['amount' => $inline($moved['other_companies']['order_cost'])]) }}</li>
                                            <li>{{ __('Orders on a rented-in car with no cost typed: :count', ['count' => $moved['other_companies']['orders_no_amount']]) }}</li>
                                        @endif
                                    @endif
                                </ul>
                                @break

                            @case('bills')
                                @if ($line['amount'] !== null)
                                    <p class="mt-1 text-xs text-chrome-500">
                                        {{ __('Limousine Expenses and petty-cash bills, by the date on the bill. Cash given to drivers and handed back is not a cost and is not here.') }}
                                    </p>
                                    @if (count($moved['bill_types']) > 0)
                                        <button type="button" class="{{ $link }}" x-on:click="open = ! open" x-bind:aria-expanded="open ? 'true' : 'false'">
                                            <span x-show="! open">{{ __('Show each type') }}</span>
                                            <span x-show="open" x-cloak>{{ __('Hide the types') }}</span>
                                        </button>
                                        <ul x-show="open" x-cloak class="mt-2 space-y-1 border-s-2 border-chrome-200 ps-3" data-bill-types>
                                            @foreach ($moved['bill_types'] as $type)
                                                <li class="flex items-center justify-between gap-3 text-xs text-chrome-600" data-bill-type="{{ $type['key'] }}">
                                                    <span>{{ $typeLabels[$type['key']] ?? __('Other') }}</span>
                                                    <span class="tabular-nums" dir="ltr">{{ $money($type['amount']) }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                @endif
                                @break

                            @case('maintenance')
                                @if ($line['amount'] !== null)
                                    <p class="mt-1 text-xs text-chrome-500">
                                        {{ __('Garage jobs in progress or done, by the date of the job. The book does not say when a job was paid, so this is close, not exact.') }}
                                    </p>
                                @endif
                                @break

                            @case('car_installments')
                                @if ($line['amount'] !== null)
                                    <p class="mt-1 text-xs text-chrome-500">
                                        {{ __('Installments marked paid on the Car installments page, by the day each was paid.') }}
                                        {{ __('Do not also type an installment as a bill or as a monthly bill, or it is counted twice.') }}
                                    </p>
                                @endif
                                @if ($mayOpenCarInstallments)
                                    <a href="{{ route('rental.car_installments.index') }}" wire:navigate class="{{ $link }}" data-open-car-installments>{{ __('Open Car installments') }}</a>
                                @endif
                                @break

                            @case('salaries')
                                @if ($line['amount'] !== null)
                                    <p class="mt-1 text-xs text-chrome-500">{{ __('Salaries marked paid on Payroll for this month.') }}</p>
                                @endif
                                @if ($mayOpenPayroll)
                                    <a href="{{ route('hr.payroll', ['month' => $moved['period']]) }}" wire:navigate class="{{ $link }}" data-open-payroll>{{ __('Open Payroll') }}</a>
                                @endif
                                @break

                            @case('monthly_bills')
                                @if ($line['amount'] !== null)
                                    <p class="mt-1 text-xs text-chrome-500">{{ __('Bills marked paid for this month in the list at the bottom of this page.') }}</p>
                                @endif
                                <a href="#monthly-bills" class="{{ $link }}" data-open-bills>{{ __('Go to the list of monthly bills') }}</a>
                                @break
                        @endswitch
                    </li>
                @endforeach
            </ul>
            <div class="border-t border-chrome-200 px-4 py-3" data-total-out>
                <div class="flex items-center justify-between gap-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Total that went out') }}</p>
                    @if ($moved['total_out'] === null)
                        <span class="{{ $pill }}">{{ __('not counted yet') }}</span>
                    @else
                        <p class="text-base font-bold tabular-nums text-chrome-900" dir="ltr">{{ $money($moved['total_out']) }}</p>
                    @endif
                </div>
                @if ($moved['total_out'] !== null && count($moved['missing_out']) > 0)
                    <p class="mt-1 text-xs font-medium text-amber-700">{{ __('Without the lines not counted yet.') }}</p>
                @endif
            </div>
        </div>
    </div>

    {{-- What is left, with its caution RIGHT beside the figure: a line that is
         not counted makes it too high, and that must not hide in small print. --}}
    <div class="rounded-xl p-4 shadow-sm ring-1 {{ $leftNegative ? 'bg-red-50 ring-red-200' : 'bg-emerald-50 ring-emerald-200' }}" data-money-left>
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <p class="text-[11px] font-semibold uppercase tracking-wide {{ $leftNegative ? 'text-red-600' : 'text-emerald-700' }}">{{ __("Left from this month's money") }}</p>
                @if ($moved['left'] === null)
                    <p class="mt-1"><span class="{{ $pill }}">{{ __('not counted yet') }}</span></p>
                    <p class="mt-1 text-xs text-chrome-600">{{ __('No line above has a figure yet.') }}</p>
                @else
                    <p class="mt-1 text-2xl font-bold tabular-nums {{ $leftNegative ? 'text-red-600' : 'text-emerald-700' }}" dir="ltr">{{ $money($moved['left']) }}</p>
                    <p class="mt-1 text-xs text-chrome-600">{{ __('What came in, less what went out, over the lines that have a figure.') }}</p>
                @endif
            </div>

            @if ($moved['left'] !== null && count($missing) > 0)
                <div class="rounded-lg bg-amber-50 p-3 ring-1 ring-amber-200 sm:max-w-md" data-left-caution>
                    @if (count($moved['missing_out']) > 0)
                        <p class="text-sm font-bold text-amber-900">{{ __('This figure is too high.') }}</p>
                        <p class="mt-1 text-xs text-amber-800">{{ __('Not taken off yet, because nobody writes it down here:') }}</p>
                        <ul class="mt-1 space-y-0.5 text-xs font-semibold text-amber-900">
                            @foreach ($moved['missing_out'] as $key)
                                <li>• {{ $lineLabels[$key] }}@isset($billsHold[$key]) <span class="font-normal">{{ __('(:amount of it is counted in Bills)', ['amount' => $inline($billsHold[$key]['amount'])]) }}</span>@endisset</li>
                            @endforeach
                        </ul>
                    @endif
                    @if (count($moved['missing_in']) > 0)
                        <p class="{{ count($moved['missing_out']) > 0 ? 'mt-2' : '' }} text-sm font-bold text-amber-900">{{ __('Some money that came in is missing from it.') }}</p>
                        <p class="mt-1 text-xs text-amber-800">{{ __('Not added yet, because nobody writes it down here:') }}</p>
                        <ul class="mt-1 space-y-0.5 text-xs font-semibold text-amber-900">
                            @foreach ($moved['missing_in'] as $key)
                                <li>• {{ $lineLabels[$key] }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
        </div>
    </div>

    {{-- The same money may have been typed in two books. Said, never silently "fixed". --}}
    @if (count($moved['warnings']) > 0)
        <div class="rounded-xl bg-amber-50 p-4 ring-1 ring-amber-200" data-money-warnings>
            <p class="text-sm font-bold text-amber-900">{{ __('Check these: the same money may be counted twice') }}</p>
            <ul class="mt-1.5 space-y-1 text-xs text-amber-800">
                @foreach ($moved['warnings'] as $warning)
                    <li data-warning="{{ $warning['key'] }}">•
                        @switch($warning['key'])
                            @case('driver_pay')
                                {{ __('Bills holds :bills under "Driver pay" this month, and drivers are also counted on their own line (:line). If the same payment was typed in both places, it is counted twice.', ['bills' => $inline($warning['bills']), 'line' => $inline($warning['line'])]) }}
                                @break
                            @case('salaries')
                                {{ __('Bills holds :bills under "Salaries" this month, and salaries are also counted on their own line (:line). If the same salary was typed in both places, it is counted twice.', ['bills' => $inline($warning['bills']), 'line' => $inline($warning['line'])]) }}
                                @break
                            @case('rent')
                                {{ __('Bills holds :bills under "Rent" this month, and monthly bills are also counted on their own line (:line). If the same rent was typed in both places, it is counted twice.', ['bills' => $inline($warning['bills']), 'line' => $inline($warning['line'])]) }}
                                @break
                            @case('maintenance')
                                {{ __('Car maintenance shows :line this month, and Bills holds :bills under "Maintenance" and "Spare parts". If the same garage bill was typed in both places, it is counted twice.', ['bills' => $inline($warning['bills']), 'line' => $inline($warning['line'])]) }}
                                @break
                            @case('salary_bill')
                                {{ __('Monthly bills hold :bills under "Salaries" this month, and Payroll shows :line. If the same salary is in both, it is counted twice.', ['bills' => $inline($warning['bills']), 'line' => $inline($warning['line'])]) }}
                                @break
                        @endswitch
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="grid items-start gap-3 lg:grid-cols-2">
        {{-- Not counted yet --}}
        <div class="{{ $card }}" data-not-counted>
            <div class="border-b border-chrome-200 px-4 py-3">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Not counted yet') }}</h2>
                <p class="mt-0.5 text-xs text-chrome-500">{{ __('None of this is in the figures above, unless someone typed it as a bill.') }}</p>
            </div>
            <ul class="space-y-1.5 px-4 py-3 text-sm text-chrome-700">
                <li>• {{ __('Refunds paid back to customers.') }}
                    @if ($moved['refunds'] !== null)
                        <span class="block ps-3 text-xs text-chrome-500" data-refunds>
                            @if ($moved['refunds']['count'] === 0)
                                {{ __('No refund was decided this month.') }}
                            @else
                                {{ __('Refunds decided this month: :amount (trips: :count). Whether the money was handed back is not recorded.', ['count' => $moved['refunds']['count'], 'amount' => $inline($moved['refunds']['amount'])]) }}
                            @endif
                        </span>
                    @endif
                </li>
                <li>• {{ __('Deposits taken from customers and given back.') }}</li>
                <li>• {{ __('VAT paid to the government.') }}</li>
                <li>• {{ __('Car instalments.') }}</li>
                <li>• {{ __('Insurance and registration.') }}</li>
                <li>• {{ __('Bank and card fees.') }}</li>
                <li>• {{ __('Traffic fines.') }}</li>
                <li>• {{ __('Money the owner takes out.') }}</li>

                @if ($moved['car_bills_have_no_page'])
                    <li data-no-car-bills>• {{ __('Day-to-day bills of the rental cars (fuel, washing): Rent A Car has no page for them.') }}</li>
                @endif

                @foreach ($missing as $key)
                    <li data-missing="{{ $key }}">• <span class="font-semibold">{{ $lineLabels[$key] }}</span>
                        <span class="block ps-3 text-xs text-chrome-500">{{ $why($key) }}</span>
                    </li>
                @endforeach

                @if ($moved['paid_no_receipt'] !== null && $moved['paid_no_receipt']['count'] > 0)
                    <li data-paid-no-receipt>• {{ __('Limousine bookings of this month marked paid with no money recorded: :count, short by :amount.', ['count' => $moved['paid_no_receipt']['count'], 'amount' => $inline($moved['paid_no_receipt']['shortfall'])]) }}</li>
                @endif

                @if ($moved['undated']['in_count'] > 0)
                    <li data-undated-in>• {{ __('Receipts with no date, so in no month: :count (:amount).', ['count' => $moved['undated']['in_count'], 'amount' => $inline($moved['undated']['in_amount'])]) }}</li>
                @endif
                @if ($moved['undated']['out_count'] > 0)
                    <li data-undated-out>• {{ __('Bills and garage jobs with no date, so in no month: :count (:amount).', ['count' => $moved['undated']['out_count'], 'amount' => $inline($moved['undated']['out_amount'])]) }}</li>
                @endif
            </ul>
        </div>

        {{-- Still owed today --}}
        <div class="{{ $card }}" data-owed-today>
            <div class="border-b border-chrome-200 px-4 py-3">
                <h2 class="text-sm font-semibold text-chrome-800">{{ __('Still owed today, do not spend') }}</h2>
                <p class="mt-0.5 text-xs text-chrome-500">{{ __('As of today, :date. It does not change with the month chosen above.', ['date' => $day($owed['as_of'])]) }}</p>
            </div>
            <ul class="divide-y divide-chrome-100">
                @foreach ($owed['rows'] as $row)
                    <li class="px-4 py-3" data-owed="{{ $row['key'] }}">
                        <div class="flex items-start justify-between gap-3">
                            <p class="text-sm font-medium text-chrome-800">{{ $owedLabels[$row['key']] }}</p>
                            @if ($row['amount'] !== null)
                                <span class="shrink-0 text-sm font-semibold tabular-nums text-chrome-900" dir="ltr">{{ $money($row['amount']) }}</span>
                            @elseif ($row['state'] === \App\Erp\Reports\MonthlyMoneyMoved::HIDDEN)
                                <span class="{{ $pill }}">{{ __('not shown') }}</span>
                            @elseif ($row['state'] === \App\Erp\Reports\MonthlyMoneyMoved::FAILED)
                                <span class="{{ $pill }}">{{ __('not worked out') }}</span>
                            @else
                                <span class="{{ $pill }}">{{ __('not counted yet') }}</span>
                            @endif
                        </div>

                        @if ($row['amount'] === null)
                            <p class="mt-1 text-xs text-chrome-500">
                                @if ($row['state'] === \App\Erp\Reports\MonthlyMoneyMoved::HIDDEN)
                                    {{ __('Only the people who can open the VAT return see this figure.') }}
                                @elseif ($row['state'] === \App\Erp\Reports\MonthlyMoneyMoved::FAILED)
                                    {{ __('This could not be worked out just now.') }}
                                @else
                                    {{ $owedEmpty[$row['key']] ?? '' }}
                                @endif
                            </p>
                        @elseif ($row['key'] === 'other_companies')
                            <p class="mt-1 text-xs text-chrome-500" data-owed-other-companies>
                                {{ __('For limousine trips in their cars: the same figure as the companies on the Money to pay page.') }}
                                @if ($moved['sections']['rental'])
                                    {{ __('Rent A Car cars rented in are not in it.') }}
                                @endif
                            </p>
                        @elseif ($row['key'] === 'car_installments')
                            <p class="mt-1 text-xs text-chrome-500" data-owed-car-installments>
                                {{ __('The same figure as "To pay this month" on the Car installments page. Late payments are in it.') }}
                            </p>
                        @elseif ($row['key'] === 'deposits')
                            <p class="mt-1 text-xs text-chrome-500">
                                {{ __('Orders holding a deposit: :count. Already due back: :due of them, :amount.', ['count' => $owed['deposits']['count'], 'amount' => $inline($owed['deposits']['due']), 'due' => $owed['deposits']['due_count']]) }}
                            </p>
                        @elseif (isset($owed['vat_periods'][$row['key']]))
                            @php $vatPeriod = $owed['vat_periods'][$row['key']]; @endphp
                            <p class="mt-1 text-xs text-chrome-500">
                                {{ __('For :from to :to. To be paid by :date.', ['from' => $day($vatPeriod['from']), 'to' => $day($vatPeriod['to']), 'date' => $day($vatPeriod['due_on'])]) }}
                                @if ($row['key'] === 'vat_before')
                                    {{ __('Whether it was paid is not recorded here.') }}
                                @endif
                            </p>
                        @endif
                    </li>
                @endforeach
            </ul>
            <div class="border-t border-chrome-200 px-4 py-3" data-owed-total>
                <div class="flex items-center justify-between gap-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-chrome-500">{{ __('Total owed today') }}</p>
                    @if ($owed['total'] === null)
                        <span class="{{ $pill }}">{{ __('not counted yet') }}</span>
                    @else
                        <p class="text-base font-bold tabular-nums text-chrome-900" dir="ltr">{{ $money($owed['total']) }}</p>
                    @endif
                </div>
                @php $notInTotal = array_filter($owed['rows'], fn ($row) => $row['amount'] === null); @endphp
                @if ($owed['total'] === null)
                    <p class="mt-1 text-xs text-chrome-500">{{ __('No line above has a figure yet.') }}</p>
                @elseif (count($notInTotal) > 0)
                    <p class="mt-1 text-xs font-medium text-amber-700">{{ __('It is more than this. Not in the total:') }}</p>
                    <ul class="mt-0.5 space-y-0.5 text-xs text-amber-700">
                        @foreach ($notInTotal as $row)
                            <li>• {{ $owedLabels[$row['key']] }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</section>
