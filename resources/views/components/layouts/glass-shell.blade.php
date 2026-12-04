{{-- Glass interface shell (a person's own choice; Classic is the other branch of
     the main layout). Navigation comes from GlassNav — the same apps, menus and
     permissions as the classic app bar. Only this shell (panel, rail, top bar)
     and pop-ups/menus use backdrop-filter; everything inside is a plain fill. --}}
@php
    $nav = \App\Erp\Navigation\GlassNav::build($activeModule);
    $me = auth()->user();
    $initials = collect(preg_split('/\s+/', trim((string) ($me?->name ?? '?'))))->filter()->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode('');
    $role = $me?->isSuperAdmin() ? __('Owner') : ($me?->isAdmin() ? __('Administrator') : __('Staff'));
    // Up to 5 tabs in the bar (the active one always among them); the rest go under "More".
    // Between 768 and 1439px only the first 4 show; the others join "More" too (CSS).
    $tabs = $nav['tabs'];
    $activeIndex = collect($tabs)->search(fn (array $t): bool => $t['active']);
    if (is_int($activeIndex) && $activeIndex >= 5) {
        $active = $tabs[$activeIndex];
        array_splice($tabs, $activeIndex, 1);
        array_splice($tabs, 4, 0, [$active]);
    }
    $shown = array_slice($tabs, 0, 5);
    $more = array_slice($tabs, 5);
    $placeholder = $nav['moduleLabel'] !== null ? __('Search :app…', ['app' => $nav['moduleLabel']]) : __('Search…');
@endphp

<div class="g-bg" aria-hidden="true"></div>

{{-- Left icon rail: the apps. --}}
<nav class="g-rail" aria-label="{{ __('Apps') }}" data-glass-rail>
    <a href="{{ url('/') }}" wire:navigate class="g-rail-item @if (request()->path() === '/') is-active @endif" data-tip="{{ __('Dashboard') }}" aria-label="{{ __('Dashboard') }}">
        <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10.707 2.293a1 1 0 0 0-1.414 0l-7 7a1 1 0 0 0 1.414 1.414L4 10.414V17a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-3h2v3a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-6.586l.293.293a1 1 0 0 0 1.414-1.414l-7-7Z"/></svg>
    </a>
    <span class="g-rail-divider" aria-hidden="true"></span>
    @foreach ($nav['apps'] as $app)
        <a href="{{ $app['url'] }}" wire:navigate class="g-rail-item @if ($app['active']) is-active @endif" data-tip="{{ $app['label'] }}" aria-label="{{ $app['label'] }}" @if ($app['active']) aria-current="page" @endif>
            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">{!! $app['icon'] !!}</svg>
        </a>
    @endforeach
</nav>

{{-- The floating glass panel. --}}
<div class="g-shell" data-glass-shell>
    <header class="g-topbar">
        {{-- Back button — same rule as Classic: the installed desktop app's
             window has no browser back button. Real history when there is
             any, else the parent page. Hidden on the dashboard. --}}
        @php
            $backSegments = request()->segments();
            $backParent = array_slice($backSegments, 0, -1);
            $backUrl = ($backParent === [] || $backParent === ['app']) ? url('/') : url('/' . implode('/', $backParent));
        @endphp
        @if ($backSegments !== [])
            <button type="button" class="g-circle" data-back-button
                x-data
                x-on:click="(window.navigation && 'canGoBack' in window.navigation ? window.navigation.canGoBack : window.history.length > 1) ? window.history.back() : window.location.replace(@js($backUrl))"
                title="{{ __('Back') }} (Alt+←)" aria-label="{{ __('Back') }}">
                <svg class="rtl:rotate-180" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" /></svg>
            </button>
        @endif

        <button type="button" class="g-search" x-on:click="$dispatch('open-command-palette')" aria-label="{{ __('Search') }}">
            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 3.5 9.74l3.38 3.38a1 1 0 0 0 1.42-1.42l-3.38-3.38A5.5 5.5 0 0 0 9 3.5ZM5 9a4 4 0 1 1 8 0 4 4 0 0 1-8 0Z" clip-rule="evenodd"/></svg>
            <span>{{ $placeholder }}</span>
            <kbd>⌘K</kbd>
        </button>

        <nav class="g-tabs" aria-label="{{ __('Pages') }}">
            @if ($nav['tabs'] === [])
                <span class="g-tab is-active">{{ request()->path() === '/' ? __('Dashboard') : __('Home') }}</span>
            @endif
            @foreach ($shown as $i => $tab)
                <a href="{{ $tab['url'] }}" wire:navigate @class(['g-tab', 'is-active' => $tab['active'], 'g-tab-wide' => $i >= 4 && ! $tab['active']]) @if ($tab['active']) aria-current="page" @endif>{{ $tab['label'] }}</a>
            @endforeach
            @if (count($shown) > 4 || $more !== [])
                <div @class(['g-more', 'g-more-narrow' => $more === []]) x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.window="open = false">
                    <button type="button" class="g-tab" x-on:click="open = ! open" :aria-expanded="open">{{ __('More') }} <span aria-hidden="true">▾</span></button>
                    <div x-show="open" x-cloak class="g-menu" role="menu">
                        @foreach ($shown as $i => $tab)
                            @if ($i >= 4 && ! $tab['active'])
                                <a href="{{ $tab['url'] }}" wire:navigate role="menuitem" class="g-more-wide">{{ $tab['label'] }}</a>
                            @endif
                        @endforeach
                        @foreach ($more as $tab)
                            <a href="{{ $tab['url'] }}" wire:navigate role="menuitem">{{ $tab['label'] }}</a>
                        @endforeach
                    </div>
                </div>
            @endif
        </nav>

        <div class="g-topbar-end">
            <div class="g-bell"><livewire:navigation.notification-bell /></div>

            {{-- What's new — same dot rule as Classic (this device hasn't opened the newest entry). --}}
            @php($latestUpdateKey = app(\App\Erp\Updates\UpdateLog::class)->latestKey())
            <a href="{{ route('updates') }}" wire:navigate data-updates-link class="g-circle"
               x-data="{ latest: @js($latestUpdateKey), fresh: false,
                         check() { try { this.fresh = this.latest !== null && localStorage.getItem('erp-updates-seen') !== this.latest } catch (e) { this.fresh = false } } }"
               x-init="check()" @erp-updates-seen.window="check()"
               title="{{ __("What's new") }}" aria-label="{{ __("What's new") }}">
                <svg fill="none" stroke="currentColor" stroke-width="1.7" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M10.34 15.84c-.688-.06-1.386-.09-2.09-.09H7.5a4.5 4.5 0 1 1 0-9h.75c.704 0 1.402-.03 2.09-.09m0 9.18c.253.962.584 1.892.985 2.783.247.55.06 1.21-.463 1.511l-.657.38c-.551.318-1.26.117-1.527-.461a20.845 20.845 0 0 1-1.44-4.282m3.102.069a18.03 18.03 0 0 1-.59-4.59c0-1.586.205-3.124.59-4.59m0 9.18a23.848 23.848 0 0 1 8.835 2.535M10.34 6.66a23.847 23.847 0 0 0 8.835-2.535m0 0A23.74 23.74 0 0 0 18.795 3m.38 1.125a23.91 23.91 0 0 1 1.014 5.395m-1.014 8.855c-.118.38-.245.754-.38 1.125m.38-1.125a23.91 23.91 0 0 0 1.014-5.395m0-3.46c.495.413.811 1.035.811 1.73 0 .695-.316 1.317-.811 1.73m0-3.46a24.347 24.347 0 0 1 0 3.46" /></svg>
                <span x-show="fresh" x-cloak class="g-dot"></span>
            </a>

            {{-- Activity log — admins only, as in Classic. --}}
            @if ($me?->isAdmin())
                <a href="{{ route('activity') }}" wire:navigate class="g-circle" data-activity-link title="{{ __('Activity log') }}" aria-label="{{ __('Activity log') }}">
                    <svg fill="none" stroke="currentColor" stroke-width="1.7" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6.75M9 15.75h6.75M9 8.25h6.75M5.25 6.75h.008v.008H5.25V6.75Zm0 3.75h.008v.008H5.25V10.5Zm0 3.75h.008v.008H5.25v-.008Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M9 6.75h.008M9 6.75H5.25A1.5 1.5 0 0 0 3.75 8.25v10.5a1.5 1.5 0 0 0 1.5 1.5h13.5a1.5 1.5 0 0 0 1.5-1.5V8.25a1.5 1.5 0 0 0-1.5-1.5H9Z" /></svg>
                </a>
            @endif

            <div class="g-user" x-data="{ open: false }" x-on:keydown.escape.window="open = false" x-on:click.outside="open = false">
                <button type="button" class="g-user-chip" x-on:click="open = ! open" :aria-expanded="open">
                    <span class="g-avatar">{{ $initials }}</span>
                    <span class="g-user-text"><b>{{ $me?->name }}</b><small>{{ $role }}</small></span>
                    <svg class="g-chevron" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
                </button>
                <div x-show="open" x-cloak class="g-menu" role="menu">
                    <a href="{{ route('profile') }}" wire:navigate role="menuitem">{{ __('Profile') }}</a>
                    <a href="{{ route('rules') }}" wire:navigate role="menuitem" data-rules-link>{{ __('Wanaan rules') }}</a>
                    @if ($me?->isAdmin() && ! $me->isLockedToWorkspace())
                        <a href="{{ url('/workspaces') }}" wire:navigate role="menuitem" data-my-database>{{ __('My database') }}</a>
                    @endif
                    @if ($me && ! $me->isAdmin() && ! $me->isLockedToWorkspace() && (int) session('erp.database_count', 0) > 1)
                        <a href="{{ route('workspaces.choose') }}" role="menuitem">{{ __('Switch database') }}</a>
                    @endif
                    <a href="{{ url('/app/settings') }}" wire:navigate role="menuitem">{{ __('Settings') }}</a>
                    {{-- Install the app, the look switch and the Glass components
                         guide live on the Profile page only (owner's call, 2026-12-03). --}}
                    <form method="POST" action="{{ route('logout') }}">@csrf
                        <button type="submit" role="menuitem" class="is-danger">{{ __('Sign out') }}</button>
                    </form>
                </div>
            </div>
        </div>
    </header>

    <main class="g-main" id="main">
        {{-- Company rules reminder — same rule as Classic: until this person
             has agreed to the current version. A reminder, never a lock. --}}
        @if ($me !== null && ! request()->routeIs('rules') && ! \App\Models\RuleAcceptance::hasAcceptedCurrent($me))
            <a href="{{ route('rules') }}" wire:navigate data-rules-banner
                {{-- Colour set inline: the shell's own link colour beats a utility class. --}}
                style="color:#111827"
                class="mx-4 mt-4 flex flex-wrap items-center justify-center gap-2 rounded-xl bg-amber-300 px-4 py-2 text-sm font-medium hover:bg-amber-400">
                <span>{{ __('The Wanaan rules are new or have changed. Please read and agree to them.') }}</span>
                <span class="font-semibold underline">{{ __('Read the rules') }}</span>
            </a>
        @endif
        {{ $slot }}
    </main>
</div>
