<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Money\Currencies;
use App\Erp\Money\DisplayCurrency;
use App\Erp\Money\ExchangeRateService;
use App\Erp\Money\ExchangeRateUnavailable;
use App\Erp\Settings\Setting;
use App\Http\Middleware\ConvertDocumentCurrency;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\LimoInvoicePdf;
use Tests\TestCase;

/**
 * Downloading an invoice or receipt (or a list of them) in another currency:
 * the printed amounts are converted at today's rate, the file says which
 * currency and rate, and nothing stored or shown on screen changes.
 */
final class DocumentCurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_accountant' => true]));
        Setting::set('currency.default', 'BHD');
        app(ModuleManager::class)->install('limousine');
    }

    private function fakeRate(string $code, float $rate): void
    {
        Http::fake(['open.er-api.com/*' => Http::response(['rates' => [$code => $rate]])]);
    }

    private function invoice(float $fare = 45): LimoInvoice
    {
        $customer = LimoCustomer::query()->create(['name' => 'Gulf Energy Co', 'type' => 'company']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => $fare]);

        return $booking->syncInvoice();
    }

    private function loadRoutes(): void
    {
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::middleware('web')->group(base_path('Modules/Rental/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    public function test_only_other_known_currencies_can_be_picked(): void
    {
        $this->assertTrue(DisplayCurrency::offered('SAR'));
        $this->assertTrue(DisplayCurrency::offered('usd'));
        $this->assertFalse(DisplayCurrency::offered('BHD'), 'the database\'s own currency is the default, not a pick');
        $this->assertFalse(DisplayCurrency::offered('XYZ'));
        $this->assertFalse(DisplayCurrency::offered(''));
        $this->assertArrayNotHasKey('BHD', DisplayCurrency::options());
        $this->assertArrayHasKey('SAR', DisplayCurrency::options());
    }

    public function test_amounts_are_converted_only_inside_the_download(): void
    {
        $this->fakeRate('SAR', 10.0);
        $display = DisplayCurrency::for('SAR', app(ExchangeRateService::class));
        $this->assertNotNull($display);

        $this->assertSame('45.00 BD', Currencies::format(45));
        $this->assertSame('450.00 SR', Currencies::showingIn($display, static fn (): string => Currencies::format(45)));
        // An explicit code is the document stating its own figure: left alone.
        $this->assertSame('45.00 BD', Currencies::showingIn($display, static fn (): string => Currencies::format(45, 'BHD')));
        $this->assertSame('45.00 BD', Currencies::format(45), 'nothing is converted after the download');

        try {
            Currencies::showingIn($display, static function (): never {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }
        $this->assertNull(Currencies::display(), 'put back even when the download fails');
    }

    public function test_a_dollar_pegged_currency_still_works_when_the_rate_lookup_fails(): void
    {
        Http::fake(['open.er-api.com/*' => Http::response([], 500)]);

        $display = DisplayCurrency::for('SAR', app(ExchangeRateService::class));
        $this->assertNotNull($display);
        $this->assertEqualsWithDelta(9.973404, $display->rate, 0.000001);

        $this->expectException(ExchangeRateUnavailable::class);
        DisplayCurrency::for('EUR', app(ExchangeRateService::class));
    }

    public function test_an_invoice_downloads_in_the_picked_currency_with_the_original_total(): void
    {
        $this->loadRoutes();
        $this->fakeRate('SAR', 10.0);
        $invoice = $this->invoice(45);

        $response = $this->get('/app/limousine/invoice/' . $invoice->id . '/download?currency=SAR');
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString(
            'tax-invoice-' . str_replace('/', '-', (string) $invoice->reference) . '-SAR.pdf',
            (string) $response->headers->get('Content-Disposition'),
        );

        $display = DisplayCurrency::for('SAR', app(ExchangeRateService::class));
        $html = Currencies::showingIn($display, fn (): string => view('limousine::invoice-pdf', app(LimoInvoicePdf::class)->viewData($invoice->fresh()))->render());
        $this->assertStringContainsString('450.00 SR', $html);
        $this->assertStringContainsString('data-currency-note', $html);
        $this->assertStringContainsString('1 BD = 10 SR', $html);
        $this->assertStringContainsString('45.00 BD', $html, 'the bill\'s own total is stated in dinars');

        // Stored figures are untouched.
        $this->assertEqualsWithDelta(45.0, (float) $invoice->fresh()?->total, 0.001);
    }

    public function test_an_ordinary_download_has_no_currency_note(): void
    {
        $invoice = $this->invoice(45);
        $html = view('limousine::invoice-pdf', app(LimoInvoicePdf::class)->viewData($invoice))->render();

        $this->assertStringNotContainsString('data-currency-note', $html);
        $this->assertStringContainsString('45.00 BD', $html);
    }

    public function test_the_list_exports_are_converted_and_say_so(): void
    {
        $this->loadRoutes();
        $this->fakeRate('USD', 2.659574);
        $this->invoice(100);

        $print = $this->get('/app/limousine/invoice/export/print?tab=all&currency=USD');
        $print->assertOk()->assertSee('$265.96', false)->assertSee('Amounts shown in US Dollar (USD)', false);

        $csv = $this->get('/app/limousine/invoice/export/csv?tab=all&currency=USD');
        $csv->assertOk();
        $this->assertMatchesRegularExpression('/filename="?limousine-invoices[^";]*-USD\.csv/', (string) $csv->headers->get('Content-Disposition'));
        $body = $csv->streamedContent();
        $this->assertStringContainsString('$265.96', $body);
        $this->assertStringContainsString('Amounts shown in US Dollar (USD)', $body);
        $this->assertStringNotContainsString('100.00 BD', str_replace('documents are issued in', '', $body));
    }

    public function test_a_receipt_and_the_rental_routes_carry_the_conversion(): void
    {
        $this->loadRoutes();
        $this->fakeRate('AED', 9.767287);
        $invoice = $this->invoice(40);
        $receipt = LimoReceipt::query()->create([
            'customer_id' => $invoice->customer_id, 'invoice_id' => $invoice->id,
            'amount' => 40, 'date' => now()->toDateString(), 'method' => 'cash',
        ]);

        $response = $this->get('/app/limousine/receipt/' . $receipt->id . '/download?currency=AED');
        $response->assertOk();
        $this->assertStringContainsString('-AED.pdf', (string) $response->headers->get('Content-Disposition'));

        foreach (['limousine.invoice.download', 'limousine.receipt.download', 'limousine.invoice.export.csv', 'limousine.receipt.export.print', 'limousine.invoice.bulk.download', 'rental.invoice.download', 'rental.receipt.download', 'rental.invoice.export.excel', 'rental.receipt.export.pdf'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains(ConvertDocumentCurrency::class, $route->gatherMiddleware(), $name);
        }
    }

    public function test_no_rate_means_a_clear_refusal_not_wrong_figures(): void
    {
        $this->loadRoutes();
        Http::fake(['open.er-api.com/*' => Http::response([], 500)]);
        $invoice = $this->invoice(45);

        $this->get('/app/limousine/invoice/' . $invoice->id . '/download?currency=EUR')
            ->assertStatus(503)
            ->assertSee('could not be fetched', false);

        // Junk or the database's own currency is just an ordinary download.
        $this->get('/app/limousine/invoice/' . $invoice->id . '/download?currency=BHD')->assertOk();
        $this->get('/app/limousine/invoice/' . $invoice->id . '/download?currency=NOPE')->assertOk();
    }

    public function test_the_picker_puts_the_currency_on_every_download_link(): void
    {
        $this->fakeRate('SAR', 9.973404);
        $invoice = $this->invoice(45);

        Livewire::test(Invoices::class)
            ->assertSee('data-document-currency', false)
            ->assertDontSee('currency=SAR', false)
            ->set('currency', 'sar')
            ->assertSet('currency', 'SAR')
            ->assertSee('/invoice/' . $invoice->id . '/download?currency=SAR', false)
            ->assertSee('export/csv?', false)
            ->assertSee('&amp;currency=SAR', false)
            ->assertSee('1 BD = 9.9734 SR', false)
            ->set('currency', 'BHD')
            ->assertSet('currency', '')
            ->set('currency', 'XYZ')
            ->assertSet('currency', '');
    }
}
