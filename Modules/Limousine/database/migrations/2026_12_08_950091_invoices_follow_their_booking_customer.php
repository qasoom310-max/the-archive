<?php

declare(strict_types=1);

use App\Erp\Activity\ActivityLogger;
use App\Erp\Backup\DatabaseBackup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Support\InvoiceServiceDates;
use Modules\Limousine\Support\LiveEntry;

/**
 * Invoices that stayed under a booking's OLD customer.
 *
 * Changing a booking's customer after its invoice was raised left the invoice
 * (and its receipts) under the customer it was first made for, so the invoice
 * did not come up on the Invoices page when the office searched or billed the
 * new customer (trips 26387, 26402, 26388, 26409, 26239, 26434, 26469, 26237,
 * 26258 were reported). New saves keep them in step (LimoBooking::followCustomer);
 * this moves the ones already out of step.
 *
 * Only bookings entered in this ERP (not imported history) and only invoices
 * not already in a bulk invoice. Then every invoice's service date is worked
 * out again, now from the first trip that was not cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_invoices') || ! Schema::hasTable('limo_bookings')) {
            return;
        }

        $hasBulk = Schema::hasColumn('limo_invoices', 'bulk_invoice_id');
        $rows = DB::table('limo_invoices as i')
            ->join('limo_bookings as b', 'b.id', '=', 'i.booking_id')
            ->whereNotNull('b.customer_id')
            ->whereNull('b.imported_at')
            ->where('b.created_at', '>=', LiveEntry::since())
            ->whereRaw('(i.customer_id IS NULL OR i.customer_id <> b.customer_id)')
            ->when($hasBulk, static fn ($q) => $q->whereNull('i.bulk_invoice_id'))
            ->get(['i.id', 'i.booking_id']);

        if ($rows->isNotEmpty()) {
            app(DatabaseBackup::class)->snapshot();

            $moved = [];
            foreach ($rows as $row) {
                $invoice = LimoInvoice::query()->find((int) $row->id);
                $booking = LimoBooking::query()->find((int) $row->booking_id);
                if ($invoice === null || $booking === null) {
                    continue;
                }
                $old = $invoice->customer_id;
                if ($booking->followCustomer($invoice)) {
                    $moved[] = (string) $invoice->reference . ' (customer ' . ($old ?? 'none') . ' → ' . (int) $booking->customer_id . ')';
                }
            }

            if ($moved !== []) {
                Log::info('Invoices moved to their booking\'s customer', ['invoices' => $moved]);
                app(ActivityLogger::class)->log(
                    'updated',
                    'Limousine invoices',
                    count($moved) . ' invoice(s) moved to their booking\'s customer: ' . implode(', ', $moved),
                );
            }
        }

        InvoiceServiceDates::sync();
    }

    public function down(): void
    {
        // A correction of which customer an invoice bills is not undone by a rollback.
    }
};
