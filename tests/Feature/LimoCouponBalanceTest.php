<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCouponRedemption;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\CouponRedeemer;
use Modules\Limousine\Support\CouponBalance;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalOrderPayment;
use Tests\TestCase;

/**
 * One coupon balance per customer (the owner's decision, 2026-12-24).
 *
 * A booking that loses four days makes four coupons. The customer holds ONE
 * amount: the office uses "their balance" on the next booking and the system
 * takes it from their coupons, the one that runs out first before the others.
 */
final class LimoCouponBalanceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('rental');
    }

    private function customer(string $name = 'Helen Friberg'): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => $name, 'phone' => '+973 1234']);
    }

    /**
     * @param  Carbon|null|false  $until  the last day; null = no limit; false = a year from now
     */
    private function coupon(?LimoCustomer $customer, string $code, float $amount, Carbon|null|false $until = false): LimoCoupon
    {
        return LimoCoupon::query()->create([
            'code' => $code,
            'customer_id' => $customer?->id,
            'leg_reference' => '1' . substr($code, -4),
            'amount' => $amount,
            'expires_at' => $until === false ? now()->addMonths(12) : $until,
        ]);
    }

    private function booking(LimoCustomer $customer, float $fare, string $reference = 'BK/00050'): LimoBooking
    {
        $booking = LimoBooking::query()->create([
            'reference' => $reference,
            'customer_id' => $customer->id,
            'pickup_at' => now()->addDay(),
            'status' => LimoBooking::STATUS_QUEUE,
        ]);

        LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $booking->id,
            'sequence' => 0,
            'reference' => '10050',
            'status' => LimoLeg::STATUS_QUEUE,
            'start_at' => now()->addDay(),
            'from_location' => 'Hotel',
            'to_location' => 'Airport',
            'rate' => $fare, 'net_amount' => $fare,
        ]);

        $booking->recalcTotal();
        $booking->save();

        return $booking->refresh();
    }

    /** Priced the way a real order is (rate × days): credit re-runs the totals. */
    private function rentalOrder(float $total): RentalOrder
    {
        $days = 4;

        $order = new RentalOrder();
        $order->forceFill([
            'reference' => 'RO/00019',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays($days)->toDateString(),
            'rate_type' => 'daily',
            'rate' => $total / $days,
            'vat_rate' => 0,
            'advance_amount' => 0,
        ]);
        $order->recalcTotals();
        $order->save();

        $this->assertSame($total, $order->refresh()->total, 'Fixture did not price as expected.');

        return $order;
    }

    /** A form with one leg on it, the way the office fills it in. */
    private function form(LimoCustomer $customer, string $rate = '60'): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Office')
            ->set('legs.0.from_location', 'Hotel')
            ->set('legs.0.to_location', 'Bahrain Airport')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('legs.0.rate', $rate)
            ->set('legs.0.car_details', 'Sedan');
    }

    /** What is left on a coupon, read from the database. */
    private function left(LimoCoupon $coupon): float
    {
        return (float) $coupon->fresh()?->remaining();
    }

    /* ── What a customer holds ───────────────────────────────────────────── */

    public function test_a_customers_coupons_read_as_one_balance(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->coupon($helen, 'CPN-0002', 52);
        $this->coupon($helen, 'CPN-0003', 52);
        $this->coupon($this->customer('Someone Else'), 'CPN-0004', 99);

        $holding = CouponBalance::ofCustomer((int) $helen->id);

        $this->assertNotNull($holding);
        $this->assertSame(138.0, $holding->balance());
        $this->assertSame(138.0, $holding->issued());
        $this->assertSame(0.0, $holding->used());
        $this->assertSame(CouponBalance::STATE_ACTIVE, $holding->state());
        $this->assertCount(3, $holding->coupons());
        $this->assertSame('Helen Friberg', $holding->name());
    }

    public function test_a_customer_who_never_had_a_coupon_holds_nothing(): void
    {
        $this->assertNull(CouponBalance::ofCustomer((int) $this->customer()->id));
    }

    public function test_expired_and_taken_back_coupons_are_not_in_the_balance(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 40);
        $this->coupon($helen, 'CPN-0002', 25, now()->subDay());
        $this->coupon($helen, 'CPN-0003', 10)->update(['kind' => LimoCoupon::KIND_GIFT, 'voided_at' => now()]);

        $holding = CouponBalance::ofCustomer((int) $helen->id);

        $this->assertNotNull($holding);
        $this->assertSame(40.0, $holding->balance());
        // What was given and still stands: the one taken back is not counted.
        $this->assertSame(65.0, $holding->issued());
        $this->assertSame(25.0, $holding->ranOut());
        $this->assertSame(['CPN-0001'], $holding->spendable()->pluck('code')->all());
    }

    public function test_a_balance_that_all_ran_out_reads_as_expired_and_one_all_used_as_used(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 25, now()->subDay());

        $omar = $this->customer('Omar');
        $spent = $this->coupon($omar, 'CPN-0002', 30);
        LimoCouponRedemption::query()->create(['limo_coupon_id' => $spent->id, 'amount' => 30, 'booking_reference' => 'BK/00001']);

        $this->assertSame(CouponBalance::STATE_EXPIRED, CouponBalance::ofCustomer((int) $helen->id)?->state());
        $this->assertSame(CouponBalance::STATE_USED, CouponBalance::ofCustomer((int) $omar->id)?->state());
        $this->assertSame(30.0, CouponBalance::ofCustomer((int) $omar->id)?->used());
    }

    public function test_the_last_day_is_said_for_the_part_that_ends_first(): void
    {
        $helen = $this->customer();
        $first = Carbon::parse('2027-03-01 23:59:59');
        $this->coupon($helen, 'CPN-0001', 40, Carbon::parse('2027-09-01 23:59:59'));
        $this->coupon($helen, 'CPN-0002', 25, $first);
        $this->coupon($helen, 'CPN-0003', 10, null);

        $holding = CouponBalance::ofCustomer((int) $helen->id);

        $this->assertNotNull($holding);
        $this->assertFalse($holding->hasNoLimit());
        $this->assertTrue($holding->lastDaysDiffer());
        $this->assertSame('01-Mar-2027', $holding->lastDayText());
        $this->assertSame(25.0, $holding->endingFirst());
        // The order they are spent in: first to end first, no limit last.
        $this->assertSame(['CPN-0002', 'CPN-0001', 'CPN-0003'], $holding->spendable()->pluck('code')->all());
    }

    public function test_a_balance_with_no_last_day_says_no_limit(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 40, null);
        $this->coupon($helen, 'CPN-0002', 25, null);

        $holding = CouponBalance::ofCustomer((int) $helen->id);

        $this->assertNotNull($holding);
        $this->assertTrue($holding->hasNoLimit());
        $this->assertFalse($holding->lastDaysDiffer());
        $this->assertSame('No limit', $holding->lastDayText());
        $this->assertNull($holding->firstLastDay());
    }

    /** No name to gather it under: it stays a balance of its own, spent by its code. */
    public function test_a_coupon_with_nobody_on_it_is_a_balance_of_its_own(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 40);
        $nobody = $this->coupon(null, 'CPN-0002', 15);
        $gone = $this->coupon($this->customer('Removed Since'), 'CPN-0003', 20);
        LimoCustomer::query()->whereKey($gone->customer_id)->delete();

        $holders = CouponBalance::holders();

        $this->assertCount(3, $holders);
        $this->assertEqualsCanonicalizing(
            ['c' . $helen->id, 'n' . $nobody->id, 'n' . $gone->id],
            $holders->pluck('key')->all(),
        );
        $this->assertSame(15.0, CouponBalance::find('n' . $nobody->id)?->balance());
        $this->assertNull(CouponBalance::find('n' . $nobody->id)?->customerId());
        $this->assertSame(40.0, CouponBalance::find('c' . $helen->id)?->balance());
        $this->assertNull(CouponBalance::find('x1'));
        $this->assertNull(CouponBalance::find('c999'));
    }

    public function test_it_knows_when_the_customers_paper_shows_an_old_figure(): void
    {
        $helen = $this->customer();
        $coupon = $this->coupon($helen, 'CPN-0001', 40);

        $this->assertFalse(CouponBalance::ofCustomer((int) $helen->id)?->changedSinceSent(), 'Never sent: nothing is out of date.');

        $this->travel(1)->hours();
        $coupon->forceFill(['sent_at' => now(), 'sent_to' => 'helen@example.com'])->save();
        $this->assertFalse(CouponBalance::ofCustomer((int) $helen->id)?->changedSinceSent());
        $this->assertSame('helen@example.com', CouponBalance::ofCustomer((int) $helen->id)?->sentTo());

        // Credit used after the paper went out: the customer's copy is now wrong.
        $this->travel(1)->hours();
        LimoCouponRedemption::query()->create(['limo_coupon_id' => $coupon->id, 'amount' => 10, 'booking_reference' => 'BK/00001']);
        $this->assertTrue(CouponBalance::ofCustomer((int) $helen->id)?->changedSinceSent());
    }

    public function test_a_coupon_added_after_the_paper_went_out_makes_it_out_of_date(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 40)->forceFill(['sent_at' => now(), 'sent_to' => 'helen@example.com'])->save();

        $this->travel(1)->hours();
        $this->coupon($helen, 'CPN-0002', 25);

        $this->assertTrue(CouponBalance::ofCustomer((int) $helen->id)?->changedSinceSent());
    }

    /* ── Spending it ─────────────────────────────────────────────────────── */

    public function test_the_balance_pays_a_booking_from_several_coupons(): void
    {
        $helen = $this->customer();
        $a = $this->coupon($helen, 'CPN-0001', 34);
        $b = $this->coupon($helen, 'CPN-0002', 52);
        $c = $this->coupon($helen, 'CPN-0003', 52);
        $booking = $this->booking($helen, 100);

        $result = app(CouponRedeemer::class)->applyBalance((int) $helen->id, $booking);

        $this->assertTrue($result['ok']);
        $this->assertSame(100.0, $result['applied']);
        $this->assertSame(38.0, $result['remaining']);
        // Same last day: the older coupon first.
        $this->assertSame([
            ['code' => 'CPN-0001', 'amount' => 34.0],
            ['code' => 'CPN-0002', 'amount' => 52.0],
            ['code' => 'CPN-0003', 'amount' => 14.0],
        ], $result['parts']);
        $this->assertSame(0.0, $this->left($a));
        $this->assertSame(0.0, $this->left($b));
        $this->assertSame(38.0, $this->left($c));

        $booking->refresh();
        $this->assertSame(100.0, (float) $booking->advance);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
        // Each line says which booking the credit went on.
        $this->assertSame(3, LimoCouponRedemption::query()->where('limo_booking_id', $booking->id)->where('booking_reference', 'BK/00050')->count());
    }

    public function test_credit_that_runs_out_first_is_spent_first_and_no_limit_last(): void
    {
        $helen = $this->customer();
        $noLimit = $this->coupon($helen, 'CPN-0001', 30, null);
        $later = $this->coupon($helen, 'CPN-0002', 30, now()->addMonths(10));
        $sooner = $this->coupon($helen, 'CPN-0003', 30, now()->addMonth());
        $booking = $this->booking($helen, 40);

        $result = app(CouponRedeemer::class)->applyBalance((int) $helen->id, $booking);

        $this->assertSame([
            ['code' => 'CPN-0003', 'amount' => 30.0],
            ['code' => 'CPN-0002', 'amount' => 10.0],
        ], $result['parts'] ?? null);
        $this->assertSame(0.0, $this->left($sooner));
        $this->assertSame(20.0, $this->left($later));
        $this->assertSame(30.0, $this->left($noLimit));
    }

    public function test_a_bill_bigger_than_the_balance_takes_all_of_it_and_the_rest_stays_owed(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 20);
        $this->coupon($helen, 'CPN-0002', 15);
        $booking = $this->booking($helen, 100);

        $result = app(CouponRedeemer::class)->applyBalance((int) $helen->id, $booking);

        $this->assertSame(35.0, $result['applied'] ?? null);
        $this->assertSame(0.0, $result['remaining'] ?? null);
        $this->assertSame(65.0, $booking->refresh()->balanceDue());
        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $booking->payment_status);
    }

    public function test_expired_and_taken_back_credit_and_other_customers_are_never_spent(): void
    {
        $helen = $this->customer();
        $good = $this->coupon($helen, 'CPN-0001', 10);
        $expired = $this->coupon($helen, 'CPN-0002', 50, now()->subDay());
        $takenBack = $this->coupon($helen, 'CPN-0003', 50);
        $takenBack->update(['kind' => LimoCoupon::KIND_GIFT, 'voided_at' => now()]);
        $other = $this->coupon($this->customer('Someone Else'), 'CPN-0004', 50);
        $nobody = $this->coupon(null, 'CPN-0005', 50);
        $booking = $this->booking($helen, 100);

        $result = app(CouponRedeemer::class)->applyBalance((int) $helen->id, $booking);

        $this->assertSame(10.0, $result['applied'] ?? null);
        $this->assertSame([['code' => 'CPN-0001', 'amount' => 10.0]], $result['parts'] ?? null);
        $this->assertSame(0.0, $this->left($good));
        $this->assertSame(0, $expired->redemptions()->count());
        $this->assertSame(0, $takenBack->redemptions()->count());
        $this->assertSame(50.0, $this->left($other));
        $this->assertSame(50.0, $this->left($nobody));
    }

    public function test_nothing_is_taken_when_nothing_is_owed(): void
    {
        $helen = $this->customer();
        $coupon = $this->coupon($helen, 'CPN-0001', 40);
        $booking = $this->booking($helen, 30);
        $booking->advance = 30;
        $booking->save();

        $result = app(CouponRedeemer::class)->applyBalance((int) $helen->id, $booking);

        $this->assertFalse($result['ok']);
        $this->assertSame(CouponRedeemer::ERROR_NOTHING_DUE, $result['error'] ?? null);
        $this->assertSame(40.0, $this->left($coupon));
        $this->assertSame(0, LimoCouponRedemption::query()->count());
    }

    public function test_a_customer_with_nothing_to_spend_is_told_so(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 40, now()->subDay());
        $booking = $this->booking($helen, 30);

        $result = app(CouponRedeemer::class)->applyBalance((int) $helen->id, $booking);

        $this->assertFalse($result['ok']);
        $this->assertSame(CouponRedeemer::ERROR_NO_BALANCE, $result['error'] ?? null);
        $this->assertSame(0.0, (float) $booking->refresh()->advance);
        $this->assertNotSame('', app(CouponRedeemer::class)->errorMessage(CouponRedeemer::ERROR_NO_BALANCE));
    }

    /** One "coupon credit" line on the order, not one per coupon it came from. */
    public function test_the_balance_pays_a_rental_order_as_one_credit_line(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->coupon($helen, 'CPN-0002', 52);
        $order = $this->rentalOrder(60.0);

        $result = app(CouponRedeemer::class)->applyBalance((int) $helen->id, $order);

        $this->assertSame(60.0, $result['applied'] ?? null);
        $this->assertSame(26.0, $result['remaining'] ?? null);
        $this->assertSame(60.0, (float) $order->refresh()->advance_amount);

        $lines = RentalOrderPayment::query()->where('order_id', $order->id)->get();
        $this->assertCount(1, $lines);
        $this->assertSame(RentalOrderPayment::KIND_CREDIT, $lines[0]->kind);
        $this->assertSame(60.0, (float) $lines[0]->amount);
        // The coupons still tell which order each part went on.
        $this->assertSame(2, LimoCouponRedemption::query()->where('booking_reference', 'RO/00019')->count());
    }

    /* ── On the booking form ─────────────────────────────────────────────── */

    public function test_the_form_offers_the_balance_of_the_customer_on_it(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->coupon($helen, 'CPN-0002', 52);

        $this->form($helen)
            ->assertViewHas('customerCouponBalance', 86.0)
            ->assertSeeHtml('data-coupon-balance="offer"')
            ->assertSee('Helen Friberg has a coupon balance of')
            ->assertSet('couponBalanceOn', false)
            // Offered, not taken: nothing comes off until it is pressed.
            ->assertViewHas('couponCredit', 0.0)
            ->assertViewHas('balance', 60.0);
    }

    public function test_a_customer_with_no_coupons_is_offered_nothing(): void
    {
        $this->coupon($this->customer('Someone Else'), 'CPN-0001', 34);

        $this->form($this->customer())
            ->assertViewHas('customerCouponBalance', 0.0)
            ->assertDontSeeHtml('data-coupon-balance=');
    }

    public function test_use_it_takes_what_is_owed_off_the_total_on_screen(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->coupon($helen, 'CPN-0002', 52);

        $this->form($helen)
            ->call('useCouponBalance')
            ->assertSet('couponBalanceOn', true)
            ->assertSeeHtml('data-coupon-balance="on"')
            ->assertViewHas('couponCredit', 60.0)
            ->assertViewHas('balance', 0.0)
            // Shown, not taken: the coupons are untouched until the booking is saved.
            ->call('dropCouponBalance')
            ->assertSet('couponBalanceOn', false)
            ->assertViewHas('couponCredit', 0.0);

        $this->assertSame(0, LimoCouponRedemption::query()->count());
    }

    public function test_saving_takes_the_balance_from_the_customers_coupons(): void
    {
        $helen = $this->customer();
        $a = $this->coupon($helen, 'CPN-0001', 34);
        $b = $this->coupon($helen, 'CPN-0002', 52);

        $this->form($helen)
            ->call('useCouponBalance')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect('/app/limousine/booking');

        $booking = LimoBooking::query()->latest('id')->firstOrFail();
        $this->assertSame(60.0, (float) $booking->advance);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
        $this->assertSame(0.0, $this->left($a));
        $this->assertSame(26.0, $this->left($b));

        // Said with "saved", and the list is told whose paper is now out of date.
        $this->assertStringContainsString('Coupon balance used', (string) session('booking_status'));
        $this->assertSame((int) $helen->id, session('coupon_balance_customer'));
    }

    /** Credit is not money handed over: no receipt is written for it. */
    public function test_the_balance_is_not_receipted_as_a_payment(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 100);

        $this->form($helen)->call('useCouponBalance')->call('save')->assertHasNoErrors();

        $this->assertSame(0, \Modules\Limousine\Models\LimoReceipt::query()->count());
    }

    public function test_another_customer_chosen_on_the_form_does_not_get_the_first_ones_balance(): void
    {
        $helen = $this->customer();
        $coupon = $this->coupon($helen, 'CPN-0001', 100);
        $omar = $this->customer('Omar');

        $this->form($helen)
            ->call('useCouponBalance')
            ->assertSet('couponBalanceOn', true)
            ->set('customer_id', $omar->id)
            ->assertSet('couponBalanceOn', false)
            ->assertViewHas('couponCredit', 0.0)
            ->set('requested_by', 'Office')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(100.0, $this->left($coupon));
    }

    /** One or the other, so the same credit is never counted twice on one form. */
    public function test_a_typed_code_and_the_balance_are_never_both_in_use(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->coupon($helen, 'CPN-0002', 52);

        $this->form($helen)
            ->set('couponCode', 'CPN-0001')
            ->call('applyCoupon')
            ->assertSet('couponAccepted', 'CPN-0001')
            ->assertViewHas('couponCredit', 34.0)
            ->call('useCouponBalance')
            ->assertSet('couponAccepted', null)
            ->assertSet('couponBalanceOn', true)
            ->assertViewHas('couponCredit', 60.0)
            ->call('dropCouponBalance')
            ->set('couponCode', 'CPN-0002')
            ->call('applyCoupon')
            ->assertSet('couponBalanceOn', false)
            ->assertViewHas('couponCredit', 52.0);
    }

    /** "Use" on a customer, from the Coupons page: the form opens with their balance in use. */
    public function test_the_form_opens_with_the_balance_in_use_when_sent_from_the_coupons_page(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);

        Livewire::withQueryParams(['customer' => $helen->id, 'balance' => '1'])
            ->test(BookingForm::class)
            ->assertSet('customer_id', $helen->id)
            ->assertSet('couponBalanceOn', true)
            ->assertSeeHtml('data-coupon-balance="on"')
            // No price on the form yet: it says so, and takes nothing.
            ->assertViewHas('couponCredit', 0.0)
            ->assertSee('Nothing is owed here yet');
    }

    public function test_the_address_cannot_switch_on_a_balance_the_customer_does_not_have(): void
    {
        $helen = $this->customer();

        Livewire::withQueryParams(['customer' => $helen->id, 'balance' => '1'])
            ->test(BookingForm::class)
            ->assertSet('couponBalanceOn', false);
    }

    /** It decides whose credit is spent, so the browser cannot set it. */
    public function test_the_browser_cannot_switch_the_balance_on(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);

        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);

        $this->form($helen)->set('couponBalanceOn', true);
    }

    public function test_an_existing_booking_can_be_paid_from_the_balance_too(): void
    {
        $helen = $this->customer();
        // Booked before the customer held anything.
        $this->form($helen, '50')->call('save')->assertHasNoErrors();
        $booking = LimoBooking::query()->latest('id')->firstOrFail();
        $this->assertSame(0.0, (float) $booking->advance);

        $coupon = $this->coupon($helen, 'CPN-0001', 80);

        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->assertViewHas('customerCouponBalance', 80.0)
            ->call('useCouponBalance')
            ->assertViewHas('couponCredit', 50.0)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(50.0, (float) $booking->refresh()->advance);
        $this->assertSame(30.0, $this->left($coupon));
    }
}
