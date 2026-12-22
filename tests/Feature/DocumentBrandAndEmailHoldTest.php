<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Branding\DocumentBrand;
use App\Erp\Mail\CustomerDocument;
use App\Erp\Mail\CustomerMailer;
use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Quotations;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Services\QuotationPdf;
use Tests\TestCase;

/**
 * A database prints its documents in its own colours, and can hold every
 * email to its customers.
 *
 * Rent A Car and Limousine are shared by every business on the system, so
 * both are settings, never something written into a view. With nothing set
 * the documents are exactly what they were.
 */
final class DocumentBrandAndEmailHoldTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'name' => 'Qassim']));
        app(ModuleManager::class)->install('limousine');
    }

    private function quote(): LimoQuotation
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Trading', 'phone' => '33000000', 'email' => 'demo@example.com']);

        $quote = LimoQuotation::query()->create([
            'customer_id' => $customer->id,
            'quote_date' => now(),
            'valid_until' => now()->addWeek(),
            'requested_by' => 'Office',
            'prepared_by' => 'Qassim',
            'status' => LimoQuotation::STATUS_DRAFT,
        ]);

        LimoLeg::query()->create([
            'legable_type' => LimoQuotation::class,
            'legable_id' => $quote->id,
            'sequence' => 0,
            'service_type' => 'transfer',
            'from_location' => 'Airport',
            'to_location' => 'Manama',
            'start_at' => now()->addDay(),
            'rate' => 20,
            'net_amount' => 20,
            'line_total' => 20,
        ]);
        $quote->refresh()->recalcTotal();

        return $quote->refresh();
    }

    private function html(LimoQuotation $quote): string
    {
        return view('limousine::quotation-pdf', app(QuotationPdf::class)->viewData($quote))->render();
    }

    public function test_with_nothing_set_the_documents_keep_their_colours(): void
    {
        $this->assertSame('#FFC837', DocumentBrand::band());
        $this->assertNull(DocumentBrand::stripe());
        $this->assertSame('#eab308', DocumentBrand::accent());
        $this->assertSame('#0b1220', DocumentBrand::dark());

        $html = $this->html($this->quote());
        $this->assertStringContainsString('.topbar { background: #FFC837; height: 40px;', $html);
    }

    public function test_a_database_prints_in_its_own_colours(): void
    {
        Setting::setMany([
            DocumentBrand::BAND_KEY => '#111111',
            DocumentBrand::ACCENT_KEY => '#82BC00',
            DocumentBrand::DARK_KEY => '#111111',
        ]);

        $html = $this->html($this->quote());
        $this->assertStringContainsString('.topbar { background: #111111; border-bottom: 6px solid #82BC00; height: 40px;', $html);
        $this->assertStringNotContainsString('#FFC837', $html);

        // The letterhead family (service order, statement, coupon) follows too.
        $styles = view('components.pdf-styles')->render();
        $this->assertStringContainsString('table.doc-head { width: 100%; background: #111111;', $styles);
        $this->assertStringContainsString('#82BC00', $styles);
        $this->assertStringNotContainsString('#eab308', $styles);

        // And the PDF still renders.
        $this->assertStringStartsWith('%PDF', app(QuotationPdf::class)->render($this->quote()));
    }

    public function test_a_setting_that_is_not_a_colour_never_reaches_the_page(): void
    {
        Setting::set(DocumentBrand::BAND_KEY, 'red; } body { display: none');

        $this->assertSame('#FFC837', DocumentBrand::band());
    }

    public function test_text_on_a_colour_stays_readable(): void
    {
        $this->assertSame('#ffffff', DocumentBrand::inkOn('#111111'));
        $this->assertSame('#111827', DocumentBrand::inkOn('#FFC837'));
        $this->assertSame('#111827', DocumentBrand::inkOn('#82BC00'));
    }

    public function test_on_hold_a_send_button_sends_nothing_and_says_why(): void
    {
        Mail::fake();
        Setting::set(CustomerMailer::HOLD_KEY, true);
        $quote = $this->quote();

        Livewire::test(Quotations::class)
            ->call('openSend', $quote->id)
            ->set('sendEmail', 'demo@example.com')
            ->call('sendQuotation')
            ->assertHasErrors('sendEmail');

        Mail::assertNothingSent();
        $this->assertNull($quote->refresh()->sent_at);
    }

    public function test_on_hold_the_automatic_emails_stop_even_when_switched_on(): void
    {
        Mail::fake();
        Setting::setMany(['mail.customer_documents' => true, CustomerMailer::HOLD_KEY => true]);

        $mailer = app(CustomerMailer::class);
        $this->assertFalse($mailer->enabled());
        $this->assertNotNull($mailer->refusal('demo@example.com'));
        $this->assertFalse($mailer->send('demo@example.com', CustomerDocument::fromTemplate('quotation', 'Demo Trading', [], [], [], 'Quotation', false)));

        Mail::assertNothingSent();
    }

    public function test_without_the_hold_a_send_button_works_as_before(): void
    {
        Mail::fake();
        $quote = $this->quote();

        Livewire::test(Quotations::class)
            ->call('openSend', $quote->id)
            ->set('sendEmail', 'demo@example.com')
            ->call('sendQuotation')
            ->assertHasNoErrors();

        $this->assertNotNull($quote->refresh()->sent_at);
    }

    public function test_the_hashtag_database_gets_its_look_and_the_hold_and_no_other_does(): void
    {
        Storage::fake('public');
        $migration = require database_path('migrations/2026_12_21_100001_hashtag_limo_document_brand_and_email_hold.php');

        Setting::set('company.name', 'Some Other Company');
        $migration->up();
        $this->assertNull(DocumentBrand::stripe());
        $this->assertFalse(app(CustomerMailer::class)->held());

        Setting::setMany(['company.name' => 'Hashtag Limo W.L.L', 'company.phone' => '+973 1700 0000']);
        $migration->up();

        $this->assertSame('#111111', DocumentBrand::band());
        $this->assertSame('#82BC00', DocumentBrand::stripe());
        $this->assertTrue(app(CustomerMailer::class)->held());
        // What somebody typed is kept; what was empty is filled in.
        $this->assertSame('Hashtag Limo W.L.L', Setting::get('company.name'));
        $this->assertSame('+973 1700 0000', Setting::get('company.phone'));
        $this->assertSame('info@hashtaglimo.com', Setting::get('company.email'));
        $this->assertSame('company/hashtag-limo.png', Setting::get('company.logo'));
        Storage::disk('public')->assertExists('company/hashtag-limo.png');
    }
}
