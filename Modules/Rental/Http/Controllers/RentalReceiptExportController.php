<?php

declare(strict_types=1);

namespace Modules\Rental\Http\Controllers;

use App\Erp\Export\Concerns\GuardsExport;
use App\Erp\Export\TabularRenderer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Rental\Services\RentalReceiptRows;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads of the receipts list: CSV, Excel, PDF and a printable view — all
 * four from the SAME filtered rows as {@see RentalReceiptRows}.
 */
final class RentalReceiptExportController
{
    use GuardsExport;

    public function __construct(private readonly RentalReceiptRows $rows, private readonly TabularRenderer $renderer) {}

    public function csv(Request $request): StreamedResponse
    {
        $this->authorizeExport('rental.receipt');

        return $this->renderer->csv($this->rows->headings(), $this->rowsFor($request), $this->exportFilename('rental-receipts'));
    }

    public function excel(Request $request): StreamedResponse
    {
        $this->authorizeExport('rental.receipt');

        return $this->renderer->excel($this->rows->headings(), $this->rowsFor($request), $this->exportFilename('rental-receipts'));
    }

    public function pdf(Request $request): Response
    {
        $this->authorizeExport('rental.receipt');

        return $this->renderer->pdf($this->rows->headings(compact: true), $this->rowsFor($request), __('Receipts'), $this->exportFilename('rental-receipts'));
    }

    public function print(Request $request): View
    {
        $this->authorizeExport('rental.receipt');

        return $this->renderer->print($this->rows->headings(compact: true), $this->rowsFor($request), __('Receipts'));
    }

    /**
     * The same rows the screen shows: search, method, paid-date range and
     * who entered it all ride along, narrowed to the ticked rows if any.
     *
     * @return list<array<string, string>>
     */
    private function rowsFor(Request $request): array
    {
        return $this->rows->all(
            (string) $request->query('q', ''),
            $this->ids($request),
            (string) $request->query('method', ''),
            (string) $request->query('from', ''),
            (string) $request->query('to', ''),
            (string) $request->query('prepared_by', ''),
        );
    }

    /**
     * The ticked rows, as `?ids=3,7,12`; empty (or junk) = the whole list.
     *
     * @return list<int>
     */
    private function ids(Request $request): array
    {
        $raw = $request->query('ids');
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        return array_values(array_unique(array_map('intval', array_filter(explode(',', $raw), 'is_numeric'))));
    }
}
