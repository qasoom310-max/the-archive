<!DOCTYPE html>
@php
    // Direction flips on locale: Arabic (and any other RTL locale we add
    // later) renders sidebar-on-the-right, right-aligned text, and
    // logical-property utilities (ms-/me-/ps-/pe-/start-/end-) reflect
    // the way the user reads. The middleware (SetLocale) has already
    // pushed the right code into app()->getLocale() by this point.
    $isRtl = in_array(app()->getLocale(), ['ar'], true);
    // The ACTIVE DATABASE's look — branding, not a personal preference, so
    // switching database switches the theme + accent with it (Wanaan yellow +
    // light, Kaleem its own). Null-safe: an unset/unseeded value falls back to
    // the default rather than rendering a bogus theme.
    $themePref = \App\Erp\Branding\Appearance::theme();
    // Render `.dark` server-side for an EXPLICIT dark choice so it survives
    // wire:navigate's <html> morph natively (no flash). `system` can only be
    // resolved client-side (matchMedia), so the head script handles that.
    $htmlClass = 'h-full' . ($themePref === 'dark' ? ' dark' : '');
    // Glass interface (a person's own choice; Classic stays untouched). Glass is
    // always dark: the `.dark` remaps give light text, glass.css the surfaces.
    $uiLook = \App\Erp\Branding\GlassUi::look();
    $glassUi = $uiLook !== 'classic';
    if ($glassUi) {
        // Modern shares the Glass layout and kit; `ui-modern` swaps glass for solid colours.
        $htmlClass = 'h-full dark ui-glass' . ($uiLook === 'modern' ? ' ui-modern' : '');
    }
    // The active database's accent (brand) colour. Server-rendered on <html>;
    // the CSS `[data-accent="…"]` remaps the `primary` palette immediately (no
    // FOUC, and wire:navigate keeps the attribute).
    $accentPref = \App\Erp\Branding\Appearance::accent();
    // Native <x-date-field  /> renders in the LANGUAGE TAG's format, and a
    // bare "en" means American — 08/31/2026 for the 31st of August. Bahrain
    // writes day/month/year, so English is served as en-GB and every date
    // picker in the app follows without a single one being touched.
    $lang = str_replace('_', '-', app()->getLocale());
    $lang = $lang === 'en' ? 'en-GB' : $lang;
@endphp
<html lang="{{ $lang }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}" data-theme="{{ $themePref }}" data-accent="{{ $accentPref }}" class="{{ $htmlClass }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="press-again" content="{{ __('That did not go through. Nothing is lost: press it again.') }}">
    {{-- The deploy this page was loaded with; release-check.js reloads the
         page at a safe moment once a newer one is live. --}}
    <meta name="app-release" content="{{ \App\Support\Release::id() }}">
    {{-- Installable as an app (Chrome / Edge "Install"): name, icon, title-bar colour. --}}
    <link rel="manifest" href="/manifest.webmanifest">
    <meta name="theme-color" content="#191919">
    <link rel="apple-touch-icon" href="/app/apple-touch-icon.png">
    <meta name="apple-mobile-web-app-title" content="Wanaan">
    <title>{{ $title ?? 'OpenERP' }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('brand/openerp-mark.svg') }}">
    <style>[x-cloak]{display:none!important}</style>
    {{-- Dark mode: apply the theme class BEFORE the stylesheet loads so there's
         no light-mode flash. `applyTheme` is exposed globally so the settings
         page can re-apply it live (via the `theme-changed` event) without a
         page reload, and OS changes are tracked while in "system" mode. --}}
    <script>
        (function () {
            window.applyTheme = function (pref) {
                var mql = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)');
                var dark = document.documentElement.classList.contains('ui-glass') || pref === 'dark' || (pref !== 'light' && mql && mql.matches);
                document.documentElement.classList.toggle('dark', dark);
                document.documentElement.dataset.themePref = pref;
            };
            var current = function () {
                // Prefer the live preference set by a theme switch; fall back to
                // the server-rendered attribute on <html>.
                return document.documentElement.dataset.themePref
                    || document.documentElement.getAttribute('data-theme')
                    || 'system';
            };
            window.applyTheme(current());
            // Livewire SPA navigation (wire:navigate) morphs <html> back to the
            // server class (dropping our `.dark`) and does NOT re-run this head
            // script — so re-apply after every navigation, else switching pages
            // reverts to light mode.
            document.addEventListener('livewire:navigated', function () {
                window.applyTheme(current());
            });
            if (window.matchMedia) {
                window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
                    if ((document.documentElement.dataset.themePref || 'system') === 'system') {
                        window.applyTheme('system');
                    }
                });
            }
        })();
    </script>
    {{-- Idle sign-out, LAPTOPS AND DESKTOPS ONLY: 1 hour with no key press,
         click, scroll or mouse movement posts to /logout/idle. Phones and
         tablets (a coarse primary pointer, no hover) are never signed out.
         - The last-activity time is shared across tabs via localStorage, so
           working in one tab keeps the others alive.
         - The check compares timestamps rather than counting down, so a laptop
           that slept for an hour signs out the moment it wakes.
         - The guest layout clears the timestamp, so a fresh sign-in never
           inherits a stale one and bounces straight back out.
         - Kitchen/shisha display screens are exempt: they are watched, not
           touched, and must stay up through a whole shift.
         Head script with a global guard: wire:navigate does not re-run it. --}}
    <script>
        (function () {
            if (window.__erpIdleLogout) { return; }
            window.__erpIdleLogout = true;

            var desktop = window.matchMedia
                && window.matchMedia('(pointer: fine)').matches
                && window.matchMedia('(hover: hover)').matches;
            if (! desktop) { return; }

            var LIMIT = 60 * 60 * 1000;
            var KEY = 'erp.lastActivity';
            var memory = Date.now();
            var lastWrite = 0;
            var leaving = false;

            var read = function () {
                try { var v = parseInt(window.localStorage.getItem(KEY) || '', 10); return isNaN(v) ? memory : Math.max(v, memory); }
                catch (e) { return memory; }
            };
            var touch = function () {
                memory = Date.now();
                if (memory - lastWrite < 5000) { return; }
                lastWrite = memory;
                try { window.localStorage.setItem(KEY, String(memory)); } catch (e) {}
            };
            var exempt = function () {
                return /^\/app\/pos\/kitchen\//.test(window.location.pathname);
            };
            var signOut = function () {
                if (leaving) { return; }
                leaving = true;
                try { window.localStorage.removeItem(KEY); } catch (e) {}
                var token = document.querySelector('meta[name="csrf-token"]');
                var form = document.createElement('form');
                form.method = 'POST';
                form.action = @js(route('logout.idle'));
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = '_token';
                input.value = token ? token.getAttribute('content') : '';
                form.appendChild(input);
                document.body.appendChild(form);
                // Pop-ups stop for this person on this computer before signing out
                // (an idle sign-out must not leave their alerts on a shared desk).
                var go = function () { form.submit(); };
                if (window.erpPush && window.Notification && Notification.permission === 'granted') {
                    Promise.race([window.erpPush.disable(), new Promise(function (r) { setTimeout(r, 1500); })]).finally(go);
                } else { go(); }
            };
            var check = function () {
                if (exempt()) { touch(); return; }
                if (Date.now() - read() >= LIMIT) { signOut(); }
            };

            // A stored time from a session left open (browser closed, laptop
            // asleep) is honoured on load; with none stored, start the clock now.
            try { if (! window.localStorage.getItem(KEY)) { window.localStorage.setItem(KEY, String(memory)); } else { memory = 0; } }
            catch (e) {}

            ['mousemove', 'mousedown', 'keydown', 'wheel', 'touchstart', 'pointerdown'].forEach(function (name) {
                window.addEventListener(name, touch, { passive: true, capture: true });
            });
            window.addEventListener('scroll', touch, { passive: true, capture: true });
            document.addEventListener('visibilitychange', function () { if (! document.hidden) { check(); } });
            window.addEventListener('focus', check);
            // Another tab signed out: follow it to the sign-in screen rather
            // than sit on a page whose session is already gone.
            window.addEventListener('storage', function (e) {
                if (e.key === KEY && e.newValue === null && ! leaving) { window.location.reload(); }
            });
            window.setInterval(check, 30000);
            check();
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="h-full font-sans"
    x-data
    x-on:language-changed.window="window.location.reload()"
    x-on:theme-changed.window="window.applyTheme($event.detail.value)"
    x-on:accent-changed.window="document.documentElement.setAttribute('data-accent', $event.detail.value)"
    x-on:scroll-to-error.window="window.scrollToFieldError && window.scrollToFieldError($event.detail.field)">
@php
    $segments = request()->segments();
    $activeModule = ($segments[0] ?? null) === 'app' ? ($segments[1] ?? null) : null;
@endphp

<div class="{{ $glassUi ? 'g-root' : 'flex h-full flex-col' }}">
@if ($glassUi)
    @include('components.layouts.glass-shell', ['activeModule' => $activeModule, 'slot' => $slot])
@else

    {{-- ───────────────────────── Top navigation bar ───────────────────────── --}}
    {{-- Brand chrome is the bright #F5EF1A; white text is unreadable on it, so
         everything in the bar uses dark (chrome-900/800) text and black/N
         translucent hover overlays instead of white/N. --}}
    <header class="flex h-12 shrink-0 items-center gap-1 bg-primary-400 px-2 text-chrome-900 sm:gap-2">
        {{-- Back button. Needed because the ERP is installed as a desktop app
             (Edge/Chrome "install as app") whose window has no browser back
             button. Goes back when the window has a page behind it (navigation.canGoBack;
             wire:navigate pushes
             entries), else falls back to the parent URL (drop the last path
             segment; "/app" alone is not a page, so it maps to "/"). Hidden on
             the home page, where there is nowhere to go back to. --}}
        @php
            $parentSegments = array_slice($segments, 0, -1);
            $parentUrl = ($parentSegments === [] || $parentSegments === ['app'])
                ? url('/')
                : url('/' . implode('/', $parentSegments));
        @endphp
        @if ($segments !== [])
            <button type="button"
                x-data
                x-on:click="(window.navigation && 'canGoBack' in window.navigation ? window.navigation.canGoBack : window.history.length > 1) ? window.history.back() : window.location.replace(@js($parentUrl))"
                class="flex size-9 shrink-0 items-center justify-center rounded-md text-chrome-800 hover:bg-black/10"
                title="{{ __('Back') }} (Alt+←)" aria-label="{{ __('Back') }}">
                {{-- Heroicons outline arrow-left; mirrored for RTL --}}
                <svg class="size-5 {{ $isRtl ? 'rotate-180' : '' }}" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" />
                </svg>
            </button>
        @endif

        {{-- Brand: custom company logo when an admin has uploaded one, else the
             OpenERP wordmark. Logo::url() is null-safe (missing file → null →
             fallback to text). Two styles, chosen per database in Settings →
             General → Logo style:
               · circle — cropped to a round badge, ringed so it reads against
                 the bright brand-yellow bar;
               · normal — the uploaded shape, letterboxed (nothing cropped),
                 sat on a white rounded plate so a dark or transparent logo
                 stays legible on the yellow.
             Both are h-9 in the h-12 bar — as large as the chrome allows. --}}
        @php
            $brandLogoUrl = \App\Erp\Branding\Logo::url();
            $brandIsCircle = \App\Erp\Branding\Logo::isCircle();
        @endphp
        <a href="{{ url('/') }}" wire:navigate class="ms-1 flex shrink-0 items-center" aria-label="{{ __('OpenERP') }}" title="{{ __('Home') }}">
            @if ($brandLogoUrl)
                @if ($brandIsCircle)
                    <img src="{{ $brandLogoUrl }}" alt="{{ __('OpenERP') }}"
                        class="size-9 shrink-0 rounded-full bg-white object-cover ring-2 ring-white shadow-sm">
                @else
                    <img src="{{ $brandLogoUrl }}" alt="{{ __('OpenERP') }}"
                        class="h-9 w-auto max-w-[9rem] shrink-0 rounded-md bg-white/95 object-contain px-1.5 py-0.5 shadow-sm">
                @endif
            @else
                <span class="text-sm font-bold tracking-tight">{{ __('OpenERP') }}</span>
            @endif
        </a>

        {{-- Always-visible app bar (replaced the 9-square dropdown). Renders
             every installed application as an inline link; the flexible
             middle region of the topbar, scrolls horizontally on overflow.
             Highlights the current module via $activeModule. --}}
        <livewire:navigation.app-switcher :active-module="$activeModule" />

        {{-- Breadcrumbs moved out of the topbar to their own strip directly
             below it (see the breadcrumb bar after </header>). --}}

        <div class="ms-auto flex items-center gap-1">
            {{-- Global search → command palette --}}
            <button type="button"
                @click="$dispatch('open-command-palette')"
                class="flex items-center gap-2 rounded-md bg-black/10 px-3 py-1.5 text-xs text-chrome-800 hover:bg-black/20">
                <svg class="size-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 3.5 9.74l3.38 3.38a1 1 0 0 0 1.42-1.42l-3.38-3.38A5.5 5.5 0 0 0 9 3.5ZM5.5 9a3.5 3.5 0 1 1 7 0 3.5 3.5 0 0 1-7 0Z" clip-rule="evenodd"/></svg>
                <span class="hidden sm:inline">{{ __('Search…') }}</span>
                <kbd class="hidden rounded border border-black/20 px-1 text-[10px] sm:inline">⌘K</kbd>
            </button>

            {{-- Notification bell — cross-module alerts via the NotificationCenter. --}}
            <livewire:navigation.notification-bell />

            {{-- What's new — the system's own news, for everyone. The dot shows
                 until this device has opened the page since the newest entry
                 (remembered in localStorage; the page writes it on open). --}}
            @php $latestUpdateKey = app(\App\Erp\Updates\UpdateLog::class)->latestKey(); @endphp
            <a href="{{ route('updates') }}" wire:navigate data-updates-link
                x-data="{ latest: @js($latestUpdateKey), fresh: false,
                          check() { try { this.fresh = this.latest !== null && localStorage.getItem('erp-updates-seen') !== this.latest } catch (e) { this.fresh = false } } }"
                x-init="check()" @erp-updates-seen.window="check()"
                class="relative flex size-9 items-center justify-center rounded-md text-chrome-800 hover:bg-black/10"
                title="{{ __("What's new") }}" aria-label="{{ __("What's new") }}">
                {{-- Heroicons outline megaphone --}}
                <svg class="size-5" fill="none" stroke="currentColor" stroke-width="1.7" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M10.34 15.84c-.688-.06-1.386-.09-2.09-.09H7.5a4.5 4.5 0 1 1 0-9h.75c.704 0 1.402-.03 2.09-.09m0 9.18c.253.962.584 1.892.985 2.783.247.55.06 1.21-.463 1.511l-.657.38c-.551.318-1.26.117-1.527-.461a20.845 20.845 0 0 1-1.44-4.282m3.102.069a18.03 18.03 0 0 1-.59-4.59c0-1.586.205-3.124.59-4.59m0 9.18a23.848 23.848 0 0 1 8.835 2.535M10.34 6.66a23.847 23.847 0 0 0 8.835-2.535m0 0A23.74 23.74 0 0 0 18.795 3m.38 1.125a23.91 23.91 0 0 1 1.014 5.395m-1.014 8.855c-.118.38-.245.754-.38 1.125m.38-1.125a23.91 23.91 0 0 0 1.014-5.395m0-3.46c.495.413.811 1.035.811 1.73 0 .695-.316 1.317-.811 1.73m0-3.46a24.347 24.347 0 0 1 0 3.46" />
                </svg>
                <span x-show="fresh" x-cloak class="absolute end-1.5 top-1.5 size-2 rounded-full bg-red-600 ring-2 ring-primary-400"></span>
            </a>

            {{-- Activity log — admin-only audit trail of everything users do. --}}
            @if (auth()->user()?->isAdmin())
                <a href="{{ route('activity') }}" wire:navigate
                    class="relative flex size-9 items-center justify-center rounded-md text-chrome-800 hover:bg-black/10"
                    title="{{ __('Activity log') }}" aria-label="{{ __('Activity log') }}">
                    {{-- Heroicons outline clipboard-document-list --}}
                    <svg class="size-5" fill="none" stroke="currentColor" stroke-width="1.7" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6.75M9 15.75h6.75M9 8.25h6.75M5.25 6.75h.008v.008H5.25V6.75Zm0 3.75h.008v.008H5.25V10.5Zm0 3.75h.008v.008H5.25v-.008Z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 6.75h.008M9 6.75H5.25A1.5 1.5 0 0 0 3.75 8.25v10.5a1.5 1.5 0 0 0 1.5 1.5h13.5a1.5 1.5 0 0 0 1.5-1.5V8.25a1.5 1.5 0 0 0-1.5-1.5H9Z" />
                    </svg>
                </a>
            @endif

            {{-- User menu — avatar URL goes through User::avatarUrl() so
                 a stale `avatar_path` pointing at a missing file falls
                 back to null (initial letter) instead of a broken-image
                 icon. Same guard runs on the profile page. --}}
            @php
                $authUser = auth()->user();
                $authAvatarUrl = $authUser?->avatarUrl();
            @endphp
            <div x-data="{ open: false }" class="relative" @keydown.escape.window="open = false">
                <button type="button" @click="open = !open"
                    class="flex items-center gap-2 rounded-md py-1 pl-1 pr-2 hover:bg-black/10">
                    <span class="flex size-7 items-center justify-center overflow-hidden rounded-full bg-black/15 text-xs font-semibold">
                        @if ($authAvatarUrl)
                            <img src="{{ $authAvatarUrl }}" alt="{{ $authUser?->name }}" class="size-full object-cover">
                        @else
                            {{ \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($authUser?->name ?? '?', 0, 1)) }}
                        @endif
                    </span>
                    <span class="hidden text-sm sm:inline">{{ $authUser?->name ?? __('Guest') }}</span>
                </button>
                <div x-show="open" x-cloak x-transition.origin.top.right @click.outside="open = false"
                    class="absolute end-0 z-40 mt-2 w-52 rounded-lg bg-white py-1 text-chrome-700 shadow-pop ring-1 ring-chrome-900/5">
                    <div class="border-b border-chrome-100 px-3 py-2 text-xs text-chrome-400">
                        {{ __('Signed in as') }}<br>
                        <span class="font-medium text-chrome-700">{{ $authUser?->name }}</span>
                        <span class="block text-chrome-400">{{ $authUser?->email }}</span>
                    </div>
                    <a href="{{ route('profile') }}" wire:navigate
                        class="flex items-center gap-2 px-3 py-2 text-sm hover:bg-chrome-100">
                        {{-- Heroicons mini user-circle --}}
                        <svg class="size-4 text-chrome-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M17.982 18.725A7.488 7.488 0 0 0 12 15.75a7.488 7.488 0 0 0-5.982 2.975m11.963 0a9 9 0 1 0-11.963 0m11.963 0A8.966 8.966 0 0 1 12 21a8.966 8.966 0 0 1-5.982-2.275M15 9.75a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                        </svg>
                        {{ __('Profile') }}
                    </a>
                    <a href="{{ route('rules') }}" wire:navigate data-rules-link
                        class="flex items-center gap-2 px-3 py-2 text-sm hover:bg-chrome-100">
                        {{-- Heroicons outline scale --}}
                        <svg class="size-4 text-chrome-500" fill="none" stroke="currentColor" stroke-width="1.7" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v17.25m0 0c-1.472 0-2.882.265-4.185.75M12 20.25c1.472 0 2.882.265 4.185.75M18.75 4.97A48.416 48.416 0 0 0 12 4.5c-2.291 0-4.545.16-6.75.47m13.5 0c1.01.143 2.01.317 3 .52m-3-.52 2.62 10.726c.122.499-.106 1.028-.589 1.202a5.988 5.988 0 0 1-2.031.352 5.988 5.988 0 0 1-2.031-.352c-.483-.174-.711-.703-.59-1.202L18.75 4.971Zm-16.5.52c.99-.203 1.99-.377 3-.52m0 0 2.62 10.726c.122.499-.106 1.028-.589 1.202a5.989 5.989 0 0 1-2.031.352 5.989 5.989 0 0 1-2.031-.352c-.483-.174-.711-.703-.59-1.202L5.25 4.971Z" />
                        </svg>
                        {{ __('Wanaan rules') }}
                    </a>
                    {{-- My database (multi-tenant) — admin-only, and hidden for a
                         user locked to a single workspace (they can't switch or
                         manage databases). Opens the database manager. --}}
                    @if ($authUser?->isAdmin() && ! $authUser->isLockedToWorkspace())
                        <a href="{{ url('/workspaces') }}" wire:navigate
                            class="flex items-center gap-2 px-3 py-2 text-sm hover:bg-chrome-100">
                            {{-- Heroicons mini circle-stack (database) --}}
                            <svg class="size-4 text-chrome-500" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 1c-3.866 0-7 1.343-7 3v12c0 1.657 3.134 3 7 3s7-1.343 7-3V4c0-1.657-3.134-3-7-3Zm5 15c0 .35-1.793 1.5-5 1.5S5 16.35 5 16v-2.05c1.298.66 3.107 1.05 5 1.05s3.702-.39 5-1.05V16Zm0-4c0 .35-1.793 1.5-5 1.5S5 12.35 5 12V9.95C6.298 10.61 8.107 11 10 11s3.702-.39 5-1.05V12Zm-5-3C6.793 9 5 7.85 5 7.5V5.95C6.298 6.61 8.107 7 10 7s3.702-.39 5-1.05V7.5c0 .35-1.793 1.5-5 1.5Z"/></svg>
                            {{ __('My database') }}
                        </a>
                    @endif
                    {{-- Staff with more than one database (an admin has My
                         database instead; a locked user has only one). The
                         count is taken when they pick at sign-in. --}}
                    @if ($authUser && ! $authUser->isAdmin() && ! $authUser->isLockedToWorkspace() && (int) session('erp.database_count', 0) > 1)
                        <a href="{{ route('workspaces.choose') }}"
                            class="flex items-center gap-2 px-3 py-2 text-sm hover:bg-chrome-100">
                            <svg class="size-4 text-chrome-500" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M13.2 2.24a.75.75 0 0 0 .04 1.06l2.1 1.95H6.75a.75.75 0 0 0 0 1.5h8.59l-2.1 1.95a.75.75 0 1 0 1.02 1.1l3.5-3.25a.75.75 0 0 0 0-1.1l-3.5-3.25a.75.75 0 0 0-1.06.04Zm-6.4 8a.75.75 0 0 0-1.06-.04l-3.5 3.25a.75.75 0 0 0 0 1.1l3.5 3.25a.75.75 0 1 0 1.02-1.1l-2.1-1.95h8.59a.75.75 0 0 0 0-1.5H4.66l2.1-1.95a.75.75 0 0 0 .04-1.06Z" clip-rule="evenodd"/></svg>
                            {{ __('Switch database') }}
                        </a>
                    @endif
                    {{-- Settings lives here (not the sidebar). Shown to every
                         authenticated user; SettingsPage enforces what each
                         role may actually edit (admins all, others language). --}}
                    <a href="{{ url('/app/settings') }}" wire:navigate
                        class="flex items-center gap-2 px-3 py-2 text-sm hover:bg-chrome-100">
                        {{-- Heroicons outline cog-6-tooth --}}
                        <svg class="size-4 text-chrome-500" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 0 1 1.37.49l1.296 2.247a1.125 1.125 0 0 1-.26 1.431l-1.003.827c-.293.24-.438.613-.43.992a7.723 7.723 0 0 1 0 .255c-.008.378.137.75.43.991l1.004.827c.424.35.534.955.26 1.43l-1.298 2.247a1.125 1.125 0 0 1-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.47 6.47 0 0 1-.22.128c-.331.183-.581.495-.644.869l-.213 1.281c-.09.543-.56.94-1.11.94h-2.594c-.55 0-1.019-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 0 1-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 0 1-1.369-.49l-1.297-2.247a1.125 1.125 0 0 1 .26-1.431l1.004-.827c.292-.24.437-.613.43-.991a6.932 6.932 0 0 1 0-.255c.007-.38-.138-.751-.43-.992l-1.004-.827a1.125 1.125 0 0 1-.26-1.43l1.297-2.247a1.125 1.125 0 0 1 1.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.086.22-.128.332-.183.582-.495.644-.869l.214-1.28Z" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                        </svg>
                        {{ __('Settings') }}
                    </a>
                    {{-- Install the app and the look switch live on the Profile
                         page only (owner's call, 2026-12-03). --}}
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="block w-full px-3 py-2 text-start text-sm text-red-600 hover:bg-chrome-100">
                            {{ __('Sign out') }}
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </header>

    {{-- ───────────────────────── Breadcrumb bar ──────────────────────────
         Its own full-width strip directly under the topbar (moved out of the
         yellow topbar so the always-visible app bar owns that row). Light
         chrome strip with muted, dark breadcrumb text. A page can override
         the LAST segment's label via the `breadcrumb_terminal_label` request
         attribute set in its render() — generic, no model coupling here.
         Hidden on phones (md+) so it doesn't eat vertical space on small
         screens. --}}
    @php
        $terminalOverride = request()->attributes->get('breadcrumb_terminal_label');
        $terminalLabel = is_string($terminalOverride) && $terminalOverride !== '' ? $terminalOverride : null;
    @endphp
    <nav class="hidden shrink-0 items-center gap-1.5 border-b border-chrome-200 bg-white px-4 py-2 text-sm text-chrome-500 md:flex"
        aria-label="{{ __('Breadcrumb') }}">
        {{-- Inside an app (/app/<module>/…) the root crumb is that module's home
             (icon + name), NOT the global dashboard — pressing it keeps the user
             in the module. The company logo (topbar) is the only way back to the
             main dashboard. Outside a module we fall back to a plain "Home". --}}
        @if ($activeModule !== null)
            @php
                $modKey = 'module.' . $activeModule;
                $modLabel = __($modKey);
                if ($modLabel === $modKey) {
                    $modLabel = \App\Models\Ir\IrModule::query()->where('name', $activeModule)->value('display_name')
                        ?: \Illuminate\Support\Str::headline($activeModule);
                }
                $modIcon = \App\Erp\Navigation\ModuleIcon::body($activeModule);
                // Crumbs after /app/<module> (the module home owns the first two).
                $rest = array_slice($segments, 2);
            @endphp
            <a href="{{ url('/app/' . $activeModule) }}" wire:navigate class="flex items-center gap-1.5 hover:text-chrome-800">
                <svg class="size-4 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">{!! $modIcon !!}</svg>
                <span>{{ $modLabel }}</span>
            </a>
            @php $cumulative = ['app', $activeModule]; @endphp
            @foreach ($rest as $segment)
                @php
                    $cumulative[] = $segment;
                    $isLast = $loop->last;
                    $words = str_replace(['-', '_'], ' ', $segment);
                    // __() on a bare segment resolves to a language FILE group
                    // when one exists by that name and hands back the whole
                    // ARRAY - lang/en/passwords.php ships with the framework,
                    // so a route at /passwords used to 500 the entire page.
                    // A segment that translates to anything but a string is
                    // shown as itself.
                    $translated = __($words);
                    $label = $isLast && $terminalLabel !== null
                        ? $terminalLabel
                        : (is_string($translated) ? $translated : $words);
                @endphp
                <span class="text-chrome-300">/</span>
                @if ($isLast)
                    <span class="{{ $terminalLabel === null ? 'capitalize' : '' }} font-medium text-chrome-800">{{ $label }}</span>
                @else
                    <a href="{{ url('/' . implode('/', $cumulative)) }}" wire:navigate class="capitalize hover:text-chrome-800">{{ $label }}</a>
                @endif
            @endforeach
        @else
            <a href="{{ url('/') }}" wire:navigate class="hover:text-chrome-800">{{ __('Home') }}</a>
            @php $cumulative = []; @endphp
            @foreach ($segments as $segment)
                @php
                    $cumulative[] = $segment;
                    $isLast = $loop->last;
                    $isAppPrefix = $loop->first && $segment === 'app';
                    $words = str_replace(['-', '_'], ' ', $segment);
                    // See above: a segment whose name matches a language file
                    // translates to an array, not a string.
                    $translated = __($words);
                    $label = $isLast && $terminalLabel !== null
                        ? $terminalLabel
                        : (is_string($translated) ? $translated : $words);
                @endphp
                <span class="text-chrome-300">/</span>
                @if ($isLast || $isAppPrefix)
                    <span class="{{ $isLast && $terminalLabel === null ? 'capitalize' : '' }} {{ $isLast ? 'font-medium text-chrome-800' : '' }}">
                        {{ $label }}
                    </span>
                @else
                    <a href="{{ url('/' . implode('/', $cumulative)) }}" wire:navigate
                        class="capitalize hover:text-chrome-800">
                        {{ $label }}
                    </a>
                @endif
            @endforeach
        @endif
    </nav>

    {{-- ───────────────────────────── Body: content ──────────────────────────
         The contextual sidebar was removed (2026-06-10). Each app lands on its
         own dashboard of tiles (the engine ModuleHome, or each module's home),
         so the app's models are reachable from there; app-to-app switching is
         the always-visible topbar app bar. The MAIN dashboard (daily report,
         KPIs) is reached via the brand logo or the breadcrumb "Home" link. --}}
    {{-- Company rules reminder: stays on every page until this person has
         agreed to the current version (and comes back when the rules change).
         Not shown on the rules page itself. A reminder, not a lock - a driver
         mid-trip must never be stopped from working by it. --}}
    @if (auth()->check() && ! request()->routeIs('rules') && ! \App\Models\RuleAcceptance::hasAcceptedCurrent(auth()->user()))
        <a href="{{ route('rules') }}" wire:navigate data-rules-banner
            class="flex shrink-0 items-center justify-center gap-2 bg-amber-100 px-4 py-2 text-sm font-medium text-amber-900 hover:bg-amber-200">
            <span>{{ __('The Wanaan rules are new or have changed. Please read and agree to them.') }}</span>
            <span class="font-semibold underline">{{ __('Read the rules') }}</span>
        </a>
    @endif

    <main class="min-h-0 flex-1 overflow-y-auto">
        {{ $slot }}
    </main>
@endif

    {{-- Global command palette (⌘K) --}}
    <livewire:navigation.command-palette />

    {{-- Abdullah, the staff assistant: pops up when he has something to say. --}}
    @auth
        <livewire:abdullah.box />
    @endauth

    {{-- Global save toast. Reads the session 'toast' flash set by FormView::save
         (so it survives a wire:navigate redirect, including a redirect-to-same-URL
         like POS product edit) and also listens to the engine's `record-saved`
         browser event for forms that don't redirect. Auto-dismisses after 2.5s.
         Notes: `@js()` is attribute-safe (escapes quotes as &quot;) — `@json()`
         is NOT and breaks `x-data="…"` when the value contains a string.
         `x-on:` longhand avoids any chance of Blade mis-parsing `@record-saved`. --}}
    @php
        $hasFlash = session()->has('toast');
        $flashMsg = (string) session('toast', __('Saved.'));
        $savedLabel = __('Saved.');
    @endphp
    {{-- The confirmation is not only a notice: it carries the REFERENCE, which
         the office passes straight on to the customer. So it can be clicked, it
         holds still while a hand is on the way to it, and it copies. A message
         reading "Ref. # 10004" that vanishes in two and a half seconds is a
         number you then have to go and find again. --}}
    <div x-data="{
            show: {{ $hasFlash ? 'true' : 'false' }},
            msg: @js($flashMsg),
            copied: false,
            timer: null,
            flash(t) { this.msg = t; this.copied = false; this.show = true; this.arm(); },
            arm() { clearTimeout(this.timer); this.timer = setTimeout(() => { this.show = false; }, 7000); },
            hold() { clearTimeout(this.timer); },
            copy() {
                $store.clip.copy(this.msg);
                this.copied = true;
                clearTimeout(this.timer);
                setTimeout(() => { this.copied = false; this.show = false; }, 1200);
            },
         }"
         x-init="if (show) arm()"
         x-on:record-saved.window="flash(@js($savedLabel))"
         x-on:mouseenter="hold()" x-on:mouseleave="arm()"
         x-show="show" x-transition x-cloak
         class="fixed bottom-4 end-4 start-4 z-50 flex items-start gap-2 rounded-lg bg-emerald-600 sm:bottom-auto sm:start-auto sm:top-16 sm:max-w-sm px-4 py-2 text-sm font-medium text-white shadow-pop"
         role="status" aria-live="polite">
        <svg class="mt-0.5 size-4 shrink-0" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-8 8a1 1 0 0 1-1.4 0l-4-4a1 1 0 1 1 1.4-1.4L8 12.6l7.3-7.3a1 1 0 0 1 1.4 0Z" clip-rule="evenodd"/></svg>
        {{-- pre-line: a multi-leg booking confirms one reference per line, and
             they must not run together into a single unreadable sentence. --}}
        <span class="whitespace-pre-line" x-text="msg"></span>
        <button type="button" x-on:click="copy()"
                :title="copied ? @js(__('Copied')) : @js(__('Copy this message'))"
                :aria-label="copied ? @js(__('Copied')) : @js(__('Copy this message'))"
                class="-me-1 ms-1 shrink-0 rounded-md p-1 transition hover:bg-white/20">
            <svg x-show="! copied" class="size-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 17.25v3.375c0 .621-.504 1.125-1.125 1.125h-9.75a1.125 1.125 0 0 1-1.125-1.125V7.875c0-.621.504-1.125 1.125-1.125H6.75a9.06 9.06 0 0 1 1.5.124m7.5 10.376h3.375c.621 0 1.125-.504 1.125-1.125V11.25c0-4.46-3.243-8.161-7.5-8.876a9.06 9.06 0 0 0-1.5-.124H9.375c-.621 0-1.125.504-1.125 1.125v3.5m7.5 10.375H9.375a1.125 1.125 0 0 1-1.125-1.125v-9.25"/>
            </svg>
            <svg x-show="copied" x-cloak class="size-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5"/>
            </svg>
        </button>
    </div>
</div>

@livewireScripts

</body>
</html>
