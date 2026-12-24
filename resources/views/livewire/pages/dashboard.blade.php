<div class="mx-auto max-w-7xl p-4 sm:p-6">
    <div class="mb-6">
        <h1 class="text-xl font-bold text-chrome-900">{{ __('Dashboard') }}</h1>
        <p class="text-sm text-chrome-500">{{ __('Welcome back.') }}
            {{ __('Press') }}
            <kbd class="rounded border border-chrome-300 bg-chrome-100 px-1 text-xs">⌘K</kbd>
            {{ __('to jump anywhere.') }}</p>
    </div>

    {{-- Travel authorizations — on the dashboard itself, one press from
         anywhere, because the letter is needed in a hurry at the desk. Shown
         where Rent A Car is installed, to anyone who may open that page. --}}
    @if (\Illuminate\Support\Facades\Route::has('rental.travel_permit.index')
        && app(\App\Erp\Security\AccessControl::class)->allows(auth()->user(), 'rental.order', \App\Erp\Security\Permission::Read))
        <a href="{{ url('/app/rental/travel-permit') }}" wire:navigate data-dashboard-travel-permits
           class="group mb-6 flex items-center gap-4 rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5 transition hover:ring-primary-400">
            <span class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-primary-400 text-chrome-900">
                {{-- Heroicons solid document-check --}}
                <svg class="size-6" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M9 1.5H5.625c-1.036 0-1.875.84-1.875 1.875v17.25c0 1.035.84 1.875 1.875 1.875h12.75c1.035 0 1.875-.84 1.875-1.875V12.75A3.75 3.75 0 0 0 16.5 9h-1.875a1.875 1.875 0 0 1-1.875-1.875V5.25A3.75 3.75 0 0 0 9 1.5Zm6.61 10.936a.75.75 0 1 0-1.22-.872l-3.236 4.53L9.53 14.47a.75.75 0 0 0-1.06 1.06l2.25 2.25a.75.75 0 0 0 1.14-.094l3.75-5.25Z" clip-rule="evenodd"/><path d="M12.971 1.816A5.23 5.23 0 0 1 14.25 5.25v1.875c0 .207.168.375.375.375H16.5a5.23 5.23 0 0 1 3.434 1.279 9.768 9.768 0 0 0-6.963-6.963Z"/></svg>
            </span>
            <span class="min-w-0">
                <span class="block text-sm font-semibold text-chrome-900">{{ __('Travel authorizations') }}</span>
                <span class="block text-xs text-chrome-500">{{ __('Make the letter for taking a car to another Gulf country') }}</span>
            </span>
            <span class="ms-auto shrink-0 rounded-lg bg-primary-400 px-3 py-1.5 text-xs font-semibold text-chrome-900">{{ __('New authorization') }}</span>
        </a>
    @endif

    {{-- IT Department tasks — for everybody signed in. The team sends IT what
         it needs here, with a picture, instead of a private message. The red
         mark says what waits for THIS person: tasks to start (IT), or answers
         they have not opened. --}}
    @if ($itTasks !== null)
        @php
            $itNew = $itTasks['answered'] + $itTasks['news'];
            $itBadge = $itTasks['waiting'] > 0
                ? trans_choice('{1} :count waiting|[2,*] :count waiting', $itTasks['waiting'], ['count' => $itTasks['waiting']])
                : ($itNew > 0 ? trans_choice('{1} :count new answer|[2,*] :count new answers', $itNew, ['count' => $itNew]) : null);
        @endphp
        <div class="mb-6 flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5 transition hover:ring-primary-400" data-dashboard-it-tasks>
            <a href="{{ route('it_tasks.index') }}" wire:navigate class="flex min-w-0 flex-1 basis-64 items-center gap-4">
                <span class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-primary-400 text-chrome-900">
                    {{-- Heroicons solid computer-desktop --}}
                    <svg class="size-6" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M2 4.25A2.25 2.25 0 0 1 4.25 2h11.5A2.25 2.25 0 0 1 18 4.25v8.5A2.25 2.25 0 0 1 15.75 15h-3.105a3.501 3.501 0 0 0 1.1 1.677A.75.75 0 0 1 13.26 18H6.74a.75.75 0 0 1-.484-1.323A3.501 3.501 0 0 0 7.355 15H4.25A2.25 2.25 0 0 1 2 12.75v-8.5Zm1.5 0a.75.75 0 0 1 .75-.75h11.5a.75.75 0 0 1 .75.75v7.5a.75.75 0 0 1-.75.75H4.25a.75.75 0 0 1-.75-.75v-7.5Z" clip-rule="evenodd"/></svg>
                </span>
                <span class="min-w-0">
                    <span class="flex flex-wrap items-center gap-2 text-sm font-semibold text-chrome-900">
                        {{ __('IT Department tasks') }}
                        @if ($itBadge !== null)
                            <span class="rounded-full bg-red-500 px-2 py-0.5 text-[11px] font-semibold text-white" data-dashboard-it-badge>{{ $itBadge }}</span>
                        @endif
                    </span>
                    <span class="block text-xs text-chrome-500">{{ __('Need something from IT? Send it here with a picture, and read the answer here.') }}</span>
                </span>
            </a>
            <a href="{{ route('it_tasks.index', ['new' => 1]) }}" wire:navigate data-dashboard-it-new
               class="ms-auto shrink-0 rounded-lg bg-primary-400 px-3 py-1.5 text-xs font-semibold text-chrome-900 transition hover:bg-primary-500">{{ __('New task') }}</a>
        </div>
    @endif

    {{-- Apps — one big button per installed app the business type allows
         (Rent A Car, Limousine, Point of Sale, …). The fastest path from the
         dashboard into the app you actually use. --}}
    @if ($apps->isNotEmpty())
        <div class="mb-6 rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
            <h2 class="mb-4 text-sm font-semibold text-chrome-800">{{ __('Your apps') }}</h2>
            {{-- Two rows: the transport apps (Rent A Car | Limousine) pinned
                 2-up on top, the rest 3-up beneath. On a non-transport business
                 `featuredApps` is empty and everything flows in the lower grid. --}}
            @php
                $groups = [
                    ['apps' => $featuredApps, 'cols' => 'sm:grid-cols-2', 'mt' => ''],
                    ['apps' => $otherApps, 'cols' => 'sm:grid-cols-3', 'mt' => $featuredApps->isNotEmpty() ? 'mt-3' : ''],
                ];
            @endphp
            @foreach ($groups as $group)
                @continue ($group['apps']->isEmpty())
                <div class="grid grid-cols-1 gap-3 {{ $group['cols'] }} {{ $group['mt'] }}">
                    @foreach ($group['apps'] as $app)
                        @php
                            // Prefer a registry translation by module slug (POS → نقطة البيع),
                            // else the server-stored display_name — same rule as the app bar.
                            $moduleKey = 'module.' . $app->name;
                            $label = __($moduleKey);
                            if ($label === $moduleKey) { $label = $app->display_name; }
                        @endphp
                        <a href="{{ url('/app/' . $app->name) }}" wire:navigate
                            class="group flex items-center gap-3 rounded-xl border border-chrome-200 bg-white p-4 transition hover:border-primary-400 hover:bg-primary-50/40 hover:shadow-sm">
                            <span class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-primary-400 text-chrome-900">
                                <svg class="size-6" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                    {!! \App\Erp\Navigation\ModuleIcon::body($app->name) !!}
                                </svg>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-semibold text-chrome-800">{{ $label }}</span>
                                <span class="block text-xs text-chrome-400">{{ __('Open') }}</span>
                            </span>
                            <svg class="size-4 shrink-0 text-chrome-300 transition group-hover:text-primary-600 rtl:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>
                        </a>
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif

    {{-- KPI tiles — system internals, super-admin only. --}}
    @if ($isSuperAdmin)
        <div class="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-3">
            @foreach ([
                ['Installed apps', $appCount, 'bg-primary-400', 'text-chrome-900'],
                ['Installed modules', $moduleCount, 'bg-emerald-600', 'text-white'],
                ['Registered models', $modelCount, 'bg-sky-600', 'text-white'],
            ] as [$label, $value, $color, $textColor])
                <div class="flex items-center gap-4 rounded-xl bg-white p-4 shadow-sm ring-1 ring-chrome-900/5">
                    <span class="flex size-10 items-center justify-center rounded-lg {{ $color }} {{ $textColor }}">
                        <svg class="size-5" viewBox="0 0 20 20" fill="currentColor"><path d="M3 4h14v3H3V4Zm0 5h14v3H3V9Zm0 5h14v3H3v-3Z"/></svg>
                    </span>
                    <div>
                        <p class="text-2xl font-bold text-chrome-900">{{ $value }}</p>
                        <p class="text-xs uppercase tracking-wide text-chrome-400">{{ __($label) }}</p>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    {{-- ───────────── Daily report containers (admin-only) ───────────── --}}
    @if ($isAdmin && $dailySales !== null && $stockSummary !== null)
        <div class="mb-6 grid grid-cols-1 gap-4 lg:grid-cols-2">
            {{-- Daily sale --}}
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
                <div class="flex items-center justify-between">
                    <h2 class="flex items-center gap-2 text-sm font-semibold text-chrome-800">
                        <span class="flex size-7 items-center justify-center rounded-lg bg-primary-400 text-chrome-900">
                            <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M10 1a1 1 0 0 1 1 1v1.06a4 4 0 0 1 3 3.87 1 1 0 1 1-2 0 2 2 0 0 0-1-1.73V9.2l1.2.4A4 4 0 0 1 11 17.94V19a1 1 0 1 1-2 0v-1.06a4 4 0 0 1-3-3.87 1 1 0 1 1 2 0 2 2 0 0 0 1 1.73v-3.13l-1.2-.4A4 4 0 0 1 9 2.06V2a1 1 0 0 1 1-1Z"/></svg>
                        </span>
                        {{ __('Daily sale') }}
                    </h2>
                    <span class="o-chip bg-chrome-100 text-chrome-500">{{ $reportPeriod }}</span>
                </div>
                <div class="mt-4 grid grid-cols-3 gap-3">
                    <div>
                        <p class="text-xs uppercase tracking-wide text-chrome-400">{{ __('Revenue') }}</p>
                        <p class="mt-0.5 text-xl font-bold text-chrome-900">{{ \App\Erp\Money\Currencies::format((float) $dailySales['revenue']) }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wide text-chrome-400">{{ __('Orders') }}</p>
                        <p class="mt-0.5 text-xl font-bold text-chrome-900">{{ $dailySales['orders'] }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wide text-chrome-400">{{ __('Avg. order') }}</p>
                        <p class="mt-0.5 text-xl font-bold text-chrome-900">{{ \App\Erp\Money\Currencies::format((float) $dailySales['aov']) }}</p>
                    </div>
                </div>
                <p class="mt-3 text-xs text-chrome-400">
                    {{ __('Tax') }} {{ \App\Erp\Money\Currencies::format((float) $dailySales['tax_total']) }}
                    · {{ __('Discounts') }} {{ \App\Erp\Money\Currencies::format((float) $dailySales['discount_total']) }}
                </p>
            </div>

            {{-- Daily stock report --}}
            <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-chrome-800">
                    <span class="flex size-7 items-center justify-center rounded-lg bg-emerald-600 text-white">
                        <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M3 4a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4Zm0 6a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v6a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-6Zm3 2a1 1 0 1 0 0 2h4a1 1 0 1 0 0-2H6Z"/></svg>
                    </span>
                    {{ __('Daily stock report') }}
                </h2>
                <div class="mt-4 grid grid-cols-3 gap-3">
                    <div>
                        <p class="text-xs uppercase tracking-wide text-chrome-400">{{ __('Products') }}</p>
                        <p class="mt-0.5 text-xl font-bold text-chrome-900">{{ $stockSummary['total'] }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wide text-chrome-400">{{ __('Low') }}</p>
                        <p class="mt-0.5 text-xl font-bold {{ $stockSummary['low_count'] > 0 ? 'text-amber-600' : 'text-chrome-900' }}">{{ $stockSummary['low_count'] }}</p>
                    </div>
                    <div>
                        <p class="text-xs uppercase tracking-wide text-chrome-400">{{ __('Out of stock') }}</p>
                        <p class="mt-0.5 text-xl font-bold {{ $stockSummary['out_count'] > 0 ? 'text-red-600' : 'text-chrome-900' }}">{{ $stockSummary['out_count'] }}</p>
                    </div>
                </div>
                @if ($inventoryValue !== null)
                    <div class="mt-4 flex items-center justify-between border-t border-chrome-100 pt-3">
                        <div>
                            <p class="text-xs uppercase tracking-wide text-chrome-400">{{ __('Inventory value') }}</p>
                            <p class="mt-0.5 text-xl font-bold text-primary-700">{{ \App\Erp\Money\Currencies::format((float) $inventoryValue) }}</p>
                        </div>
                        <a href="{{ url('/app/pos/stock-report') }}" wire:navigate class="o-btn-primary shrink-0">
                            {{ __('Open Stock Report') }} →
                        </a>
                    </div>
                @endif
                <p class="mt-3 text-xs text-chrome-400">{{ __('On-hand × cost. Full breakdown in the Stock Report.') }}</p>
            </div>
        </div>
    @endif

    {{-- Owner's reports & team — quick-access tiles. Someone given the reports
         by name (not an admin) sees only the report tiles. The two money
         pages (Money to pay, Petty Cash) come first, each for whoever may
         open it, so the block also shows to someone who has only those. --}}
    @if ($isAdmin || $seesReports || $moneyPages !== [])
        @php
            $ownerTiles = [
                ['url' => '/fares', 'label' => __('Website fares'), 'sub' => __('Prices the website shows'),
                 'icon' => 'M5.5 3A2.5 2.5 0 0 0 3 5.5v2.879a2.5 2.5 0 0 0 .732 1.767l6.5 6.5a2.5 2.5 0 0 0 3.536 0l2.878-2.878a2.5 2.5 0 0 0 0-3.536l-6.5-6.5A2.5 2.5 0 0 0 8.38 3H5.5ZM6 7a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z'],
                // Rent Car Fares sits beside Website fares (owner, 2026-12-06), only where Rent A Car runs.
                ...(\Illuminate\Support\Facades\Route::has('rental.fare_car.index')
                    ? [['url' => '/app/rental/fare_car', 'label' => __('Rent Car Fares'), 'sub' => __('Cars and prices the website rents out'),
                        'icon' => 'M6.5 3c-1.051 0-2.093.04-3.125.117A1.49 1.49 0 0 0 2 4.607V10.5h9V4.606c0-.771-.59-1.43-1.375-1.489A41.568 41.568 0 0 0 6.5 3ZM2 12v2.5A1.5 1.5 0 0 0 3.5 16h.041a3 3 0 0 1 5.918 0h.791a.75.75 0 0 0 .75-.75V12H2ZM6.5 18a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3ZM13.25 5a.75.75 0 0 0-.75.75v8.514a3.001 3.001 0 0 1 4.893 1.44c.37-.275.607-.719.607-1.204v-2.5a.75.75 0 0 0-.13-.42l-2.13-3.124A3 3 0 0 0 13.37 5h-.12ZM14.5 18a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z']]
                    : []),
                ['url' => '/corporate-rates', 'label' => __('Corporate rates'), 'sub' => __('Prices agreed with companies'),
                 'icon' => 'M4 16.5v-13h-.25a.75.75 0 0 1 0-1.5h12.5a.75.75 0 0 1 0 1.5H16v13h.25a.75.75 0 0 1 0 1.5h-3.5a.75.75 0 0 1-.75-.75v-2.5a.75.75 0 0 0-.75-.75h-2.5a.75.75 0 0 0-.75.75v2.5a.75.75 0 0 1-.75.75h-3.5a.75.75 0 0 1 0-1.5H4Zm3-11a.5.5 0 0 1 .5-.5h1a.5.5 0 0 1 .5.5v1a.5.5 0 0 1-.5.5h-1a.5.5 0 0 1-.5-.5v-1ZM7.5 9a.5.5 0 0 0-.5.5v1a.5.5 0 0 0 .5.5h1a.5.5 0 0 0 .5-.5v-1a.5.5 0 0 0-.5-.5h-1ZM11 5.5a.5.5 0 0 1 .5-.5h1a.5.5 0 0 1 .5.5v1a.5.5 0 0 1-.5.5h-1a.5.5 0 0 1-.5-.5v-1Zm.5 3.5a.5.5 0 0 0-.5.5v1a.5.5 0 0 0 .5.5h1a.5.5 0 0 0 .5-.5v-1a.5.5 0 0 0-.5-.5h-1Z'],
                ['url' => '/logins', 'label' => __('Saved logins'), 'sub' => __('Logins this business runs on'),
                 'icon' => 'M10 1a4.5 4.5 0 0 0-4.5 4.5V9H5a2 2 0 0 0-2 2v5a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-5a2 2 0 0 0-2-2h-.5V5.5A4.5 4.5 0 0 0 10 1Zm3 8V5.5a3 3 0 1 0-6 0V9h6Z'],
                ['url' => '/calendar', 'label' => __('Ad calendar'), 'sub' => __('When to advertise'),
                 'icon' => 'M5.75 2a.75.75 0 0 1 .75.75V4h7V2.75a.75.75 0 0 1 1.5 0V4h.25A2.75 2.75 0 0 1 18 6.75v8.5A2.75 2.75 0 0 1 15.25 18H4.75A2.75 2.75 0 0 1 2 15.25v-8.5A2.75 2.75 0 0 1 4.75 4H5V2.75A.75.75 0 0 1 5.75 2ZM3.5 8.5v6.75c0 .69.56 1.25 1.25 1.25h10.5c.69 0 1.25-.56 1.25-1.25V8.5h-13Z'],
                ['url' => '/reports/daily-summary', 'label' => __('Daily Summary'), 'sub' => __('Cash in vs out'),
                 'icon' => 'M13.2 2.24a.75.75 0 0 0 .04 1.06l2.1 1.95H6.75a.75.75 0 0 0 0 1.5h8.59l-2.1 1.95a.75.75 0 1 0 1.02 1.1l3.5-3.25a.75.75 0 0 0 0-1.1l-3.5-3.25a.75.75 0 0 0-1.06.04Zm-6.4 8a.75.75 0 0 0-1.06-.04l-3.5 3.25a.75.75 0 0 0 0 1.1l3.5 3.25a.75.75 0 1 0 1.02-1.1l-2.1-1.95h8.59a.75.75 0 0 0 0-1.5H4.66l2.1-1.95a.75.75 0 0 0 .04-1.06Z'],
                ['url' => '/reports/profit', 'label' => __('Profit & Expenses'), 'sub' => __('Real monthly profit'),
                 'icon' => 'M15.5 2A1.5 1.5 0 0 0 14 3.5v13a1.5 1.5 0 0 0 1.5 1.5h.5a1.5 1.5 0 0 0 1.5-1.5v-13A1.5 1.5 0 0 0 16 2h-.5ZM9.5 6A1.5 1.5 0 0 0 8 7.5v9A1.5 1.5 0 0 0 9.5 18h.5a1.5 1.5 0 0 0 1.5-1.5v-9A1.5 1.5 0 0 0 10 6h-.5ZM3.5 10A1.5 1.5 0 0 0 2 11.5v5A1.5 1.5 0 0 0 3.5 18h.5a1.5 1.5 0 0 0 1.5-1.5v-5A1.5 1.5 0 0 0 4 10h-.5Z'],
                // The quarterly VAT return: owner, accountants, or given by name — not every admin.
                ...(auth()->user()?->seesReportPage('vat_return')
                    ? [['url' => '/reports/vat-return', 'label' => __('VAT return'), 'sub' => __('Quarterly, for NBR'),
                        'icon' => 'M4.5 2A1.5 1.5 0 0 0 3 3.5v13A1.5 1.5 0 0 0 4.5 18h11a1.5 1.5 0 0 0 1.5-1.5V7.621a1.5 1.5 0 0 0-.44-1.06l-4.12-4.122A1.5 1.5 0 0 0 11.378 2H4.5Zm2.25 8.5a.75.75 0 0 0 0 1.5h6.5a.75.75 0 0 0 0-1.5h-6.5Zm0 3a.75.75 0 0 0 0 1.5h6.5a.75.75 0 0 0 0-1.5h-6.5Z']]
                    : []),
                // One schedule for both desks; owner only, and only where there are cars.
                ...(auth()->user()?->seesCarIncome() && \Illuminate\Support\Facades\Schema::hasTable('rental_vehicles')
                    ? [['url' => '/reports/car-income', 'label' => __('Car income'), 'sub' => __('Rent + limousine, per car'),
                        'icon' => 'M6.5 3c-1.051 0-2.093.04-3.125.117A1.49 1.49 0 0 0 2 4.607V10.5h9V4.606c0-.771-.59-1.43-1.375-1.489A41.568 41.568 0 0 0 6.5 3ZM2 12v2.5A1.5 1.5 0 0 0 3.5 16h.041a3 3 0 0 1 5.918 0h.791a.75.75 0 0 0 .75-.75V12H2ZM6.5 18a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3ZM13.25 5a.75.75 0 0 0-.75.75v8.514a3.001 3.001 0 0 1 4.893 1.44c.37-.275.607-.719.607-1.204v-2.5a.75.75 0 0 0-.13-.42l-2.13-3.124A3 3 0 0 0 13.37 5h-.12ZM14.5 18a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z']]
                    : []),
                // Where Limousine runs, Outside drivers takes the Employees spot
                // (the owner's call, 2026-10-21); Employees is still one click
                // away from Payroll. Elsewhere Employees stays.
                \Illuminate\Support\Facades\Route::has('limousine.outside_drivers')
                    ? ['url' => '/app/limousine/outside-drivers', 'label' => __('Outside drivers'), 'sub' => __('Commission per trip'),
                       'icon' => 'M6.5 3c-1.051 0-2.093.04-3.125.117A1.49 1.49 0 0 0 2 4.607V10.5h9V4.606c0-.771-.59-1.43-1.375-1.489A41.568 41.568 0 0 0 6.5 3ZM2 12v2.5A1.5 1.5 0 0 0 3.5 16h.041a3 3 0 0 1 5.918 0h.791a.75.75 0 0 0 .75-.75V12H2ZM6.5 18a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3ZM13.25 5a.75.75 0 0 0-.75.75v8.514a3.001 3.001 0 0 1 4.893 1.44c.37-.275.607-.719.607-1.204v-2.5a.75.75 0 0 0-.13-.42l-2.13-3.124A3 3 0 0 0 13.37 5h-.12ZM14.5 18a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z']
                    : ['url' => '/hr/employees', 'label' => __('Employees'), 'sub' => __('Staff & contracts'),
                       'icon' => 'M7 8a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm5.5 1a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5ZM1.6 16.5a5.4 5.4 0 0 1 10.8 0 .5.5 0 0 1-.5.5H2.1a.5.5 0 0 1-.5-.5Zm11.9.5a6.9 6.9 0 0 0-1.2-3.9 4 4 0 0 1 5.1 3.4.5.5 0 0 1-.5.5h-3.4Z'],
                ['url' => '/hr/payroll', 'label' => __('Payroll'), 'sub' => __('Salaries & overtime'),
                 'icon' => 'M1 5.5A1.5 1.5 0 0 1 2.5 4h15A1.5 1.5 0 0 1 19 5.5v9a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 1 14.5v-9ZM10 13a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM4.5 8a1 1 0 1 1-2 0 1 1 0 0 1 2 0Zm13 4a1 1 0 1 1-2 0 1 1 0 0 1 2 0Z'],
            ];
            if (! $isAdmin) {
                // A non-admin sees the tiles they may open: the owner-report set
                // (reports_access) and/or the pages given to them one by one.
                $viewer = auth()->user();
                $pageOf = ['/fares' => 'fares', '/app/rental/fare_car' => 'rent_fares', '/corporate-rates' => 'corporate', '/reports/daily-summary' => 'daily', '/reports/profit' => 'profit', '/reports/car-income' => 'car_income', '/reports/vat-return' => 'vat_return'];
                $ownerReports = $viewer?->seesOwnerReports() ?? false;
                $ownerTiles = array_values(array_filter($ownerTiles, static fn (array $t): bool => isset($pageOf[$t['url']])
                    ? (bool) $viewer?->seesReportPage($pageOf[$t['url']])
                    : ($ownerReports && in_array($t['url'], ['/app/limousine/outside-drivers', '/hr/payroll'], true))));
            }
            // Money going out, first in the row (the owner's request, 2026-12-20).
            // Added after the filter above: who sees each one is decided by the
            // page's own rule (Dashboard::moneyPages()), not by the report pages.
            $moneyTiles = [];
            if (in_array('money_to_pay', $moneyPages, true)) {
                $moneyTiles[] = ['url' => '/app/limousine/money_to_pay', 'label' => __('Money to pay'), 'sub' => __('Who we have to pay'),
                    'icon' => 'M2.273 5.625A4.483 4.483 0 0 1 5.25 4.5h9.5c1.141 0 2.183.425 2.977 1.125A3 3 0 0 0 14.75 3h-9.5a3 3 0 0 0-2.977 2.625ZM2.273 8.625A4.483 4.483 0 0 1 5.25 7.5h9.5c1.141 0 2.183.425 2.977 1.125A3 3 0 0 0 14.75 6h-9.5a3 3 0 0 0-2.977 2.625ZM5.25 9a3 3 0 0 0-3 3v3a3 3 0 0 0 3 3h9.5a3 3 0 0 0 3-3v-3a3 3 0 0 0-3-3H13a1 1 0 0 0-1 1 2 2 0 1 1-4 0 1 1 0 0 0-1-1H5.25Z'];
            }
            if (in_array('petty_cash', $moneyPages, true)) {
                $moneyTiles[] = ['url' => '/app/limousine/petty_cash', 'label' => __('Petty Cash'), 'sub' => __('Cash with drivers'),
                    'icon' => 'M1 4a1 1 0 0 1 1-1h16a1 1 0 0 1 1 1v8a1 1 0 0 1-1 1H2a1 1 0 0 1-1-1V4Zm12 4a3 3 0 1 1-6 0 3 3 0 0 1 6 0ZM4 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2Zm13-1a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM1.75 14.5a.75.75 0 0 0 0 1.5c4.417 0 8.693.603 12.749 1.73 1.111.309 2.251-.512 2.251-1.696v-.784a.75.75 0 0 0-1.5 0v.784a.272.272 0 0 1-.35.25A49.043 49.043 0 0 0 1.75 14.5Z'];
            }
            if (in_array('car_installments', $moneyPages, true)) {
                $moneyTiles[] = ['url' => '/app/rental/car_installments', 'label' => __('Car installments'), 'sub' => __('Balance on our cars'),
                    'icon' => 'M6.5 3c-1.051 0-2.093.04-3.125.117A1.49 1.49 0 0 0 2 4.607V10.5h9V4.606c0-.771-.59-1.43-1.375-1.489A41.568 41.568 0 0 0 6.5 3ZM2 12v2.5A1.5 1.5 0 0 0 3.5 16h.041a3 3 0 0 1 5.918 0h.791a.75.75 0 0 0 .75-.75V12H2ZM6.5 18a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3ZM13.25 5a.75.75 0 0 0-.75.75v8.514a3.001 3.001 0 0 1 4.893 1.44c.37-.275.607-.719.607-1.204v-2.5a.75.75 0 0 0-.13-.42l-2.13-3.124A3 3 0 0 0 13.37 5h-.12ZM14.5 18a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z'];
            }
            $ownerTiles = [...$moneyTiles, ...$ownerTiles];
        @endphp
        <div class="mb-6 rounded-xl bg-white p-5 shadow-sm ring-1 ring-chrome-900/5" data-owner-tiles>
            <h2 class="mb-4 flex items-center gap-2 text-sm font-semibold text-chrome-800">
                <span class="flex size-7 items-center justify-center rounded-lg bg-primary-400 text-chrome-900">
                    <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path d="M4.25 2A2.25 2.25 0 0 0 2 4.25v2.5A2.25 2.25 0 0 0 4.25 9h2.5A2.25 2.25 0 0 0 9 6.75v-2.5A2.25 2.25 0 0 0 6.75 2h-2.5Zm0 9A2.25 2.25 0 0 0 2 13.25v2.5A2.25 2.25 0 0 0 4.25 18h2.5A2.25 2.25 0 0 0 9 15.75v-2.5A2.25 2.25 0 0 0 6.75 11h-2.5Zm9-9A2.25 2.25 0 0 0 11 4.25v2.5A2.25 2.25 0 0 0 13.25 9h2.5A2.25 2.25 0 0 0 18 6.75v-2.5A2.25 2.25 0 0 0 15.75 2h-2.5Zm0 9A2.25 2.25 0 0 0 11 13.25v2.5A2.25 2.25 0 0 0 13.25 18h2.5A2.25 2.25 0 0 0 18 15.75v-2.5A2.25 2.25 0 0 0 15.75 11h-2.5Z"/></svg>
                </span>
                {{ __('Reports & Team') }}
            </h2>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($ownerTiles as $t)
                    <a href="{{ url($t['url']) }}" wire:navigate data-tile="{{ $t['url'] }}"
                        class="group flex items-center gap-3 rounded-xl border border-chrome-200 bg-white p-4 transition hover:border-primary-400 hover:bg-primary-50/40 hover:shadow-sm">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary-400 text-chrome-900">
                            <svg class="size-5" viewBox="0 0 20 20" fill="currentColor"><path d="{{ $t['icon'] }}"/></svg>
                        </span>
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold text-chrome-800">{{ $t['label'] }}</span>
                            <span class="block truncate text-xs text-chrome-400">{{ $t['sub'] }}</span>
                        </span>
                        <svg class="ms-auto size-4 shrink-0 text-chrome-300 transition group-hover:text-primary-600 rtl:rotate-180" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>
                    </a>
                @endforeach
            </div>
        </div>
    @endif

    <div>
        <section>
            @if (auth()->user()?->isAdmin())
                {{-- Admin-only: manage per-phone customer discounts. An admin
                     assigns an open discount % to a phone number; when the
                     cashier adds that customer at the register, it applies to
                     the order total automatically. --}}
                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-chrome-900/5">
                    <div class="flex items-start gap-4">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-emerald-600 text-white">
                            <svg class="size-5" viewBox="0 0 20 20" fill="currentColor"><path d="M17.78 2.22a.75.75 0 0 1 0 1.06l-14.5 14.5a.75.75 0 1 1-1.06-1.06l14.5-14.5a.75.75 0 0 1 1.06 0ZM5.5 7a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3Zm9 9a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3Z"/></svg>
                        </span>
                        <div class="min-w-0">
                            <h2 class="text-sm font-semibold text-chrome-800">{{ __('Customer Discounts') }}</h2>
                            <p class="mt-1 text-sm text-chrome-500">
                                {{ __('Assign an open discount % to a phone number. When the cashier adds that customer at the register, it comes off the order total.') }}
                            </p>
                            <a href="{{ url('/app/pos/customer_discount') }}" wire:navigate class="o-btn-primary mt-4">
                                {{ __('Manage customer discounts') }} →
                            </a>
                        </div>
                    </div>
                </div>
            @endif
        </section>
    </div>
</div>
