<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Livewire\Coupons;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\TripCancellation;
use Modules\Limousine\Support\CouponBalance;
use Tests\TestCase;

/**
 * A booking that lost several trips has a refund on record for each. They are
 * given as coupons in ONE press instead of one press per trip (the owner's
 * request, 2026-12-24): the box on the bookings list is about the booking,
 * lists every such trip ticked, and the customer's one balance takes them all.
 */
final class LimoRefundAllTripsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        // Mid-month: trips five days ahead stay inside the month the list shows.
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    /**
     * A booking paid in full, its trips five days ahead, with the trips at
     * `$cancel` (0-based) cancelled early: each has its refund on record.
     *
     * @param  list<float>  $prices
     * @param  list<int>  $cancel
     */
    private function booking(array $prices, array $cancel, ?float $advance = null): LimoBooking
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Guest ' . fake()->unique()->numberBetween(100, 999)]);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id,
            'pickup_at' => now()->addDays(5),
            'status' => LimoBooking::STATUS_CONFIRMED,
            'advance' => $advance ?? array_sum($prices),
            'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ]);

        foreach ($prices as $i => $price) {
            LimoLeg::query()->create([
                'legable_type' => LimoBooking::class,
                'legable_id' => $booking->id,
                'sequence' => $i,
                'status' => LimoLeg::STATUS_CONFIRMED,
                'service_type' => LimoLeg::TYPE_TRANSFER,
                'start_at' => now()->addDays(5 + $i),
                'from_location' => 'Demo Hotel',
                'to_location' => 'Bahrain Airport',
                'rate' => $price, 'line_total' => $price, 'net_amount' => $price,
            ]);
        }

        $booking->recalcTotal();
        $booking->save();
        $booking->syncPaymentFromAdvance();
        $booking->syncInvoice();

        foreach ($cancel as $i) {
            $leg = $this->trip($booking, $i);
            $leg->setRelation('legable', $booking->refresh());
            $result = app(TripCancellation::class)->cancel($leg, 'changed plans', false);
            $this->assertSame(TripCancellation::OUTCOME_REFUNDED, $result['outcome']);
        }

        return $booking->refresh();
    }

    private function trip(LimoBooking $booking, int $position): LimoLeg
    {
        $leg = $booking->legs()->where('sequence', $position)->first();
        $this->assertInstanceOf(LimoLeg::class, $leg);

        return $leg;
    }

    private function cancellation(): TripCancellation
    {
        return app(TripCancellation::class);
    }

    /**
     * Everything about the booking's money and its coupons that one press
     * must leave exactly as one press per trip does.
     *
     * @return array<string, mixed>
     */
    private function moneyState(LimoBooking $booking): array
    {
        $booking = LimoBooking::query()->findOrFail($booking->id);
        $invoice = $booking->invoices()->first();

        return [
            'fare' => round((float) $booking->fare, 3),
            'advance' => round((float) $booking->advance, 3),
            'payment' => $booking->payment_status,
            'balance' => $booking->balanceDue(),
            'received' => $booking->amountReceived(),
            'status' => $booking->status,
            'trips' => $booking->legs()->orderBy('sequence')->get()->map(static fn (LimoLeg $leg): array => [
                'status' => $leg->status,
                'outcome' => $leg->refund_outcome,
                'refund' => round((float) $leg->refund_amount, 3),
                'charged' => $leg->charged_amount === null ? null : round((float) $leg->charged_amount, 3),
                'coupon' => LimoCoupon::query()->where('limo_leg_id', $leg->id)->value('amount'),
            ])->all(),
            'invoice total' => $invoice === null ? null : round((float) $invoice->total, 3),
            'invoice status' => $invoice?->status,
        ];
    }

    public function test_the_list_of_refunds_is_this_bookings_cancelled_trips_with_a_refund_on_record(): void
    {
        // Five days booked, four called off; the fifth still runs.
        $booking = $this->booking([35.0, 50.0, 50.0, 50.0, 35.0], cancel: [0, 1, 2, 3]);
        // One of them already has its coupon.
        $this->assertInstanceOf(LimoCoupon::class, $this->cancellation()->refundToCoupon($this->trip($booking, 1)->load('legable')));
        // Another booking's refund is not this booking's business.
        $other = $this->booking([40.0, 40.0], cancel: [0]);

        $listed = $this->cancellation()->refundsOnRecord($booking->refresh());

        $this->assertSame(
            [$this->trip($booking, 0)->id, $this->trip($booking, 2)->id, $this->trip($booking, 3)->id],
            $listed->modelKeys(),
        );
        $this->assertSame([$this->trip($other, 0)->id], $this->cancellation()->refundsOnRecord($other)->modelKeys());
    }

    public function test_all_the_refunds_of_a_booking_become_coupons_in_one_go(): void
    {
        $booking = $this->booking([35.0, 50.0, 50.0, 50.0, 35.0], cancel: [0, 1, 2, 3]);
        // The four refunds took the money off the booking: only the fifth trip's is left.
        $this->assertSame(35.0, round((float) $booking->advance, 3));
        $ids = $this->cancellation()->refundsOnRecord($booking)->modelKeys();
        $this->assertCount(4, $ids);

        $result = $this->cancellation()->refundsToCoupons($booking, array_map('intval', $ids));

        $this->assertSame([], $result['refused']);
        $this->assertCount(4, $result['coupons']);
        $this->assertSame([35.0, 50.0, 50.0, 50.0], array_map(static fn (LimoCoupon $coupon): float => $coupon->amount, $result['coupons']));
        // One coupon per trip underneath, all the customer's: one balance.
        foreach ($result['coupons'] as $coupon) {
            $this->assertSame($booking->customer_id, $coupon->customer_id);
        }
        $this->assertSame(185.0, CouponBalance::ofCustomer((int) $booking->customer_id)?->balance());

        // The money is back on the booking, and no refund is on record any more.
        $booking->refresh();
        $this->assertSame(220.0, round((float) $booking->advance, 3));
        $this->assertSame(0, $booking->refundedLegs()->count());
        $this->assertSame(0.0, $booking->balanceDue());
        $this->assertSame([], $this->cancellation()->refundsOnRecord($booking)->modelKeys());
    }

    public function test_one_press_leaves_exactly_what_one_press_per_trip_leaves(): void
    {
        // A deposit, so the first refund is only the part paid towards that trip.
        $together = $this->booking([50.0, 50.0, 50.0], cancel: [0, 1, 2], advance: 120.0);
        $oneByOne = $this->booking([50.0, 50.0, 50.0], cancel: [0, 1, 2], advance: 120.0);

        $ids = array_map('intval', $this->cancellation()->refundsOnRecord($together)->modelKeys());
        $this->assertSame([], $this->cancellation()->refundsToCoupons($together, $ids)['refused']);

        foreach ($this->cancellation()->refundsOnRecord($oneByOne) as $leg) {
            $this->assertInstanceOf(LimoCoupon::class, $this->cancellation()->refundToCoupon($leg));
        }

        $this->assertSame($this->moneyState($oneByOne), $this->moneyState($together));
        // And the part-paid trip stayed on the bill for its part only.
        $this->assertSame(20.0, $this->trip($together, 0)->charged_amount);
    }

    public function test_a_trip_of_another_booking_is_not_touched(): void
    {
        $booking = $this->booking([50.0, 50.0], cancel: [0, 1]);
        $other = $this->booking([40.0, 40.0], cancel: [0]);
        $foreign = $this->trip($other, 0);

        $result = $this->cancellation()->refundsToCoupons($booking, [$this->trip($booking, 0)->id, $foreign->id]);

        $this->assertCount(1, $result['coupons']);
        $this->assertSame([], $result['refused']);
        // The other booking's refund is still on record, with no coupon.
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $foreign->fresh()?->refund_outcome);
        $this->assertSame(0, LimoCoupon::query()->where('limo_booking_id', $other->id)->count());
        // And this booking's second trip, not asked for, kept its refund.
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $this->trip($booking, 1)->refund_outcome);
    }

    public function test_a_trip_that_cannot_be_done_says_why_while_the_others_go_through(): void
    {
        $booking = $this->booking([50.0, 50.0, 50.0], cancel: [0, 1, 2]);
        $ids = array_map('intval', $this->cancellation()->refundsOnRecord($booking)->modelKeys());
        // Someone gave the second trip's coupon in the meantime.
        $this->assertInstanceOf(LimoCoupon::class, $this->cancellation()->refundToCoupon($this->trip($booking, 1)->load('legable')));

        $result = $this->cancellation()->refundsToCoupons($booking, $ids);

        $this->assertCount(2, $result['coupons']);
        $this->assertCount(1, $result['refused']);
        $this->assertStringContainsString((string) $this->trip($booking, 1)->reference, $result['refused'][0]);
        // Three coupons in all, and the money back on the booking three times, not four.
        $this->assertSame(3, LimoCoupon::query()->where('limo_booking_id', $booking->id)->count());
        $this->assertSame(150.0, round((float) $booking->refresh()->advance, 3));
    }

    public function test_no_limit_gives_coupons_with_no_last_day_even_for_an_old_booking(): void
    {
        $booking = $this->booking([50.0, 50.0], cancel: [0, 1]);
        // Booked thirteen months ago: a coupon with a last day would be out of date.
        LimoBooking::query()->whereKey($booking->id)->update(['created_at' => now()->subMonths(13)]);
        $booking->refresh();

        $this->assertSame([], $this->cancellation()->refundsOnRecord($booking)->modelKeys());
        $ids = array_map('intval', $this->cancellation()->refundsOnRecord($booking, true)->modelKeys());
        $this->assertCount(2, $ids);

        // Asked for with a last day, both are refused; with none, both are given.
        $dated = $this->cancellation()->refundsToCoupons($booking, $ids);
        $this->assertSame([], $dated['coupons']);
        $this->assertCount(2, $dated['refused']);

        $open = $this->cancellation()->refundsToCoupons($booking, $ids, null, true);
        $this->assertCount(2, $open['coupons']);
        foreach ($open['coupons'] as $coupon) {
            $this->assertNull($coupon->expires_at);
            $this->assertTrue($coupon->isUsable());
        }
    }

    public function test_the_box_lists_every_refund_of_the_booking_ticked_and_one_press_gives_them_all(): void
    {
        $booking = $this->booking([35.0, 50.0, 50.0, 50.0, 35.0], cancel: [0, 1, 2, 3]);
        $ids = array_map(fn (int $i): int => $this->trip($booking, $i)->id, [0, 1, 2, 3]);

        // Opened from ONE trip's menu, it is about the whole booking.
        $list = Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->call('openRefundCoupon', $ids[2])
            ->assertSet('refundCouponPicked', $ids)
            ->assertSeeHtml('data-refund-coupon-trips')
            ->assertSee('This booking has 4 cancelled trips with a refund on record')
            ->assertSee('Refunds on record, ticked')
            ->assertSee('has NOT been sent back')
            ->assertSee('Give the coupons');
        foreach ($ids as $id) {
            $list->assertSeeHtml('data-refund-coupon-pick="' . $id . '"');
        }
        $this->assertSame(0, LimoCoupon::query()->count());

        $list->call('confirmRefundCoupon')
            ->assertDontSeeHtml('data-refund-coupon-box')
            ->assertSee('The refunds of 4 trips')
            // One balance per customer: what they hold now, and the button to email it.
            ->assertSee('coupon balance is now')
            ->assertSeeHtml('data-banner-send-balance');

        $this->assertSame(4, LimoCoupon::query()->where('limo_booking_id', $booking->id)->count());
        $this->assertSame(185.0, CouponBalance::ofCustomer((int) $booking->customer_id)?->balance());
        $this->assertSame(0, $booking->refresh()->refundedLegs()->count());
        // None of the rows offers it any more.
        foreach ($ids as $id) {
            $list->assertDontSeeHtml('data-refund-coupon="' . $id . '"');
        }
    }

    public function test_an_unticked_trip_keeps_its_refund(): void
    {
        $booking = $this->booking([50.0, 50.0, 50.0], cancel: [0, 1, 2]);
        $ids = array_map(fn (int $i): int => $this->trip($booking, $i)->id, [0, 1, 2]);

        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->call('openRefundCoupon', $ids[0])
            // The second trip's money was already sent back: its tick is cleared.
            // (The browser sends ticks as text.)
            ->set('refundCouponPicked', [(string) $ids[0], (string) $ids[2]])
            ->assertSee('Refunds on record, ticked')
            ->call('confirmRefundCoupon')
            ->assertSee('The refunds of 2 trips');

        $this->assertSame(1, LimoCoupon::query()->where('limo_leg_id', $ids[0])->count());
        $this->assertSame(0, LimoCoupon::query()->where('limo_leg_id', $ids[1])->count());
        $this->assertSame(1, LimoCoupon::query()->where('limo_leg_id', $ids[2])->count());
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $this->trip($booking, 1)->refund_outcome);
        // Its refund still counts as money gone back: 100 of the 150 is on the booking.
        $this->assertSame(100.0, round((float) $booking->refresh()->advance, 3));
    }

    public function test_with_nothing_ticked_the_box_stays_and_nothing_is_given(): void
    {
        $booking = $this->booking([50.0, 50.0], cancel: [0, 1]);

        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->call('openRefundCoupon', $this->trip($booking, 0)->id)
            ->set('refundCouponPicked', [])
            ->call('confirmRefundCoupon')
            ->assertHasErrors('refundCouponPicked')
            ->assertSeeHtml('data-refund-coupon-box')
            ->assertSee('Tick at least one trip.');

        $this->assertSame(0, LimoCoupon::query()->count());
    }

    public function test_ticks_sent_for_another_bookings_trips_are_not_read(): void
    {
        $booking = $this->booking([50.0, 50.0], cancel: [0, 1]);
        $other = $this->booking([40.0, 40.0], cancel: [0, 1]);
        $mine = $this->trip($booking, 0)->id;

        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->call('openRefundCoupon', $mine)
            // What a tampered request could send: the other booking's trips, and rubbish.
            ->set('refundCouponPicked', [$mine, $this->trip($other, 0)->id, $this->trip($other, 1)->id, 'x', ['7'], -1])
            ->call('confirmRefundCoupon');

        $this->assertSame(1, LimoCoupon::query()->count());
        $this->assertSame(1, LimoCoupon::query()->where('limo_leg_id', $mine)->count());
        $this->assertSame(2, $other->refresh()->refundedLegs()->count());
    }

    public function test_the_owner_can_give_them_with_no_last_day(): void
    {
        $booking = $this->booking([50.0, 50.0], cancel: [0, 1]);

        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->call('openRefundCoupon', $this->trip($booking, 0)->id)
            ->assertSeeHtml('data-refund-coupon-no-limit')
            ->assertSee('valid until')
            ->set('refundCouponNoLimit', true)
            ->assertSee('with no last day')
            ->call('confirmRefundCoupon');

        $coupons = LimoCoupon::query()->where('limo_booking_id', $booking->id)->get();
        $this->assertCount(2, $coupons);
        foreach ($coupons as $coupon) {
            $this->assertNull($coupon->expires_at);
        }
    }

    public function test_no_limit_is_the_owners_alone(): void
    {
        $booking = $this->booking([50.0, 50.0], cancel: [0, 1]);
        $this->grantEveryone('limousine.booking');
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_accountant' => true]));

        // The Accountant may give the coupons, but is not offered the tick…
        $box = Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->call('openRefundCoupon', $this->trip($booking, 0)->id)
            ->assertSeeHtml('data-refund-coupon-box')
            ->assertDontSeeHtml('data-refund-coupon-no-limit');
        // …and a request that sets it anyway is turned away.
        $box->set('refundCouponNoLimit', true)->assertForbidden();
        $this->assertSame(0, LimoCoupon::query()->count());

        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->call('openRefundCoupon', $this->trip($booking, 0)->id)
            ->call('confirmRefundCoupon');

        $coupons = LimoCoupon::query()->where('limo_booking_id', $booking->id)->get();
        $this->assertCount(2, $coupons);
        foreach ($coupons as $coupon) {
            $this->assertNotNull($coupon->expires_at);
        }
    }

    public function test_an_old_booking_opens_for_the_owner_with_no_limit_decided_and_not_for_the_accountant(): void
    {
        $booking = $this->booking([50.0, 50.0], cancel: [0, 1]);
        LimoBooking::query()->whereKey($booking->id)->update(['created_at' => now()->subMonths(13)]);
        $first = $this->trip($booking, 0)->id;

        // The owner: the box opens, "No limit" is on and fixed, and both are given.
        $box = Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->call('openRefundCoupon', $first)
            ->assertSet('refundCouponNoLimit', true)
            ->assertSeeHtml('data-refund-coupon-no-limit-fixed')
            ->assertSee('with no last day');
        // A request that clears the tick is put right: a dated coupon would be dead.
        $box->set('refundCouponNoLimit', false)
            ->assertSet('refundCouponNoLimit', true)
            ->call('confirmRefundCoupon');
        $this->assertSame(2, LimoCoupon::query()->where('limo_booking_id', $booking->id)->whereNull('expires_at')->count());

        // The Accountant, on another old booking: told why, and no box.
        $second = $this->booking([50.0], cancel: [0]);
        LimoBooking::query()->whereKey($second->id)->update(['created_at' => now()->subMonths(13)]);
        $this->grantEveryone('limousine.booking');
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_accountant' => true]));

        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->call('openRefundCoupon', $this->trip($second, 0)->id)
            ->assertDontSeeHtml('data-refund-coupon-box')
            ->assertSee('out of date');
        $this->assertSame(0, LimoCoupon::query()->where('limo_booking_id', $second->id)->count());
    }

    public function test_a_single_refund_still_gets_the_short_box_and_names_the_balance_after(): void
    {
        $booking = $this->booking([50.0, 50.0], cancel: [0]);
        // The customer already holds a coupon from an earlier trip.
        $earlier = $this->booking([30.0], cancel: [0]);
        LimoBooking::query()->whereKey($earlier->id)->update(['customer_id' => $booking->customer_id]);
        $this->assertInstanceOf(LimoCoupon::class, $this->cancellation()->refundToCoupon($this->trip($earlier, 0)->load('legable')));

        $leg = $this->trip($booking, 0);
        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->call('openRefundCoupon', $leg->id)
            // One trip: no list of ticks, the box of before.
            ->assertDontSeeHtml('data-refund-coupon-trips')
            ->assertSee('Refund on record')
            ->assertSee('Give the coupon')
            ->assertDontSee('Give the coupons')
            // What they hold already, and what it becomes.
            ->assertSee('already has a coupon balance of')
            ->call('confirmRefundCoupon')
            ->assertSee('the refund of')
            ->assertSee('is now coupon')
            ->assertSeeHtml('data-banner-send-balance');

        $this->assertSame(80.0, CouponBalance::ofCustomer((int) $booking->customer_id)?->balance());
    }

    /* ── The same choice in the "Give a coupon" box ──────────────────────── */

    public function test_the_give_box_offers_all_the_bookings_refunds_and_gives_them_in_one_press(): void
    {
        $booking = $this->booking([45.0, 45.0, 45.0, 45.0], cancel: [0, 1, 2]);
        $chosen = $this->trip($booking, 1);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $chosen->id)
            ->assertSet('giftMode', Coupons::MODE_INSTEAD)
            // The booking's other two refunds are named, and "all" is ticked.
            ->assertSet('giftAllTrips', true)
            ->assertSeeHtml('data-give-all-trips')
            ->assertSee('All 3 cancelled trips of this booking')
            ->assertSee((string) $this->trip($booking, 0)->reference)
            ->assertSee((string) $this->trip($booking, 2)->reference)
            ->assertSeeHtml('data-give-instead-all')
            ->assertSee('Give the coupons')
            ->call('giveCoupon')
            ->assertHasNoErrors()
            ->assertSet('giving', false)
            ->assertSee('The refunds of 3 trips')
            ->assertSee('To send them to the customer, press the three dots on their line.');

        $this->assertSame(3, LimoCoupon::query()->where('limo_booking_id', $booking->id)->count());
        $this->assertSame(135.0, CouponBalance::ofCustomer((int) $booking->customer_id)?->balance());
        $this->assertSame(0, $booking->refresh()->refundedLegs()->count());
        $this->assertSame(180.0, round((float) $booking->advance, 3));
    }

    public function test_with_the_tick_cleared_the_give_box_gives_the_chosen_trip_only(): void
    {
        $booking = $this->booking([45.0, 45.0, 45.0, 45.0], cancel: [0, 1, 2]);
        $chosen = $this->trip($booking, 1);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $chosen->id)
            ->set('giftAllTrips', false)
            // The tick is still offered; the box is back to this one trip.
            ->assertSeeHtml('data-give-all-trips')
            ->assertDontSeeHtml('data-give-instead-all')
            ->assertSee('Give coupon')
            ->call('giveCoupon')
            ->assertHasNoErrors()
            ->assertSee('To send it to the customer, press the three dots on their line.');

        $coupon = LimoCoupon::query()->sole();
        $this->assertSame($chosen->id, $coupon->limo_leg_id);
        $this->assertSame(2, $booking->refresh()->refundedLegs()->count());
    }

    public function test_the_give_box_has_no_all_trips_tick_when_the_booking_has_one_refund(): void
    {
        $booking = $this->booking([45.0, 45.0], cancel: [0]);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $this->trip($booking, 0)->id)
            ->assertSet('giftMode', Coupons::MODE_INSTEAD)
            ->assertDontSeeHtml('data-give-all-trips')
            ->assertSee('Give coupon')
            ->call('giveCoupon')
            ->assertHasNoErrors();

        $this->assertSame(1, LimoCoupon::query()->count());
    }

    public function test_an_extra_coupon_on_top_never_touches_the_other_refunds(): void
    {
        $booking = $this->booking([45.0, 45.0, 45.0], cancel: [0, 1, 2]);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $this->trip($booking, 0)->id)
            // "Extra, on top of the refund": a gift, so "all trips" is not asked.
            ->set('giftMode', Coupons::MODE_GIFT)
            ->assertDontSeeHtml('data-give-all-trips')
            ->set('giftAmount', '10')
            ->set('giftReason', 'An apology')
            ->call('giveCoupon')
            ->assertHasNoErrors();

        $gift = LimoCoupon::query()->sole();
        $this->assertTrue($gift->isGift());
        // All three refunds are still on record.
        $this->assertSame(3, $booking->refresh()->refundedLegs()->count());
    }

    public function test_the_give_box_gives_an_old_bookings_refunds_with_no_limit(): void
    {
        $booking = $this->booking([45.0, 45.0, 45.0], cancel: [0, 1]);
        LimoBooking::query()->whereKey($booking->id)->update(['created_at' => now()->subMonths(13)]);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $this->trip($booking, 0)->id)
            // A coupon with a last day would be out of date: "instead" waits for the tick.
            ->assertSet('giftMode', Coupons::MODE_GIFT)
            ->assertDontSeeHtml('data-give-all-trips')
            ->set('giftNoLimit', true)
            ->set('giftMode', Coupons::MODE_INSTEAD)
            ->assertSeeHtml('data-give-all-trips')
            ->assertSee('All 2 cancelled trips of this booking')
            ->call('giveCoupon')
            ->assertHasNoErrors();

        $this->assertSame(2, LimoCoupon::query()->where('limo_booking_id', $booking->id)->whereNull('expires_at')->count());
    }

    public function test_a_booking_with_nobody_on_it_puts_the_chosen_customer_on_every_coupon(): void
    {
        $booking = $this->booking([45.0, 45.0, 45.0], cancel: [0, 1]);
        // The customer's record was removed since.
        LimoBooking::query()->whereKey($booking->id)->update(['customer_id' => null]);
        $guest = LimoCustomer::query()->create(['name' => 'Demo Guest Chosen']);

        $box = Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $this->trip($booking, 0)->id)
            ->assertSet('giftMode', Coupons::MODE_INSTEAD)
            ->assertSeeHtml('data-give-all-trips')
            // No name to put on them: nothing is made without one.
            ->call('giveCoupon')
            ->assertHasErrors('giftCustomer');
        $this->assertSame(0, LimoCoupon::query()->count());

        $box->set('giftCustomer', (string) $guest->id)
            ->call('giveCoupon')
            ->assertHasNoErrors();

        $coupons = LimoCoupon::query()->where('limo_booking_id', $booking->id)->get();
        $this->assertCount(2, $coupons);
        foreach ($coupons as $coupon) {
            $this->assertSame($guest->id, $coupon->customer_id);
        }
        $this->assertSame(90.0, CouponBalance::ofCustomer((int) $guest->id)?->balance());
    }
}
