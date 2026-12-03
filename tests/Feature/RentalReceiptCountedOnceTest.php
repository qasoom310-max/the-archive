<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Livewire\Pages\DailySummary;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Rental\Livewire\ReceiptForm;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalInvoice;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalOrderPayment;
use Modules\Rental\Models\RentalReceipt;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * One payment, recorded once (the owner, 2026-12-03). A receipt puts the money
 * its order still owes on the order's Received; a receipt for money the order
 * already shows received is the paper only. The Daily Summary counts it once.
 */
final class RentalReceiptCountedOnceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('purchases');
        app(ModuleManager::class)->install('rental');
    }

    /** A 3-day hire at 10 a day with no VAT: total 30. */
    private function invoiceFor(float $received): RentalInvoice
    {
        $customer = RentalCustomer::query()->create(['name' => 'Sam Hire']);
        $order = RentalOrder::query()->create([
            'customer_id' => $customer->id,
            'vehicle_id' => Vehicle::query()->create(['name' => 'Nissan Sunny', 'daily_rate' => 10])->id,
            'order_date' => now()->toDateString(), 'start_date' => now()->toDateString(), 'end_date' => now()->addDays(3)->toDateString(),
            'rate_type' => 'daily', 'rate' => 10, 'vat_rate' => 0, 'state' => RentalOrder::STATE_ACTIVE, 'advance_amount' => 0,
        ]);
        $order->recalcTotals();
        $order->save();
        if ($received > 0) {
            $order->advance_amount = $received;
            $order->recalcTotals();
            $order->save();
        }

        return RentalInvoice::query()->create(['order_id' => $order->id, 'customer_id' => $customer->id, 'issue_date' => now(), 'total' => $order->total]);
    }

    private function receipt(RentalInvoice $invoice, string $amount): RentalReceipt
    {
        Livewire::test(ReceiptForm::class)
            ->set('invoice_id', $invoice->id)
            ->set('amount', $amount)
            ->set('method', 'cash')
            ->call('save')
            ->assertHasNoErrors();

        return RentalReceipt::query()->latest('id')->firstOrFail();
    }

    private function moneyInToday(): float
    {
        $rental = 0.0;
        Livewire::test(DailySummary::class)->assertViewHas('today', function (array $t) use (&$rental): bool {
            $rental = (float) $t['rental'];

            return true;
        });

        return $rental;
    }

    public function test_a_receipt_puts_the_money_on_its_order_once(): void
    {
        $invoice = $this->invoiceFor(0);
        $order = $invoice->order()->firstOrFail();
        $this->assertSame(30.0, (float) $order->total);

        $receipt = $this->receipt($invoice, '30');

        $order->refresh();
        $this->assertSame(30.0, (float) $order->advance_amount);
        $this->assertSame(0.0, (float) $order->balance);
        $this->assertSame(RentalOrder::PAYMENT_PAID, $order->payment_status);
        $this->assertSame(30.0, $receipt->new_money);
        $this->assertSame(RentalOrderPayment::KIND_RECEIPT, RentalOrderPayment::query()->where('order_id', $order->id)->latest('id')->value('kind'));
        $this->assertSame(30.0, $this->moneyInToday(), 'The receipt and the order line are one payment.');
    }

    public function test_a_receipt_for_money_already_received_on_the_order_is_the_paper_only(): void
    {
        $invoice = $this->invoiceFor(30);
        $order = $invoice->order()->firstOrFail();
        $this->assertSame(30.0, $this->moneyInToday());

        // Nothing is owed, so the form offers the invoice amount for the paper…
        Livewire::test(ReceiptForm::class)->set('invoice_id', $invoice->id)->assertSet('amount', '30');

        // …and the receipt counts nothing new.
        $receipt = $this->receipt($invoice, '30');

        $this->assertSame(0.0, $receipt->new_money);
        $this->assertSame(30.0, (float) $order->refresh()->advance_amount);
        $this->assertSame(30.0, $this->moneyInToday(), 'Not 60: the same money is not counted twice.');
    }

    public function test_part_received_counts_only_the_rest_and_deleting_takes_it_back(): void
    {
        $invoice = $this->invoiceFor(10);
        $order = $invoice->order()->firstOrFail();

        Livewire::test(ReceiptForm::class)->set('invoice_id', $invoice->id)->assertSet('amount', '20');
        $receipt = $this->receipt($invoice, '30');

        $this->assertSame(20.0, $receipt->new_money);
        $this->assertSame(30.0, (float) $order->refresh()->advance_amount);
        $this->assertSame(30.0, $this->moneyInToday());

        $receipt->delete();

        $this->assertSame(10.0, (float) $order->refresh()->advance_amount);
        $this->assertSame(RentalOrder::PAYMENT_PARTIAL, $order->payment_status);
        $this->assertSame(10.0, $this->moneyInToday());
    }

    public function test_older_receipts_keep_counting_as_before(): void
    {
        $invoice = $this->invoiceFor(0);
        RentalReceipt::query()->create(['invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'date' => now(), 'amount' => 30, 'method' => 'cash']);

        $this->assertSame(30.0, $this->moneyInToday());
        $this->assertSame(0.0, (float) $invoice->order()->firstOrFail()->advance_amount, 'Only receipts made on the screen touch the order.');
    }

    public function test_editing_a_receipt_keeps_the_payment_confirmation(): void
    {
        $invoice = $this->invoiceFor(0);
        $receipt = $this->receipt($invoice, '30');
        $order = $invoice->order()->firstOrFail();
        $order->confirmPayment(User::query()->firstOrFail());

        Livewire::test(ReceiptForm::class, ['id' => $receipt->id])->set('notes', 'Paid at the desk')->call('save')->assertHasNoErrors();

        $order->refresh();
        $this->assertTrue((bool) $order->payment_confirmed, 'An edit must not clear Accounts\' confirmation.');
        $this->assertSame(30.0, (float) $order->advance_amount);
        $this->assertSame(30.0, $this->moneyInToday());
    }

    public function test_an_older_receipt_on_the_order_is_brought_onto_it(): void
    {
        $invoice = $this->invoiceFor(0);
        $older = RentalReceipt::query()->create(['invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'date' => now(), 'amount' => 20, 'method' => 'cash']);

        $receipt = $this->receipt($invoice, '10');

        $order = $invoice->order()->firstOrFail();
        $this->assertSame(30.0, (float) $order->advance_amount);
        $this->assertSame(RentalOrder::PAYMENT_PAID, $order->payment_status, 'Not part paid: both receipts are on the order.');
        $this->assertSame(10.0, $receipt->new_money);
        $this->assertSame(20.0, $older->refresh()->new_money);
        $this->assertSame(30.0, $this->moneyInToday());
    }
}
