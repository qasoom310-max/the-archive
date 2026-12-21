@php
    use Modules\Rental\Models\RentalOrder;

    /** @var RentalOrder $order */
    $cust = $order->customer;
    $veh = $order->vehicle;

    // Plain digits (the form already prints "BD"), but at the currency's own
    // precision — this was hard-coded to 3 decimals against the 2-decimal policy.
    $decimals = \App\Erp\Money\Currencies::active()->decimals;
    $money = static fn ($v): string => number_format((float) $v, $decimals);
    $intf = static fn ($v): string => $v === null || $v === '' ? '' : number_format((float) $v);

    $od = $order->order_date;
    $carType = trim(($veh?->make ?? '') . ' ' . ($veh?->model ?? ''));
    if ($carType === '') { $carType = (string) ($veh?->name ?? ''); }

    // 24-hour clock: "Date / Time out" has room for 16 characters, not 19.
    $timeOut = $order->started_at
        ? $order->started_at->format('d-m-Y H:i')
        : trim(($order->start_date?->format('d-m-Y') ?? '') . ' ' . ($order->hired_time ?? ''));
    $timeIn = $order->returned_at?->format('d-m-Y H:i') ?? '';

    $kmOut = $order->handover_km ?? $order->pickup_mileage;
    $kmIn = $order->return_km;
    $kmUsed = ($kmOut !== null && $kmIn !== null) ? max(0, (int) $kmIn - (int) $kmOut) : null;

    // Daily / weekly / monthly rate goes in its matching row.
    $rate = (float) $order->rate;
    $rateDay = $order->rate_type === 'daily' ? $rate : null;
    $rateWeek = $order->rate_type === 'weekly' ? $rate : null;
    $rateMonth = $order->rate_type === 'monthly' ? $rate : null;

    // The date boxes take one digit each (DD MM YYYY).
    $dateDigits = $od ? str_split($od->format('dmY')) : [];
    $dateLeft = [137.7, 143.8, 149.6, 155.4, 161.2, 166.8, 171.8, 176.8];

    // Each field: [top_mm, left_mm, value, align(l|r), font pt (optional)].
    // 'r' = left_mm is where the text ENDS. Positions were measured on
    // 2026-12-21 from a scan of a real print on the WANAAN continuous form
    // (same printer, same browser settings), so they hold the printer's own
    // offset. Append ?grid=1 to see them; nudge here if the paper changes.
    $F = [
        // Agreement number — the clear space under the title
        [25.1, 96, $order->reference, 'l'],
        // Customer
        [32.8, 27.2, $cust?->name, 'l'],
        [40.3, 30.7, $cust?->address ? \Illuminate\Support\Str::limit(trim((string) preg_replace('/\s+/', ' ', (string) $cust->address)), 60, '') : null, 'l'],
        [46.9, 29, $order->phone ?: ($cust?->phone), 'l'],
        // Charges table (BHD column, ending inside the box)
        [63.7, 74.9, $rateDay !== null ? $money($rateDay) : null, 'r'],
        [71, 74.9, $rateWeek !== null ? $money($rateWeek) : null, 'r'],
        [78.4, 74.9, $rateMonth !== null ? $money($rateMonth) : null, 'r'],
        [100.8, 74.9, $money($order->subtotal), 'r'],
        [106.8, 55.4, $intf($veh?->next_maintenance_mileage), 'l'],
        // Right column — licence + vehicle
        [53.2, 125.1, $cust?->license_no, 'l'],
        [69.6, 115.8, $carType, 'l'],
        [74.7, 109.9, $veh?->plate_no, 'l'],
        [79.8, 119.8, $timeOut, 'l'],
        [85.1, 117.8, $timeIn, 'l'],
        [100.7, 122, $order->additional_driver, 'l'],
        [106.4, 124.8, $order->additional_driver_license, 'l'],
        // Deposit (small: its cell is nearly full) / payment / KM
        [121.4, 119, (float) $order->deposit > 0 ? number_format((float) $order->deposit, $decimals, '.', '') : null, 'l', 8.5],
        [126.4, 132.2, __(ucfirst((string) ($order->payment_type ?? ''))), 'l'],
        [131.8, 109.9, $intf($kmOut), 'l'],
        [131.8, 142.3, $intf($kmIn), 'l'],
        [131.8, 178, $kmUsed !== null ? (string) $kmUsed : null, 'l'],
    ];
    foreach ($dateDigits as $i => $digit) {
        $F[] = [33.4, $dateLeft[$i], $digit, 'l'];
    }
@endphp
<!doctype html>
<html @if (app()->getLocale() === 'ar') dir="ltr" @endif>
<head>
    <meta charset="utf-8">
    <title>{{ $order->reference }} · {{ __('Agreement') }}</title>
    <style>
        @page { size: A4; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { background: #e5e7eb; font-family: "Courier New", monospace; }
        .page {
            position: relative;
            width: 210mm; height: 297mm;
            margin: 12px auto;
            background: #fff;
            color: #111;
            font-size: 10.5pt;
            box-shadow: 0 1px 6px rgba(0,0,0,.15);
            overflow: hidden;
        }
        .f { position: absolute; white-space: nowrap; line-height: 1; }
        .toolbar {
            position: sticky; top: 0; z-index: 50;
            display: flex; gap: 10px; align-items: center; justify-content: center;
            padding: 10px; background: #1f2937; color: #fff; font-family: system-ui, sans-serif; font-size: 13px;
        }
        .toolbar a, .toolbar button {
            font: inherit; cursor: pointer; text-decoration: none;
            border: 0; border-radius: 6px; padding: 7px 14px;
            background: #facc15; color: #111;
        }
        .toolbar a.ghost { background: transparent; color: #cbd5e1; }
        /* Calibration aids */
        .grid line { stroke: #cbd5e1; stroke-width: .2; }
        .grid .major { stroke: #93c5fd; }
        .grid text { fill: #60a5fa; font: 3px system-ui; }
        .cal .f { outline: .2mm dotted #ef4444; min-width: 6mm; min-height: 4mm; }
        @media print {
            body { background: #fff; }
            .page { margin: 0; box-shadow: none; }
            .toolbar { display: none; }
            .grid, .cal-note { display: none; }
        }
    </style>
</head>
<body @unless ($calibrate) onload="window.print()" @endunless>
    <div class="toolbar">
        <button onclick="window.print()">{{ __('Print agreement') }}</button>
        @if ($calibrate)
            <a class="ghost" href="{{ url('/app/rental/order/' . $order->id . '/agreement') }}">{{ __('Hide grid') }}</a>
            <span style="color:#cbd5e1">{{ __('Grid = 10 mm. Tell me the mm offset for any value that’s off.') }}</span>
        @else
            <a class="ghost" href="{{ url('/app/rental/order/' . $order->id . '/agreement') }}?grid=1">{{ __('Calibration grid') }}</a>
        @endif
    </div>

    <div class="page {{ $calibrate ? 'cal' : '' }}">
        @if ($calibrate)
            <svg class="grid" width="210mm" height="297mm" viewBox="0 0 210 297" style="position:absolute;inset:0">
                @for ($x = 0; $x <= 210; $x += 10)
                    <line class="{{ $x % 50 === 0 ? 'major' : '' }}" x1="{{ $x }}" y1="0" x2="{{ $x }}" y2="297"/>
                    @if ($x % 50 === 0)<text x="{{ $x + 0.5 }}" y="4">{{ $x }}</text>@endif
                @endfor
                @for ($y = 0; $y <= 297; $y += 10)
                    <line class="{{ $y % 50 === 0 ? 'major' : '' }}" x1="0" y1="{{ $y }}" x2="210" y2="{{ $y }}"/>
                    @if ($y % 50 === 0)<text x="1" y="{{ $y + 3 }}">{{ $y }}</text>@endif
                @endfor
            </svg>
        @endif

        @foreach ($F as $field)
            @php
                [$top, $left, $value, $align] = $field;
                $pt = $field[4] ?? null;
            @endphp
            @if ($value !== null && $value !== '')
                <span class="f" style="top:{{ $top }}mm; left:{{ $left }}mm;@if($align === 'r') transform:translateX(-100%);@endif @if($pt) font-size:{{ $pt }}pt;@endif">{{ $value }}</span>
            @endif
        @endforeach
    </div>
</body>
</html>
