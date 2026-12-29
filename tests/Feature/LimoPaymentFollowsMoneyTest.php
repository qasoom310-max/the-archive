<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Livewire\ReceiptForm;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Services\LimoQueueRows;
use Tests\TestCase;

/**
 * Every payment, whichever screen it is typed on, lands on the trip, its
 * invoice and its customer; the trip leaves the Unpaid list once the money
 * covers it; and the same money cannot be taken twice.
 */
final class LimoPaymentFollowsMoneyTest extends TestCase
{
    use DatabaseMigrations;

    private LimoBooking $booking;

    private LimoLeg $leg;

    private LimoInvoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        app(ModuleManager::class)->install('limousine');

        $customer = LimoCustomer::query()->create(['name' => 'Demo Travel']);
        $this->booking = LimoBooking::query()->create([
            'customer_id' => $customer->id,
            'pickup_at' => now()->addDay(),
            'status' => LimoBooking::STATUS_QUEUE,
            'advance' => 0,
            'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ]);
        $this->leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $this->booking->id, 'sequence' => 0,
            'status' => LimoLeg::STATUS_QUEUE, 'start_at' => now()->addDay(),
            'from_location' => 'Seef', 'to_location' => 'Bahrain Airport',
            'rate' => 100, 'net_amount' => 100,
        ]);
        LimoBooking::query()->whereKey($this->booking->id)->update(['fare' => 100, 'amount' => 100]);
        $this->booking->refresh();
        $this->invoice = $this->booking->syncInvoice();
    }

    /** @return list<int> */
    private function unpaidTab(): array
    {
        return array_values(array_unique(array_map(
            static fn (array $r): int => $r['booking_id'],
            app(LimoQueueRows::class)->all(LimoQueueRows::TAB_UNPAID, '', ''),
        )));
    }

    /** Money written on the invoice alone, the way the Receipts screen used to. */
    private function paidOnInvoiceOnly(float $amount): void
    {
        LimoReceipt::query()->create([
            'invoice_id' => $this->invoice->id,
            'customer_id' => $this->invoice->customer_id,
            'date' => now()->toDateString(),
            'amount' => $amount,
            'method' => 'transfer',
        ]);
        Carbon::setTestNow(now()->addMinutes(10));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_receipt_written_by_hand_is_tied_to_the_trip_and_takes_it_off_the_unpaid_list(): void
    {
        $this->assertContains($this->booking->id, $this->unpaidTab());

        Livewire::test(ReceiptForm::class)
            ->set('invoice_id', $this->invoice->id)
            ->set('amount', '100')
            ->set('method', 'transfer')
            ->call('save')
            ->assertHasNoErrors();

        $receipt = LimoReceipt::query()->latest('id')->firstOrFail();
        $this->assertSame($this->booking->id, $receipt->booking_id, 'the receipt names its trip');
        $this->assertSame($this->invoice->id, $receipt->invoice_id);
        $this->assertSame($this->invoice->customer_id, $receipt->customer_id);
        $this->assertEqualsWithDelta(0.0, (float) $receipt->balance_after, 0.001);

        $booking = LimoBooking::query()->findOrFail($this->booking->id);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->paymentState());
        $this->assertSame(LimoInvoice::STATUS_PAID, $this->invoice->fresh()?->status);
        $this->assertNotContains($this->booking->id, $this->unpaidTab());
    }

    public function test_the_booking_payment_dialog_counts_money_already_on_the_invoice(): void
    {
        $this->paidOnInvoiceOnly(60);

        $page = Livewire::test(Bookings::class)
            ->call('openCollect', $this->leg->id)
            ->assertSet('collectAmount', '40');

        // The full fare again would be the same money taken twice.
        $page->set('collectAmount', '100')->call('saveCollect')->assertHasErrors('collectAmount');
        $this->assertSame(1, LimoReceipt::query()->count());

        $page->set('collectAmount', '40')->call('saveCollect')->assertHasNoErrors();

        $booking = $this->booking->fresh();
        $this->assertEqualsWithDelta(0.0, $booking?->amountOwed() ?? -1, 0.001);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking?->payment_status);
        $this->assertNotContains($this->booking->id, $this->unpaidTab());

        $last = LimoReceipt::query()->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(0.0, (float) $last->balance_after, 0.001, 'the receipt says paid in full, not 60 still to pay');
        $this->assertStringContainsString('Paid in full', (string) $last->notes);
    }

    public function test_the_same_payment_twice_in_a_row_is_refused_then_allowed_later(): void
    {
        $page = Livewire::test(Bookings::class)->call('openCollect', $this->leg->id);
        $page->set('collectAmount', '30')->set('collectMethod', 'cash')->call('saveCollect')->assertHasNoErrors();

        $page->call('openCollect', $this->leg->id)
            ->set('collectAmount', '30')->set('collectMethod', 'cash')
            ->call('saveCollect')->assertHasErrors('collectAmount');
        $this->assertSame(1, LimoReceipt::query()->count());

        Carbon::setTestNow(now()->addMinutes(BookingPayments::REPEAT_MINUTES + 1));
        $page->call('openCollect', $this->leg->id)
            ->set('collectAmount', '30')->set('collectMethod', 'cash')
            ->call('saveCollect')->assertHasNoErrors();
        $this->assertSame(2, LimoReceipt::query()->count());
        $this->assertEqualsWithDelta(40.0, $this->booking->fresh()?->amountOwed() ?? -1, 0.001);
    }

    public function test_the_invoices_list_will_not_take_more_than_the_booking_still_owes(): void
    {
        // The booking was settled at the counter; an older second invoice for
        // the same trip still shows a balance.
        app(BookingPayments::class)->receive($this->booking, 100, 'cash');
        Carbon::setTestNow(now()->addMinutes(10));
        $second = new LimoInvoice;
        $second->forceFill([
            'booking_id' => $this->booking->id, 'customer_id' => $this->booking->customer_id,
            'issue_date' => now()->toDateString(), 'total' => 100, 'amount_paid' => 0,
            'status' => LimoInvoice::STATUS_UNPAID,
        ])->saveQuietly();

        Livewire::test(Invoices::class)
            ->call('openCollect', $second->id)
            ->set('collectAmount', '100')
            ->call('saveCollect')
            ->assertHasErrors('collectAmount');

        $this->assertSame(1, LimoReceipt::query()->count());
    }

    public function test_a_receipt_written_by_hand_cannot_be_more_than_is_left(): void
    {
        $this->paidOnInvoiceOnly(60);

        Livewire::test(ReceiptForm::class)
            ->set('invoice_id', $this->invoice->id)
            ->set('amount', '100')
            ->call('save')
            ->assertHasErrors('amount');

        $this->assertSame(1, LimoReceipt::query()->count());
    }

    public function test_money_already_taken_online_is_still_recorded_as_it_came(): void
    {
        app(BookingPayments::class)->receive($this->booking, 100, 'cash');

        // A payment link paid after the counter took the money: the card was
        // charged, so it is recorded rather than refused.
        $receipt = app(BookingPayments::class)->receive($this->booking->fresh() ?? $this->booking, 50, 'online');

        $this->assertNotNull($receipt);
        $this->assertSame(2, LimoReceipt::query()->count());
    }
}
