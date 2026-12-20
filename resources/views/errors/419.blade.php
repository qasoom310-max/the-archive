{{--
    Custom 419 (CSRF token mismatch) page.

    Laravel's stock 419 template renders a friendly "Page Expired" message
    that the browser also accompanies with a confirm dialog on form re-POST.
    Neither is useful on a POS terminal mid-checkout — the cashier just
    needs the page back. We auto-reload via meta-refresh AND a JS redirect
    so it works whether scripts are enabled or not.

    The body is intentionally blank: at 0s the meta refresh fires, so any
    text would only flash for a millisecond before the reload.
--}}@php
    // A form that was SENT (not a page that was opened) cannot be reloaded: its
    // address only takes a form, so reloading it showed "This page cannot be
    // opened directly" with a way to the dashboard. Go back to the page the
    // form was on instead; the dashboard only when that is not known.
    $here = url()->current();
    if (! request()->isMethod('GET')) {
        $from = (string) request()->headers->get('referer', '');
        $sameSite = $from !== '' && parse_url($from, PHP_URL_HOST) === request()->getHost();
        $here = $sameSite && ! str_contains($from, '/livewire/') ? $from : url('/');
    }
@endphp<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="1; url={{ $here }}">
    <title>{{ __('Refreshing…') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('brand/openerp-mark.svg') }}">
    {{-- Inside a dialog on another page (a frame): bring that page up to date, never open an address inside the frame. --}}
    <script>if (window.top !== window.self) { try { window.top.location.reload(); } catch (e) {} } else { window.location.replace({!! json_encode($here) !!}); }</script>
</head>
<body></body>
</html>
