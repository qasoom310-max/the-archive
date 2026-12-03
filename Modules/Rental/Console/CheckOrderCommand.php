<?php

declare(strict_types=1);

namespace Modules\Rental\Console;

use App\Erp\Tenancy\WorkspaceManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Rental\Models\RentalInvoice;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalOrderPayment;
use Modules\Rental\Models\RentalReceipt;

/**
 * Why a Rent A Car order's money looks wrong, without showing the money: how
 * the order, its invoices, receipts, advance changes and payment links agree,
 * as states, counts and "less / equal / more". No amounts, no names, no phone
 * numbers, because the output of the GitHub run that calls it is public.
 * Also lists the last Rent A Car errors in the server log (error type and code
 * line only, never the message, which can hold customer data).
 *
 *   php artisan rental:check-order RO/01677 --workspace=7
 */
final class CheckOrderCommand extends Command
{
    protected $signature = 'rental:check-order {reference : The order number, e.g. RO/01677} {--workspace= : Workspace id (Wanaan is 7)}';

    protected $description = 'Explain a rental order\'s payment state with flags and counts only (no amounts or names).';

    public function handle(WorkspaceManager $workspaces): int
    {
        $option = $this->option('workspace');
        $workspaceId = is_string($option) && $option !== '' ? (int) $option : null;
        if ($workspaceId !== null && $workspaces->findAny($workspaceId) === null) {
            $this->error("Workspace {$workspaceId} does not exist.");

            return self::FAILURE;
        }

        /** @var int $result */
        $result = $workspaces->runFor($workspaceId, fn (): int => $this->report(trim((string) $this->argument('reference'))));
        $this->errorsInLog();

        return $result;
    }

    private function report(string $reference): int
    {
        $order = RentalOrder::query()->where('reference', $reference)->first();
        if ($order === null) {
            $this->warn("Order {$reference}: not found in this database.");

            return self::SUCCESS;
        }

        $total = (float) $order->total;
        $advance = (float) $order->advance_amount;
        $this->info("Order {$reference}");
        $this->line('  State: '.$order->state.' · payment status: '.$order->payment_status.' · payment confirmed: '.($order->payment_confirmed ? 'yes' : 'no'));
        $this->line('  Total above zero: '.$this->yes($total > 0.0005).' · advance (Received) above zero: '.$this->yes($advance > 0.0005).' · balance above zero: '.$this->yes((float) $order->balance > 0.0005));
        $this->line('  Received compared with the total: '.$this->compare($advance, $total));
        $this->line('  Stored balance = total − received: '.$this->yes(abs((float) $order->balance - max(0.0, $total - $advance)) < 0.0005));
        $this->line('  Last changed: '.($order->updated_at?->toDateTimeString() ?? '—'));

        if (Schema::hasTable('rental_order_payments')) {
            $moves = RentalOrderPayment::query()->where('order_id', $order->id)->get();
            $this->line('  Advance changes recorded: '.$moves->count().($moves->isEmpty() ? '' : ' ('.$moves->countBy('kind')->map(fn (int $n, string $k): string => "{$k} {$n}")->implode(', ').')'));
        }

        $invoices = RentalInvoice::query()->where('order_id', $order->id)->orderBy('id')->get();
        $this->line('  Invoices: '.$invoices->count());
        $receiptTotal = 0.0;
        $olderTotal = 0.0;
        foreach ($invoices as $invoice) {
            $receipts = RentalReceipt::query()->where('invoice_id', $invoice->id)->get();
            $paid = round((float) $receipts->sum('amount'), 3);
            $receiptTotal += $paid;
            $olderTotal += (float) $receipts->whereNull('new_money')->sum('amount');
            $this->line('    '.$invoice->reference.': status '.$invoice->status
                .' · invoice total vs order total: '.$this->compare((float) $invoice->total, $total)
                .' · receipts '.$receipts->count()
                .' · receipts vs invoice total: '.$this->compare($paid, (float) $invoice->total)
                .' · stored "paid" matches the receipts: '.$this->yes(abs((float) $invoice->amount_paid - $paid) < 0.0005));
            foreach ($receipts as $receipt) {
                $this->line('      '.$receipt->reference.' dated '.($receipt->date?->toDateString() ?? '—').', made '.($receipt->created_at?->toDateTimeString() ?? '—').', method '.$receipt->method.', amount above zero: '.$this->yes((float) $receipt->amount > 0.0005).', '.($receipt->new_money === null ? 'older receipt (not on the order)' : 'new money vs amount: '.$this->compare((float) $receipt->new_money, (float) $receipt->amount)));
            }
        }
        if ($invoices->isNotEmpty()) {
            $this->line('  All receipts vs order total: '.$this->compare($receiptTotal, $total));
            $this->line('  Received + older receipts vs order total: '.$this->compare($advance + $olderTotal, $total).' (more = the same money may be counted twice)');
        }

        if (Schema::hasTable('limo_payment_links') && Schema::hasColumn('limo_payment_links', 'rental_order_id')) {
            $links = LimoPaymentLink::query()->where('rental_order_id', $order->id)->get();
            $this->line('  Online payment links: '.$links->count().($links->isEmpty() ? '' : ' ('.$links->countBy('status')->map(fn (int $n, string $s): string => "{$s} {$n}")->implode(', ').')'));
        }

        return self::SUCCESS;
    }

    /** The last Rent A Car errors in the log: time, error type and code line only. */
    private function errorsInLog(): void
    {
        $files = glob(storage_path('logs/laravel*.log')) ?: [];
        rsort($files);
        $found = [];
        foreach (array_slice($files, 0, 3) as $file) {
            $handle = @fopen($file, 'r');
            if ($handle === false) {
                continue;
            }
            $size = (int) filesize($file);
            fseek($handle, max(0, $size - 4_000_000));
            while (($line = fgets($handle)) !== false) {
                if (! preg_match('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\] \w+\.ERROR:/', $line, $time)) {
                    continue;
                }
                if (! str_contains($line, 'Rental') && ! str_contains($line, 'rental_')) {
                    continue;
                }
                $type = preg_match('/\[object\] \(([A-Za-z0-9_\\\\]+)\(code/', $line, $m) ? $m[1] : 'error';
                $where = preg_match('#/((?:Modules|app)/[A-Za-z0-9_/]+\.php):(\d+)\)#', $line, $w) ? $w[1].':'.$w[2] : '';
                $found[] = $time[1].' · '.$type.($where !== '' ? ' · '.$where : '');
            }
            fclose($handle);
        }
        $found = array_slice(array_values(array_unique($found)), -10);
        $this->info('Rent A Car errors in the server log (last '.count($found).'):');
        foreach ($found as $entry) {
            $this->line('  '.$entry);
        }
    }

    private function compare(float $a, float $b): string
    {
        return match (true) {
            abs($a - $b) < 0.0005 => 'equal',
            $a < $b => 'less',
            default => 'more',
        };
    }

    private function yes(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }
}
