<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Mail\CustomerDocument;
use App\Erp\Mail\CustomerMailer;
use App\Erp\Mail\EmailTracking;
use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Models\ActivityLog;
use App\Models\CustomerEmailTrack;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Quotations;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Services\CustomerDocumentEmails;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * "Opened" and "Link pressed" for emails to customers: an email that knows
 * its record carries a hidden picture and a counted button; a mail program
 * asking for the picture marks it opened, a press of the button marks it
 * pressed, and the list shows a small mark beside the record. Emails to
 * staff, tests and previews are left exactly as they were.
 */
final class CustomerEmailTrackingTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutDefer();
        $this->owner = User::factory()->create(['is_admin' => true, 'name' => 'Owner']);
        $this->actingAs($this->owner);
        Setting::set('company.name', 'Demo Limousine');
    }

    /** @param  array{label: string, url: string}|null  $button */
    private function document(?array $button = null): CustomerDocument
    {
        return new CustomerDocument(
            subject: 'Your quotation QT/00001',
            heading: 'Your quotation',
            customerName: 'Demo',
            paragraphs: ['Please find your quotation.'],
            facts: [['Quotation no.', 'QT/00001']],
            attachments: [],
            label: 'Quotation QT/00001',
            withTerms: false,
            button: $button,
        );
    }

    /** The email as the mail server was given it. */
    private function lastHtml(): string
    {
        /** @var \Illuminate\Mail\Transport\ArrayTransport $transport */
        $transport = Mail::mailer()->getSymfonyTransport();
        $message = $transport->messages()->last()?->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $message);

        return (string) $message->getHtmlBody();
    }

    /** @return array{0: string, 1: string} the two addresses in the last email: picture, button */
    private function addresses(): array
    {
        $track = CustomerEmailTrack::query()->latest('id')->firstOrFail();
        $base = '/api/mail/' . (int) app(\App\Erp\Tenancy\WorkspaceManager::class)->activeWorkspaceId() . '/' . $track->token;

        return [$base . '/seen.gif', $base . '/go'];
    }

    public function test_an_email_about_a_record_carries_the_picture_and_is_remembered(): void
    {
        $sent = app(CustomerMailer::class)->send('customer@example.com', $this->document()->about($this->owner));

        $this->assertTrue($sent);
        $track = CustomerEmailTrack::query()->sole();
        $this->assertSame($this->owner->getMorphClass(), $track->record_type);
        $this->assertSame((int) $this->owner->id, $track->record_id);
        $this->assertSame('customer@example.com', $track->to_address);
        $this->assertSame('Quotation QT/00001', $track->label);
        $this->assertNotNull($track->sent_at);
        $this->assertNull($track->link_url);
        $this->assertSame(40, strlen($track->token));

        $html = $this->lastHtml();
        $this->assertStringContainsString('/' . $track->token . '/seen.gif', $html);
        $this->assertStringNotContainsString('/go"', $html);
        // The picture sits inside the page, not after it.
        $this->assertLessThan(strripos($html, '</body>'), strpos($html, 'seen.gif'));
    }

    public function test_an_email_with_no_record_is_left_exactly_as_it_was(): void
    {
        app(CustomerMailer::class)->send('team@example.com', $this->document(['label' => 'Open the orders', 'url' => 'https://erp.example.com/app/rental/order']));

        $this->assertSame(0, CustomerEmailTrack::query()->count());
        $html = $this->lastHtml();
        $this->assertStringNotContainsString('seen.gif', $html);
        $this->assertStringNotContainsString('/api/mail/', $html);
        $this->assertSame(2, substr_count($html, 'href="https://erp.example.com/app/rental/order"'));
    }

    public function test_the_button_is_counted_and_the_written_link_stays_as_it_is(): void
    {
        $pay = 'https://pay.example.com/charge?id=tr_1&lang=en';
        app(CustomerMailer::class)->send('customer@example.com', $this->document(['label' => 'Pay now', 'url' => $pay])->about($this->owner));

        $track = CustomerEmailTrack::query()->sole();
        $this->assertSame($pay, $track->link_url);

        $html = $this->lastHtml();
        // The button goes through the ERP; the address written under it is the real one.
        $this->assertSame(1, substr_count($html, '/' . $track->token . '/go"'));
        $this->assertSame(1, substr_count($html, 'href="' . e($pay) . '"'));
        $this->assertStringContainsString('>' . e($pay) . '</a>', $html);
    }

    public function test_a_mail_program_asking_for_the_picture_marks_the_email_opened_once_in_the_history(): void
    {
        app(CustomerMailer::class)->send('customer@example.com', $this->document()->about($this->owner));
        [$picture] = $this->addresses();
        auth()->logout();

        $this->travel(5)->minutes();
        $answer = $this->get($picture);
        $answer->assertOk()->assertHeader('Content-Type', 'image/gif');
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->assertStringStartsWith('GIF89a', (string) $answer->getContent());

        $this->travel(1)->hours();
        $this->get($picture)->assertOk();

        $track = CustomerEmailTrack::query()->sole();
        $this->assertSame(2, $track->open_count);
        $this->assertNotNull($track->first_opened_at);
        $this->assertTrue($track->last_opened_at?->gt($track->first_opened_at));
        $this->assertNull($track->first_pressed_at);

        // Said once, on the record's own history, by nobody signed in.
        $log = ActivityLog::query()->where('action', 'email_opened')->sole();
        $this->assertSame('System', $log->user_name);
        $this->assertSame($this->owner->getMorphClass(), $log->subject_type);
        $this->assertSame((int) $this->owner->id, (int) $log->subject_id);
        $this->assertStringContainsString('Quotation QT/00001: opened by customer@example.com', (string) $log->description);
    }

    public function test_pressing_the_button_sends_the_customer_on_and_marks_the_email(): void
    {
        $pay = 'https://pay.example.com/charge?id=tr_1&lang=en';
        app(CustomerMailer::class)->send('customer@example.com', $this->document(['label' => 'Pay now', 'url' => $pay])->about($this->owner));
        [, $button] = $this->addresses();
        auth()->logout();

        $this->travel(5)->minutes();
        $this->get($button)->assertRedirect($pay);
        $this->get($button)->assertRedirect($pay);

        $track = CustomerEmailTrack::query()->sole();
        $this->assertSame(2, $track->press_count);
        $this->assertNotNull($track->first_pressed_at);
        // Whoever pressed it has it open, even with pictures switched off.
        $this->assertNotNull($track->first_opened_at);
        $this->assertSame(0, $track->open_count);

        $this->assertSame(1, ActivityLog::query()->where('action', 'email_link')->count());
        $this->assertSame(0, ActivityLog::query()->where('action', 'email_opened')->count());
    }

    public function test_the_button_address_cannot_send_anyone_anywhere_else(): void
    {
        $pay = 'https://pay.example.com/charge?id=tr_1';
        app(CustomerMailer::class)->send('customer@example.com', $this->document(['label' => 'Pay now', 'url' => $pay])->about($this->owner));
        [, $button] = $this->addresses();
        $this->travel(5)->minutes();

        // Whatever is added to the address, it goes where the email's own button went.
        $this->get($button . '?u=https://evil.example.com&url=https://evil.example.com&to=https://evil.example.com')->assertRedirect($pay);

        // An email with no button has nowhere to go; an unknown token is nothing.
        app(CustomerMailer::class)->send('customer@example.com', $this->document()->about($this->owner));
        [, $none] = $this->addresses();
        $this->get($none)->assertNotFound();
        $this->get('/api/mail/0/' . str_repeat('a', 40) . '/go')->assertNotFound();
        $this->get('/api/mail/0/short/go')->assertNotFound();
    }

    public function test_an_unknown_token_gets_the_same_picture_and_changes_nothing(): void
    {
        app(CustomerMailer::class)->send('customer@example.com', $this->document()->about($this->owner));
        $this->travel(5)->minutes();

        $answer = $this->get('/api/mail/0/' . str_repeat('a', 40) . '/seen.gif');
        $answer->assertOk()->assertHeader('Content-Type', 'image/gif');

        $this->assertSame(0, CustomerEmailTrack::query()->sole()->open_count);
        $this->assertSame(0, ActivityLog::query()->where('action', 'email_opened')->count());
    }

    public function test_a_mail_filter_that_looks_the_second_it_lands_is_not_the_customer(): void
    {
        Carbon::setTestNow('2026-12-24 12:00:00');
        $pay = 'https://pay.example.com/charge?id=tr_1';
        app(CustomerMailer::class)->send('customer@example.com', $this->document(['label' => 'Pay now', 'url' => $pay])->about($this->owner));
        [$picture, $button] = $this->addresses();

        Carbon::setTestNow('2026-12-24 12:00:04');
        $this->get($picture)->assertOk();
        // The filter is still taken to the page: only the counting is skipped.
        $this->get($button)->assertRedirect($pay);

        $track = CustomerEmailTrack::query()->sole();
        $this->assertSame(0, $track->open_count);
        $this->assertSame(0, $track->press_count);
        $this->assertNull($track->first_opened_at);

        Carbon::setTestNow('2026-12-24 12:00:30');
        $this->get($picture)->assertOk();
        $this->assertSame(1, CustomerEmailTrack::query()->sole()->open_count);
    }

    public function test_an_email_the_mail_server_never_took_shows_no_mark(): void
    {
        CustomerEmailTrack::query()->create([
            'token' => str_repeat('b', 40),
            'record_type' => $this->owner->getMorphClass(),
            'record_id' => $this->owner->id,
            'label' => 'Quotation QT/00001',
            'to_address' => 'customer@example.com',
            'sent_at' => null,
        ]);

        $this->assertSame([], app(EmailTracking::class)->marksFor([$this->owner]));
        // And its picture counts nothing.
        $this->get('/api/mail/0/' . str_repeat('b', 40) . '/seen.gif')->assertOk();
        $this->assertSame(0, CustomerEmailTrack::query()->sole()->open_count);
    }

    public function test_a_send_that_fails_still_fails_the_same_way_and_leaves_no_mark(): void
    {
        Mail::extend('down', static fn (): \Symfony\Component\Mailer\Transport\AbstractTransport => new class extends \Symfony\Component\Mailer\Transport\AbstractTransport
        {
            protected function doSend(\Symfony\Component\Mailer\SentMessage $message): void
            {
                throw new \RuntimeException('Connection to the mail server was closed.');
            }

            public function __toString(): string
            {
                return 'down://';
            }
        });
        config(['mail.mailers.down' => ['transport' => 'down'], 'mail.default' => 'down']);

        $sent = app(CustomerMailer::class)->send('customer@example.com', $this->document()->about($this->owner));

        $this->assertFalse($sent);
        $this->assertNull(CustomerEmailTrack::query()->sole()->sent_at);
        $this->assertSame([], app(EmailTracking::class)->marksFor([$this->owner]));
        $this->assertSame(1, ActivityLog::query()->where('description', 'like', 'Email to customer@example.com failed:%')->count());
    }

    public function test_the_mark_tells_the_best_news_of_all_the_emails_for_a_record(): void
    {
        $tracking = app(EmailTracking::class);
        $mailer = app(CustomerMailer::class);

        $this->assertCount(0, $tracking->marksFor([$this->owner]));

        Carbon::setTestNow('2026-12-20 09:00:00');
        $mailer->send('old@example.com', $this->document(['label' => 'Pay now', 'url' => 'https://pay.example.com/1'])->about($this->owner));
        [$picture, $button] = $this->addresses();
        $this->assertSame('sent', $tracking->marksFor([$this->owner])[$this->owner->id]['state']);

        Carbon::setTestNow('2026-12-21 10:00:00');
        $this->get($picture);
        $mark = $tracking->marksFor([$this->owner])[$this->owner->id];
        $this->assertSame('opened', $mark['state']);
        $this->assertSame(1, $mark['opens']);

        // Sent again to a new address: the mark names the newest address, and
        // the open of the first one still counts.
        Carbon::setTestNow('2026-12-22 11:00:00');
        $mailer->send('new@example.com', $this->document()->about($this->owner));
        $mark = $tracking->marksFor([$this->owner])[$this->owner->id];
        $this->assertSame('opened', $mark['state']);
        $this->assertSame('new@example.com', $mark['to']);
        $this->assertSame(2, $mark['emails']);

        Carbon::setTestNow('2026-12-23 12:00:00');
        $this->get($button);
        $mark = $tracking->marksFor([$this->owner])[$this->owner->id];
        $this->assertSame('pressed', $mark['state']);
        $this->assertSame('2026-12-23 12:00:00', $mark['pressed_at']?->format('Y-m-d H:i:s'));
    }

    /** A made-up email about this record, already opened by the customer. */
    private function opened(\Illuminate\Database\Eloquent\Model $record): void
    {
        CustomerEmailTrack::query()->create([
            'token' => \Illuminate\Support\Str::random(40),
            'record_type' => $record->getMorphClass(),
            'record_id' => $record->getKey(),
            'label' => 'Demo',
            'to_address' => 'customer@example.com',
            'sent_at' => now()->subDay(),
            'first_opened_at' => now()->subHour(),
            'last_opened_at' => now()->subHour(),
            'open_count' => 1,
        ]);
    }

    /**
     * How many marks a list draws, and that each one says "opened".
     *
     * @param  class-string<\Livewire\Component>  $component
     * @param  array<string, string>  $with
     */
    private function marksOn(string $component, array $with = []): int
    {
        $html = Livewire::test($component, $with)->html();
        $this->assertSame(substr_count($html, 'data-email-seen='), substr_count($html, 'data-email-seen="opened"'));

        return substr_count($html, 'data-email-seen=');
    }

    public function test_the_limousine_booking_invoice_and_receipt_lists_show_the_mark(): void
    {
        app(ModuleManager::class)->install('limousine');
        $customer = LimoCustomer::query()->create(['name' => 'Demo Customer', 'phone' => '39000000']);

        // A booking with a part payment: one trip, one invoice, one receipt.
        Livewire::test(\Modules\Limousine\Livewire\BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Office')
            ->set('legs.0.from_location', 'Hotel')
            ->set('legs.0.to_location', 'Airport')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('legs.0.rate', '45')
            ->set('legs.0.car_details', 'Sedan')
            ->set('advance', '10')
            ->call('save')->assertHasNoErrors();

        $booking = \Modules\Limousine\Models\LimoBooking::query()->sole();
        $invoice = \Modules\Limousine\Models\LimoInvoice::query()->sole();
        $receipt = \Modules\Limousine\Models\LimoReceipt::query()->sole();

        // Nothing emailed yet: no list draws a mark.
        $this->assertSame(0, $this->marksOn(\Modules\Limousine\Livewire\Bookings::class, ['tab' => 'all']));
        $this->assertSame(0, $this->marksOn(\Modules\Limousine\Livewire\Invoices::class));
        $this->assertSame(0, $this->marksOn(\Modules\Limousine\Livewire\Receipts::class, ['tab' => 'all']));

        $this->opened($booking);
        $this->opened($invoice);
        $this->opened($receipt);

        $this->assertSame(1, $this->marksOn(\Modules\Limousine\Livewire\Bookings::class, ['tab' => 'all']));
        $this->assertSame(1, $this->marksOn(\Modules\Limousine\Livewire\Invoices::class));
        $this->assertSame(1, $this->marksOn(\Modules\Limousine\Livewire\Receipts::class, ['tab' => 'all']));
    }

    public function test_the_rent_a_car_lists_show_the_mark(): void
    {
        app(ModuleManager::class)->install('rental');
        $customer = \Modules\Rental\Models\RentalCustomer::query()->create(['name' => 'Demo Renter', 'phone' => '36000000']);
        $vehicle = \Modules\Rental\Models\Vehicle::query()->create(['name' => 'Eco Sport', 'daily_rate' => 10]);

        $quote = \Modules\Rental\Models\RentalQuotation::query()->create([
            'customer_id' => $customer->id, 'start_date' => Carbon::today(), 'end_date' => Carbon::today()->addDays(3),
            'rate' => 20, 'days' => 3, 'subtotal' => 60, 'total' => 60,
        ]);
        $invoice = \Modules\Rental\Models\RentalInvoice::query()->create([
            'customer_id' => $customer->id, 'issue_date' => Carbon::today(), 'subtotal' => 60, 'total' => 60,
        ]);
        $receipt = \Modules\Rental\Models\RentalReceipt::query()->create([
            'invoice_id' => $invoice->id, 'customer_id' => $customer->id, 'date' => Carbon::today(), 'amount' => 30, 'method' => 'cash',
        ]);
        $order = \Modules\Rental\Models\RentalOrder::query()->create([
            'customer_id' => $customer->id, 'vehicle_id' => $vehicle->id,
            'order_date' => Carbon::today(), 'start_date' => Carbon::today(), 'end_date' => Carbon::today()->addDay(),
            'rate_type' => 'daily', 'rate' => 10, 'state' => \Modules\Rental\Models\RentalOrder::STATE_ACTIVE,
        ]);

        foreach ([$quote, $invoice, $receipt, $order] as $record) {
            $this->opened($record);
        }

        $this->assertSame(1, $this->marksOn(\Modules\Rental\Livewire\Quotations::class));
        $this->assertSame(1, $this->marksOn(\Modules\Rental\Livewire\Invoices::class));
        $this->assertSame(1, $this->marksOn(\Modules\Rental\Livewire\Receipts::class));
        $this->assertSame(1, $this->marksOn(\Modules\Rental\Livewire\Orders::class));
    }

    public function test_a_quotation_emailed_to_the_customer_shows_its_mark_on_the_list(): void
    {
        app(ModuleManager::class)->install('limousine');
        Setting::set('mail.customer_documents', true);

        $customer = LimoCustomer::query()->create(['name' => 'Demo Customer', 'phone' => '39000000', 'email' => 'customer@example.com']);
        $quote = LimoQuotation::query()->create([
            'customer_id' => $customer->id,
            'quote_date' => Carbon::today(),
            'pickup_at' => now()->addDay(),
            'fare' => 60,
        ]);
        $other = LimoQuotation::query()->create([
            'customer_id' => $customer->id,
            'quote_date' => Carbon::today(),
            'pickup_at' => now()->addDay(),
            'fare' => 80,
        ]);

        app(CustomerDocumentEmails::class)->quotationCreated((int) $quote->id, now: true);

        $track = CustomerEmailTrack::query()->sole();
        $this->assertSame($quote->getMorphClass(), $track->record_type);
        $this->assertSame((int) $quote->id, $track->record_id);
        $this->assertSame('Quotation ' . $quote->reference, $track->label);

        Livewire::test(Quotations::class)
            ->assertSeeHtml('data-email-seen="sent"')
            ->assertDontSeeHtml('data-email-seen="opened"');

        [$picture] = $this->addresses();
        $this->travel(5)->minutes();
        $this->get($picture)->assertOk();

        $page = Livewire::test(Quotations::class)->assertSeeHtml('data-email-seen="opened"');
        // One mark only: the quotation that was never emailed has none.
        $this->assertSame(1, substr_count($page->html(), 'data-email-seen='));
        $this->assertNotSame($quote->id, $other->id);

        // On the quotation's own history, where the follow-up report reads it.
        $log = ActivityLog::query()->where('action', 'email_opened')->sole();
        $this->assertSame($quote->getMorphClass(), $log->subject_type);
        $this->assertSame((int) $quote->id, (int) $log->subject_id);
    }
}
