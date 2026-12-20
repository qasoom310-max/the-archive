<!DOCTYPE html>
@php
    $isRtl = in_array(app()->getLocale(), ['ar'], true);
    // Native date pickers render in the LANGUAGE TAG's format, and a bare
    // "en" means American. Bahrain writes day/month/year, so English is
    // served as en-GB — same as the app layout.
    $lang = str_replace('_', '-', app()->getLocale());
    $lang = $lang === 'en' ? 'en-GB' : $lang;
@endphp
<html lang="{{ $lang }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="press-again" content="{{ __('That did not go through. Nothing is lost: press it again.') }}">
    {{-- Installable as an app (Chrome / Edge "Install"): name, icon, title-bar colour. --}}
    <link rel="manifest" href="/manifest.webmanifest">
    <meta name="theme-color" content="#191919">
    <link rel="apple-touch-icon" href="/app/apple-touch-icon.png">
    <meta name="apple-mobile-web-app-title" content="Wanaan">
    <title>{{ $title ?? __('Sign in') }} · {{ __('OpenERP') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('brand/openerp-mark.svg') }}">
    <style>[x-cloak]{display:none!important}</style>
    {{-- Forget the idle-sign-out clock (see layouts/app.blade.php) so the next
         sign-in starts fresh instead of inheriting a stale timestamp. --}}
    <script>try { window.localStorage.removeItem('erp.lastActivity'); } catch (e) {}</script>
    {{-- A sign-in screen left open for hours (signed out at night, back next
         morning) holds a security token the server may have dropped. Reload it
         when someone comes back to it, BEFORE they type, so the first sign-in
         works instead of bouncing them to type it all again. --}}
    <script>
        (function () {
            var opened = Date.now();
            var STALE = 30 * 60 * 1000;
            var freshen = function () {
                if (! document.hidden && Date.now() - opened > STALE) { window.location.reload(); }
            };
            document.addEventListener('visibilitychange', freshen);
            window.addEventListener('focus', freshen);
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="flex h-full items-center justify-center bg-primary-400 font-sans">
    <div class="w-full max-w-sm px-6">
        {{-- Big "ERP" wordmark. A bold, tightly-tracked mark on the brand
             yellow reads cleaner than a boxed logo on the login screen. --}}
        <div class="mb-6 text-center">
            <h1 class="text-7xl font-black leading-none tracking-tight text-chrome-900 drop-shadow-sm">ERP</h1>
            <p class="mt-2 text-xs font-semibold uppercase tracking-[0.35em] text-chrome-800/60">{{ __('Modular ERP') }}</p>
        </div>
        <div class="rounded-2xl bg-white p-6 shadow-pop">
            {{ $slot }}
        </div>
    </div>
    @livewireScripts
</body>
</html>
