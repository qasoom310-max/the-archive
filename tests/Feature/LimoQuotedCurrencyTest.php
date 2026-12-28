<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Services\LimoInvoicePdf;
use Modules\Limousine\Services\ServiceOrderPortalClient;
use Modules\Limousine\Support\QuotedCurrency;
use Tests\TestCase;

/**
 * A trip priced in riyals is still charged in dinars, but the customer sees
 * the riyal figure beside it: in the payment link dialog, on the payment page
 * (sent to the portal) and on the invoice.
 */
final class LimoQuotedCurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    /**
     * @param  list<array{0: string, 1: float, 2: float}>  $trips  [currency, typed rate, BHD per unit]
     */
    private function booking(array $trips): LimoBooking
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Customer', 'phone' => '30000000']);
        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id,
            'pickup_at' => now()->addDay(),
            'status' => LimoBooking::STATUS_QUEUE,
        ]);

        foreach ($trips as $i => [$currency, $quote, $exchange]) {
            $bhd = $currency === 'BHD' ? $quote : round($quote * $exchange, 3);
            LimoLeg::query()->create([
                'legable_type' => LimoBooking::class,
                'legable_id' => $booking->id,
                'sequence' => $i,
                'status' => LimoLeg::STATUS_QUEUE,
                'start_at' => now()->addDay(),
                'from_location' => 'Bahrain airport',
                'to_location' => 'Khobar',
                'currency' => $currency,
                'quote_rate' => $currency === 'BHD' ? null : $quote,
                'exchange_rate' => $currency === 'BHD' ? null : $exchange,
                'rate' => $bhd, 'net_amount' => $bhd,
            ]);
        }

        $booking->recalcTotal();
        $booking->save();

        return $booking->refresh();
    }

    private function enablePortal(): void
    {
        $config = LimoPortalConfiguration::current();
        $config->portal_url = 'https://wanaan-bh.com';
        $config->shared_secret = 'test-secret';
        $config->enabled = true;
        $config->save();
    }

    public function test_a_trip_priced_in_riyals_gives_the_riyal_figure(): void
    {
        $quoted = QuotedCurrency::ofBooking($this->booking([['SAR', 450.0, 0.1]]));

        $this->assertNotNull($quoted);
        $this->assertSame('SAR', $quoted['code']);
        $this->assertSame('450.00 SAR', QuotedCurrency::format(45.0, $quoted));
        // A part payment converts at the same rate.
        $this->assertSame('225.00 SAR', QuotedCurrency::format(22.5, $quoted));
    }

    public function test_a_booking_in_dinars_or_in_two_foreign_currencies_shows_no_second_figure(): void
    {
        $this->assertNull(QuotedCurrency::ofBooking($this->booking([['BHD', 45.0, 1.0]])));
        $this->assertNull(QuotedCurrency::ofBooking($this->booking([['SAR', 450.0, 0.1], ['AED', 100.0, 0.1]])));
    }

    public function test_trips_priced_on_different_days_are_weighted_by_price(): void
    {
        // 100 SAR at 0.1 (10 BHD) and 300 SAR at 0.102 (30.6 BHD): 400 SAR for 40.6 BHD.
        $quoted = QuotedCurrency::ofBooking($this->booking([['SAR', 100.0, 0.1], ['SAR', 300.0, 0.102]]));

        $this->assertNotNull($quoted);
        $this->assertSame('400.00 SAR', QuotedCurrency::format(40.6, $quoted));
    }

    public function test_the_payment_page_is_sent_the_riyal_figure(): void
    {
        $this->enablePortal();
        $booking = $this->booking([['SAR', 450.0, 0.1]]);
        $leg = $booking->legs()->firstOrFail();
        Http::fake(['*/wp-json/wanaan/v1/booking' => Http::response(['url' => 'https://wanaan-bh.com/service-order/x', 'token' => 'x'], 200)]);

        $link = LimoPaymentLink::query()->create(['leg_id' => $leg->id, 'booking_id' => $booking->id, 'amount' => 45.0]);
        $this->assertTrue(app(ServiceOrderPortalClient::class)->push($link));

        Http::assertSent(static function ($request): bool {
            $body = json_decode($request->body(), true);

            return ($body['currency'] ?? null) === 'BHD'
                && ($body['amount'] ?? null) === '45.000'
                && ($body['quoted_currency'] ?? null) === 'SAR'
                && ($body['quoted_amount'] ?? null) === '450.000';
        });
    }

    public function test_a_booking_in_dinars_sends_no_riyal_figure(): void
    {
        $this->enablePortal();
        $booking = $this->booking([['BHD', 45.0, 1.0]]);
        Http::fake(['*/wp-json/wanaan/v1/booking' => Http::response(['url' => 'https://wanaan-bh.com/service-order/x', 'token' => 'x'], 200)]);

        $link = LimoPaymentLink::query()->create(['leg_id' => $booking->legs()->firstOrFail()->id, 'booking_id' => $booking->id, 'amount' => 45.0]);
        app(ServiceOrderPortalClient::class)->push($link);

        Http::assertSent(static fn ($request): bool => (json_decode($request->body(), true)['quoted_currency'] ?? null) === '');
    }

    public function test_the_payment_link_dialog_shows_the_riyal_figure(): void
    {
        $this->enablePortal();
        $booking = $this->booking([['SAR', 450.0, 0.1]]);

        Livewire::test(Bookings::class)
            ->call('openPaymentLink', $booking->legs()->firstOrFail()->id)
            ->assertSeeHtml('data-payment-quoted')
            ->assertSee('450.00 SAR')
            ->set('paymentAmount', '22.5')
            ->assertSee('225.00 SAR');
    }

    public function test_the_invoice_shows_the_riyal_figure(): void
    {
        $booking = $this->booking([['SAR', 450.0, 0.1]]);
        $invoice = $booking->createInvoice();

        $html = view('limousine::invoice-pdf', app(LimoInvoicePdf::class)->viewData($invoice))->render();

        $this->assertStringContainsString('data-invoice-quoted', $html);
        $this->assertStringContainsString('450.00 SAR', $html);
    }

    public function test_an_invoice_in_dinars_has_no_riyal_line(): void
    {
        $invoice = $this->booking([['BHD', 45.0, 1.0]])->createInvoice();

        $html = view('limousine::invoice-pdf', app(LimoInvoicePdf::class)->viewData($invoice))->render();

        $this->assertStringNotContainsString('data-invoice-quoted', $html);
    }
}
