{{-- Driver authorization — Wanaan's own letter saying this driver receives
     passengers for the company, for one period. A4 portrait, one page. --}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ __('Driver Authorization') }} {{ $authorization->reference() }}</title>
    <x-pdf-styles />
    <style>
        @page { margin: 26px 30px 60px; }
        .doc-title { font-size: 17px; letter-spacing: 1.5px; }
        .para { font-size: 12px; line-height: 1.8; margin: 14px 0 0; }
        .para-ar { font-size: 13px; font-weight: bold; margin: 10px 0 0; text-align: right; color: #0b1220; }
        table.who { width: 100%; margin-top: 16px; background: #f8fafc; border-radius: 6px; border-left: 3px solid #eab308; }
        table.who td { padding: 9px 14px; border-bottom: 1px solid #eef2f7; font-size: 12px; }
        table.who tr:last-child td { border-bottom: none; }
        table.who .k { width: 150px; font-weight: bold; font-size: 9.5px; text-transform: uppercase; letter-spacing: .4px; color: #0b1220; }
        table.valid { width: 100%; margin-top: 18px; }
        table.valid td { width: 50%; padding: 14px 18px; background: #0b1220; color: #ffffff; text-align: center; }
        table.valid .cap { font-size: 9px; letter-spacing: 2px; color: #eab308; font-weight: bold; }
        table.valid .date { font-size: 19px; font-weight: bold; margin-top: 3px; }
        .note { margin-top: 14px; font-size: 10px; color: #64748b; }
        table.sign { width: 100%; margin-top: 46px; }
        table.sign td { width: 50%; vertical-align: bottom; font-size: 10.5px; }
        .line { border-top: 1px solid #94a3b8; width: 220px; padding-top: 5px; color: #4b5563; }
    </style>
</head>
<body>

<table class="doc-head">
    <tr>
        <td style="width:55%">
            @if ($logoPath)
                <div class="doc-logo-chip"><img src="{{ $logoPath }}" style="height:40px" alt="{{ $companyName }}"></div>
            @else
                <div class="doc-brand-fallback">{{ $companyName }}</div>
            @endif
        </td>
        <td class="doc-title-block">
            <div class="doc-title">{{ __('Driver Authorization') }}</div>
            <div class="doc-ref">{{ __('No.') }}: <b>{{ $authorization->reference() }}</b></div>
            <div class="doc-sub">{{ __('Issued') }}: {{ $authorization->created_at?->isoFormat('DD-MMM-YYYY') }}</div>
        </td>
    </tr>
</table>
<div class="doc-accent">&nbsp;</div>

<p class="para"><b>To whom it may concern,</b></p>
<p class="para">
    {{ $companyName }} confirms that the driver named below works with the company and is authorized
    to meet, receive and transport its passengers on the company's behalf during the period shown.
</p>
<p class="para-ar">تخويل سائق</p>

<table class="who">
    <tr><td class="k">{{ __('Driver name') }}</td><td>{{ $driver->name }}</td></tr>
    @if (trim((string) $driver->cpr) !== '')
        <tr><td class="k">{{ __('CPR / ID') }}</td><td>{{ $driver->cpr }}</td></tr>
    @endif
    @if (trim((string) $driver->license_no) !== '')
        <tr><td class="k">{{ __('Licence no.') }}</td><td>{{ $driver->license_no }}</td></tr>
    @endif
    @if (trim((string) $driver->nationality) !== '')
        <tr><td class="k">{{ __('Nationality') }}</td><td>{{ $driver->nationality }}</td></tr>
    @endif
    @if (trim((string) $driver->phone) !== '')
        <tr><td class="k">{{ __('Phone') }}</td><td>{{ $driver->phone }}</td></tr>
    @endif
</table>

<table class="valid">
    <tr>
        <td style="border-right: 2px solid #eab308">
            <div class="cap">VALID FROM</div>
            <div class="date">{{ $authorization->valid_from->isoFormat('DD-MMM-YYYY') }}</div>
        </td>
        <td>
            <div class="cap">VALID UNTIL</div>
            <div class="date">{{ $authorization->valid_until->isoFormat('DD-MMM-YYYY') }}</div>
        </td>
    </tr>
</table>

<p class="note">This authorization is for the named driver only and is not valid after the date above.</p>

<table class="sign">
    <tr>
        <td><div class="line">{{ __('For') }} {{ $companyName }}</div></td>
        <td style="text-align:right"><div class="line" style="margin-left:auto; text-align:left">{{ __('Signature & stamp') }}</div></td>
    </tr>
</table>

</body>
</html>
