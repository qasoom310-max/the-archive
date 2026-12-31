<?php

declare(strict_types=1);

namespace Modules\Limousine\Http\Controllers;

use App\Erp\Export\TabularRenderer;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\LimoStatement;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Download a customer's statement of account for a date range, as a PDF or
 * as an Excel file.
 *
 * Staff-only, like every other document here: the office sends it, the customer
 * does not fetch it. The range comes off the query string so the same link works
 * from the account page and from a saved bookmark.
 *
 * Both files are written from one {@see LimoStatement::build()} and the same
 * {@see LimoStatement::cells()}, so they cannot show different figures.
 */
final class LimoStatementController
{
    public function __invoke(int $customer, Request $request, LimoStatement $statements): Response
    {
        [$model, $data] = $this->data($customer, $request, $statements);

        return response($statements->render($data), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $statements->filename($model) . '"',
        ]);
    }

    public function excel(int $customer, Request $request, LimoStatement $statements): StreamedResponse
    {
        [$model, $data] = $this->data($customer, $request, $statements);

        return response()->streamDownload(function () use ($data): void {
            $book = $this->workbook($data);
            (new Xlsx($book))->save('php://output');
            // Spreadsheets hold their sheets in memory until released.
            $book->disconnectWorksheets();
        }, $statements->filename($model, 'xlsx'), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * The statement as a workbook: the ledger with its summary, then the
     * reconciliation on a sheet of its own.
     *
     * @param  array<string, mixed>  $data
     */
    public function workbook(array $data): Spreadsheet
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr((string) __('Statement'), 0, 31));

        $from = LimoStatement::day($data['from']);
        $to = LimoStatement::day($data['to']);
        $row = 1;
        TabularRenderer::writeRow($sheet, [(string) __('Statement of account'), (string) $data['customer']->name], $row++);
        TabularRenderer::writeRow($sheet, [(string) __('Period'), $from === '' && $to === '' ? (string) __('All time') : ($from . ' — ' . $to)], $row++);
        TabularRenderer::writeRow($sheet, [(string) __('Status'), (string) $data['statusLabel']], $row++);
        $row++;

        $headRow = $row;
        TabularRenderer::writeRow($sheet, LimoStatement::headings(), $row++);
        TabularRenderer::writeRow($sheet, [(string) __('Opening balance'), '', '', '', '', '', '', null, null, (float) $data['opening']], $row++);
        foreach ($data['lines'] as $line) {
            TabularRenderer::writeRow($sheet, LimoStatement::cells($line), $row++);
        }
        TabularRenderer::writeRow($sheet, [(string) __('Closing balance'), '', '', '', '', '', '', (float) $data['charged'], round((float) $data['paid'] + (float) $data['credited'], 3), (float) $data['closing']], $row++);
        $sheet->getStyle('A' . $headRow . ':J' . $headRow)->getFont()->setBold(true);
        $sheet->getStyle('H' . ($headRow + 1) . ':J' . $row)->getNumberFormat()->setFormatCode('#,##0.000');

        $row++;
        $summaryStart = $row;
        foreach ([
            [__('Total opening balance'), $data['opening']],
            [__('Total charges'), $data['charged']],
            [__('Total payments'), $data['paid']],
            [__('Total credit notes and adjustments'), $data['credited']],
            [__('Closing outstanding balance'), $data['outstanding']],
            [__('Available customer credit'), $data['customerCredit']],
        ] as [$label, $value]) {
            TabularRenderer::writeRow($sheet, [(string) $label, (float) $value], $row++);
        }
        $sheet->getStyle('B' . $summaryStart . ':B' . $row)->getNumberFormat()->setFormatCode('#,##0.000');
        if ($data['needsReconciliation']) {
            TabularRenderer::writeRow($sheet, [(string) __('Reconciliation needed: there are payments not matched to an invoice. See the list below.')], ++$row);
        }
        $this->autosize($sheet);

        $this->reconciliationSheet($book->createSheet(), $data['reconciliation']);
        $book->setActiveSheetIndex(0);

        return $book;
    }

    /** @param array<string, mixed> $rec */
    private function reconciliationSheet(Worksheet $sheet, array $rec): void
    {
        $sheet->setTitle(mb_substr((string) __('Reconciliation'), 0, 31));
        $row = 1;

        TabularRenderer::writeRow($sheet, [(string) __('Unmatched invoices'), (string) __('Trip / Booking'), (string) __('Invoice date'), (string) __('Due date'), (string) __('Total'), (string) __('Paid'), (string) __('Still owed'), (string) __('Status')], $row);
        $sheet->getStyle('A' . $row . ':H' . $row)->getFont()->setBold(true);
        $row++;
        foreach ($rec['openInvoices'] as $line) {
            TabularRenderer::writeRow($sheet, [
                $line['reference'], $line['booking'], LimoStatement::day($line['issued']), LimoStatement::day($line['due']),
                $line['total'], $line['paid'], $line['owed'],
                $line['overdue'] ? (string) __('Overdue :days days', ['days' => $line['days']]) : ($line['paid'] > 0 ? (string) __('Partially paid') : (string) __('Unpaid')),
            ], $row++);
        }

        $row++;
        TabularRenderer::writeRow($sheet, [(string) __('Payments not matched to an invoice'), (string) __('Payment date'), (string) __('Method'), (string) __('Note'), (string) __('Amount')], $row);
        $sheet->getStyle('A' . $row . ':E' . $row)->getFont()->setBold(true);
        $row++;
        /** @var LimoReceipt $receipt */
        foreach ($rec['unallocated'] as $receipt) {
            TabularRenderer::writeRow($sheet, [
                (string) $receipt->reference, LimoStatement::day($receipt->date),
                \App\Erp\Views\ValueFormat::paymentMethod($receipt->method), (string) $receipt->notes, (float) $receipt->amount,
            ], $row++);
        }

        if (count($rec['overpaid']) > 0) {
            $row++;
            TabularRenderer::writeRow($sheet, [(string) __('Invoices paid more than they charge'), (string) __('Total'), (string) __('Paid'), (string) __('Paid over')], $row);
            $sheet->getStyle('A' . $row . ':D' . $row)->getFont()->setBold(true);
            $row++;
            foreach ($rec['overpaid'] as $line) {
                TabularRenderer::writeRow($sheet, [$line['reference'], $line['total'], $line['paid'], $line['excess']], $row++);
            }
        }

        if (count($rec['uninvoiced']) > 0) {
            $row++;
            TabularRenderer::writeRow($sheet, [(string) __('Trips not invoiced yet'), (string) __('Still owed')], $row);
            $sheet->getStyle('A' . $row . ':B' . $row)->getFont()->setBold(true);
            $row++;
            foreach ($rec['uninvoiced'] as $line) {
                TabularRenderer::writeRow($sheet, [$line['label'], $line['owed']], $row++);
            }
        }

        $this->autosize($sheet);
    }

    private function autosize(Worksheet $sheet): void
    {
        foreach (range('A', $sheet->getHighestColumn()) as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
    }

    /**
     * @return array{0: LimoCustomer, 1: array<string, mixed>}
     */
    private function data(int $customer, Request $request, LimoStatement $statements): array
    {
        app(AccessControl::class)->authorize(Auth::user(), 'limousine.customer', Permission::Read);

        $model = LimoCustomer::query()->findOrFail($customer);

        return [$model, $statements->build(
            $model,
            (string) $request->query('from', ''),
            (string) $request->query('to', ''),
        )];
    }
}
