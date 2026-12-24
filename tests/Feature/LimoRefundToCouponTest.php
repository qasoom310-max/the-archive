<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\TripCancellation;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A refund already recorded for a cancelled trip, given as a coupon instead.
 *
 * Nothing could do this before: putting the trip back and cancelling again
 * found "nothing paid" (the first cancellation had taken the money off the
 * booking), and a coupon given by hand left the refund on record beside it.
 * The result has to be what choosing the coupon when cancelling leaves.
 */
final class LimoRefundToCouponTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        // Mid-month: a trip five days ahead stays inside the month the list shows.
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    /**
     * A booking with its trips five days ahead and money on its advance.
     *
     * @param  list<float>  $prices
     * @param  array<string, mixed>  $extra
     */
    private function booking(array $prices, float $advance, array $extra = []): LimoBooking
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Guest ' . fake()->unique()->numberBetween(100, 999)]);

        $booking = LimoBooking::query()->create(array_merge([
            'customer_id' => $customer->id,
            'pickup_at' => now()->addDays(5),
            'status' => LimoBooking::STATUS_CONFIRMED,
            'advance' => $advance,
            'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ], $extra));

        foreach ($prices as $i => $price) {
            LimoLeg::query()->create([
                'legable_type' => LimoBooking::class,
                'legable_id' => $booking->id,
                'sequence' => $i,
                'status' => LimoLeg::STATUS_CONFIRMED,
                'service_type' => LimoLeg::TYPE_TRANSFER,
                'start_at' => now()->addDays(5),
                'from_location' => 'Demo Hotel',
                'to_location' => 'Bahrain Airport',
                'rate' => $price, 'line_total' => $price, 'net_amount' => $price,
            ]);
        }

        $booking->recalcTotal();
        $booking->save();
        $booking->syncPaymentFromAdvance();
        $booking->syncInvoice();

        return $booking->refresh();
    }

    private function firstTrip(LimoBooking $booking): LimoLeg
    {
        $leg = $booking->legs()->orderBy('sequence')->first();
        $this->assertInstanceOf(LimoLeg::class, $leg);
        $leg->setRelation('legable', $booking);

        return $leg;
    }

    private function cancellation(): TripCancellation
    {
        return app(TripCancellation::class);
    }

    /** Cancel the booking's first trip early, the refund recorded (no coupon tick). */
    private function cancelledWithRefund(LimoBooking $booking): LimoLeg
    {
        $leg = $this->firstTrip($booking);
        $result = $this->cancellation()->cancel($leg, 'changed plans', false);
        $this->assertSame(TripCancellation::OUTCOME_REFUNDED, $result['outcome']);

        return LimoLeg::query()->with('legable')->findOrFail($leg->id);
    }

    /**
     * Everything about the money that the two routes must agree on.
     *
     * @return array<string, mixed>
     */
    private function moneyState(LimoBooking $booking): array
    {
        $booking = LimoBooking::query()->findOrFail($booking->id);
        $leg = $this->firstTrip($booking);
        $coupon = LimoCoupon::query()->where('limo_leg_id', $leg->id)->first();
        $invoice = $booking->invoices()->first();

        return [
            'fare' => round((float) $booking->fare, 3),
            'advance' => round((float) $booking->advance, 3),
            'payment' => $booking->payment_status,
            'balance' => $booking->balanceDue(),
            'received' => $booking->amountReceived(),
            'booking status' => $booking->status,
            'trip status' => $leg->status,
            'outcome' => $leg->refund_outcome,
            'refund amount' => round((float) $leg->refund_amount, 3),
            'charged' => $leg->charged_amount === null ? null : round((float) $leg->charged_amount, 3),
            'billed' => $leg->billedAmount(),
            'coupon amount' => $coupon === null ? null : round((float) $coupon->amount, 3),
            'coupon until' => $coupon?->expires_at?->toDateString(),
            'coupon customer' => $coupon === null ? null : $coupon->customer_id === $booking->customer_id,
            'coupon kind' => $coupon?->kind,
            'coupon left' => $coupon?->remaining(),
            'invoice total' => $invoice === null ? null : round((float) $invoice->total, 3),
            'invoice status' => $invoice?->status,
        ];
    }

    public function test_a_recorded_refund_becomes_a_coupon_and_the_money_goes_back_on_the_booking(): void
    {
        $booking = $this->booking([50.0], advance: 50.0);
        $leg = $this->cancelledWithRefund($booking);

        // The refund took the money off the booking.
        $this->assertSame(0.0, round((float) $booking->refresh()->advance, 3));
        $this->assertSame(0, LimoCoupon::query()->count());

        $coupon = $this->cancellation()->refundToCoupon($leg);

        $this->assertInstanceOf(LimoCoupon::class, $coupon);
        $this->assertSame(50.0, $coupon->amount);
        $this->assertSame($leg->id, $coupon->limo_leg_id);
        $this->assertSame($booking->id, $coupon->limo_booking_id);
        $this->assertSame((string) $leg->reference, (string) $coupon->leg_reference);
        $this->assertSame($booking->customer_id, $coupon->customer_id);
        $this->assertFalse($coupon->isGift());
        $this->assertTrue($coupon->isUsable());
        // Its year runs from the booking, as for every trip coupon.
        $this->assertSame($booking->created_at?->copy()->addMonths(LimoCoupon::VALID_MONTHS)->toDateString(), $coupon->expires_at?->toDateString());

        $leg = $leg->fresh();
        $this->assertNotNull($leg);
        $this->assertSame(LimoLeg::STATUS_CANCELLED, $leg->status);
        $this->assertSame(LimoLeg::REFUND_COUPON, $leg->refund_outcome);
        $this->assertSame(50.0, $leg->refund_amount);
        $this->assertNull($leg->charged_amount);

        // The money is back on the booking and nothing is owed either way.
        $booking->refresh();
        $this->assertSame(50.0, round((float) $booking->advance, 3));
        $this->assertSame(50.0, round((float) $booking->fare, 3));
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
        $this->assertSame(0.0, $booking->balanceDue());
        $this->assertSame(0, $booking->refundedLegs()->count());
    }

    /**
     * @return array<string, array{0: list<float>, 1: float, 2: array<string, mixed>}>
     */
    public static function bookings(): array
    {
        return [
            'one trip, paid in full' => [[50.0], 50.0, []],
            'one trip with meet & greet, paid in full' => [[50.0], 55.0, ['meet_greet' => true, 'meet_greet_price' => 5.0]],
            'two trips, paid in full' => [[50.0, 50.0], 100.0, []],
            'two trips, a deposit that covers part of the first' => [[50.0, 50.0], 60.0, []],
            'one trip, overpaid' => [[50.0], 70.0, []],
        ];
    }

    /**
     * @param  list<float>  $prices
     * @param  array<string, mixed>  $extra
     */
    #[DataProvider('bookings')]
    public function test_it_ends_exactly_as_if_the_coupon_had_been_chosen_when_cancelling(array $prices, float $advance, array $extra): void
    {
        // The route this feature adds: refund recorded first, coupon afterwards.
        $later = $this->booking($prices, $advance, $extra);
        $leg = $this->cancelledWithRefund($later);
        $this->assertInstanceOf(LimoCoupon::class, $this->cancellation()->refundToCoupon($leg));

        // The route that always existed: the coupon tick when cancelling.
        $atTheTime = $this->booking($prices, $advance, $extra);
        $result = $this->cancellation()->cancel($this->firstTrip($atTheTime), 'changed plans', true);
        $this->assertSame(TripCancellation::OUTCOME_COUPON, $result['outcome']);

        $this->assertSame($this->moneyState($atTheTime), $this->moneyState($later));
    }

    public function test_a_part_paid_refund_keeps_the_trip_on_the_bill_for_that_part_only(): void
    {
        // Two trips of 50 with 60 paid: 50 pays the second trip, 10 was towards the first.
        $booking = $this->booking([50.0, 50.0], advance: 60.0);
        $leg = $this->cancelledWithRefund($booking);
        $this->assertSame(10.0, $leg->refund_amount);
        $this->assertSame(50.0, round((float) $booking->refresh()->advance, 3));

        $coupon = $this->cancellation()->refundToCoupon($leg);

        $this->assertInstanceOf(LimoCoupon::class, $coupon);
        $this->assertSame(10.0, $coupon->amount);
        $leg = $leg->fresh();
        $this->assertNotNull($leg);
        $this->assertSame(10.0, $leg->charged_amount);
        $this->assertSame(10.0, $leg->billedAmount());
        $booking->refresh();
        $this->assertSame(60.0, round((float) $booking->advance, 3));
        $this->assertSame(60.0, round((float) $booking->fare, 3));
        $this->assertSame(0.0, $booking->balanceDue());
    }

    public function test_it_is_refused_when_no_refund_is_on_record(): void
    {
        $rule = $this->cancellation();

        // Never paid: cancelled with nothing to give back.
        $unpaid = $this->firstTrip($this->booking([50.0], advance: 0.0));
        $rule->cancel($unpaid, null, false);
        // Paid and cancelled with the coupon chosen at the time.
        $withCoupon = $this->firstTrip($this->booking([50.0], advance: 50.0));
        $rule->cancel($withCoupon, null, true);
        // Still to run.
        $open = $this->firstTrip($this->booking([50.0], advance: 50.0));

        foreach ([$unpaid, $withCoupon, $open] as $leg) {
            $fresh = LimoLeg::query()->with('legable')->findOrFail($leg->id);
            $answer = $rule->refundToCoupon($fresh);
            $this->assertIsString($answer);
            $this->assertStringContainsString('no refund on record', $answer);
            $this->assertStringContainsString((string) $fresh->reference, $answer);
        }

        // Only the coupon the tick made.
        $this->assertSame(1, LimoCoupon::query()->count());
    }

    public function test_it_is_refused_while_the_coupon_rule_is_switched_off(): void
    {
        $booking = $this->booking([50.0], advance: 50.0);
        $leg = $this->cancelledWithRefund($booking);
        $this->cancellation()->setCouponRule(false);

        $answer = $this->cancellation()->refundToCoupon($leg);

        $this->assertIsString($answer);
        $this->assertStringContainsString('coupon rule is switched off', $answer);
        $this->assertSame(0, LimoCoupon::query()->count());
        // Nothing moved: the refund is still on record.
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $leg->fresh()?->refund_outcome);
        $this->assertSame(0.0, round((float) $booking->refresh()->advance, 3));
    }

    public function test_a_second_press_gives_no_second_coupon(): void
    {
        $booking = $this->booking([50.0], advance: 50.0);
        $leg = $this->cancelledWithRefund($booking);

        $first = $this->cancellation()->refundToCoupon($leg);
        // The same stale copy again, as a second press or a second person would send.
        $second = $this->cancellation()->refundToCoupon($leg);

        $this->assertInstanceOf(LimoCoupon::class, $first);
        $this->assertIsString($second);
        $this->assertSame(1, LimoCoupon::query()->count());
        // And the money went back on the booking once, not twice.
        $this->assertSame(50.0, round((float) $booking->refresh()->advance, 3));
    }

    public function test_it_is_refused_when_the_coupon_would_already_be_out_of_date(): void
    {
        $booking = $this->booking([50.0], advance: 50.0);
        $leg = $this->cancelledWithRefund($booking);
        // Booked thirteen months ago: its coupon's year is already over.
        LimoBooking::query()->whereKey($booking->id)->update(['created_at' => now()->subMonths(13)]);
        $leg = LimoLeg::query()->with('legable')->findOrFail($leg->id);

        $answer = $this->cancellation()->refundToCoupon($leg);

        $this->assertIsString($answer);
        $this->assertStringContainsString('out of date', $answer);
        $this->assertSame(0, LimoCoupon::query()->count());
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $leg->fresh()?->refund_outcome);
    }

    public function test_the_trip_can_still_be_put_back_afterwards(): void
    {
        $booking = $this->booking([50.0], advance: 50.0);
        $leg = $this->cancelledWithRefund($booking);
        $this->assertInstanceOf(LimoCoupon::class, $this->cancellation()->refundToCoupon($leg));

        $this->assertNull($this->cancellation()->restore(LimoLeg::query()->with('legable')->findOrFail($leg->id)));

        // The unused coupon is withdrawn, and the trip is back, paid for.
        $this->assertSame(0, LimoCoupon::query()->count());
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg->fresh()?->status);
        $booking->refresh();
        $this->assertSame(50.0, round((float) $booking->advance, 3));
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
    }

    public function test_the_owner_gives_the_coupon_from_the_trips_menu(): void
    {
        $booking = $this->booking([50.0], advance: 50.0);
        $leg = $this->cancelledWithRefund($booking);

        $list = Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->assertSeeHtml('data-refund-coupon="' . $leg->id . '"')
            ->assertDontSeeHtml('data-refund-coupon-box');

        // The box says what it does before anything is done.
        $list->call('openRefundCoupon', $leg->id)
            ->assertSeeHtml('data-refund-coupon-box')
            ->assertSee('Refund on record')
            ->assertSee('has NOT been sent back');
        $this->assertSame(0, LimoCoupon::query()->count());

        // Closing it changes nothing.
        $list->call('closeRefundCoupon')->assertDontSeeHtml('data-refund-coupon-box');
        $this->assertSame(0, LimoCoupon::query()->count());

        $list->call('openRefundCoupon', $leg->id)->call('confirmRefundCoupon')
            ->assertDontSeeHtml('data-refund-coupon-box')
            // The row no longer offers it: the refund is gone from the record.
            ->assertDontSeeHtml('data-refund-coupon="' . $leg->id . '"');

        $coupon = LimoCoupon::query()->where('limo_leg_id', $leg->id)->first();
        $this->assertNotNull($coupon);
        $this->assertSame(50.0, $coupon->amount);
        $this->assertSame(LimoLeg::REFUND_COUPON, $leg->fresh()?->refund_outcome);
    }

    public function test_the_menu_offers_it_only_for_a_recorded_refund(): void
    {
        $rule = $this->cancellation();
        $refunded = $this->cancelledWithRefund($this->booking([50.0], advance: 50.0));
        $unpaid = $this->firstTrip($this->booking([50.0], advance: 0.0));
        $rule->cancel($unpaid, null, false);
        $withCoupon = $this->firstTrip($this->booking([50.0], advance: 50.0));
        $rule->cancel($withCoupon, null, true);

        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->assertSeeHtml('data-refund-coupon="' . $refunded->id . '"')
            ->assertDontSeeHtml('data-refund-coupon="' . $unpaid->id . '"')
            ->assertDontSeeHtml('data-refund-coupon="' . $withCoupon->id . '"');

        // With the coupon rule off nobody is offered it, and a press is answered with the reason.
        $rule->setCouponRule(false);
        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->assertDontSeeHtml('data-refund-coupon="' . $refunded->id . '"')
            ->call('openRefundCoupon', $refunded->id)
            ->assertDontSeeHtml('data-refund-coupon-box');
        $this->assertSame(0, LimoCoupon::query()->where('limo_leg_id', $refunded->id)->count());
    }

    public function test_the_accountant_may_do_it_and_other_staff_may_not(): void
    {
        $leg = $this->cancelledWithRefund($this->booking([50.0], advance: 50.0));
        // Everyone may open and change bookings here: the rule under test is WHO, not the page.
        $this->grantEveryone('limousine.booking');

        // Staff who may edit bookings, but are neither the owner nor the Accountant.
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->assertDontSeeHtml('data-refund-coupon="' . $leg->id . '"')
            ->call('openRefundCoupon', $leg->id)
            ->assertForbidden();
        Livewire::test(Bookings::class)->call('confirmRefundCoupon')->assertForbidden();
        $this->assertSame(0, LimoCoupon::query()->count());

        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_accountant' => true]));
        Livewire::test(Bookings::class)->set('tab', 'cancelled')
            ->assertSeeHtml('data-refund-coupon="' . $leg->id . '"')
            ->call('openRefundCoupon', $leg->id)
            ->call('confirmRefundCoupon');
        $this->assertSame(1, LimoCoupon::query()->where('limo_leg_id', $leg->id)->count());
    }
}
