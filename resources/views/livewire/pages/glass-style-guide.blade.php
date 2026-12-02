<div class="space-y-6">
    <div>
        <h1 class="g-h1 text-xl font-bold text-chrome-900">{{ __('Glass components') }}</h1>
        <p class="g-label text-sm text-chrome-500">{{ __('Every colour and building block of the Glass look, in one place.') }}</p>
    </div>

    @unless ($glass)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            {{ __('You are on Classic. Switch to Glass from your Profile to see these components styled.') }}
        </div>
    @endunless

    {{-- Colours --}}
    <section class="g-card space-y-3">
        <h2 class="g-h2">{{ __('Colours') }}</h2>
        <div class="grid grid-cols-3 gap-3 sm:grid-cols-6">
            @foreach (['--glass-shell' => 'Shell', '--glass-card' => 'Card', '--glass-strong' => 'Strong', '--hero-card' => 'Hero', '--border-glass-hi' => 'Border', '--btn-primary-bg' => 'Primary', '--text-1' => 'Text 1', '--text-2' => 'Text 2', '--text-3' => 'Text 3', '--ok' => 'OK', '--warn' => 'Warning', '--bad' => 'Problem'] as $token => $name)
                <div>
                    <div class="g-swatch" style="background: var({{ $token }})"></div>
                    <p class="g-label mt-1">{{ $name }} <span dir="ltr">{{ $token }}</span></p>
                </div>
            @endforeach
        </div>
    </section>

    {{-- KPI row: one hero, the rest plain --}}
    <section class="space-y-3">
        <h2 class="g-h2">{{ __('Figures') }}</h2>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="g-card-hero g-kpi-card">
                <div class="flex items-start justify-between"><p class="g-label">{{ __('Revenue') }}</p><span class="g-icon-circle"><svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M3 4a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4Zm3 9h2V8H6v5Zm3 0h2V6H9v7Zm3 0h2v-3h-2v3Z"/></svg></span></div>
                <p class="g-kpi mt-2" dir="ltr">BD 1,284.50</p>
                <p class="g-caption mt-1">{{ __('Across 42 bookings this month') }}</p>
            </div>
            <div class="g-card g-kpi-card">
                <div class="flex items-start justify-between"><p class="g-label">{{ __('Bookings') }}</p><span class="g-icon-circle"><svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M3 4a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4Zm3 9h2V8H6v5Zm3 0h2V6H9v7Zm3 0h2v-3h-2v3Z"/></svg></span></div>
                <p class="g-kpi mt-2">42</p>
                <p class="g-caption mt-1">{{ __('3 need a car and driver') }}</p>
            </div>
            <div class="g-card g-kpi-card">
                <div class="flex items-start justify-between"><p class="g-label">{{ __('Average') }}</p><span class="g-icon-circle"><svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M3 4a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4Zm3 9h2V8H6v5Zm3 0h2V6H9v7Zm3 0h2v-3h-2v3Z"/></svg></span></div>
                <p class="g-kpi mt-2" dir="ltr">BD 30.58</p>
                <p class="g-caption mt-1">{{ __('Per booking') }}</p>
            </div>
            <div class="g-card g-kpi-card">
                <div class="flex items-start justify-between"><p class="g-label">{{ __('Unpaid') }}</p><span class="g-icon-circle"><svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M3 4a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4Zm3 9h2V8H6v5Zm3 0h2V6H9v7Zm3 0h2v-3h-2v3Z"/></svg></span></div>
                <p class="g-kpi mt-2">—</p>
                <p class="g-caption mt-1">{{ __('No figure for this yet') }}</p>
            </div>
        </div>
    </section>

    {{-- Buttons & controls --}}
    <section class="g-card space-y-4">
        <h2 class="g-h2">{{ __('Buttons and fields') }}</h2>
        <div class="flex flex-wrap items-center gap-3">
            <button type="button" class="g-btn g-btn-primary">{{ __('Save') }}</button>
            <button type="button" class="g-btn">{{ __('Cancel') }}</button>
            <button type="button" class="g-btn" disabled>{{ __('Disabled') }}</button>
            <button type="button" class="g-btn g-btn-danger">{{ __('Delete') }}</button>
            <button type="button" class="o-btn-primary">{{ __('Primary (existing)') }}</button>
            <button type="button" class="o-btn-ghost">{{ __('Ghost (existing)') }}</button>
            <div class="g-seg" role="tablist">
                @foreach (['day' => [__('All'), 12], 'week' => [__('Pending'), 3], 'month' => [__('Confirmed'), 7]] as $key => [$label, $count])
                    <button type="button" role="tab" wire:click="$set('segment', '{{ $key }}')" @class(['is-active' => $segment === $key]) aria-selected="{{ $segment === $key ? 'true' : 'false' }}">{{ $label }} <span class="g-count">{{ $count }}</span></button>
                @endforeach
            </div>
        </div>
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="block"><span class="g-label">{{ __('Customer name') }}</span><input type="text" class="g-input mt-1" placeholder="{{ __('Type a name') }}"></label>
            <label class="block"><span class="g-label">{{ __('Email') }}</span><input type="email" class="g-input is-error mt-1" value="not-an-email"><span class="g-error mt-1 block">{{ __('Please enter a valid email address.') }}</span></label>
            <label class="block"><span class="g-label">{{ __('Status') }}</span>
                <select class="g-input mt-1"><option>{{ __('Confirmed') }}</option><option>{{ __('Pending') }}</option></select>
            </label>
        </div>
        <div class="flex flex-wrap gap-2">
            <span class="g-badge">{{ __('Draft') }}</span>
            <span class="g-badge g-badge-ok">{{ __('Paid') }}</span>
            <span class="g-badge g-badge-warn">{{ __('Pending') }}</span>
            <span class="g-badge g-badge-bad">{{ __('Cancelled') }}</span>
        </div>
    </section>

    {{-- Table --}}
    <section class="g-card space-y-3">
        <h2 class="g-h2">{{ __('Table') }}</h2>
        <div class="overflow-x-auto">
            <table class="g-table">
                <thead><tr><th>{{ __('Reference') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Status') }}</th><th class="num">{{ __('Total') }}</th></tr></thead>
                <tbody>
                    <tr><td dir="ltr" class="text-start">BK/00121</td><td>{{ __('Demo customer') }}</td><td><span class="g-badge g-badge-ok">{{ __('Paid') }}</span></td><td class="num" dir="ltr">BD 45.00</td></tr>
                    <tr><td dir="ltr" class="text-start">BK/00122</td><td>—</td><td><span class="g-badge g-badge-warn">{{ __('Pending') }}</span></td><td class="num" dir="ltr">BD 18.50</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    {{-- Board column, tiles, empty state --}}
    <section class="grid gap-4 lg:grid-cols-3">
        <div class="grid grid-cols-2 gap-3">
            <div class="g-col">
                <p class="g-h2">{{ __('Pending') }} <span class="g-badge">2</span></p>
                <div class="g-card">{{ __('Airport pickup') }}</div>
                <div class="g-card">{{ __('Hourly booking') }}</div>
            </div>
            <div class="g-col is-ok">
                <p class="g-h2">{{ __('Confirmed') }} <span class="g-badge">0</span></p>
                <div class="g-drop">{{ __('Drop a booking here') }}</div>
            </div>
        </div>
        <div class="g-tile g-tile-violet">
            <span class="g-chip" dir="ltr">↑ 12% · 12 mo</span>
            <div>
                <span class="g-chip">{{ __('Fleet') }}</span>
                <p class="mt-2 text-lg font-semibold">{{ __('SUV') }}</p>
                <p class="text-sm text-white/80">{{ __('Vehicle class tile, for landing pages only.') }}</p>
            </div>
            <span class="g-arrow" aria-hidden="true">→</span>
        </div>
        <div class="g-card">
            <div class="g-empty">
                <span class="g-icon-circle"><svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M5.75 2a.75.75 0 0 1 .75.75V4h7V2.75a.75.75 0 0 1 1.5 0V4h.25A2.75 2.75 0 0 1 18 6.75v8.5A2.75 2.75 0 0 1 15.25 18H4.75A2.75 2.75 0 0 1 2 15.25v-8.5A2.75 2.75 0 0 1 4.75 4H5V2.75A.75.75 0 0 1 5.75 2Z"/></svg></span>
                <p class="g-h2">{{ __('Nothing here yet') }}</p>
                <p>{{ __('New records will show up here.') }}</p>
                <button type="button" class="g-btn g-btn-primary">+ {{ __('New booking') }}</button>
            </div>
            <div class="mt-3 space-y-2" aria-hidden="true">
                <div class="g-skeleton h-4 w-2/3"></div>
                <div class="g-skeleton h-4 w-1/2"></div>
            </div>
        </div>
    </section>

    {{-- Pop-ups --}}
    <section class="grid gap-4 lg:grid-cols-2">
        <div class="g-modal">
            <h2 class="g-h2">{{ __('Dialog') }}</h2>
            <p class="mt-1 text-sm">{{ __('Dialogs and menus are the only parts besides the frame that blur what is behind them.') }}</p>
            <div class="mt-4 flex justify-end gap-2"><button type="button" class="g-btn">{{ __('Cancel') }}</button><button type="button" class="g-btn g-btn-primary">{{ __('Confirm') }}</button></div>
        </div>
        <div class="flex items-start"><div class="g-toast">{{ __('Saved') }}</div></div>
    </section>
</div>
