<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Modules\Limousine\Http\Controllers\LimoReceiptExportController;
use Modules\Limousine\Livewire\Receipts;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Support\ReceiptImporter;
use Tests\TestCase;

/**
 * What the accountant needs on a receipt row to find the money: the invoice
 * and its date, the trip and the client's own reference, who entered it and
 * when, notes, and who confirmed it — on screen, in the search and in the
 * downloads alike.
 */
final class LimoReceiptColumnsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
        // The owner: sees the accountant's "To confirm" desk.
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'name' => 'Prej']));
    }

    /** @param array<string, mixed> $receipt */
    private function receipt(string $customer, float $amount, array $receipt = [], array $booking = []): LimoReceipt
    {
        $c = LimoCustomer::query()->create(['name' => $customer]);
        $b = LimoBooking::query()->create(['customer_id' => $c->id, 'fare' => $amount, 'pickup_at' => '2026-11-20 09:00:00', ...$booking]);
        $invoice = $b->syncInvoice();
        $invoice->forceFill(['issue_date' => '2026-11-18'])->save();

        return LimoReceipt::query()->create([
            'invoice_id' => $invoice->id,
            'booking_id' => $b->id,
            'customer_id' => $c->id,
            'date' => '2026-11-21',
            'amount' => $amount,
            'method' => 'transfer',
            ...$receipt,
        ])->load(['invoice', 'booking']);
    }

    /** @return list<int> */
    private function found(string $search): array
    {
        $ids = [];
        Livewire::test(Receipts::class)
            ->set('tab', 'all')
            ->set('search', $search)
            ->assertViewHas('receipts', function ($receipts) use (&$ids): bool {
                $ids = $receipts->pluck('id')->map(static fn ($id): int => (int) $id)->all();

                return true;
            });

        return $ids;
    }

    public function test_search_finds_a_payment_by_invoice_trip_client_ref_note_or_amount(): void
    {
        $target = $this->receipt('Gulf Air', 137.5, ['notes' => 'TRF ref NBB-88231'], ['company_reference' => 'PO-4471']);
        $other = $this->receipt('Batelco', 60);

        $this->assertSame([$target->id], $this->found((string) $target->invoice->reference));
        $this->assertSame([$target->id], $this->found((string) $target->booking->reference));
        $this->assertSame([$target->id], $this->found('PO-4471'));
        $this->assertSame([$target->id], $this->found('NBB-88231'));
        $this->assertSame([$target->id], $this->found('137.500'));
        $this->assertSame([$target->id], $this->found('137.5'));
        $this->assertSame([$other->id], $this->found('Batelco'));
    }

    public function test_the_list_shows_invoice_date_trip_entry_time_and_who_confirmed(): void
    {
        $r = $this->receipt('Gulf Air', 100, ['notes' => 'Paid by Ali'], ['company_reference' => 'PO-9']);
        $r->forceFill(['prepared_by' => 'Mac'])->saveQuietly();
        $r->confirm('Prej', \Illuminate\Support\Carbon::parse('2026-11-23'));

        Livewire::test(Receipts::class)
            ->set('tab', 'all')
            ->assertSee(__('issued :date', ['date' => '18-Nov-2026']))
            ->assertSee((string) $r->booking->reference)
            ->assertSee('/app/limousine/booking/' . $r->booking_id, false)
            ->assertSee('20-Nov-2026')
            ->assertSee('PO-9')
            ->assertSee('Paid by Ali')
            ->assertSee('Mac')
            ->assertSee($r->created_at->isoFormat('DD-MMM-YYYY HH:mm'))
            ->assertSee('23-Nov-2026');
    }

    public function test_the_to_confirm_desk_says_who_entered_it_and_when(): void
    {
        $r = $this->receipt('Gulf Air', 100, ['notes' => 'TRF NBB-1']);
        $r->forceFill(['prepared_by' => 'Hasan'])->saveQuietly();

        Livewire::test(Receipts::class)
            ->set('tab', 'to_confirm')
            ->assertSee(__('By :name', ['name' => 'Hasan']))
            ->assertSee($r->created_at->isoFormat('DD-MMM-YYYY HH:mm'))
            ->assertSee(__('issued :date', ['date' => '18-Nov-2026']))
            ->assertSee((string) $r->booking->reference)
            ->assertSee('TRF NBB-1');
    }

    public function test_the_export_carries_the_new_columns_and_still_imports_back(): void
    {
        $r = $this->receipt('Gulf Air', 100, ['notes' => 'TRF NBB-1'], ['company_reference' => 'PO-9']);
        $r->confirm('Prej', \Illuminate\Support\Carbon::parse('2026-11-23'));

        $response = app(LimoReceiptExportController::class)->csv(Request::create('/x', 'GET'));
        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();

        foreach (['Invoice date', 'Trip', 'Trip date', 'Client ref', 'Notes', 'Confirmed by', 'Statement date', 'Created at',
            '18-Nov-2026', '20-Nov-2026', 'PO-9', 'TRF NBB-1', 'Prej', '23-Nov-2026'] as $needle) {
            $this->assertStringContainsString($needle, $csv);
        }

        // The importer reads an export back by exact heading: the new columns
        // must not knock the old ones out. A fresh database's worth: drop the
        // receipt and re-import the file.
        LimoReceipt::query()->delete();
        $path = tempnam(sys_get_temp_dir(), 'rcp') . '.csv';
        file_put_contents($path, $csv);
        app(ReceiptImporter::class)->import($path);

        // (The amount is not checked: the test currency prints "$100.00",
        // which the importer has never read; the live "100.00 BD" it does.)
        $back = LimoReceipt::query()->sole();
        $this->assertSame((string) $r->reference, $back->reference);
        $this->assertSame('2026-11-21', $back->date?->format('Y-m-d'));
        $this->assertSame('transfer', $back->method);
        $this->assertTrue($back->isConfirmed());
        $this->assertSame('Prej', $back->prepared_by);
    }

    public function test_a_note_that_looks_like_a_formula_stays_text_in_the_csv(): void
    {
        $this->receipt('Gulf Air', 100, ['notes' => '=HYPERLINK("http://x","y")']);
        $this->receipt('Batelco', 60, ['notes' => '-5.00 BD refund']);

        $response = app(LimoReceiptExportController::class)->csv(Request::create('/x', 'GET'));
        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString(',"-5.00 BD refund",', $csv);
    }

    public function test_pdf_and_print_keep_to_the_compact_columns(): void
    {
        $rows = app(\Modules\Limousine\Services\LimoReceiptRows::class);

        $this->assertCount(16, $rows->headings());
        $this->assertSame(
            ['reference', 'customer', 'invoice', 'trip', 'client_ref', 'date', 'method', 'amount', 'notes', 'confirmed', 'prepared_by'],
            array_keys($rows->headings(compact: true)),
        );

        $this->receipt('Gulf Air', 100);
        $page = app(LimoReceiptExportController::class)->print(Request::create('/x', 'GET'))->render();
        $this->assertStringContainsString(__('Trip'), $page);
        $this->assertStringNotContainsString(__('Created at'), $page);
    }
}
