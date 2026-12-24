{{-- The customer's one paper for everything they hold in coupons. Table-based
     layout with inline styles because DomPDF supports neither flexbox nor grid.

     The BALANCE is the headline: what the customer can still put towards a
     booking today. Underneath, where it came from (one line per coupon) and
     where it was used, so the figure is never just asserted. --}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ __('Coupon balance') }} — {{ $customerName }}</title>
    <x-pdf-styles />
    <style>
        @page { margin: 30px 34px 60px; }
        .muted { color: #6b7280; }
        /* On the dark box: light, or the name and the last day cannot be read. */
        .who { font-size: 16px; font-weight: bold; color: #ffffff; }
        .who .muted { font-size: 11px; font-weight: normal; color: #cbd5e1; }
        .until { margin-top: 6px; font-size: 10.5px; color: #e2e8f0; }
        .until b { color: #ffffff; }
    </style>
</head>
<body>

<table class="doc-head">
    <tr>
        <td style="width:55%">
            @if ($logoPath)
                <div class="doc-logo-chip"><img src="{{ $logoPath }}" style="height:{{ (int) round(40 * $logoScale / 100) }}px" alt="{{ $companyName }}"></div>
            @else
                <div class="doc-brand-fallback">{{ $companyName }}</div>
            @endif
        </td>
        <td class="doc-title-block">
            <div class="doc-title">{{ __('Coupon balance') }}</div>
            <div class="doc-ref">{{ __('As of') }}: <b>{{ $date }}</b></div>
        </td>
    </tr>
</table>
<div class="doc-accent">&nbsp;</div>

<div class="doc-figure-box">
    <div class="doc-figure-label">{{ __('Customer') }}</div>
    <div class="who">{{ $customerName ?: '—' }}@if ($customerPhone) <span class="muted">· {{ $customerPhone }}</span>@endif</div>
    <div style="margin-top:10px" class="{{ $balance <= 0 ? 'owed' : '' }}">
        @if ($balance <= 0)
            {{ __('NOTHING LEFT — there is no coupon balance to use.') }}
        @else
            <span class="doc-figure-label">{{ __('Balance you can use') }}</span><br>
            <span class="doc-figure">{{ \App\Erp\Views\ValueFormat::money($balance) }}</span>
        @endif
    </div>
    @if ($balance > 0)
        <div class="until">
            @if ($noLimit)
                {{ __('No last day: it stays yours until you use it.') }}
            @elseif ($lastDaysDiffer)
                {{ __(':amount of it must be used by :date. The last day of each part is shown below.', ['amount' => \App\Erp\Views\ValueFormat::money($endingFirst), 'date' => $lastDay]) }}
            @else
                {{ __('Valid until') }}: <b>{{ $lastDay }}</b>
            @endif
        </div>
    @endif
</div>

<div style="margin-top:16px">
    <div class="doc-figure-label" style="margin-bottom:4px">{{ __('Where it came from') }}</div>
    <table class="doc-table">
        <thead>
            <tr>
                <th>{{ __('Coupon') }}</th>
                <th>{{ __('About') }}</th>
                <th>{{ __('Date') }}</th>
                <th class="num">{{ __('Amount') }}</th>
                <th class="num">{{ __('Used') }}</th>
                <th class="num">{{ __('Left') }}</th>
                <th>{{ __('Valid until') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td>{{ $line['code'] }}</td>
                    <td>{{ $line['about'] }}</td>
                    <td>{{ $line['on'] }}</td>
                    <td class="num">{{ \App\Erp\Views\ValueFormat::money($line['amount']) }}</td>
                    <td class="num">{{ \App\Erp\Views\ValueFormat::money($line['used']) }}</td>
                    <td class="num">{{ \App\Erp\Views\ValueFormat::money($line['left']) }}</td>
                    <td>{{ $line['until'] }}@if ($line['expired']) — {{ __('ran out') }}@endif</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<table style="width:100%; margin-top:10px">
    <tr>
        <td></td>
        <td style="width:230px">
            <table class="doc-totals">
                <tr>
                    <td class="k">{{ __('Given in all') }}</td>
                    <td class="v">{{ \App\Erp\Views\ValueFormat::money($issued) }}</td>
                </tr>
                <tr>
                    <td class="k">{{ __('Used') }}</td>
                    <td class="v">{{ \App\Erp\Views\ValueFormat::money($used) }}</td>
                </tr>
                @if ($ranOut > 0)
                    <tr>
                        <td class="k">{{ __('Ran out') }}</td>
                        <td class="v">{{ \App\Erp\Views\ValueFormat::money($ranOut) }}</td>
                    </tr>
                @endif
                <tr class="grand">
                    <td class="k">{{ __('Balance') }}</td>
                    <td class="v">{{ \App\Erp\Views\ValueFormat::money($balance) }}</td>
                </tr>
            </table>
        </td>
    </tr>
</table>

@if (count($uses))
    <div style="margin-top:16px">
        <div class="doc-figure-label" style="margin-bottom:4px">{{ __('Where it was used') }}</div>
        <table class="doc-table">
            <thead>
                <tr>
                    <th>{{ __('Used on') }}</th>
                    <th>{{ __('Booking') }}</th>
                    <th>{{ __('Coupon') }}</th>
                    <th class="num">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($uses as $use)
                    <tr>
                        <td>{{ $use['on']?->isoFormat('DD-MMM-YYYY') }}</td>
                        <td>{{ $use['reference'] ?: '—' }}</td>
                        <td>{{ $use['code'] }}</td>
                        <td class="num">{{ \App\Erp\Views\ValueFormat::money($use['amount']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

<div class="doc-note">
    {{ __('Give your name when you book and the balance is taken off your fare. You can use it on a limousine trip or a rental car, across more than one booking, until it runs out. This paper shows the balance on the date above: ask us for a new copy at any time.') }}
</div>

<x-document-footer />

</body>
</html>
