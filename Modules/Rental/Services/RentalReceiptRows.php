<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use App\Erp\Views\ValueFormat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Modules\Rental\Models\RentalReceipt;

/**
 * The one definition of a receipts-list row, read by both the screen and its
 * export, so the two can never disagree about which rows are in scope.
 */
final class RentalReceiptRows
{
    /**
     * @return Builder<RentalReceipt>
     */
    public function query(string $search = '', string $method = '', string $from = '', string $to = '', string $preparedBy = ''): Builder
    {
        // Everything Accounts reads off a row to find the money: the invoice
        // with its issue date, and the rental behind it with its car and dates.
        // Newest first by the day the money changed hands; receipts of one day
        // in the order they were written.
        $query = RentalReceipt::query()->with([
            'customer:id,name',
            'invoice:id,reference,issue_date,order_id',
            'invoice.order:id,reference,vehicle_id,start_date,end_date',
            'invoice.order.vehicle:id,name,plate_no',
        ])->orderByDesc('date')->orderByDesc('id');

        if (in_array($method, array_column(RentalReceipt::methodOptions(), 'value'), true)) {
            $query->where('method', $method);
        }

        // The receipt's OWN date: the day the money changed hands.
        if ($from !== '') {
            $query->whereDate('date', '>=', $from);
        }
        if ($to !== '') {
            $query->whereDate('date', '<=', $to);
        }

        if ($preparedBy !== '' && $this->hasPreparedBy()) {
            $query->where('prepared_by', $preparedBy);
        }

        $term = trim($search);
        if ($term !== '') {
            // Whatever Accounts has in hand: the receipt, invoice or rental
            // number, the car's plate, a word from the notes (a transfer
            // reference), the customer, or the amount off the bank statement.
            $query->where(function ($q) use ($term): void {
                $like = "%{$term}%";
                $q->where('reference', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like))
                    ->orWhereHas('invoice', fn ($i) => $i->where(fn ($w) => $w
                        ->where('reference', 'like', $like)
                        ->orWhereHas('order', fn ($o) => $o->where(fn ($ow) => $ow
                            ->where('reference', 'like', $like)
                            ->orWhereHas('vehicle', fn ($v) => $v->where('plate_no', 'like', $like))))));

                $amount = str_replace(',', '', $term);
                if (is_numeric($amount)) {
                    $q->orWhere('amount', round((float) $amount, 3));
                }
            });
        }

        return $query;
    }

    /**
     * @param  list<int>  $ids  the rows ticked on screen; empty = the whole list
     * @return list<array<string, string>>
     */
    public function all(string $search, array $ids = [], string $method = '', string $from = '', string $to = '', string $preparedBy = ''): array
    {
        $query = $this->query($search, $method, $from, $to, $preparedBy);
        if ($ids !== []) {
            $query->whereKey($ids);
        }

        return $query->get()->map(fn (RentalReceipt $r): array => $this->row($r))->all();
    }

    /**
     * Everyone who has entered a receipt, for the "Created by" filter.
     *
     * @return list<string>
     */
    public function preparers(): array
    {
        if (! $this->hasPreparedBy()) {
            return [];
        }

        return RentalReceipt::query()
            ->whereNotNull('prepared_by')
            ->where('prepared_by', '!=', '')
            ->distinct()
            ->orderBy('prepared_by')
            ->pluck('prepared_by')
            ->map(static fn (mixed $name): string => (string) $name)
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function row(RentalReceipt $receipt): array
    {
        $order = $receipt->invoice?->order;
        $vehicle = $order?->vehicle;
        $car = trim(($vehicle->plate_no ?? '') . ' ' . ($vehicle !== null && ($vehicle->plate_no ?? '') !== '' ? '· ' : '') . ($vehicle->name ?? ''));

        // The first six keep their headings: ReceiptImporter reads this export
        // back by EXACT heading, so renaming one would drop that column on
        // re-import. New columns only ever get new headings.
        return [
            'reference' => (string) ($receipt->reference ?? ''),
            'customer' => (string) ($receipt->customer->name ?? ''),
            'invoice' => (string) ($receipt->invoice->reference ?? ''),
            'invoice_date' => $receipt->invoice?->issue_date?->isoFormat('DD-MMM-YYYY') ?? '',
            'rental' => (string) ($order->reference ?? ''),
            'car' => $car,
            'rental_dates' => $this->rentalDates($order?->start_date, $order?->end_date),
            'date' => $receipt->date?->isoFormat('DD-MMM-YYYY') ?? '',
            'method' => ValueFormat::paymentMethod($receipt->method),
            'amount' => ValueFormat::money($receipt->amount),
            'notes' => trim((string) ($receipt->notes ?? '')),
            'prepared_by' => (string) ($receipt->prepared_by ?? ''),
            'created_at' => $receipt->created_at?->isoFormat('DD-MMM-YYYY HH:mm') ?? '',
        ];
    }

    /**
     * $compact is for PDF and Print: thirteen columns on one A4 page squeeze
     * every cell into a few letters, so the paper copy drops the secondary
     * dates. CSV and Excel keep every column.
     *
     * @return array<string, string>
     */
    public function headings(bool $compact = false): array
    {
        $all = [
            'reference' => __('Reference'), 'customer' => __('Customer'), 'invoice' => __('Invoice'),
            'invoice_date' => __('Invoice date'), 'rental' => __('Rental'), 'car' => __('Car'),
            'rental_dates' => __('Rental dates'),
            'date' => __('Date'), 'method' => __('Method'), 'amount' => __('Amount'), 'notes' => __('Notes'),
            'prepared_by' => __('Created by'), 'created_at' => __('Created at'),
        ];

        return $compact
            ? array_diff_key($all, array_flip(['invoice_date', 'rental_dates', 'created_at']))
            : $all;
    }

    private function rentalDates(?\Illuminate\Support\Carbon $start, ?\Illuminate\Support\Carbon $end): string
    {
        if ($start === null) {
            return '';
        }

        return $start->isoFormat('DD-MMM-YYYY') . ($end !== null ? ' – ' . $end->isoFormat('DD-MMM-YYYY') : '');
    }

    private function hasPreparedBy(): bool
    {
        // Present once this change's migration has run; a deploy runs the
        // code a moment before it.
        return Schema::hasColumn('rental_receipts', 'prepared_by');
    }
}
