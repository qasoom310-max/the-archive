@php
    $m = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);
    $rtl = app()->getLocale() === 'ar';
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $closing->number() }} · {{ $driver?->name }}</title>
    <style>
        body { font-family: system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; color: #111; margin: 24px; font-size: 13px; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        .muted { color: #666; }
        table { width: 100%; border-collapse: collapse; margin-top: 14px; }
        th, td { border-bottom: 1px solid #ddd; padding: 6px 4px; text-align: start; }
        td.n, th.n { text-align: end; white-space: nowrap; }
        .sum td { border: 0; padding: 3px 4px; }
        .sum .total td { border-top: 2px solid #111; font-weight: 700; font-size: 15px; }
        .signs { display: flex; gap: 40px; margin-top: 56px; }
        .signs div { flex: 1; border-top: 1px solid #111; padding-top: 6px; }
        .void { border: 2px solid #b00; color: #b00; padding: 8px; margin: 12px 0; font-weight: 700; }
        @media print { .noprint { display: none; } body { margin: 10mm; } }
    </style>
</head>
<body data-closing-slip>
    <button class="noprint" onclick="window.print()" style="float: inline-end; padding: 6px 14px;">{{ __('Print') }}</button>
    <h1>{{ __('Petty cash closing') }} {{ $closing->number() }}</h1>
    <div class="muted">{{ $driver?->name }} · {{ $closing->closed_at?->isoFormat('DD-MMM-YYYY HH:mm') }} · {{ __('Closed by :name', ['name' => $closing->closed_by]) }}</div>

    @if ($closing->reversed_at)
        <div class="void">{{ __('This closing was undone by :name. This slip is not valid.', ['name' => $closing->reversed_by]) }}</div>
    @endif

    <table>
        <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Movement') }}</th><th>{{ __('Details') }}</th><th class="n">{{ __('Given') }}</th><th class="n">{{ __('Off his cash') }}</th></tr></thead>
        <tbody>
            @foreach ($advances as $a)
                <tr><td>{{ $a->date?->isoFormat('DD-MMM-YYYY') }}</td><td>{{ __('Cash given') }}</td><td>{{ $a->reference }} · {{ $a->issued_by }}</td><td class="n">{{ $m((float) $a->amount) }}</td><td></td></tr>
            @endforeach
            @foreach ($lines as $l)
                <tr><td>{{ $l->date?->isoFormat('DD-MMM-YYYY') }}</td><td>{{ __('Bill') }}</td><td>{{ trim(($l->expense->reference ?? '') . ' · ' . $l->category . ' · ' . str_replace((string) ($l->expense->reference ?? "\0"), '', (string) ($l->description ?? '')), ' ·') }}</td><td></td><td class="n">{{ $m((float) $l->amount) }}</td></tr>
            @endforeach
            @foreach ($moves as $mv)
                @if ($mv->isOpening())
                    @php $held = $mv->kind === \Modules\Limousine\Models\LimoPettyMove::KIND_OPENING_HELD; @endphp
                    <tr><td>{{ $mv->date?->isoFormat('DD-MMM-YYYY') }}</td><td>{{ __('Opening balance') }}</td><td>{{ trim(($held ? __('He held our cash before we started here') : __('We owed him before we started here')) . ' · ' . $mv->by . ' · ' . ($mv->notes ?? ''), ' ·') }}</td><td class="n">{{ $held ? $m((float) $mv->amount) : '' }}</td><td class="n">{{ $held ? '' : $m((float) $mv->amount) }}</td></tr>
                @else
                    <tr><td>{{ $mv->date?->isoFormat('DD-MMM-YYYY') }}</td><td>{{ $mv->kind === 'returned' ? __('Cash returned') : __('Not collected') }}</td><td>{{ trim($mv->by . ' · ' . ($mv->notes ?? ''), ' ·') }}</td><td></td><td class="n">{{ $m((float) $mv->amount) }}</td></tr>
                @endif
            @endforeach
        </tbody>
    </table>

    <table class="sum" style="width: 340px; margin-inline-start: auto;">
        {{-- An opening balance this closing took in is inside its "opening" figure: shown as its own line. --}}
        @php $openingIn = round((float) $moves->filter(fn ($mv) => $mv->isOpening())->sum(fn ($mv) => $mv->effect()), 3); @endphp
        <tr><td>{{ __('Carried from before') }}</td><td class="n">{{ $m(round($closing->opening - $openingIn, 3)) }}</td></tr>
        @if (abs($openingIn) > 0.0005)<tr><td>{{ __('Opening balance') }}</td><td class="n">{{ $openingIn < 0 ? '−' : '+' }} {{ $m(abs($openingIn)) }}</td></tr>@endif
        <tr><td>{{ __('Cash given') }}</td><td class="n">+ {{ $m($closing->given) }}</td></tr>
        <tr><td>{{ __('His bills') }}</td><td class="n">− {{ $m($closing->bills) }}</td></tr>
        <tr><td>{{ __('Cash returned') }}</td><td class="n">− {{ $m($closing->returned) }}</td></tr>
        <tr><td>{{ __('Not collected') }}</td><td class="n">− {{ $m($closing->written_off) }}</td></tr>
        <tr class="total">
            <td>{{ $closing->carried > 0.0005 ? __('He holds, carried forward') : ($closing->carried < -0.0005 ? __('We owe him, carried forward') : __('Clear')) }}</td>
            <td class="n">{{ $m(abs($closing->carried)) }}</td>
        </tr>
    </table>

    @if ($closing->notes)<p class="muted">{{ $closing->notes }}</p>@endif

    <div class="signs">
        <div>{{ __('Driver') }}: {{ $driver?->name }}</div>
        <div>{{ __('Office') }}: {{ $closing->closed_by }}</div>
    </div>
</body>
</html>
