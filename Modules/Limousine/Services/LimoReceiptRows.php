<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Views\ValueFormat;
use Illuminate\Database\Eloquent\Builder;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Support\LiveEntry;

/**
 * The one definition of a receipts-list row, read by both the screen and its
 * export — sized to this screen's own tab + method + search state. The
 * accountant's grouped "to confirm" view is a presentation of these same
 * rows, so the export reads whichever ones the tab, method and search select.
 */
final class LimoReceiptRows
{
    /**
     * $ids narrows to the ticked rows on the screen; empty = everything the
     * other filters select.
     *
     * @param  list<int>  $ids
     * @return Builder<LimoReceipt>
     */
    public function query(string $tab = '', string $method = '', string $search = '', string $from = '', string $to = '', string $preparedBy = '', bool $onlyLive = false, array $ids = []): Builder
    {
        // Everything the accountant reads off a row to find the money: the
        // invoice with its issue date, and the trip with its date and the
        // client's own PO number (company_reference).
        $query = LimoReceipt::query()->with([
            'customer:id,name',
            'invoice:id,reference,issue_date',
            'booking:id,reference,pickup_at,company_reference',
        ])->orderByDesc('id');

        if ($tab === 'to_confirm') {
            $query->whereNull('confirmed_at');
        } elseif ($tab === 'confirmed') {
            $query->whereNotNull('confirmed_at');
        }

        if (in_array($method, array_column(LimoReceipt::methodOptions(), 'value'), true)) {
            $query->where('method', $method);
        }

        // The receipt's OWN date — the day the money actually changed hands,
        // not the day the row was typed in — so this matches what the office
        // means by "receipts from last week".
        if ($from !== '') {
            $query->whereDate('date', '>=', $from);
        }
        if ($to !== '') {
            $query->whereDate('date', '<=', $to);
        }

        if ($preparedBy !== '') {
            $query->where('prepared_by', $preparedBy);
        }

        if ($ids !== []) {
            $query->whereKey($ids);
        }

        $term = trim($search);
        if ($term !== '') {
            // Whatever the accountant has in hand when hunting for a payment:
            // the receipt or invoice number, the trip number or the client's
            // PO, a word from the notes (a transfer reference), the customer —
            // or the amount itself, as read off the bank statement.
            $query->where(function ($q) use ($term): void {
                $like = "%{$term}%";
                $q->where('reference', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like))
                    ->orWhereHas('invoice', fn ($i) => $i->where('reference', 'like', $like))
                    ->orWhereHas('booking', fn ($b) => $b->where(fn ($w) => $w
                        ->where('reference', 'like', $like)
                        ->orWhere('company_reference', 'like', $like)));

                $amount = str_replace(',', '', $term);
                if (is_numeric($amount)) {
                    $q->orWhere('amount', round((float) $amount, 3));
                }
            });
        }

        // The historical CSV import keeps the old system's own receipt number
        // VERBATIM ("L-RCPT12968"), never the app's own auto-generated
        // "RCP/00042" shape — see LegacyReceiptImporter. That prefix is the
        // one reliable marker: anything else came from the register or the
        // ongoing Import button, i.e. was entered live.
        if ($onlyLive) {
            $query->where('reference', 'not like', 'L-RCPT%')
                ->where('created_at', '>=', LiveEntry::since());
        }

        return $query;
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, string>>
     */
    public function all(string $tab, string $method, string $search, string $from = '', string $to = '', string $preparedBy = '', bool $onlyLive = false, array $ids = []): array
    {
        return $this->query($tab, $method, $search, $from, $to, $preparedBy, $onlyLive, $ids)->get()->map(fn (LimoReceipt $r): array => $this->row($r))->all();
    }

    /**
     * Everyone who has ever raised a receipt by hand or through the register,
     * for the "Created by" filter's options. Distinct names, not user ids — the
     * column is a NAME SNAPSHOT (see {@see LimoReceipt}), so a renamed or
     * deleted account still filters correctly by what is actually stored.
     *
     * @return list<string>
     */
    public function preparers(): array
    {
        return LimoReceipt::query()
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
    public function row(LimoReceipt $receipt): array
    {
        // The first eight keep their headings: ReceiptImporter reads this
        // export back by EXACT heading ("Date", "Created by"…), so renaming
        // one would quietly drop that column on re-import. New columns only
        // ever get new headings.
        return [
            'reference' => (string) ($receipt->reference ?? ''),
            'customer' => (string) ($receipt->customer->name ?? ''),
            'invoice' => (string) ($receipt->invoice->reference ?? ''),
            'invoice_date' => $receipt->invoice?->issue_date?->isoFormat('DD-MMM-YYYY') ?? '',
            'trip' => (string) ($receipt->booking->reference ?? ''),
            'trip_date' => $receipt->booking?->pickup_at?->isoFormat('DD-MMM-YYYY') ?? '',
            'client_ref' => (string) ($receipt->booking->company_reference ?? ''),
            'date' => $receipt->date?->isoFormat('DD-MMM-YYYY') ?? '',
            'method' => ValueFormat::paymentMethod($receipt->method),
            'amount' => ValueFormat::money($receipt->amount),
            'notes' => trim((string) ($receipt->notes ?? '')),
            'confirmed' => $receipt->isConfirmed() ? __('Confirmed') : __('Unconfirmed'),
            'confirmed_by' => (string) ($receipt->confirmed_by ?? ''),
            'statement_date' => $receipt->statement_date?->isoFormat('DD-MMM-YYYY') ?? '',
            'prepared_by' => (string) ($receipt->prepared_by ?? ''),
            'created_at' => $receipt->created_at?->isoFormat('DD-MMM-YYYY HH:mm') ?? '',
        ];
    }

    /**
     * $compact is for PDF and Print: sixteen columns on one A4 page squeeze
     * every cell into a few letters, so the paper copy drops the second-line
     * dates and the confirmation details. CSV and Excel keep every column.
     *
     * @return array<string, string>
     */
    public function headings(bool $compact = false): array
    {
        if ($compact) {
            return array_diff_key($this->headings(), array_flip([
                'invoice_date', 'trip_date', 'confirmed_by', 'statement_date', 'created_at',
            ]));
        }

        return [
            'reference' => __('Reference'), 'customer' => __('Customer'), 'invoice' => __('Invoice'),
            'invoice_date' => __('Invoice date'), 'trip' => __('Trip'), 'trip_date' => __('Trip date'),
            'client_ref' => __('Client ref'),
            'date' => __('Date'), 'method' => __('Method'), 'amount' => __('Amount'), 'notes' => __('Notes'),
            'confirmed' => __('Confirmed'), 'confirmed_by' => __('Confirmed by'), 'statement_date' => __('Statement date'),
            'prepared_by' => __('Created by'), 'created_at' => __('Created at'),
        ];
    }
}
