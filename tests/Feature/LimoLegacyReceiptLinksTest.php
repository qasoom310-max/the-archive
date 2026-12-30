<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Services\LegacyReceiptLinks;
use Tests\TestCase;

/**
 * Receipts written on the Receipts screen before 2026-12-29 went on their
 * invoice only. Linking them to their trip changes no figure on screen, and
 * deleting one afterwards takes off exactly the money it brought.
 */
final class LimoLegacyReceiptLinksTest extends TestCase
{
    use DatabaseMigrations;

    private LimoBooking $booking;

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
        LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $this->booking->id, 'sequence' => 0,
            'status' => LimoLeg::STATUS_QUEUE, 'start_at' => now()->addDay(),
            'from_location' => 'Seef', 'to_location' => 'Bahrain Airport',
            'rate' => 100, 'net_amount' => 100,
        ]);
        LimoBooking::query()->whereKey($this->booking->id)->update(['fare' => 100, 'amount' => 100]);
        $this->booking->refresh();
        $this->invoice = $this->booking->syncInvoice();
    }

    /** A receipt the old way: on the invoice, with no trip. */
    private function oldReceipt(float $amount, bool $withCustomer = true): LimoReceipt
    {
        return LimoReceipt::query()->create([
            'invoice_id' => $this->invoice->id,
            'customer_id' => $withCustomer ? $this->invoice->customer_id : null,
            'date' => now()->toDateString(),
            'amount' => $amount,
            'method' => 'transfer',
        ]);
    }

    private function booking(): LimoBooking
    {
        return LimoBooking::query()->findOrFail($this->booking->id);
    }

    public function test_an_old_receipt_is_linked_and_the_figures_stay_the_same(): void
    {
        $receipt = $this->oldReceipt(60);
        $this->assertEqualsWithDelta(60.0, $this->booking()->amountReceived(), 0.001);

        $done = app(LegacyReceiptLinks::class)->link();

        $this->assertSame(['receipts' => 1, 'bookings' => 1, 'paid' => 0, 'skipped' => 0], $done);
        $this->assertSame($this->booking->id, $receipt->fresh()?->booking_id);
        $booking = $this->booking();
        $this->assertEqualsWithDelta(60.0, $booking->amountReceived(), 0.001);
        $this->assertEqualsWithDelta(40.0, $booking->amountOwed(), 0.001);
        $this->assertEqualsWithDelta(60.0, (float) $booking->advance, 0.001, 'counted on the trip as a new receipt would be');
    }

    public function test_deleting_a_linked_receipt_takes_off_only_its_own_money(): void
    {
        $receipt = $this->oldReceipt(60);
        app(LegacyReceiptLinks::class)->link();

        app(BookingPayments::class)->remove(collect([LimoReceipt::query()->findOrFail($receipt->id)]));

        $booking = $this->booking();
        $this->assertEqualsWithDelta(0.0, (float) $booking->advance, 0.001);
        $this->assertEqualsWithDelta(100.0, $booking->amountOwed(), 0.001);
    }

    public function test_money_already_on_the_advance_is_not_counted_twice(): void
    {
        // An advance typed in on the booking and the same money on its invoice.
        DB::table('limo_bookings')->where('id', $this->booking->id)->update(['advance' => 60]);
        $this->oldReceipt(60);

        app(LegacyReceiptLinks::class)->link();

        $booking = $this->booking();
        $this->assertEqualsWithDelta(60.0, (float) $booking->advance, 0.001);
        $this->assertEqualsWithDelta(60.0, $booking->amountReceived(), 0.001);
    }

    public function test_a_trip_marked_paid_by_hand_stays_paid(): void
    {
        $this->oldReceipt(60);
        DB::table('limo_bookings')->where('id', $this->booking->id)->update(['payment_status' => LimoBooking::PAYMENT_PAID]);

        app(LegacyReceiptLinks::class)->link();

        $this->assertSame(LimoBooking::PAYMENT_PAID, $this->booking()->payment_status);
    }

    public function test_a_fully_paid_trip_is_marked_paid(): void
    {
        $this->oldReceipt(100);
        DB::table('limo_bookings')->where('id', $this->booking->id)->update(['payment_status' => LimoBooking::PAYMENT_UNPAID]);

        $done = app(LegacyReceiptLinks::class)->link();

        $this->assertSame(1, $done['paid']);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $this->booking()->payment_status);
    }

    public function test_a_receipt_with_no_customer_gets_the_invoices_customer(): void
    {
        $receipt = $this->oldReceipt(30, withCustomer: false);

        app(LegacyReceiptLinks::class)->link();

        $this->assertSame($this->invoice->customer_id, $receipt->fresh()?->customer_id);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->oldReceipt(60);
        app(LegacyReceiptLinks::class)->link();

        $again = app(LegacyReceiptLinks::class)->link();

        $this->assertSame(0, $again['receipts']);
        $this->assertEqualsWithDelta(60.0, (float) $this->booking()->advance, 0.001);
    }

    public function test_a_receipt_on_an_invoice_with_no_trip_is_left_alone(): void
    {
        $loose = LimoInvoice::query()->create(['customer_id' => $this->invoice->customer_id, 'issue_date' => now()->toDateString()]);
        $receipt = LimoReceipt::query()->create([
            'invoice_id' => $loose->id, 'date' => now()->toDateString(), 'amount' => 20, 'method' => 'cash',
        ]);

        app(LegacyReceiptLinks::class)->link();

        $this->assertNull($receipt->fresh()?->booking_id);
    }
}
