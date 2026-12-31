{{-- Statement of account. Table layout with inline styles because DomPDF
     supports neither flexbox nor grid. Landscape: ten columns do not fit
     across a portrait page.

     Every charge and every payment in date order with a running balance, so
     the customer's accounts department can tick it against their own ledger
     line by line. The cells come from LimoStatement::cells(), the same as the
     Excel copy, so the two can never print different figures. --}}
@php
    use App\Erp\Views\ValueFormat;
    use Modules\Limousine\Services\LimoStatement;

    $statusTone = [
        LimoStatement::STATUS_PAID => '#047857',
        LimoStatement::STATUS_CREDIT => '#1d4ed8',
        LimoStatement::STATUS_OVERDUE => '#b91c1c',
        LimoStatement::STATUS_PARTIAL => '#b45309',
        LimoStatement::STATUS_UNPAID => '#b91c1c',
    ][$status] ?? '#334155';
    $rec = $reconciliation;
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ __('Statement of account') }} — {{ $customer->name }}</title>
    <x-pdf-styles />
    <style>
        @page { margin: 26px 28px 60px; }
        .ledger th { font-size: 8px; }
        .ledger td { font-size: 8.5px; }
        /* `.ledger th` is the more specific selector, so without this the
           money HEADINGS stayed left-aligned over right-aligned figures and
           no column read as a column. */
        .ledger th.num { text-align: right; }
        .ledger .open td { background: #f8fafc; font-weight: bold; }
        .ledger .close td { border-top: 2px solid {{ \App\Erp\Branding\DocumentBrand::accent() }}; font-weight: bold; font-size: 10px; }
        .ledger .credit-line td { color: #1d4ed8; }
        .summary td { padding: 3px 6px; font-size: 10px; }
        .summary td.num { text-align: right; font-weight: bold; }
        .status-chip { display: inline-block; padding: 2px 8px; border-radius: 3px; color: #fff; font-weight: bold; font-size: 9px; text-transform: uppercase; }
        h3.section { font-size: 11px; margin: 16px 0 4px; }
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
            <div class="doc-title">{{ __('Statement of account') }}</div>
            <div class="doc-ref">{{ __('Account') }}: <b>{{ $customer->name }}</b></div>
            <div class="doc-sub">
                {{ __('Period') }}:
                @if ($from || $to)
                    {{ $from?->isoFormat('DD-MMM-YYYY') ?? '…' }} — {{ $to?->isoFormat('DD-MMM-YYYY') ?? '…' }}
                @else
                    {{ __('All time') }}
                @endif
                · {{ __('Issued') }} {{ now()->isoFormat('DD-MMM-YYYY') }}
            </div>
            <div style="margin-top:4px"><span class="status-chip" style="background:{{ $statusTone }}" data-statement-status="{{ $status }}">{{ $statusLabel }}</span></div>
        </td>
    </tr>
</table>
<div class="doc-accent">&nbsp;</div>

@if ($customer->phone)
    <table class="doc-meta">
        <tr><td class="k" style="width:80px">{{ __('Phone') }}</td><td class="v">{{ $customer->phone }}</td></tr>
    </table>
@endif

<table class="doc-table ledger" style="margin-top:12px">
    <thead>
    <tr>
        @foreach (LimoStatement::headings() as $i => $heading)
            <th @class(['num' => $i >= 7])>{{ $heading }}</th>
        @endforeach
    </tr>
    </thead>
    <tbody>
    {{-- Without this a statement for one month would read as though the
         account opened that morning at zero. --}}
    <tr class="open">
        <td colspan="9">{{ __('Opening balance') }}</td>
        <td class="num">{{ ValueFormat::money($opening) }}</td>
    </tr>

    @forelse ($lines as $line)
        @php $cells = LimoStatement::cells($line); @endphp
        <tr @class(['credit-line' => $line['kind'] === 'credit'])>
            @foreach ($cells as $i => $cell)
                @if ($i >= 7)
                    <td class="num">{{ $cell === null ? '' : ValueFormat::money((float) $cell) }}</td>
                @else
                    <td>{{ $cell }}</td>
                @endif
            @endforeach
        </tr>
    @empty
        <tr><td colspan="10" style="padding:16px 4px; text-align:center" class="muted">{{ __('Nothing on this account for the period.') }}</td></tr>
    @endforelse

    <tr class="close">
        <td colspan="7">{{ __('Closing balance') }}</td>
        <td class="num">{{ ValueFormat::money($charged) }}</td>
        <td class="num">{{ ValueFormat::money(round($paid + $credited, 3)) }}</td>
        <td class="num {{ $closing > 0 ? 'owed' : 'settled' }}">{{ ValueFormat::money($closing) }}</td>
    </tr>
    </tbody>
</table>

{{-- The figures an accounts department ticks first. --}}
<table style="width:100%; margin-top:12px">
    <tr>
        <td style="width:50%; vertical-align:top">
            <table class="summary" style="width:100%; border:1px solid #e2e8f0" data-statement-summary>
                <tr><td>{{ __('Total opening balance') }}</td><td class="num">{{ ValueFormat::money($opening) }}</td></tr>
                <tr><td>{{ __('Total charges') }}</td><td class="num">{{ ValueFormat::money($charged) }}</td></tr>
                <tr><td>{{ __('Total payments') }}</td><td class="num">{{ ValueFormat::money($paid) }}</td></tr>
                <tr><td>{{ __('Total credit notes and adjustments') }}</td><td class="num">{{ ValueFormat::money($credited) }}</td></tr>
                <tr><td><b>{{ __('Closing outstanding balance') }}</b></td><td class="num owed">{{ ValueFormat::money($outstanding) }}</td></tr>
                <tr><td><b>{{ __('Available customer credit') }}</b></td><td class="num" style="color:#1d4ed8">{{ ValueFormat::money($customerCredit) }}</td></tr>
            </table>
        </td>
        <td style="width:50%; vertical-align:top; padding-left:14px">
            @if ($needsReconciliation)
                <p class="owed"><b>{{ __('Reconciliation needed: there are payments not matched to an invoice. See the list below.') }}</b></p>
            @endif
            @if ($customerCredit > 0)
                <p style="color:#1d4ed8"><b>{{ __('Customer credit available: :amount. It can be applied to future invoices.', ['amount' => ValueFormat::money($customerCredit)]) }}</b></p>
            @elseif ($outstanding > 0)
                <p class="owed"><b>{{ __('Amount due') }}: {{ ValueFormat::money($outstanding) }}</b></p>
                @if ($rec['overdue'] > 0)
                    <p class="owed">{{ __('Overdue') }}: {{ ValueFormat::money($rec['overdue']) }}</p>
                @endif
            @elseif (! $needsReconciliation)
                <p class="settled"><b>{{ __('Account settled — nothing outstanding.') }}</b></p>
            @endif
        </td>
    </tr>
</table>

{{-- What does not match up yet. --}}
@if (count($rec['openInvoices']) > 0 || $rec['unallocated']->isNotEmpty() || count($rec['overpaid']) > 0 || count($rec['uninvoiced']) > 0)
    <h3 class="section">{{ __('Reconciliation') }}</h3>

    @if (count($rec['openInvoices']) > 0)
        <table class="doc-table" style="margin-top:4px" data-reconcile-invoices>
            <thead><tr>
                <th>{{ __('Unmatched invoices') }}</th><th>{{ __('Trip / Booking') }}</th><th>{{ __('Invoice date') }}</th><th>{{ __('Due date') }}</th>
                <th class="num">{{ __('Total') }}</th><th class="num">{{ __('Paid') }}</th><th class="num">{{ __('Still owed') }}</th><th>{{ __('Status') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rec['openInvoices'] as $row)
                <tr>
                    <td>{{ $row['reference'] }}</td><td>{{ $row['booking'] }}</td>
                    <td>{{ LimoStatement::day($row['issued']) }}</td><td>{{ LimoStatement::day($row['due']) }}</td>
                    <td class="num">{{ ValueFormat::money($row['total']) }}</td><td class="num">{{ ValueFormat::money($row['paid']) }}</td>
                    <td class="num owed">{{ ValueFormat::money($row['owed']) }}</td>
                    <td>{{ $row['overdue'] ? __('Overdue :days days', ['days' => $row['days']]) : ($row['paid'] > 0 ? __('Partially paid') : __('Unpaid')) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    @if ($rec['unallocated']->isNotEmpty())
        <table class="doc-table" style="margin-top:8px" data-reconcile-receipts>
            <thead><tr>
                <th>{{ __('Payments not matched to an invoice') }}</th><th>{{ __('Payment date') }}</th><th>{{ __('Method') }}</th><th>{{ __('Note') }}</th><th class="num">{{ __('Amount') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rec['unallocated'] as $receipt)
                <tr>
                    <td>{{ $receipt->reference }}</td><td>{{ LimoStatement::day($receipt->date) }}</td>
                    <td>{{ ValueFormat::paymentMethod($receipt->method) }}</td><td>{{ $receipt->notes }}</td>
                    <td class="num">{{ ValueFormat::money((float) $receipt->amount) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    @if (count($rec['overpaid']) > 0)
        <table class="doc-table" style="margin-top:8px">
            <thead><tr><th>{{ __('Invoices paid more than they charge') }}</th><th class="num">{{ __('Total') }}</th><th class="num">{{ __('Paid') }}</th><th class="num">{{ __('Paid over') }}</th></tr></thead>
            <tbody>
            @foreach ($rec['overpaid'] as $row)
                <tr><td>{{ $row['reference'] }}</td><td class="num">{{ ValueFormat::money($row['total']) }}</td><td class="num">{{ ValueFormat::money($row['paid']) }}</td><td class="num">{{ ValueFormat::money($row['excess']) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif

    @if (count($rec['uninvoiced']) > 0)
        <table class="doc-table" style="margin-top:8px">
            <thead><tr><th>{{ __('Trips not invoiced yet') }}</th><th class="num">{{ __('Still owed') }}</th></tr></thead>
            <tbody>
            @foreach ($rec['uninvoiced'] as $row)
                <tr><td>{{ $row['label'] }}</td><td class="num owed">{{ ValueFormat::money($row['owed']) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif
@endif

<x-document-footer />

</body>
</html>
