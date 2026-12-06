<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Erp\Vat\VatReturn;
use App\Livewire\Pages\VatReturnPage;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The VAT return as a spreadsheet (CSV): the return lines first, then every
 * document behind them, then what needs attention. Figures only, BHD, three
 * decimals.
 */
final class VatReturnExportController extends Controller
{
    public function __invoke(Request $request): StreamedResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->seesReportPage('vat_return'), 403);

        [$year, $quarter] = VatReturnPage::clamp((int) $request->query('year'), (int) $request->query('quarter'));
        $corrections = VatReturnPage::amount((string) $request->query('corrections', ''));
        $carried = VatReturnPage::amount((string) $request->query('carried', ''));
        $return = new VatReturn($year, $quarter);
        $report = $return->report();
        $n = static fn (float $v): string => number_format($v, 3, '.', '');
        // Text typed by staff (references, names) must not run as a formula when the file is
        // opened in Excel: a cell starting with = + - @ or a tab / carriage return gets a quote.
        $safe = static fn (string $v): string => preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'" . $v : $v;

        return response()->streamDownload(static function () use ($report, $return, $corrections, $carried, $n, $safe): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            // So Excel opens Arabic names correctly.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['VAT return', $return->from->toDateString() . ' to ' . $return->to->toDateString(), 'Due ' . $return->dueDate()->toDateString()]);
            fputcsv($out, ['Line', 'Description', 'Amount (BHD)', 'Adjustment (BHD)', 'VAT amount (BHD)']);
            foreach (VatReturn::SALES_LINES as $key) {
                $l = $report['lines'][$key];
                fputcsv($out, [$l['number'], $l['label'], $n($l['amount']), $n($l['adjustment']), $n($l['vat'])]);
            }
            $t = $report['totals'];
            fputcsv($out, ['7', 'Total sales', $n($t['sales_amount']), $n($t['sales_adjustment']), $n($t['sales_vat'])]);
            foreach (VatReturn::PURCHASE_LINES as $key) {
                $l = $report['lines'][$key];
                fputcsv($out, [$l['number'], $l['label'], $n($l['amount']), $n($l['adjustment']), $n($l['vat'])]);
            }
            fputcsv($out, ['14', 'Total purchases', $n($t['purchases_amount']), $n($t['purchases_adjustment']), $n($t['purchases_vat'])]);
            fputcsv($out, ['15', 'Total VAT due for current period', '', '', $n($t['vat_due'])]);
            fputcsv($out, ['16', 'Corrections from previous period (between BHD ±5,000)', '', '', $n($corrections)]);
            fputcsv($out, ['17', 'VAT credit carried forward from previous period(s)', '', '', $n($carried)]);
            fputcsv($out, ['18', 'Net VAT due (or reclaimed)', '', '', $n(VatReturn::netDue($t['vat_due'], $corrections, $carried))]);

            fputcsv($out, []);
            fputcsv($out, ['Documents']);
            fputcsv($out, ['Line', 'Source', 'Document', 'Date', 'Customer / supplier', 'VAT registered', 'Before VAT (BHD)', 'VAT (BHD)', 'Reversal']);
            foreach (array_merge(VatReturn::SALES_LINES, VatReturn::PURCHASE_LINES) as $key) {
                foreach ($report['lines'][$key]['rows'] as $row) {
                    fputcsv($out, [$report['lines'][$key]['number'], $row['source'], $safe($row['document']), $row['date'] ?? '', $safe($row['customer']), ! empty($row['registered']) ? 'yes' : 'no', $n((float) $row['net']), $n((float) $row['vat']), ! empty($row['adjustment']) ? 'yes' : '']);
                }
            }

            if ($report['attention'] !== []) {
                fputcsv($out, []);
                fputcsv($out, ['Needs attention']);
                foreach ($report['attention'] as $group) {
                    fputcsv($out, [$safe($group['title']), count($group['rows']) . ' document(s)', $n($group['amount']), $n($group['vat']), $safe($group['note'])]);
                    foreach ($group['rows'] as $row) {
                        fputcsv($out, ['', $row['source'], $safe($row['document']), $row['date'] ?? '', $safe($row['customer']), '', $n((float) $row['net']), $n((float) $row['vat'])]);
                    }
                }
            }
            fputcsv($out, []);
            fputcsv($out, ['Accountant to confirm (figures above not changed for these)']);
            foreach (VatReturn::TO_CONFIRM as $point) {
                fputcsv($out, [$point]);
            }
            fclose($out);
        }, "vat-return-{$year}-Q{$quarter}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
