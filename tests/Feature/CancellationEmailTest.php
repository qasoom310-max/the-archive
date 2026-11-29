<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Mail\CustomerDocumentMail;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Rental\Livewire\OrderForm;
use Modules\Rental\Livewire\Orders;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * Cancelling a limousine trip / booking or a car hire order emails the
 * customer: which trips or hire, and what happens to what they paid.
 */
final class CancellationEmailTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutDefer();
        Mail::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
        Setting::set('company.name', 'Wanaan Car Rental W.L.L');
        Setting::set('mail.customer_documents', true);
    }

    /**
     * @param  list<array{0: string, 1: float}>  $trips  start offset, price
     */
    private function booking(array $trips, bool $paid, ?string $email = 'helen@example.com'): LimoBooking
    {
        $total = array_sum(array_column($trips, 1));
        $booking = LimoBooking::query()->create([
            'reference' => 'BK/' . fake()->unique()->numberBetween(1000, 9999),
            'customer_id' => LimoCustomer::query()->create(['name' => 'Helen Friberg', 'email' => $email])->id,
            'status' => LimoBooking::STATUS_QUEUE,
            'fare' => $total,
            'advance' => $paid ? $total : 0,
            'payment_status' => $paid ? LimoBooking::PAYMENT_PAID : LimoBooking::PAYMENT_UNPAID,
            'requested_by' => 'Customer', 'prepared_by' => 'Office',
        ]);

        foreach ($trips as $i => [$startsIn, $price]) {
            LimoLeg::query()->create([
                'legable_type' => LimoBooking::class, 'legable_id' => $booking->id,
                'sequence' => $i, 'status' => LimoLeg::STATUS_QUEUE,
                'start_at' => now()->add($startsIn), 'from_location' => 'Airport', 'to_location' => 'Hotel',
                'rate' => $price, 'net_amount' => $price,
            ]);
        }

        return $booking->refresh();
    }

    private function cancelFromList(LimoLeg $leg, bool $asCoupon = false): void
    {
        Livewire::test(Bookings::class)
            ->call('openCancel', $leg->id)
            ->set('cancelAsCoupon', $asCoupon)
            ->call('confirmCancel');
    }

    private function text(CustomerDocumentMail $mail): string
    {
        return implode(' ', $mail->document->paragraphs) . ' '
            . implode(' ', array_map(static fn (array $f): string => $f[0] . ' ' . $f[1], $mail->document->facts));
    }

    public function test_an_unpaid_trip_cancelled_from_the_list_emails_the_customer(): void
    {
        $leg = $this->booking([['3 days', 25]], paid: false)->legs()->firstOrFail();

        $this->cancelFromList($leg);

        Mail::assertSent(CustomerDocumentMail::class, 1);
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $mail): bool => $mail->hasTo('helen@example.com')
            && str_contains($mail->document->subject, 'Cancellation')
            && str_contains($this->text($mail), (string) $leg->reference)
            && str_contains($this->text($mail), 'Nothing was paid')
            && $mail->attachmentFiles === []);
    }

    public function test_a_refund_due_names_the_amount(): void
    {
        $leg = $this->booking([['5 days', 25]], paid: true)->legs()->firstOrFail();

        $this->cancelFromList($leg);

        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $mail): bool => str_contains($this->text($mail), 'A refund of')
            && str_contains($this->text($mail), '25'));
    }

    public function test_a_coupon_goes_out_with_the_email_and_counts_as_sent(): void
    {
        $leg = $this->booking([['10 hours', 30]], paid: true)->legs()->firstOrFail();

        $this->cancelFromList($leg);

        $coupon = LimoCoupon::query()->firstOrFail();
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $mail): bool => str_contains($this->text($mail), $coupon->code)
            && ($mail->document->callout['title'] ?? null) === $coupon->code
            && count($mail->attachmentFiles) === 1);
        $this->assertNotNull($coupon->fresh()?->sent_at);
        $this->assertSame('helen@example.com', $coupon->fresh()?->sent_to);
    }

    public function test_cancelling_a_whole_booking_sends_one_email_naming_every_trip(): void
    {
        $booking = $this->booking([['3 days', 20], ['4 days', 30]], paid: false);
        $refs = $booking->legs()->pluck('reference')->all();

        Livewire::test(BookingForm::class, ['id' => $booking->id])->call('cancelBooking');

        Mail::assertSent(CustomerDocumentMail::class, 1);
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $mail): bool => str_contains($this->text($mail), (string) $refs[0])
            && str_contains($this->text($mail), (string) $refs[1])
            && str_contains($mail->document->subject, (string) $booking->reference));
    }

    public function test_nothing_is_sent_when_customer_emails_are_off_or_the_trip_was_not_open(): void
    {
        Setting::set('mail.customer_documents', false);
        $leg = $this->booking([['3 days', 25]], paid: false)->legs()->firstOrFail();
        $this->cancelFromList($leg);
        Mail::assertNothingSent();

        Setting::set('mail.customer_documents', true);
        $this->cancelFromList($leg->fresh() ?? $leg); // already cancelled
        Mail::assertNothingSent();
    }

    private function order(string $state = RentalOrder::STATE_ACTIVE, float $advance = 0, ?string $email = 'sam@example.com'): RentalOrder
    {
        return RentalOrder::query()->create([
            'customer_id' => RentalCustomer::query()->create(['name' => 'Sam Hire', 'email' => $email])->id,
            'vehicle_id' => Vehicle::query()->create(['name' => 'Nissan Sunny', 'daily_rate' => 10])->id,
            'order_date' => '2026-06-01', 'start_date' => '2026-06-01', 'end_date' => '2026-06-03',
            'rate_type' => 'daily', 'rate' => 10, 'state' => $state, 'advance_amount' => $advance,
        ]);
    }

    public function test_cancelling_a_car_hire_emails_the_customer(): void
    {
        $order = $this->order(advance: 20);

        Livewire::test(OrderForm::class, ['id' => $order->id])->call('cancelOrder');

        $this->assertSame(RentalOrder::STATE_CANCELLED, $order->fresh()?->state);
        Mail::assertSent(CustomerDocumentMail::class, 1);
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $mail): bool => $mail->hasTo('sam@example.com')
            && str_contains($mail->document->subject, (string) $order->reference)
            && str_contains($this->text($mail), 'Nissan Sunny')
            && str_contains($this->text($mail), 'Our team will contact you'));
    }

    public function test_a_trip_cancelled_earlier_can_be_emailed_from_the_list_and_the_booking_page(): void
    {
        $booking = $this->booking([['3 days', 20], ['4 days', 30]], paid: false);
        $legs = $booking->legs()->orderBy('sequence')->get();
        // Cancelled before emails existed: straight in the database, nothing sent.
        LimoLeg::query()->whereKey($legs->modelKeys())->update(['status' => LimoLeg::STATUS_CANCELLED, 'refund_outcome' => LimoLeg::REFUND_NONE]);
        $booking->forceFill(['status' => LimoBooking::STATUS_CANCELLED])->saveQuietly();
        Mail::assertNothingSent();

        Livewire::test(Bookings::class)
            ->set('tab', 'cancelled')
            ->assertSeeHtml('data-email-cancellation="' . $legs[0]->id . '"')
            ->call('emailCancellation', $legs[0]->id);
        Mail::assertSent(CustomerDocumentMail::class, 1);

        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->assertSeeHtml('data-email-cancellation')
            ->call('emailCancellation');
        Mail::assertSent(CustomerDocumentMail::class, 2);
        Mail::assertSent(CustomerDocumentMail::class, fn (CustomerDocumentMail $mail): bool => str_contains($this->text($mail), (string) $legs[1]->reference)
            && str_contains($this->text($mail), (string) $legs[0]->reference));
    }

    public function test_the_button_says_why_when_the_customer_has_no_email_and_an_open_trip_has_none(): void
    {
        $booking = $this->booking([['3 days', 20]], paid: false, email: null);
        $leg = $booking->legs()->firstOrFail();

        // Still open: nothing to email.
        Livewire::test(BookingForm::class, ['id' => $booking->id])->assertDontSeeHtml('data-email-cancellation');

        $leg->forceFill(['status' => LimoLeg::STATUS_CANCELLED])->saveQuietly();
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->call('emailCancellation')
            ->assertHasErrors('restore');
        Mail::assertNothingSent();
    }

    public function test_a_car_hire_cancelled_earlier_can_be_emailed_from_its_page(): void
    {
        $order = $this->order(RentalOrder::STATE_CANCELLED);

        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->assertSeeHtml('data-email-cancellation')
            ->call('emailCancellation');

        Mail::assertSent(CustomerDocumentMail::class, 1);
        Mail::assertSent(CustomerDocumentMail::class, static fn (CustomerDocumentMail $mail): bool => $mail->hasTo('sam@example.com'));

        // An open order has no such button and sends nothing.
        $open = $this->order();
        Livewire::test(OrderForm::class, ['id' => $open->id])
            ->assertDontSeeHtml('data-email-cancellation')
            ->call('emailCancellation');
        Mail::assertSent(CustomerDocumentMail::class, 1);
    }

    public function test_bulk_cancel_emails_each_customer_but_delete_and_closed_orders_do_not(): void
    {
        $open = $this->order();
        $closed = $this->order(RentalOrder::STATE_CLOSED);

        Livewire::test(Orders::class)
            ->set('selected', [(string) $open->id, (string) $closed->id])
            ->call('cancelSelected');
        Mail::assertSent(CustomerDocumentMail::class, 1);

        $doomed = $this->order(email: 'gone@example.com');
        Livewire::test(Orders::class)
            ->set('selected', [(string) $doomed->id])
            ->call('deleteSelected');
        Mail::assertNotSent(CustomerDocumentMail::class, static fn (CustomerDocumentMail $mail): bool => $mail->hasTo('gone@example.com'));
    }
}
