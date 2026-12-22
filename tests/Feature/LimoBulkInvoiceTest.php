<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoBulkInvoice;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BulkInvoices;
use Tests\TestCase;

/**
 * A bulk invoice: several of one customer's invoices saved as one document
 * that can be followed and paid as one. An invoice is in one at most.
 */
final class LimoBulkInvoiceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    private function customer(string $name = 'Dadabhai Travel'): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => $name, 'type' => 'company']);
    }

    private function trip(LimoCustomer $customer, float $fare, string $day): LimoInvoice
    {
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => $fare, 'pax_name' => 'Helen']);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Airport',
            'to_location' => 'Hotel', 'start_at' => $day . ' 09:00:00', 'days' => 1,
            'rate' => $fare, 'rate_basis' => 'trip', 'net_amount' => $fare,
        ]);

        $invoice = $booking->syncInvoice();
        $invoice->forceFill(['issue_date' => $day])->save();

        return $invoice->fresh() ?? $invoice;
    }

    public function test_ticked_invoices_are_saved_as_one_bulk_invoice(): void
    {
        $customer = $this->customer();
        $a = $this->trip($customer, 40, '2026-06-10');
        $b = $this->trip($customer, 60, '2026-06-12');
        $other = $this->trip($customer, 15, '2026-06-20');

        Livewire::test(Invoices::class)
            ->set('selected', [$a->id, $b->id])
            ->call('createBulk')
            ->assertHasNoErrors()
            ->assertSet('tab', 'bulk')
            ->assertSet('selected', [])
            ->assertSee('BINV/00001')
            ->assertSee('Dadabhai Travel');

        $bulk = LimoBulkInvoice::query()->with('invoices')->firstOrFail();
        $this->assertSame('BINV/00001', $bulk->reference);
        $this->assertSame($customer->id, $bulk->customer_id);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $bulk->invoices->modelKeys());
        $this->assertSame(100.0, $bulk->total());
        $this->assertSame(LimoBulkInvoice::STATUS_UNPAID, $bulk->status());
        $this->assertNull($other->fresh()?->bulk_invoice_id);
    }

    public function test_an_invoice_cannot_go_in_a_second_bulk_invoice(): void
    {
        $customer = $this->customer();
        $a = $this->trip($customer, 40, '2026-06-10');
        $b = $this->trip($customer, 60, '2026-06-12');
        $c = $this->trip($customer, 25, '2026-06-14');

        app(BulkInvoices::class)->create([$a->id, $b->id]);

        Livewire::test(Invoices::class)
            ->set('selected', [$b->id, $c->id])
            ->assertSee('Already in a bulk invoice')
            ->assertDontSeeHtml('data-make-bulk')
            ->call('createBulk')
            ->assertHasErrors('bulk')
            ->call('untickBulked')
            ->assertSet('selected', [$c->id]);

        $this->assertSame(1, LimoBulkInvoice::query()->count());
        $this->assertNull($c->fresh()?->bulk_invoice_id);
    }

    public function test_two_customers_cannot_share_a_bulk_invoice(): void
    {
        $a = $this->trip($this->customer(), 40, '2026-06-10');
        $b = $this->trip($this->customer('Gulf Air'), 60, '2026-06-12');

        $this->expectException(ValidationException::class);
        app(BulkInvoices::class)->create([$a->id, $b->id]);
    }

    public function test_one_payment_is_shared_over_its_invoices_oldest_first(): void
    {
        $customer = $this->customer();
        $old = $this->trip($customer, 40, '2026-06-10');
        $new = $this->trip($customer, 60, '2026-06-12');
        $outside = $this->trip($customer, 99, '2026-06-01');
        $bulk = app(BulkInvoices::class)->create([$new->id, $old->id]);

        Livewire::test(Invoices::class)
            ->set('tab', 'bulk')
            ->call('openBulkPay', $bulk->id)
            ->assertSet('collectAmount', '100')
            ->set('collectAmount', '70')
            ->set('collectMethod', 'transfer')
            ->call('saveBulkPay')
            ->assertHasNoErrors()
            ->assertSet('payingBulkId', null);

        $this->assertSame(LimoInvoice::STATUS_PAID, $old->fresh()?->status);
        $this->assertSame(30.0, $new->fresh()?->amount_paid);
        // An older bill that is not in this bulk invoice gets none of it.
        $this->assertSame(0.0, $outside->fresh()?->amount_paid);
        $this->assertSame(2, LimoReceipt::query()->count());
        $this->assertStringContainsString('BINV/00001', (string) LimoReceipt::query()->value('notes'));

        $bulk = LimoBulkInvoice::query()->with('invoices')->findOrFail($bulk->id);
        $this->assertSame(LimoBulkInvoice::STATUS_PARTIAL, $bulk->status());
        $this->assertSame(30.0, $bulk->balance());

        app(BulkInvoices::class)->pay($bulk, 30);
        $this->assertSame(LimoBulkInvoice::STATUS_PAID, LimoBulkInvoice::query()->with('invoices')->findOrFail($bulk->id)->status());
    }

    public function test_it_refuses_more_than_is_left(): void
    {
        $customer = $this->customer();
        $bulk = app(BulkInvoices::class)->create([$this->trip($customer, 40, '2026-06-10')->id]);

        Livewire::test(Invoices::class)
            ->call('openBulkPay', $bulk->id)
            ->set('collectAmount', '41')
            ->call('saveBulkPay')
            ->assertHasErrors('collectAmount');

        $this->assertSame(0, LimoReceipt::query()->count());
    }

    public function test_cancelling_frees_the_invoices_and_keeps_the_record(): void
    {
        $customer = $this->customer();
        $a = $this->trip($customer, 40, '2026-06-10');
        $bulk = app(BulkInvoices::class)->create([$a->id]);

        Livewire::test(Invoices::class)->set('tab', 'bulk')->call('cancelBulk', $bulk->id)->assertSee('Cancelled');

        $this->assertNull($a->fresh()?->bulk_invoice_id);
        $this->assertTrue((bool) $bulk->fresh()?->isCancelled());

        // Free again, so it can go in a new one.
        $again = app(BulkInvoices::class)->create([$a->id]);
        $this->assertSame('BINV/00002', $again->reference);
    }

    public function test_only_a_manager_can_cancel(): void
    {
        $bulk = app(BulkInvoices::class)->create([$this->trip($this->customer(), 40, '2026-06-10')->id]);

        $this->grantEveryone('limousine.invoice');
        $this->actingAs(User::factory()->create());

        Livewire::test(Invoices::class)->set('tab', 'bulk')->call('cancelBulk', $bulk->id)->assertForbidden();
        $this->assertFalse((bool) $bulk->fresh()?->isCancelled());
    }

    public function test_it_can_be_marked_sent_and_its_invoices_opened(): void
    {
        $customer = $this->customer();
        $in = $this->trip($customer, 40, '2026-06-10');
        $out = $this->trip($customer, 60, '2026-06-12');
        $bulk = app(BulkInvoices::class)->create([$in->id]);

        Livewire::test(Invoices::class)
            ->set('tab', 'bulk')
            ->call('toggleBulkSent', $bulk->id)
            ->call('showBulk', $bulk->id)
            ->assertSet('tab', 'all')
            ->assertSee((string) $in->reference)
            ->assertDontSee((string) $out->reference);

        $this->assertNotNull($bulk->fresh()?->sent_at);
    }

    public function test_it_downloads_as_one_pdf_with_its_own_number(): void
    {
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();

        $customer = $this->customer();
        $bulk = app(BulkInvoices::class)->create([
            $this->trip($customer, 40, '2026-06-10')->id,
            $this->trip($customer, 60, '2026-06-12')->id,
        ]);

        $response = $this->get('/app/limousine/invoice/bulk/' . $bulk->id . '/download');
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('tax-invoice-BINV-00001.pdf', (string) $response->headers->get('Content-Disposition'));

        $html = view('limousine::combined-invoice-pdf', [
            ...app(\Modules\Limousine\Services\LimoCombinedInvoicePdf::class)->viewData($bulk->invoices()->get()),
            'bulkReference' => 'BINV/00001',
        ])->render();
        $this->assertStringContainsString('BINV/00001', $html);
        $this->assertStringContainsString('Tax Invoice BINV/00001', $html);
    }

    public function test_ticked_invoices_are_removed_from_a_bulk_invoice(): void
    {
        $customer = $this->customer();
        $a = $this->trip($customer, 40, '2026-06-10');
        $b = $this->trip($customer, 60, '2026-06-12');
        $c = $this->trip($customer, 25, '2026-06-14');
        $bulk = app(BulkInvoices::class)->create([$a->id, $b->id, $c->id]);

        Livewire::test(Invoices::class)->set('tab', 'bulk')
            ->assertSeeHtml('data-bulk-remove-open')
            ->call('openBulkRemove', $bulk->id)
            ->assertSeeHtml('data-bulk-remove-row')
            ->set('removePicked', [(string) $b->id])
            ->call('saveBulkRemove')
            ->assertHasNoErrors()
            ->assertSet('removingBulkId', null);

        $this->assertNull($b->fresh()->bulk_invoice_id);
        $this->assertSame($bulk->id, $a->fresh()->bulk_invoice_id);
        $this->assertSame($bulk->id, $c->fresh()->bulk_invoice_id);
        $this->assertEqualsWithDelta(65.0, $bulk->fresh()->total(), 0.001);
        // The invoice itself is untouched and free for another bulk invoice.
        $this->assertEqualsWithDelta(60.0, (float) $b->fresh()->total, 0.001);
        app(BulkInvoices::class)->create([$b->id]);
    }

    public function test_removing_needs_a_tick_and_must_leave_one_invoice(): void
    {
        $customer = $this->customer();
        $a = $this->trip($customer, 40, '2026-06-10');
        $b = $this->trip($customer, 60, '2026-06-12');
        $bulk = app(BulkInvoices::class)->create([$a->id, $b->id]);
        $other = $this->trip($this->customer('Other Co'), 10, '2026-06-15');

        $page = Livewire::test(Invoices::class)->set('tab', 'bulk')->call('openBulkRemove', $bulk->id);

        $page->call('saveBulkRemove')->assertHasErrors('removePicked');
        // An invoice that is not in this bulk invoice counts as no tick.
        $page->set('removePicked', [$other->id])->call('saveBulkRemove')->assertHasErrors('removePicked');
        $page->set('removePicked', [$a->id, $b->id])->call('saveBulkRemove')->assertHasErrors('removePicked');

        $this->assertSame(2, LimoInvoice::query()->where('bulk_invoice_id', $bulk->id)->count());
    }

    public function test_removing_needs_permission_to_change_invoices(): void
    {
        $customer = $this->customer();
        $a = $this->trip($customer, 40, '2026-06-10');
        $b = $this->trip($customer, 60, '2026-06-12');
        $bulk = app(BulkInvoices::class)->create([$a->id, $b->id]);

        $staff = User::factory()->create(['is_admin' => false]);
        $group = \App\Models\Auth\Group::query()->create(['name' => 'Readers', 'code' => 'readers']);
        $staff->groups()->attach($group->id);
        \App\Models\Auth\ModelAccess::query()->create([
            'name' => 'read invoices', 'model' => 'limousine.invoice', 'group_id' => $group->id,
            'perm_read' => true, 'perm_write' => false, 'perm_create' => false, 'perm_unlink' => false,
        ]);

        Livewire::actingAs($staff)->test(Invoices::class)->set('tab', 'bulk')
            ->assertDontSeeHtml('data-bulk-remove-open')
            ->set('removePicked', [$a->id])
            ->call('openBulkRemove', $bulk->id)
            ->assertForbidden();

        $this->assertSame($bulk->id, $a->fresh()->bulk_invoice_id);
    }

    public function test_more_invoices_are_added_to_an_existing_bulk_invoice(): void
    {
        $customer = $this->customer();
        $a = $this->trip($customer, 40, '2026-06-10');
        $b = $this->trip($customer, 60, '2026-06-12');
        $c = $this->trip($customer, 25, '2026-06-14');
        $bulk = app(BulkInvoices::class)->create([$a->id]);
        $stranger = $this->trip($this->customer('Other Co'), 10, '2026-06-15');

        $page = Livewire::test(Invoices::class)->set('tab', 'bulk')
            ->assertSeeHtml('data-bulk-add-open')
            ->call('openBulkAdd', $bulk->id)
            ->assertSee($b->reference)
            ->assertSee($c->reference)
            ->assertDontSee($stranger->reference);

        // Searching narrows the list to the invoice typed.
        $page->set('addSearch', (string) $c->reference)
            ->assertSeeHtml('lbulk-add-' . $c->id)
            ->assertDontSeeHtml('lbulk-add-' . $b->id);

        $page->set('addSearch', '')
            ->set('addPicked', [(string) $b->id, (string) $c->id])
            ->call('saveBulkAdd')
            ->assertHasNoErrors()
            ->assertSet('addingBulkId', null);

        $this->assertSame(3, LimoInvoice::query()->where('bulk_invoice_id', $bulk->id)->count());
        $this->assertEqualsWithDelta(125.0, $bulk->fresh()->total(), 0.001);
    }

    public function test_adding_refuses_other_customers_and_invoices_already_in_a_bulk_invoice(): void
    {
        $customer = $this->customer();
        $a = $this->trip($customer, 40, '2026-06-10');
        $b = $this->trip($customer, 60, '2026-06-12');
        $bulk = app(BulkInvoices::class)->create([$a->id]);
        $otherBulk = app(BulkInvoices::class)->create([$b->id]);
        $stranger = $this->trip($this->customer('Other Co'), 10, '2026-06-15');

        $page = Livewire::test(Invoices::class)->set('tab', 'bulk')->call('openBulkAdd', $bulk->id);

        $page->call('saveBulkAdd')->assertHasErrors('addPicked');
        $page->set('addPicked', [$stranger->id])->call('saveBulkAdd')->assertHasErrors('addPicked');
        $page->set('addPicked', [$b->id])->call('saveBulkAdd')->assertHasErrors('addPicked');

        $this->assertNull($stranger->fresh()->bulk_invoice_id);
        $this->assertSame($otherBulk->id, $b->fresh()->bulk_invoice_id);
        $this->assertSame(1, LimoInvoice::query()->where('bulk_invoice_id', $bulk->id)->count());
    }

    public function test_a_cancelled_bulk_invoice_takes_no_more_invoices(): void
    {
        $customer = $this->customer();
        $a = $this->trip($customer, 40, '2026-06-10');
        $b = $this->trip($customer, 60, '2026-06-12');
        $bulk = app(BulkInvoices::class)->create([$a->id]);
        app(BulkInvoices::class)->cancel($bulk);

        $this->expectException(ValidationException::class);
        app(BulkInvoices::class)->add($bulk->fresh(), [$b->id]);
    }

    public function test_a_bulk_invoice_downloads_as_a_sheet_of_its_own_trips(): void
    {
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();

        $customer = $this->customer();
        $a = $this->trip($customer, 40, '2026-06-10');
        $b = $this->trip($customer, 60, '2026-06-12');
        $outside = $this->trip($customer, 75, '2026-06-14');
        $a->booking?->forceFill(['company_reference' => 'PO-7781'])->save();
        $bulk = app(BulkInvoices::class)->create([$a->id, $b->id]);

        $trip = static fn (LimoInvoice $i): string => (string) $i->booking?->legs()->value('reference');

        $response = $this->get('/app/limousine/invoice/export/csv?bulk=' . $bulk->id);
        $response->assertOk();
        $this->assertStringContainsString('bulk-invoice-BINV-00001.csv', (string) $response->headers->get('Content-Disposition'));

        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", ltrim($response->streamedContent(), "\xEF\xBB\xBF")))));

        // The nine columns, in the order the customer's system reads them.
        $this->assertSame(['Ref. #', 'Service type', 'Car Type', 'From', 'To', 'Service date', 'Company ref.', 'Pax name', 'Total'], $rows[0]);

        // One row per trip of this bulk invoice, oldest first; nothing else.
        $this->assertSame($trip($a), $rows[1][0]);
        $this->assertSame('Airport', $rows[1][3]);
        $this->assertSame('Hotel', $rows[1][4]);
        $this->assertSame('PO-7781', $rows[1][6]);
        $this->assertSame('Helen', $rows[1][7]);
        $this->assertSame($trip($b), $rows[2][0]);
        $this->assertStringNotContainsString($trip($outside), $response->streamedContent());

        // Totalled at the foot.
        $this->assertContains(['', '', '', '', '', '', '', 'Total', \App\Erp\Views\ValueFormat::money(100.0)], $rows);

        $this->get('/app/limousine/invoice/export/excel?bulk=' . $bulk->id)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        // A bulk invoice that is gone exports nothing, never every invoice.
        $gone = $this->get('/app/limousine/invoice/export/csv?bulk=999')->streamedContent();
        $this->assertStringNotContainsString($trip($a), $gone);
    }

    public function test_the_list_narrowed_to_a_bulk_invoice_downloads_only_that_bulk_invoice(): void
    {
        $customer = $this->customer();
        $bulk = app(BulkInvoices::class)->create([$this->trip($customer, 40, '2026-06-10')->id]);

        Livewire::test(Invoices::class)
            ->call('showBulk', $bulk->id)
            ->assertSeeHtml('&amp;bulk=' . $bulk->id);

        Livewire::test(Invoices::class)
            ->set('tab', 'bulk')
            ->assertSeeHtml('data-bulk-excel')
            ->assertSeeHtml('export/excel?bulk=' . $bulk->id);
    }
}
