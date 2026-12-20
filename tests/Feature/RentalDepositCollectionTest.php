<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Limousine\Http\Controllers\PaymentCallbackController;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Support\PortalSignature;
use Modules\Rental\Livewire\OrderForm;
use Modules\Rental\Livewire\Orders;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalReceipt;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\RentalInvoicePdf;
use Modules\Rental\Services\RentalReceiptPdf;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The refundable security deposit can be collected on a payment link (on top
 * of the rental money) or recorded at the counter. Either way it is kept apart
 * from the order's advance, so it is never counted as rental income, and it
 * prints on the invoice and the receipt as its own line.
 */
final class RentalDepositCollectionTest extends TestCase
{
    use DatabaseMigrations;

    private const SECRET = 'shhh-super-secret-key';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('rental');
    }

    private function enablePortal(): void
    {
        $config = LimoPortalConfiguration::current();
        $config->portal_url = 'https://wanaan-bh.com';
        $config->shared_secret = self::SECRET;
        $config->enabled = true;
        $config->save();

        Http::fake([
            '*/wp-json/wanaan/v1/booking' => Http::response(['url' => 'https://wanaan-bh.com/service-order/tok1', 'token' => 'tok1'], 200),
        ]);
    }

    /** 2 days at 50 = 100, no VAT, with a deposit. */
    private function order(float $deposit = 30, float $advance = 0, string $state = RentalOrder::STATE_DRAFT): RentalOrder
    {
        $customer = RentalCustomer::query()->create(['name' => 'Saad AlOtaibi', 'phone' => '39000001', 'email' => 'saad@example.com']);
        $vehicle = Vehicle::query()->create(['name' => 'Ford Taurus', 'plate_no' => '111629', 'daily_rate' => 50]);

        $order = RentalOrder::query()->create([
            'customer_id' => $customer->id, 'vehicle_id' => $vehicle->id,
            'order_date' => '2026-11-20', 'start_date' => '2026-11-20', 'end_date' => '2026-11-22',
            'rate_type' => 'daily', 'rate' => 50, 'vat_rate' => 0, 'state' => $state,
            'advance_amount' => $advance, 'deposit' => $deposit,
        ]);
        $order->recalcTotals();
        $order->save();

        return $order->refresh();
    }

    public function test_the_link_adds_the_deposit_on_top_of_the_balance(): void
    {
        $this->enablePortal();
        $order = $this->order();

        Livewire::test(Orders::class)
            ->call('openPaymentLink', $order->id)
            ->assertSet('paymentAmount', '100.000')
            ->assertSet('paymentWithDeposit', true)
            ->assertSeeHtml('data-pay-link-deposit')
            ->assertSeeHtml('data-pay-link-total')
            ->call('createPaymentLink')
            ->assertHasNoErrors();

        $link = LimoPaymentLink::query()->firstOrFail();
        $this->assertEqualsWithDelta(130.0, $link->amount, 0.001);
        $this->assertEqualsWithDelta(30.0, $link->deposit_amount, 0.001);

        Http::assertSent(fn ($request): bool => json_decode($request->body(), true)['amount'] === '130.000');
    }

    public function test_the_deposit_can_be_left_off_the_link(): void
    {
        $this->enablePortal();
        $order = $this->order();

        Livewire::test(Orders::class)
            ->call('openPaymentLink', $order->id)
            ->set('paymentWithDeposit', false)
            ->call('createPaymentLink')
            ->assertHasNoErrors();

        $link = LimoPaymentLink::query()->firstOrFail();
        $this->assertEqualsWithDelta(100.0, $link->amount, 0.001);
        $this->assertEqualsWithDelta(0.0, $link->deposit_amount, 0.001);
    }

    public function test_a_paid_order_can_still_get_a_link_for_the_deposit_alone(): void
    {
        $this->enablePortal();
        $order = $this->order(advance: 100);
        $this->assertEqualsWithDelta(0.0, $order->balance, 0.001);

        Livewire::test(Orders::class)
            ->assertSeeHtml('data-pay-link')
            ->call('openPaymentLink', $order->id)
            ->assertSet('paymentAmount', '0.000')
            ->call('createPaymentLink')
            ->assertHasNoErrors();

        $link = LimoPaymentLink::query()->firstOrFail();
        $this->assertEqualsWithDelta(30.0, $link->amount, 0.001);
        $this->assertEqualsWithDelta(30.0, $link->deposit_amount, 0.001);
    }

    public function test_paying_the_link_keeps_the_deposit_off_the_rental_money(): void
    {
        $order = $this->order(advance: 20);
        $this->enablePortal();
        $link = new LimoPaymentLink(['rental_order_id' => $order->id, 'amount' => 110]);
        $link->setAttribute('deposit_amount', 30);
        $link->save();

        $payload = ['erp_payment_id' => $link->id, 'amount' => '110.000', 'transaction_ref' => 'chg_1'];
        $this->assertSame(200, $this->postCallback($payload)->getStatusCode());
        // A replayed callback records nothing more.
        $this->assertSame(200, $this->postCallback($payload)->getStatusCode());

        $order->refresh();
        $this->assertEqualsWithDelta(100.0, $order->advance_amount, 0.001, 'Only the rental part is on the advance.');
        $this->assertEqualsWithDelta(0.0, $order->balance, 0.001);
        $this->assertSame(RentalOrder::PAYMENT_PAID, $order->payment_status);
        $this->assertEqualsWithDelta(30.0, $order->deposit_received, 0.001);
        $this->assertSame('online', $order->deposit_received_method);
        $this->assertNotNull($order->deposit_received_at);
        $this->assertTrue($order->depositIsReceived());
    }

    public function test_the_counter_records_the_deposit_without_moving_the_balance(): void
    {
        $order = $this->order();

        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->assertSeeHtml('data-deposit-receive')
            ->assertSee('Not received')
            ->call('openDepositReceive')
            ->assertSet('showDepositReceive', true)
            ->assertSet('depositReceiveAmount', '30.000')
            ->set('depositReceiveAmount', '31')
            ->call('confirmDepositReceive')
            ->assertHasErrors(['depositReceiveAmount'])
            ->set('depositReceiveAmount', '30')
            ->set('depositReceiveMethod', 'benefit')
            ->call('confirmDepositReceive')
            ->assertHasNoErrors()
            ->assertSet('showDepositReceive', false)
            ->assertDontSeeHtml('data-deposit-receive"')
            ->assertSeeHtml('data-deposit-received-line');

        $order->refresh();
        $this->assertEqualsWithDelta(30.0, $order->deposit_received, 0.001);
        $this->assertSame('benefit', $order->deposit_received_method);
        $this->assertEqualsWithDelta(0.0, $order->advance_amount, 0.001);
        $this->assertEqualsWithDelta(100.0, $order->balance, 0.001);
        $this->assertSame(0.0, $order->depositOutstanding());
    }

    public function test_a_deposit_recorded_by_mistake_can_be_taken_back(): void
    {
        $order = $this->order();
        $order->receiveDeposit(30, 'cash');
        $order->save();

        // A plain admin cannot take it back: only an accountant / super-admin.
        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->assertDontSeeHtml('data-deposit-receive-undo')
            ->call('undoDepositReceive')
            ->assertForbidden();
        $this->assertEqualsWithDelta(30.0, $order->refresh()->deposit_received, 0.001);

        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->assertSeeHtml('data-deposit-receive-undo')
            ->call('undoDepositReceive');

        $order->refresh();
        $this->assertEqualsWithDelta(0.0, $order->deposit_received, 0.001);
        $this->assertNull($order->deposit_received_at);
    }

    public function test_a_settled_deposit_has_nothing_left_to_collect(): void
    {
        $order = $this->order(state: RentalOrder::STATE_CLOSED);
        $order->deposit_status = RentalOrder::DEPOSIT_REFUNDED;

        $this->assertSame(0.0, $order->depositOutstanding());
        $this->assertSame(0.0, $order->receiveDeposit(30, 'cash'));
    }

    public function test_the_invoice_shows_the_deposit_apart_from_the_total(): void
    {
        $order = $this->order();
        $invoice = $order->createInvoice();

        $data = app(RentalInvoicePdf::class)->viewData($invoice);
        $html = view('rental::invoice-pdf', $data)->render();
        $this->assertStringContainsString('Security deposit (refundable, no VAT)', $html);
        $this->assertStringContainsString('Not received yet', $html);
        $this->assertEqualsWithDelta(100.0, $data['total'], 0.001, 'The deposit is not part of the invoice total.');

        $order->receiveDeposit(30, 'cash');
        $order->save();
        $data = app(RentalInvoicePdf::class)->viewData($invoice->fresh());
        $html = view('rental::invoice-pdf', $data)->render();
        $this->assertEqualsWithDelta(30.0, $data['depositReceived'], 0.001);
        $this->assertStringContainsString('Total received incl. deposit', $html);
        $this->assertStringNotContainsString('Not received yet', $html);
    }

    public function test_the_first_receipt_lists_the_deposit_and_the_total(): void
    {
        $order = $this->order();
        $order->receiveDeposit(30, 'card');
        $order->save();
        $invoice = $order->createInvoice();

        $first = RentalReceipt::query()->create([
            'invoice_id' => $invoice->id, 'customer_id' => $order->customer_id,
            'date' => '2026-11-20', 'amount' => 60, 'method' => 'cash',
        ]);
        $second = RentalReceipt::query()->create([
            'invoice_id' => $invoice->id, 'customer_id' => $order->customer_id,
            'date' => '2026-11-21', 'amount' => 40, 'method' => 'cash',
        ]);

        $data = app(RentalReceiptPdf::class)->viewData($first->fresh());
        $this->assertEqualsWithDelta(30.0, $data['depositReceived'], 0.001);
        $html = view('rental::receipt-pdf', $data)->render();
        $this->assertStringContainsString('Security deposit (refundable, no VAT)', $html);
        $this->assertStringContainsString('Total received', $html);
        $this->assertStringContainsString(\App\Erp\Views\ValueFormat::money(90.0), $html);

        // The second receipt does not claim the same deposit again.
        $data = app(RentalReceiptPdf::class)->viewData($second->fresh());
        $this->assertEqualsWithDelta(0.0, $data['depositReceived'], 0.001);
        $this->assertStringNotContainsString('Security deposit (refundable, no VAT)', view('rental::receipt-pdf', $data)->render());
    }

    /** @param  array<string, mixed>  $payload */
    private function postCallback(array $payload): Response
    {
        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) time();

        $request = Request::create('/limousine/payment-callback', 'POST', [], [], [], [
            'HTTP_' . strtoupper(str_replace('-', '_', PortalSignature::TIMESTAMP_HEADER)) => $timestamp,
            'HTTP_' . strtoupper(str_replace('-', '_', PortalSignature::SIGNATURE_HEADER)) => PortalSignature::sign($body, $timestamp, self::SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $body);

        return (new PaymentCallbackController())($request);
    }
}
