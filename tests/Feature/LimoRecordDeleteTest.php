<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Livewire\Quotations;
use Modules\Limousine\Livewire\Receipts;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCouponRedemption;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BookingPayments;
use Tests\TestCase;

/** The super admin deletes ticked invoices, receipts, quotations and bookings. */
final class LimoRecordDeleteTest extends TestCase
{
    use DatabaseMigrations;

    private LimoCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        app(ModuleManager::class)->install('limousine');
        $this->customer = LimoCustomer::query()->create(['name' => 'Gulf Co', 'type' => 'company']);
    }

    /** @return array{0: LimoBooking, 1: LimoLeg, 2: LimoInvoice, 3: LimoReceipt} */
    private function paidBooking(float $paid = 30): array
    {
        $booking = LimoBooking::query()->create(['customer_id' => $this->customer->id]);
        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => 0,
            'reference' => '26900', 'status' => LimoLeg::STATUS_QUEUE, 'from_location' => 'Airport',
            'rate' => 50, 'net_amount' => 50,
        ]);
        $booking->recalcTotal();
        $booking->save();
        $invoice = $booking->syncInvoice();
        $receipt = app(BookingPayments::class)->receive($booking, $paid, 'cash');
        $this->assertNotNull($receipt);

        return [$booking->fresh() ?? $booking, $leg, $invoice, $receipt];
    }

    public function test_only_the_super_admin_may_delete(): void
    {
        [, , $invoice] = $this->paidBooking();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(Invoices::class)
            ->set('selected', [$invoice->id])
            ->assertDontSee('Delete selected')
            ->call('openDelete')
            ->assertForbidden();

        $this->assertNotNull($invoice->fresh());
    }

    public function test_an_invoice_goes_with_its_receipts_after_a_preview_and_a_reason(): void
    {
        [$booking, , $invoice, $receipt] = $this->paidBooking();

        $page = Livewire::test(Invoices::class)
            ->set('selected', [$invoice->id])
            ->assertSee('Delete selected')
            ->call('openDelete')
            ->assertSee((string) $invoice->reference)
            ->assertSee((string) $receipt->reference)
            ->assertSee('A booking with no invoice gets a new one');
        $this->assertNotNull($invoice->fresh(), 'the preview deletes nothing');

        $page->call('confirmDelete')->assertHasErrors('deleteReason');
        $this->assertNotNull($invoice->fresh(), 'not without a reason');

        $page->set('deleteReason', 'Raised twice')->call('confirmDelete')->assertHasNoErrors();

        $this->assertNull($invoice->fresh());
        $this->assertNull($receipt->fresh());
        $this->assertEqualsWithDelta(0.0, (float) $booking->fresh()?->advance, 0.001, 'the money comes off the booking');
        $this->assertTrue(DB::table('activity_logs')->where('action', 'deleted')->where('description', 'like', '%Raised twice%')->exists());
    }

    public function test_a_receipt_is_deleted_from_the_receipts_list(): void
    {
        [, , $invoice, $receipt] = $this->paidBooking();

        Livewire::test(Receipts::class)
            ->set('selected', [(string) $receipt->id])
            ->call('openDelete')
            ->set('deleteReason', 'Wrong amount')
            ->call('confirmDelete')
            ->assertHasNoErrors();

        $this->assertNull($receipt->fresh());
        $this->assertNotNull($invoice->fresh());
        $this->assertEqualsWithDelta(0.0, (float) $invoice->fresh()->amount_paid, 0.001);
    }

    public function test_a_booking_goes_with_its_trips_money_and_unused_coupons(): void
    {
        [$booking, $leg, $invoice, $receipt] = $this->paidBooking();
        $unused = LimoCoupon::query()->create([
            'code' => 'CPN-0101', 'limo_booking_id' => $booking->id, 'limo_leg_id' => $leg->id,
            'customer_id' => $this->customer->id, 'amount' => 20, 'expires_at' => now()->addYear(),
        ]);
        $used = LimoCoupon::query()->create([
            'code' => 'CPN-0102', 'limo_booking_id' => $booking->id, 'customer_id' => $this->customer->id,
            'amount' => 20, 'expires_at' => now()->addYear(),
        ]);
        $other = LimoBooking::query()->create(['customer_id' => $this->customer->id]);
        LimoCouponRedemption::query()->create([
            'limo_coupon_id' => $used->id, 'redeemable_type' => LimoBooking::class, 'redeemable_id' => $other->id,
            'limo_booking_id' => $other->id, 'amount' => 5,
        ]);
        $link = LimoPaymentLink::query()->create([
            'booking_id' => $booking->id, 'leg_id' => $leg->id, 'amount' => 20, 'status' => LimoPaymentLink::STATUS_UNPAID,
        ]);

        Livewire::test(Bookings::class)
            ->set('deleteBookings', [(string) $booking->id])
            ->call('openDelete')
            ->assertSee('CPN-0101')
            ->assertSee('CPN-0102')
            ->set('deleteReason', 'Test booking')
            ->call('confirmDelete')
            ->assertHasNoErrors();

        $this->assertNull($booking->fresh());
        $this->assertNull($leg->fresh());
        $this->assertNull($invoice->fresh());
        $this->assertNull($receipt->fresh());
        $this->assertNull($unused->fresh());
        $this->assertNotNull($used->fresh(), 'a coupon already spent stays');
        $this->assertNull($used->fresh()->limo_booking_id);
        $this->assertSame(LimoPaymentLink::STATUS_CANCELLED, $link->fresh()?->status);
        $this->assertNull($link->fresh()->booking_id);
        $this->assertNotNull($other->fresh(), 'other bookings untouched');
    }

    public function test_a_quotation_goes_with_its_trips_but_not_the_booking_made_from_it(): void
    {
        [$booking] = $this->paidBooking();
        $quote = LimoQuotation::query()->create(['customer_id' => $this->customer->id, 'fare' => 50, 'booking_id' => $booking->id]);
        $qLeg = LimoLeg::query()->create([
            'legable_type' => LimoQuotation::class, 'legable_id' => $quote->id, 'sequence' => 0,
            'status' => LimoLeg::STATUS_QUEUE, 'from_location' => 'Airport', 'rate' => 50, 'net_amount' => 50,
        ]);
        $loose = LimoQuotation::query()->create(['customer_id' => $this->customer->id, 'fare' => 70]);
        $quoteInvoice = $loose->convertToInvoice();

        Livewire::test(Quotations::class)
            ->set('selected', [(string) $quote->id, (string) $loose->id])
            ->call('openDelete')
            ->set('deleteReason', 'Old quotes')
            ->call('confirmDelete')
            ->assertHasNoErrors();

        $this->assertNull($quote->fresh());
        $this->assertNull($loose->fresh());
        $this->assertNull($qLeg->fresh());
        $this->assertNull($quoteInvoice->fresh(), 'an invoice raised from a quote with no trip goes too');
        $this->assertNotNull($booking->fresh(), 'the booking made from the quote stays');
    }
}
