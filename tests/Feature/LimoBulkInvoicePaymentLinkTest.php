<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Limousine\Http\Controllers\PaymentCallbackController;
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoBulkInvoice;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BulkInvoices;
use Modules\Limousine\Support\PortalSignature;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * One payment link for a whole bulk invoice: the customer pays everything
 * left on it online, and the money lands on its invoices by itself.
 */
final class LimoBulkInvoicePaymentLinkTest extends TestCase
{
    use DatabaseMigrations;

    private const SECRET = 'shhh-super-secret-key';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    private function enablePortal(): void
    {
        $config = LimoPortalConfiguration::current();
        $config->portal_url = 'https://wanaan-bh.com';
        $config->shared_secret = self::SECRET;
        $config->enabled = true;
        $config->save();
    }

    private function fakePortal(): void
    {
        Http::fake([
            '*/wp-json/wanaan/v1/booking' => Http::response(['url' => 'https://wanaan-bh.com/service-order/tok1', 'token' => 'tok1'], 200),
        ]);
    }

    private function customer(): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => 'Dadabhai Travel', 'type' => 'company']);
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

    private function bulk(LimoCustomer $customer): LimoBulkInvoice
    {
        return app(BulkInvoices::class)->create([
            $this->trip($customer, 40, '2026-06-10')->id,
            $this->trip($customer, 60, '2026-06-12')->id,
        ]);
    }

    /** @param  array<string, mixed>  $payload */
    private function paid(array $payload): Response
    {
        $body = (string) json_encode($payload);
        $timestamp = (string) time();

        $request = Request::create('/limousine/payment-callback', 'POST', [], [], [], [
            'HTTP_' . strtoupper(str_replace('-', '_', PortalSignature::TIMESTAMP_HEADER)) => $timestamp,
            'HTTP_' . strtoupper(str_replace('-', '_', PortalSignature::SIGNATURE_HEADER)) => PortalSignature::sign($body, $timestamp, self::SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $body);

        return (new PaymentCallbackController())($request);
    }

    public function test_the_link_button_shows_only_when_the_portal_is_on(): void
    {
        $this->bulk($this->customer());

        Livewire::test(Invoices::class)->set('tab', 'bulk')
            ->assertSeeHtml('data-bulk-pay-open')
            ->assertDontSeeHtml('data-bulk-link-open');

        $this->enablePortal();
        Livewire::test(Invoices::class)->set('tab', 'bulk')->assertSeeHtml('data-bulk-link-open');
    }

    public function test_it_makes_one_link_for_everything_left(): void
    {
        $this->enablePortal();
        $this->fakePortal();
        $bulk = $this->bulk($this->customer());

        Livewire::test(Invoices::class)->set('tab', 'bulk')
            ->call('bulkPaymentLink', $bulk->id)
            ->assertHasNoErrors()
            ->assertSet('bulkLinkUrl', 'https://wanaan-bh.com/service-order/tok1')
            ->assertSet('bulkLinkAmount', 100.0)
            ->assertSeeHtml('data-bulk-link-url');

        $link = LimoPaymentLink::query()->sole();
        $this->assertSame($bulk->id, $link->bulk_invoice_id);
        $this->assertNull($link->booking_id);
        $this->assertSame(100.0, $link->amount);

        Http::assertSent(static function (SentRequest $request) use ($bulk, $link): bool {
            $data = $request->data();

            return $data['confirmation_no'] === $bulk->reference
                && $data['erp_payment_id'] === $link->id
                && $data['amount'] === '100.000'
                && $data['customer_name'] === 'Dadabhai Travel'
                && count($data['trips']) === 2;
        });
    }

    public function test_asking_again_gives_the_same_link_with_what_is_owed_now(): void
    {
        $this->enablePortal();
        $this->fakePortal();
        $bulk = $this->bulk($this->customer());
        $bulks = app(BulkInvoices::class);

        $first = $bulks->paymentLink($bulk);
        $again = $bulks->paymentLink($bulk);
        $this->assertSame($first->id, $again->id);
        Http::assertSentCount(1);

        // Cash taken at the desk: the link now asks for the rest only.
        $bulks->pay($bulk, 30);
        $after = $bulks->paymentLink($bulk);
        $this->assertSame($first->id, $after->id);
        $this->assertSame(70.0, $after->amount);
        $this->assertSame(1, LimoPaymentLink::query()->count());
        Http::assertSentCount(2);
    }

    public function test_no_link_when_the_website_does_not_answer(): void
    {
        $this->enablePortal();
        Http::fake(['*' => Http::response('down', 500)]);
        $bulk = $this->bulk($this->customer());

        Livewire::test(Invoices::class)->set('tab', 'bulk')
            ->call('bulkPaymentLink', $bulk->id)
            ->assertHasErrors('bulk')
            ->assertSet('bulkLinkUrl', '');

        $this->assertSame(0, LimoPaymentLink::query()->count());
    }

    public function test_no_link_for_a_paid_or_cancelled_bulk_invoice(): void
    {
        $this->enablePortal();
        $this->fakePortal();
        $bulks = app(BulkInvoices::class);

        $paid = $this->bulk($this->customer());
        $bulks->pay($paid, 100);
        Livewire::test(Invoices::class)->call('bulkPaymentLink', $paid->id)->assertHasErrors('bulk');

        $cancelled = $this->bulk($this->customer());
        $bulks->cancel($cancelled);
        Livewire::test(Invoices::class)->call('bulkPaymentLink', $cancelled->id)->assertHasErrors('bulk');

        $this->assertSame(0, LimoPaymentLink::query()->count());
    }

    public function test_paying_the_link_pays_every_invoice_once(): void
    {
        $this->enablePortal();
        $this->fakePortal();
        $bulk = $this->bulk($this->customer());
        $link = app(BulkInvoices::class)->paymentLink($bulk);

        $payload = ['erp_payment_id' => $link->id, 'transaction_ref' => 'chg_1', 'amount' => '100.000', 'woo_order_id' => 55];
        $this->assertSame(200, $this->paid($payload)->getStatusCode());
        // The website sends it twice: nothing is taken twice.
        $this->assertSame(200, $this->paid($payload)->getStatusCode());

        $bulk = LimoBulkInvoice::query()->with('invoices')->findOrFail($bulk->id);
        $this->assertSame(LimoBulkInvoice::STATUS_PAID, $bulk->status());
        $this->assertSame(2, LimoReceipt::query()->count());
        $this->assertSame(100.0, (float) LimoReceipt::query()->sum('amount'));
        $this->assertSame('online', LimoReceipt::query()->value('method'));
        $this->assertStringContainsString((string) $bulk->reference, (string) LimoReceipt::query()->value('notes'));

        $link->refresh();
        $this->assertTrue($link->isPaid());
        $this->assertNull($link->unallocated);
    }

    public function test_money_paid_online_after_the_desk_took_it_is_never_lost(): void
    {
        $this->enablePortal();
        $this->fakePortal();
        $customer = $this->customer();
        $bulk = $this->bulk($customer);
        $other = $this->trip($customer, 25, '2026-07-01');
        $bulks = app(BulkInvoices::class);
        $link = $bulks->paymentLink($bulk);

        // The customer paid cash for all of it, then also paid the link.
        $bulks->pay($bulk, 100);
        $this->assertSame(200, $this->paid(['erp_payment_id' => $link->id, 'transaction_ref' => 'chg_2'])->getStatusCode());

        // It first clears what else this customer owes; the rest is kept on
        // the link and shown on the bulk invoice's row.
        $this->assertSame(LimoInvoice::STATUS_PAID, $other->fresh()?->status);
        $this->assertSame(125.0, (float) LimoReceipt::query()->sum('amount'));
        $this->assertSame(75.0, $link->refresh()->unallocated);

        Livewire::test(Invoices::class)->set('tab', 'bulk')->assertSeeHtml('data-bulk-overpaid');
    }

    public function test_a_link_paid_after_the_bulk_invoice_was_cancelled_still_pays_the_invoices(): void
    {
        $this->enablePortal();
        $this->fakePortal();
        $bulk = $this->bulk($this->customer());
        $bulks = app(BulkInvoices::class);
        $link = $bulks->paymentLink($bulk);
        $bulks->cancel($bulk);

        $this->assertSame(200, $this->paid(['erp_payment_id' => $link->id])->getStatusCode());

        $this->assertSame(100.0, (float) LimoReceipt::query()->sum('amount'));
        $this->assertSame(0, LimoInvoice::query()->where('status', '!=', LimoInvoice::STATUS_PAID)->count());
        $this->assertNull($link->refresh()->unallocated);
    }
}
