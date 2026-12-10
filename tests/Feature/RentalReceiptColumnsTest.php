<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Rental\Http\Controllers\RentalReceiptExportController;
use Modules\Rental\Livewire\ReceiptForm;
use Modules\Rental\Livewire\Receipts;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalInvoice;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalReceipt;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Support\ReceiptImporter;
use Tests\TestCase;

/**
 * What Accounts needs on a rental receipt row to find the money: the invoice
 * and its date, the rental with its car and dates, the note, and who entered
 * it and when — on screen, in the search, in the filters and in the downloads.
 */
final class RentalReceiptColumnsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'name' => 'Via']));
        app(ModuleManager::class)->install('purchases');
        app(ModuleManager::class)->install('rental');
    }

    private function invoice(string $customer, string $plate): RentalInvoice
    {
        $c = RentalCustomer::query()->create(['name' => $customer]);
        $order = RentalOrder::query()->create([
            'customer_id' => $c->id,
            'vehicle_id' => Vehicle::query()->create(['name' => 'Nissan Sunny', 'plate_no' => $plate, 'daily_rate' => 10])->id,
            'order_date' => '2026-11-19', 'start_date' => '2026-11-20', 'end_date' => '2026-11-23',
            'rate_type' => 'daily', 'rate' => 10, 'vat_rate' => 0, 'state' => RentalOrder::STATE_ACTIVE, 'advance_amount' => 0,
        ]);
        $order->recalcTotals();
        $order->save();

        return RentalInvoice::query()->create(['order_id' => $order->id, 'customer_id' => $c->id, 'issue_date' => '2026-11-18', 'total' => $order->total]);
    }

    /** @param array<string, mixed> $extra */
    private function receipt(RentalInvoice $invoice, float $amount, array $extra = []): RentalReceipt
    {
        return RentalReceipt::query()->create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id,
            'date' => '2026-11-21', 'amount' => $amount, 'method' => 'transfer', ...$extra,
        ])->load('invoice.order.vehicle');
    }

    /** @return list<int> */
    private function found(array $set): array
    {
        $ids = [];
        $test = Livewire::test(Receipts::class);
        foreach ($set as $k => $v) {
            $test->set($k, $v);
        }
        $test->assertViewHas('receipts', function ($receipts) use (&$ids): bool {
            $ids = $receipts->pluck('id')->map(static fn ($id): int => (int) $id)->all();

            return true;
        });

        return $ids;
    }

    private function csv(array $query = []): string
    {
        $response = app(RentalReceiptExportController::class)->csv(Request::create('/x', 'GET', $query));
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    public function test_a_new_receipt_records_who_entered_it(): void
    {
        $invoice = $this->invoice('Gulf Air', '11111');

        Livewire::test(ReceiptForm::class)
            ->set('invoice_id', $invoice->id)
            ->set('amount', '10')
            ->set('method', 'cash')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Via', RentalReceipt::query()->sole()->prepared_by);
    }

    public function test_search_finds_a_payment_by_invoice_rental_plate_note_or_amount(): void
    {
        $target = $this->receipt($this->invoice('Gulf Air', '55123'), 27.5, ['notes' => 'TRF ref NBB-88231']);
        $other = $this->receipt($this->invoice('Batelco', '99001'), 12);

        $this->assertSame([$target->id], $this->found(['search' => (string) $target->invoice->reference]));
        $this->assertSame([$target->id], $this->found(['search' => (string) $target->invoice->order->reference]));
        $this->assertSame([$target->id], $this->found(['search' => '55123']));
        $this->assertSame([$target->id], $this->found(['search' => 'NBB-88231']));
        $this->assertSame([$target->id], $this->found(['search' => '27.500']));
        $this->assertSame([$other->id], $this->found(['search' => 'Batelco']));
    }

    public function test_the_filters_narrow_by_method_paid_date_and_who_entered_it(): void
    {
        $a = $this->receipt($this->invoice('A', '1'), 10, ['method' => 'cash', 'date' => '2026-11-01', 'prepared_by' => 'Mac']);
        $b = $this->receipt($this->invoice('B', '2'), 10, ['method' => 'transfer', 'date' => '2026-11-20', 'prepared_by' => 'Hasan']);

        $this->assertSame([$a->id], $this->found(['method' => 'cash']));
        $this->assertSame([$b->id], $this->found(['from' => '2026-11-15', 'to' => '2026-11-25']));
        $this->assertSame([$a->id], $this->found(['preparedBy' => 'Mac']));

        Livewire::test(Receipts::class)->assertViewHas('preparedByOptions', ['Hasan', 'Mac']);
        $this->assertStringNotContainsString('Hasan', $this->csv(['prepared_by' => 'Mac']));
    }

    public function test_the_list_shows_invoice_date_rental_car_and_entry_time(): void
    {
        $r = $this->receipt($this->invoice('Gulf Air', '55123'), 10, ['notes' => 'Paid by Ali', 'prepared_by' => 'Mac']);

        Livewire::test(Receipts::class)
            ->assertSee(__('issued :date', ['date' => '18-Nov-2026']))
            ->assertSee((string) $r->invoice->order->reference)
            ->assertSee('/app/rental/order/' . $r->invoice->order->id, false)
            ->assertSee('/app/rental/invoice/' . $r->invoice_id, false)
            ->assertSee('55123')
            ->assertSee('20-Nov')
            ->assertSee('Paid by Ali')
            ->assertSee('Mac')
            ->assertSee($r->created_at->isoFormat('DD-MMM-YYYY HH:mm'));
    }

    public function test_the_export_carries_the_new_columns_and_still_imports_back(): void
    {
        $this->receipt($this->invoice('Gulf Air', '55123'), 10, ['notes' => 'TRF NBB-1', 'prepared_by' => 'Mac']);

        $csv = $this->csv();
        foreach (['Invoice date', 'Rental', 'Car', 'Rental dates', 'Notes', 'Created by', 'Created at', '18-Nov-2026', '55123', 'TRF NBB-1', 'Mac'] as $needle) {
            $this->assertStringContainsString($needle, $csv);
        }

        // The importer reads an export back by exact heading: the new columns
        // must not knock the old ones out.
        RentalReceipt::query()->get()->each->delete();
        $path = tempnam(sys_get_temp_dir(), 'rrc') . '.csv';
        file_put_contents($path, $csv);
        app(ReceiptImporter::class)->import($path);

        $back = RentalReceipt::query()->sole();
        $this->assertSame('2026-11-21', $back->date?->format('Y-m-d'));
        $this->assertSame('transfer', $back->method);
    }

    public function test_pdf_and_print_keep_to_the_compact_columns(): void
    {
        $this->receipt($this->invoice('Gulf Air', '55123'), 10);

        $page = app(RentalReceiptExportController::class)->print(Request::create('/x', 'GET'))->render();
        $this->assertStringContainsString(__('Rental'), $page);
        $this->assertStringNotContainsString(__('Created at'), $page);
    }

    public function test_older_receipts_take_their_name_from_the_order_payment_log(): void
    {
        // Written through the form, so the order's payment log records "Receipt
        // RCP/…" with the signed-in name — as live receipts have since 3 Dec.
        $invoice = $this->invoice('Gulf Air', '55123');
        Livewire::test(ReceiptForm::class)
            ->set('invoice_id', $invoice->id)->set('amount', '10')->set('method', 'cash')
            ->call('save')->assertHasNoErrors();
        $logged = RentalReceipt::query()->sole();
        $silent = $this->receipt($this->invoice('Batelco', '99001'), 5);

        // Back to before this change: no column, so no names.
        Schema::table('rental_receipts', function (Blueprint $table): void {
            $table->dropIndex(['prepared_by']);
            $table->dropColumn('prepared_by');
        });
        $migration = require base_path('Modules/Rental/database/migrations/2026_12_10_900080_add_prepared_by_to_rental_receipts.php');
        $migration->up();

        $this->assertSame('Via', $logged->refresh()->prepared_by);
        $this->assertNull($silent->refresh()->prepared_by);
    }
}
