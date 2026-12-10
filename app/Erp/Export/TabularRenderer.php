<?php

declare(strict_types=1);

namespace App\Erp\Export;

use App\Erp\Money\Currencies;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The one CSV/Excel/PDF/Print engine behind every export in the app.
 *
 * Extracted out of {@see \App\Http\Controllers\ListExportController} so a
 * bespoke hand-written list (the booking queue's shape, generalised) gets the
 * same four formats without re-writing the fputcsv/PhpSpreadsheet/DomPDF
 * plumbing per screen — only WHAT the rows are differs screen to screen, never
 * how they are turned into a file. Every caller hands over rows already built
 * (headings + formatted string cells), so this class knows nothing about any
 * particular model.
 */
final class TabularRenderer
{
    /**
     * @param  array<string, string>  $headings  field => label, in column order
     * @param  iterable<array<string, string>>  $rows
     */
    public function csv(array $headings, iterable $rows, string $filenameBase): StreamedResponse
    {
        $rows = $this->withCurrencyNote($headings, $rows);
        $display = Currencies::display();

        // Streamed after the response leaves the controller, so the currency
        // in force now is carried into the stream.
        $write = function () use ($rows, $headings): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            // Excel opens UTF-8 CSV as mojibake without a BOM — matters here
            // since names and addresses are often Arabic.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_values($headings));
            foreach ($rows as $row) {
                fputcsv($out, $this->line($row, $headings));
            }
            fclose($out);
        };

        return \response()->streamDownload(static function () use ($display, $write): void {
            Currencies::showingIn($display, $write);
        }, $filenameBase . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  array<string, string>  $headings
     * @param  iterable<array<string, string>>  $rows
     */
    public function excel(array $headings, iterable $rows, string $filenameBase): StreamedResponse
    {
        $rows = $this->withCurrencyNote($headings, $rows);
        $display = Currencies::display();

        $write = function () use ($rows, $headings): void {
            $book = new Spreadsheet();
            $sheet = $book->getActiveSheet();
            self::writeRow($sheet, array_values($headings), 1);

            $line = 2;
            foreach ($rows as $row) {
                self::writeRow($sheet, $this->line($row, $headings), $line);
                $line++;
            }

            $sheet->getStyle('A1:' . $sheet->getHighestColumn() . '1')->getFont()->setBold(true);
            foreach (range('A', $sheet->getHighestColumn()) as $column) {
                $sheet->getColumnDimension($column)->setAutoSize(true);
            }

            (new Xlsx($book))->save('php://output');
            // Spreadsheets hold their sheets in memory until released.
            $book->disconnectWorksheets();
        };

        return \response()->streamDownload(static function () use ($display, $write): void {
            Currencies::showingIn($display, $write);
        }, $filenameBase . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @param  array<string, string>  $headings
     * @param  list<array<string, string>>  $rows
     */
    public function pdf(array $headings, array $rows, string $title, string $filenameBase): Response
    {
        // Landscape whenever there are enough columns that portrait would
        // squeeze them past reading size.
        $paper = count($headings) > 6 ? 'landscape' : 'portrait';

        return Pdf::loadView('exports.list-print', [
            'rows' => $rows,
            'headings' => $headings,
            'title' => $title,
            'forPdf' => true,
            // Under the table, not in a cell: a long line in a cell widens its column.
            'currencyNote' => Currencies::display()?->note(),
        ])->setPaper('a4', $paper)->download($filenameBase . '.pdf');
    }

    /**
     * @param  array<string, string>  $headings
     * @param  list<array<string, string>>  $rows
     */
    public function print(array $headings, array $rows, string $title): View
    {
        return \view('exports.list-print', [
            'rows' => $rows,
            'headings' => $headings,
            'title' => $title,
            'forPdf' => false,
            'currencyNote' => Currencies::display()?->note(),
        ]);
    }

    /**
     * One spreadsheet row, every cell as what it is. Text that starts with
     * "=" is written as text: the spreadsheet library otherwise takes it for
     * a formula, so a note such as "== VIP ==" made the whole download fail,
     * and a crafted one would run as a live formula on the reader's machine.
     *
     * @param  list<string|int|float|null>  $values
     */
    public static function writeRow(Worksheet $sheet, array $values, int $row): void
    {
        foreach ($values as $i => $value) {
            $cell = Coordinate::stringFromColumnIndex($i + 1) . $row;

            if (is_string($value) && str_starts_with($value, '=')) {
                $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
            } else {
                $sheet->setCellValue($cell, $value);
            }
        }
    }

    /**
     * The rows, plus one last line saying which currency and rate the amounts
     * are in, when the download was asked for in another currency. Written
     * into the first column of a CSV or Excel sheet; the PDF and Print views
     * put it under the table instead.
     *
     * @param  array<string, string>  $headings
     * @param  iterable<array<string, string>>  $rows
     * @return iterable<array<string, string>>
     */
    private function withCurrencyNote(array $headings, iterable $rows): iterable
    {
        $display = Currencies::display();
        $first = array_key_first($headings);
        if ($display === null || $first === null) {
            return $rows;
        }

        $note = [$first => $display->note()];

        if (is_array($rows)) {
            return [...array_values($rows), $note];
        }

        return (static function () use ($rows, $note): \Generator {
            yield from $rows;
            yield $note;
        })();
    }

    /**
     * One row in heading order, so every format lines up with its header.
     *
     * @param  array<string, string>  $row
     * @param  array<string, string>  $headings
     * @return list<string>
     */
    private function line(array $row, array $headings): array
    {
        $out = [];
        foreach (array_keys($headings) as $key) {
            $out[] = self::inertCsvCell($row[$key] ?? '');
        }

        return $out;
    }

    /**
     * A typed note such as "=HYPERLINK(…)" would run as a formula when the
     * CSV is opened in Excel. A leading quote keeps it as text. "+" and "-"
     * are only treated as a formula when the cell carries a call or a pipe,
     * so negative amounts like "-5.00 BD" are left exactly as they were.
     */
    private static function inertCsvCell(string $value): string
    {
        $first = substr($value, 0, 1);
        $risky = in_array($first, ['=', '@', "\t", "\r"], true)
            || (in_array($first, ['+', '-'], true) && preg_match('/[(|!]/', $value) === 1);

        return $risky ? "'" . $value : $value;
    }
}
