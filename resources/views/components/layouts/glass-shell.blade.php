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

            <div class="g-user" x-data="{ open: false }" x-on:keydown.escape.window="open = false" x-on:click.outside="open = false">
                <button type="button" class="g-user-chip" x-on:click="open = ! open" :aria-expanded="open">
                    <span class="g-avatar">{{ $initials }}</span>
                    <span class="g-user-text"><b>{{ $me?->name }}</b><small>{{ $role }}</small></span>
                    <svg class="g-chevron" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
                </button>
                <div x-show="open" x-cloak class="g-menu" role="menu">
                    <a href="{{ route('profile') }}" wire:navigate role="menuitem">{{ __('Profile') }}</a>
                    <a href="{{ url('/app/settings') }}" wire:navigate role="menuitem">{{ __('Settings') }}</a>
                    <button type="button" role="menuitem" data-install-app hidden onclick="window.erpInstall()">{{ __('Install the app') }}</button>
                    @if (\App\Erp\Branding\GlassUi::maySeeGuide($me))
                        <a href="{{ route('glass.guide') }}" wire:navigate role="menuitem">{{ __('Glass components') }}</a>
                    @endif
                    @if (\App\Erp\Branding\GlassUi::maySwitch($me))
                        @php($currentLook = \App\Erp\Branding\GlassUi::chosenBy($me))
                        @foreach (['classic' => __('Switch to Classic'), 'glass' => __('Switch to Glass'), 'modern' => __('Switch to Modern')] as $look => $label)
                            @continue($look === $currentLook)
                            <form method="POST" action="{{ route('interface') }}">@csrf
                                <input type="hidden" name="theme" value="{{ $look }}">
                                <button type="submit" role="menuitem" data-switch-{{ $look }}>{{ $label }}</button>
                            </form>
                        @endforeach
                    @endif
                    <form method="POST" action="{{ route('logout') }}">@csrf
                        <button type="submit" role="menuitem" class="is-danger">{{ __('Sign out') }}</button>
                    </form>
                </div>
            </div>
        </div>
    </header>

    <main class="g-main" id="main">
        {{ $slot }}
    </main>
</div>
