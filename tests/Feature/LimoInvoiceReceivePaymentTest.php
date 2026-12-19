<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Limousine\Livewire\InvoiceForm;
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BulkInvoices;
use Tests\TestCase;

/**
 * Receive payment on a limousine invoice: the money is dated the day the
 * office says it came in, lands on THAT invoice, and is filed under the
 * customer the invoice is billed to.
 */
final class LimoInvoiceReceivePaymentTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    private function customer(string $name): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => $name, 'type' => 'company']);
    }

    private function trip(LimoCustomer $customer, float $fare): LimoInvoice
    {
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => $fare, 'pax_name' => 'Helen']);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Airport',
            'to_location' => 'Hotel', 'start_at' => '2026-06-10 09:00:00', 'days' => 1,
            'rate' => $fare, 'rate_basis' => 'trip', 'net_amount' => $fare,
        ]);

        return $booking->syncInvoice()->fresh() ?? $booking->syncInvoice();
    }

    public function test_the_payment_is_dated_the_day_chosen_and_never_a_future_day(): void
    {
        $invoice = $this->trip($this->customer('Dadabhai Travel'), 40);
        $paidOn = Carbon::now()->subDays(4)->toDateString();

        Livewire::test(Invoices::class)
            ->call('openCollect', $invoice->id)
            ->assertSet('collectDate', Carbon::now()->toDateString())
            ->assertSeeHtml('data-collect-date')
            ->assertSee('Dadabhai Travel')
            ->set('collectDate', Carbon::now()->addDay()->toDateString())
            ->call('saveCollect')
            ->assertHasErrors('collectDate');
        $this->assertSame(0, LimoReceipt::query()->count());

        Livewire::test(Invoices::class)
            ->call('openCollect', $invoice->id)
            ->set('collectDate', $paidOn)
            ->set('collectAmount', '25')
            ->call('saveCollect')
            ->assertHasNoErrors();

        $receipt = LimoReceipt::query()->firstOrFail();
        $this->assertSame($paidOn, $receipt->date?->toDateString());
        $this->assertSame(25.0, $receipt->amount);

        $invoice->refresh();
        $this->assertSame(25.0, $invoice->amount_paid);
        $this->assertSame(15.0, $invoice->balance());
        $this->assertSame(LimoInvoice::STATUS_PARTIAL, $invoice->status);
        $this->assertSame(15.0, $invoice->booking?->fresh()?->amountOwed());
    }

    public function test_the_receipt_is_filed_under_the_customer_the_invoice_is_billed_to(): void
    {
        $agent = $this->customer('Agent Who Booked');
        $company = $this->customer('Company That Pays');
        $invoice = $this->trip($agent, 60);
        // Billed to the company on the invoice itself; the booking stays the agent's.
        $invoice->customer_id = $company->id;
        $invoice->save();

        Livewire::test(Invoices::class)
            ->call('openCollect', $invoice->id)
            ->call('saveCollect')
            ->assertHasNoErrors();

        $receipt = LimoReceipt::query()->firstOrFail();
        $this->assertSame($company->id, $receipt->customer_id);
        $this->assertSame($agent->id, $invoice->booking?->fresh()?->customer_id);
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->fresh()?->status);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $invoice->booking?->fresh()?->payment_status);
    }

    public function test_money_goes_on_the_invoice_that_was_opened_when_a_booking_has_two(): void
    {
        $customer = $this->customer('Dadabhai Travel');
        $first = $this->trip($customer, 50);
        $second = LimoInvoice::query()->create([
            'customer_id' => $customer->id, 'booking_id' => $first->booking_id,
            'issue_date' => now(), 'subtotal' => 20, 'total' => 20,
        ]);

        Livewire::test(InvoiceForm::class, ['id' => $second->id])
            ->call('openCollect')
            ->assertSet('collectAmount', '20')
            ->call('saveCollect')
            ->assertHasNoErrors();

        $receipt = LimoReceipt::query()->firstOrFail();
        $this->assertSame($second->id, $receipt->invoice_id);
        $this->assertSame(LimoInvoice::STATUS_PAID, $second->fresh()?->status);
        $this->assertSame(0.0, $first->fresh()?->amount_paid);
    }

    public function test_more_than_the_invoice_balance_is_refused(): void
    {
        $invoice = $this->trip($this->customer('Dadabhai Travel'), 40);

        Livewire::test(Invoices::class)
            ->call('openCollect', $invoice->id)
            ->set('collectAmount', '41')
            ->call('saveCollect')
            ->assertHasErrors('collectAmount');

        $this->assertSame(0, LimoReceipt::query()->count());
        $this->assertSame(0.0, (float) $invoice->booking?->fresh()?->advance);
    }

    public function test_a_bulk_invoice_payment_carries_the_date_on_every_receipt(): void
    {
        $customer = $this->customer('Dadabhai Travel');
        $a = $this->trip($customer, 40);
        $b = $this->trip($customer, 60);
        $bulk = app(BulkInvoices::class)->create([$a->id, $b->id]);
        $paidOn = Carbon::now()->subDays(2)->toDateString();

        Livewire::test(Invoices::class)
            ->call('openBulkPay', $bulk->id)
            ->set('collectDate', $paidOn)
            ->call('saveBulkPay')
            ->assertHasNoErrors();

        $receipts = LimoReceipt::query()->orderBy('id')->get();
        $this->assertCount(2, $receipts);
        foreach ($receipts as $receipt) {
            $this->assertSame($paidOn, $receipt->date?->toDateString());
            $this->assertSame($customer->id, $receipt->customer_id);
        }
        $this->assertSame([$a->id, $b->id], $receipts->pluck('invoice_id')->all());
    }
}
