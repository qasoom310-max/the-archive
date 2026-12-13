{{-- Welcome paper — what the driver holds up at arrivals. A4 landscape, one
     page: the passenger's name as big as it fits, the flight number under it.
     Table layout with fixed heights because DomPDF has no flexbox. --}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $pax }}</title>
    <style>
        @page { margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: 'DejaVu Sans', sans-serif; color: #0b1220; }
        table { border-collapse: collapse; width: 100%; }
        .band { background: #0b1220; height: 118px; }
        .band td { vertical-align: middle; padding: 0 44px; }
        .chip { display: inline-block; background: #ffffff; padding: 9px 18px; border-radius: 7px; line-height: 0; }
        .brand { display: inline-block; background: #ffffff; color: #0b1220; padding: 12px 22px; font-size: 26px; font-weight: bold; letter-spacing: 1px; border-radius: 7px; }
        .welcome { text-align: right; color: #eab308; font-size: 40px; font-weight: bold; letter-spacing: 6px; }
        .welcome-ar { text-align: right; color: #ffffff; font-size: 22px; margin-top: 2px; }
        .seam { height: 8px; background: #eab308; font-size: 0; line-height: 0; }
        .stage td { height: 622px; vertical-align: middle; text-align: center; padding: 0 60px; }
        .name { font-weight: bold; line-height: 1.12; letter-spacing: 1px; }
        .flight-label { margin-top: 34px; font-size: 17px; font-weight: bold; letter-spacing: 5px; color: #64748b; }
        .flight { display: inline-block; margin-top: 8px; background: #0b1220; color: #ffffff; font-size: 54px; font-weight: bold; letter-spacing: 5px; padding: 6px 38px 10px; border-radius: 12px; border-bottom: 6px solid #eab308; }
        .foot { background: #0b1220; height: 44px; }
        .foot td { vertical-align: middle; text-align: center; color: #cbd5e1; font-size: 13px; letter-spacing: 3px; }
    </style>
</head>
<body>
<table class="band">
    <tr>
        <td style="width:50%">
            @if ($logoPath)
                <div class="chip"><img src="{{ $logoPath }}" style="height:62px" alt="{{ $companyName }}"></div>
            @else
                <div class="brand">{{ $companyName }}</div>
            @endif
        </td>
        <td>
            <div class="welcome">WELCOME</div>
            <div class="welcome-ar">أهلاً وسهلاً</div>
        </td>
    </tr>
</table>
<div class="seam">&nbsp;</div>
<table class="stage">
    <tr>
        <td>
            <div class="name" style="font-size: {{ $size }}px">{{ $pax }}</div>
            @if ($flight !== '')
                <div class="flight-label">FLIGHT</div>
                <div class="flight">{{ $flight }}</div>
            @endif
        </td>
    </tr>
</table>
<table class="foot">
    <tr><td>{{ mb_strtoupper($companyName) }}</td></tr>
</table>
</body>
</html>
