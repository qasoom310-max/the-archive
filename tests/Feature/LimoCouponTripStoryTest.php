<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Coupons;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCouponRedemption;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Services\CouponGiver;
use Modules\Limousine\Services\CouponVoucherPdf;
use Modules\Limousine\Services\TripCancellation;
use Modules\Limousine\Support\CouponStory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The owner names the cancelled trip a coupon is about, and every coupon
 * tells where it came from.
 *
 * He asked for both on 2026-12-24: to choose the cancelled trip when giving a
 * coupon, "so it can give a whole idea for the next staff who is going to use
 * that coupon". Two things must hold whatever he chooses: the customer never
 * gets the same money twice without him choosing that, and a coupon he GAVE
 * about a trip never moves that trip's money.
 */
final class LimoCouponTripStoryTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        // Mid-month: a trip five days ahead stays inside the month.
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        $this->owner = User::factory()->create(['name' => 'Demo Owner', 'is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($this->owner);
        app(ModuleManager::class)->install('limousine');
    }

    private function customer(string $name = 'Demo Guest'): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => $name, 'phone' => '+973 0000 0000']);
    }

    /**
     * A booking with money on its advance and its trips `$daysAhead` away.
     *
     * @param  list<float>  $prices
     */
    private function booking(LimoCustomer $customer, array $prices, float $advance, int $daysAhead = 5): LimoBooking
    {
        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id,
            'pickup_at' => now()->addDays($daysAhead),
            'status' => LimoBooking::STATUS_CONFIRMED,
            'advance' => $advance,
            'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ]);

        foreach ($prices as $i => $price) {
            LimoLeg::query()->create([
                'legable_type' => LimoBooking::class,
                'legable_id' => $booking->id,
                'sequence' => $i,
                'status' => LimoLeg::STATUS_CONFIRMED,
                'service_type' => LimoLeg::TYPE_TRANSFER,
                'start_at' => now()->addDays($daysAhead),
                'from_location' => 'Demo Hotel',
                'from_country' => 'BH',
                'to_location' => 'Bahrain Airport',
                'to_country' => 'BH',
                'rate' => $price, 'line_total' => $price, 'net_amount' => $price,
            ]);
        }

        $booking->recalcTotal();
        $booking->save();
        $booking->syncPaymentFromAdvance();
        $booking->syncInvoice();

        return $booking->refresh();
    }

    private function trip(LimoBooking $booking, int $index = 0): LimoLeg
    {
        $leg = $booking->legs()->orderBy('sequence')->skip($index)->first();
        $this->assertInstanceOf(LimoLeg::class, $leg);
        $leg->setRelation('legable', LimoBooking::query()->findOrFail($booking->id));

        return $leg;
    }

    private function cancellation(): TripCancellation
    {
        return app(TripCancellation::class);
    }

    /** Cancel a trip and hand back the record as it now stands. */
    private function cancel(LimoLeg $leg, string $reason = 'Flight cancelled', bool $asCoupon = false): LimoLeg
    {
        $this->cancellation()->cancel($leg, $reason, $asCoupon);

        return LimoLeg::query()->with('legable')->findOrFail($leg->id);
    }

    /** A trip nobody had paid for, cancelled. */
    private function unpaidCancelledTrip(?LimoCustomer $customer = null, string $reason = 'Our car arrived late'): LimoLeg
    {
        $trip = $this->cancel($this->trip($this->booking($customer ?? $this->customer(), [45.0], 0.0)), $reason);
        $this->assertSame(LimoLeg::REFUND_NONE, $trip->refund_outcome);

        return $trip;
    }

    /** A paid trip cancelled early: its refund is on record. */
    private function refundedTrip(?LimoCustomer $customer = null): LimoLeg
    {
        $trip = $this->cancel($this->trip($this->booking($customer ?? $this->customer(), [45.0], 45.0)));
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $trip->refund_outcome);

        return $trip;
    }

    private function giveAbout(LimoLeg $trip, float $amount = 20.0, string $reason = 'Apology for the late car'): LimoCoupon
    {
        $booking = $trip->legable;
        $this->assertInstanceOf(LimoBooking::class, $booking);

        return app(CouponGiver::class)->give(
            LimoCustomer::query()->findOrFail($booking->customer_id),
            $amount,
            now()->addYear(),
            $reason,
            $this->owner->id,
            $trip,
        );
    }

    /* ── Choosing the trip ───────────────────────────────────────────────── */

    public function test_choosing_a_cancelled_trip_fills_in_its_customer_and_shows_the_trip(): void
    {
        $guest = $this->customer('Demo Guest');
        $trip = $this->unpaidCancelledTrip($guest);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->assertSeeHtml('data-give-trip')
            ->assertDontSeeHtml('data-give-trip-facts')
            ->set('giftTrip', (string) $trip->id)
            ->assertSet('giftCustomer', (string) $guest->id)
            ->assertSet('giftMode', Coupons::MODE_GIFT)
            ->assertSeeHtml('data-give-trip-facts')
            ->assertSeeHtml('data-give-customer-locked')
            // With a trip chosen the customer is the trip's: nobody to add.
            ->assertDontSeeHtml('data-give-new-customer')
            ->assertSee('Demo Hotel → Bahrain Airport')
            ->assertSee('Our car arrived late')
            ->assertSee('Nothing had been paid for this trip.')
            // Nothing was paid, so the coupon is plainly the company's gift.
            ->assertSee('Nobody paid for this credit')
            // No refund on record, so nothing to choose between.
            ->assertDontSeeHtml('data-give-mode');
    }

    public function test_the_list_offers_cancelled_trips_only_and_a_chosen_customer_narrows_it(): void
    {
        $first = $this->customer('Demo Guest One');
        $second = $this->customer('Demo Guest Two');
        $ofFirst = $this->unpaidCancelledTrip($first);
        $ofSecond = $this->unpaidCancelledTrip($second);
        // Still to run: not a trip a coupon can be about.
        $this->booking($first, [45.0], 0.0);

        $offered = static fn (array $ids): \Closure => static fn (array $options): bool => array_column($options, 'value') == $ids;

        Livewire::test(Coupons::class)
            ->call('openGive')
            // Newest cancellation first.
            ->assertViewHas('giftTrips', $offered([$ofSecond->id, $ofFirst->id]))
            ->assertViewHas('giftTrips', static fn (array $options): bool => str_contains($options[0]['label'], 'Demo Guest Two')
                && str_contains($options[0]['label'], (string) $ofSecond->reference))
            ->set('giftCustomer', (string) $first->id)
            ->assertViewHas('giftTrips', $offered([$ofFirst->id]))
            // Once a trip is chosen every trip is offered again, so he can change to another one.
            ->set('giftTrip', (string) $ofFirst->id)
            ->assertViewHas('giftTrips', $offered([$ofSecond->id, $ofFirst->id]))
            ->set('giftTrip', (string) $ofSecond->id)
            ->assertSet('giftCustomer', (string) $second->id);
    }

    public function test_clearing_the_trip_clears_the_customer_it_filled_in(): void
    {
        $trip = $this->unpaidCancelledTrip();

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->set('giftTrip', '')
            ->assertSet('giftCustomer', '')
            ->assertDontSeeHtml('data-give-trip-facts');
    }

    public function test_a_long_list_is_cut_and_says_so(): void
    {
        $booking = $this->booking($this->customer(), [45.0], 0.0);
        $rows = [];
        for ($i = 1; $i <= Coupons::TRIP_LIST_LIMIT + 1; $i++) {
            $rows[] = [
                'legable_type' => LimoBooking::class,
                'legable_id' => $booking->id,
                'sequence' => $i,
                'reference' => 'T' . $i,
                'status' => LimoLeg::STATUS_CANCELLED,
                'cancelled_at' => now()->subMinutes($i),
                'service_type' => LimoLeg::TYPE_TRANSFER,
                'rate' => 10, 'line_total' => 10, 'net_amount' => 10,
            ];
        }
        LimoLeg::query()->insert($rows);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->assertViewHas('giftTripsCapped', true)
            ->assertViewHas('giftTrips', static fn (array $options): bool => count($options) === Coupons::TRIP_LIST_LIMIT)
            ->assertSee('most recently cancelled trips are listed');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notACancelledTrip(): array
    {
        return [
            'a trip still to run' => ['open'],
            'a line of a quotation' => ['quotation'],
            'a number that is no trip' => ['missing'],
        ];
    }

    #[DataProvider('notACancelledTrip')]
    public function test_only_a_cancelled_trip_of_a_booking_can_be_chosen(string $what): void
    {
        $id = match ($what) {
            'open' => $this->trip($this->booking($this->customer(), [45.0], 0.0))->id,
            'quotation' => LimoLeg::query()->create([
                'legable_type' => LimoQuotation::class,
                'legable_id' => 1,
                'sequence' => 0,
                'status' => LimoLeg::STATUS_CANCELLED,
                'service_type' => LimoLeg::TYPE_TRANSFER,
                'rate' => 10, 'line_total' => 10, 'net_amount' => 10,
            ])->id,
            default => 999999,
        };

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $id)
            ->assertSet('giftTrip', '')
            ->assertDontSeeHtml('data-give-trip-facts');
    }

    public function test_nobody_but_the_owner_chooses_a_trip(): void
    {
        $trip = $this->unpaidCancelledTrip();

        $this->grantEveryone('limousine.booking');
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        Livewire::test(Coupons::class)->set('giftTrip', (string) $trip->id)->assertForbidden();
    }

    /* ── A coupon given about a trip ─────────────────────────────────────── */

    public function test_a_coupon_given_about_a_trip_carries_its_number_and_leaves_its_money_alone(): void
    {
        $guest = $this->customer();
        $trip = $this->unpaidCancelledTrip($guest);
        $booking = LimoBooking::query()->findOrFail($trip->legable_id);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->set('giftAmount', '20')
            ->set('giftReason', 'Apology for the late car')
            ->call('giveCoupon')
            ->assertHasNoErrors()
            ->assertSet('giving', false);

        $coupon = LimoCoupon::query()->sole();
        $this->assertTrue($coupon->isGift());
        $this->assertSame((string) $trip->reference, $coupon->leg_reference);
        $this->assertSame($guest->id, $coupon->customer_id);
        $this->assertSame(20.0, $coupon->amount);
        // A label only: the two links a cancellation's own coupon carries stay empty.
        $this->assertNull($coupon->limo_leg_id);
        $this->assertNull($coupon->limo_booking_id);

        $after = LimoBooking::query()->findOrFail($booking->id);
        $this->assertSame(LimoLeg::REFUND_NONE, $trip->fresh()?->refund_outcome);
        $this->assertSame((float) $booking->fare, (float) $after->fare);
        $this->assertSame((float) $booking->advance, (float) $after->advance);

        $logged = ActivityLog::query()->where('action', 'created')->latest('id')->first();
        $this->assertNotNull($logged);
        $this->assertStringContainsString('About cancelled trip ' . $trip->reference, (string) $logged->description);
    }

    public function test_the_coupon_goes_to_the_trips_customer_whatever_the_request_says(): void
    {
        $guest = $this->customer('Demo Guest');
        $other = $this->customer('Demo Other');
        $trip = $this->unpaidCancelledTrip($guest);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            // The box locks the field; a request can still say anything.
            ->set('giftCustomer', (string) $other->id)
            ->set('giftAmount', '20')
            ->set('giftReason', 'Apology for the late car')
            ->call('giveCoupon')
            ->assertHasNoErrors();

        $this->assertSame($guest->id, LimoCoupon::query()->sole()->customer_id);
    }

    public function test_the_trips_customer_gets_it_even_when_their_record_was_switched_off(): void
    {
        $guest = $this->customer();
        $trip = $this->unpaidCancelledTrip($guest);
        $guest->update(['active' => false]);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->set('giftAmount', '20')
            ->set('giftReason', 'Apology for the late car')
            ->call('giveCoupon')
            ->assertHasNoErrors();

        $this->assertSame($guest->id, LimoCoupon::query()->sole()->customer_id);
    }

    public function test_a_trip_put_back_before_the_coupon_is_given_stops_it(): void
    {
        $trip = $this->unpaidCancelledTrip();

        $box = Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->set('giftAmount', '20')
            ->set('giftReason', 'Apology for the late car');

        $this->assertNull($this->cancellation()->restore($trip));

        $box->call('giveCoupon')->assertHasErrors('giftTrip')->assertSet('giving', true);
        $this->assertSame(0, LimoCoupon::query()->count());
    }

    public function test_money_that_was_kept_is_offered_as_the_amount(): void
    {
        // Rule off and cancelled the day before: the payment is kept, no coupon.
        $this->cancellation()->setCouponRule(false);
        $trip = $this->cancel($this->trip($this->booking($this->customer(), [45.0], 45.0, daysAhead: 1)));
        $this->assertSame(LimoLeg::REFUND_FORFEITED, $trip->refund_outcome);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->assertSet('giftAmount', '45')
            ->assertSee('was kept: it was cancelled late')
            // This customer DID pay: the note must not say that nobody did.
            ->assertSee('paid for this trip stays kept as it is')
            ->assertDontSee('Nobody paid for this credit')
            ->assertDontSeeHtml('data-give-mode');
    }

    public function test_an_amount_offered_for_one_trip_does_not_stay_for_the_next(): void
    {
        // Rule off and cancelled the day before: each payment is kept.
        $this->cancellation()->setCouponRule(false);
        $kept45 = $this->cancel($this->trip($this->booking($this->customer('Demo Guest One'), [45.0], 45.0, daysAhead: 1)));
        $kept30 = $this->cancel($this->trip($this->booking($this->customer('Demo Guest Two'), [30.0], 30.0, daysAhead: 1)));
        $unpaid = $this->unpaidCancelledTrip($this->customer('Demo Guest Three'));

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $kept45->id)
            ->assertSet('giftAmount', '45')
            // Another trip: its own amount, not the first trip's.
            ->set('giftTrip', (string) $kept30->id)
            ->assertSet('giftAmount', '30')
            // A trip nobody paid for has nothing to offer, and nothing is left behind.
            ->set('giftTrip', (string) $unpaid->id)
            ->assertSet('giftAmount', '')
            // An amount he typed himself is his: a change of trip leaves it.
            ->set('giftAmount', '12')
            ->set('giftTrip', (string) $kept45->id)
            ->assertSet('giftAmount', '12')
            // No trip at all: an offered amount goes with its trip.
            ->set('giftAmount', '')
            ->set('giftTrip', (string) $kept30->id)
            ->assertSet('giftAmount', '30')
            ->set('giftTrip', '')
            ->assertSet('giftAmount', '');
    }

    public function test_a_cancelled_trip_whose_booking_is_gone_is_not_offered(): void
    {
        $kept = $this->unpaidCancelledTrip($this->customer('Demo Guest One'));
        $orphan = $this->unpaidCancelledTrip($this->customer('Demo Guest Two'));
        // Its booking's record is gone and the trip was left behind.
        DB::table((new LimoLeg())->getTable())->where('id', $orphan->id)->update(['legable_id' => 999999]);

        Livewire::test(Coupons::class)
            ->call('openGive')
            // A line that could not be chosen would be a dead end.
            ->assertViewHas('giftTrips', static fn (array $options): bool => array_column($options, 'value') == [$kept->id])
            // Asked for by its id all the same: it is no trip.
            ->set('giftTrip', (string) $orphan->id)
            ->assertSet('giftTrip', '');
    }

    /** The same trip once its booking has nobody on it: the customer's record was removed since. */
    private function withNobodyOnItsBooking(LimoLeg $trip): LimoLeg
    {
        DB::table((new LimoBooking())->getTable())->where('id', $trip->legable_id)->update(['customer_id' => null]);

        return LimoLeg::query()->with('legable')->findOrFail($trip->id);
    }

    public function test_a_trip_with_nobody_on_its_booking_leaves_the_customer_for_him_to_choose(): void
    {
        $first = $this->customer('Demo Guest One');
        $second = $this->customer('Demo Guest Two');
        $ofFirst = $this->unpaidCancelledTrip($first);
        $nobodys = $this->withNobodyOnItsBooking($this->unpaidCancelledTrip($this->customer('Demo Guest Three')));

        $box = Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $ofFirst->id)
            ->assertSet('giftCustomer', (string) $first->id)
            // Straight on to the other trip. The first trip's customer must
            // not stay in the box: this trip's coupon would go to them.
            ->set('giftTrip', (string) $nobodys->id)
            ->assertSet('giftCustomer', '')
            ->assertSeeHtml('data-give-trip-facts')
            // Nobody to take from the trip, so the field is his to fill.
            ->assertDontSeeHtml('data-give-customer-locked')
            ->assertSeeHtml('data-give-new-customer')
            ->set('giftAmount', '20')
            ->set('giftReason', 'Apology for the late car')
            ->call('giveCoupon')
            ->assertHasErrors('giftCustomer');
        $this->assertSame(0, LimoCoupon::query()->count());

        $box->set('giftCustomer', (string) $second->id)
            ->call('giveCoupon')
            ->assertHasNoErrors();

        $coupon = LimoCoupon::query()->sole();
        $this->assertSame($second->id, $coupon->customer_id);
        $this->assertSame((string) $nobodys->reference, (string) $coupon->leg_reference);
        // And its story still reads: the trip, with no customer of its own.
        $story = CouponStory::for($coupon);
        $this->assertSame(CouponStory::KIND_GIFT_TRIP, $story['kind']);
        $this->assertSame('', $story['trip']['customer'] ?? null);
    }

    public function test_the_refund_of_a_trip_with_nobody_on_its_booking_goes_to_the_customer_he_chooses(): void
    {
        $guest = $this->customer('Demo Guest');
        $trip = $this->withNobodyOnItsBooking($this->refundedTrip($this->customer('Demo Guest Three')));

        $box = Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->assertSet('giftMode', Coupons::MODE_INSTEAD)
            ->assertSet('giftCustomer', '')
            ->assertDontSeeHtml('data-give-customer-locked')
            // No name to put on the coupon: it is not made without one.
            ->call('giveCoupon')
            ->assertHasErrors('giftCustomer')
            ->assertSet('giving', true);
        $this->assertSame(0, LimoCoupon::query()->count());
        $this->assertSame(LimoLeg::REFUND_REFUNDED, LimoLeg::query()->findOrFail($trip->id)->refund_outcome);

        $box->set('giftCustomer', (string) $guest->id)
            ->call('giveCoupon')
            ->assertHasNoErrors()
            ->assertSet('giving', false);

        $coupon = LimoCoupon::query()->sole();
        // The one he chose, on the refund's own coupon.
        $this->assertSame($guest->id, $coupon->customer_id);
        $this->assertSame($trip->id, $coupon->limo_leg_id);
        $this->assertEqualsWithDelta(45.0, (float) $coupon->amount, 0.0005);
        $this->assertSame(LimoLeg::REFUND_COUPON, LimoLeg::query()->findOrFail($trip->id)->refund_outcome);
    }

    public function test_a_trip_that_has_its_customer_keeps_them_on_the_refunds_coupon(): void
    {
        $guest = $this->customer('Demo Guest');
        $other = $this->customer('Demo Other');
        $trip = $this->refundedTrip($guest);

        // Whoever the caller names, the booking's own customer holds it.
        $coupon = $this->cancellation()->refundToCoupon($trip, $other->id);

        $this->assertInstanceOf(LimoCoupon::class, $coupon);
        $this->assertSame($guest->id, $coupon->customer_id);
    }

    public function test_a_trip_that_already_has_a_coupon_says_so_before_another_is_given(): void
    {
        // Cancelled the day before with the rule on: the coupon makes itself.
        $trip = $this->cancel($this->trip($this->booking($this->customer(), [45.0], 45.0, daysAhead: 1)));
        $made = LimoCoupon::query()->sole();
        $this->assertSame($trip->id, $made->limo_leg_id);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->assertSeeHtml('data-give-trip-has-coupon')
            ->assertSee($made->code)
            // His decision all the same: warned, not stopped.
            ->set('giftAmount', '10')
            ->set('giftReason', 'On top, as an apology')
            ->call('giveCoupon')
            ->assertHasNoErrors();

        $this->assertSame(2, LimoCoupon::query()->count());
    }

    /* ── A refund on record ──────────────────────────────────────────────── */

    public function test_a_refund_on_record_becomes_the_coupon_when_given_instead(): void
    {
        $guest = $this->customer();
        $trip = $this->refundedTrip($guest);
        $booking = LimoBooking::query()->findOrFail($trip->legable_id);
        $this->assertSame(0.0, (float) $booking->advance);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            // The choice that hands the value over once is the one offered first.
            ->assertSet('giftMode', Coupons::MODE_INSTEAD)
            ->assertSeeHtml('data-give-mode')
            ->assertSeeHtml('data-give-instead')
            ->assertSeeHtml('data-give-instead-warning')
            // Nothing to type: the amount and the last day are not his to set here.
            ->assertDontSeeHtml('data-give-amount')
            ->assertDontSeeHtml('data-give-gift-note')
            ->set('giftAmount', '999')
            ->call('giveCoupon')
            ->assertHasNoErrors()
            ->assertSet('giving', false)
            // He is on the Coupons page already: the message says where on it.
            ->assertSee('To send it to the customer, press the three dots on their line.');

        $coupon = LimoCoupon::query()->sole();
        $this->assertFalse($coupon->isGift());
        $this->assertSame($trip->id, $coupon->limo_leg_id);
        $this->assertSame($guest->id, $coupon->customer_id);
        $this->assertSame(45.0, $coupon->amount);
        $this->assertSame($booking->created_at?->copy()->addMonths(LimoCoupon::VALID_MONTHS)->toDateString(), $coupon->expires_at?->toDateString());

        $this->assertSame(LimoLeg::REFUND_COUPON, $trip->fresh()?->refund_outcome);
        // The money the refund had taken off the booking is back on it.
        $this->assertSame(45.0, (float) $booking->fresh()?->advance);
    }

    public function test_given_as_extra_the_refund_stays_on_record(): void
    {
        $trip = $this->refundedTrip();

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->set('giftMode', Coupons::MODE_GIFT)
            ->assertSeeHtml('data-give-amount')
            ->assertDontSeeHtml('data-give-instead')
            ->set('giftAmount', '10')
            ->set('giftReason', 'Apology for the flight mix-up')
            ->call('giveCoupon')
            ->assertHasNoErrors();

        $coupon = LimoCoupon::query()->sole();
        $this->assertTrue($coupon->isGift());
        $this->assertSame(10.0, $coupon->amount);
        $this->assertSame((string) $trip->reference, $coupon->leg_reference);

        $after = LimoLeg::query()->with('legable')->findOrFail($trip->id);
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $after->refund_outcome);
        $this->assertSame(45.0, (float) $after->refund_amount);
        $this->assertSame(0.0, (float) LimoBooking::query()->findOrFail($trip->legable_id)->advance);
        // And the refund can still be turned into a coupon later: the gift is not in its way.
        $this->assertNull($this->cancellation()->refundCouponRefusal($after));
    }

    public function test_instead_of_the_refund_is_not_offered_while_the_coupon_rule_is_off(): void
    {
        $trip = $this->refundedTrip();
        $this->cancellation()->setCouponRule(false);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->assertSet('giftMode', Coupons::MODE_GIFT)
            ->assertSeeHtml('data-give-instead-refusal')
            ->assertDontSeeHtml('data-give-instead-warning')
            // A request that asks for it anyway is told why not, and gives nothing.
            ->set('giftMode', Coupons::MODE_INSTEAD)
            ->call('giveCoupon')
            ->assertHasErrors('giftTrip')
            ->assertSet('giving', true);

        $this->assertSame(0, LimoCoupon::query()->count());
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $trip->fresh()?->refund_outcome);
    }

    public function test_asking_for_it_instead_a_second_time_gives_no_second_coupon(): void
    {
        $trip = $this->refundedTrip();

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->call('giveCoupon')
            ->assertHasNoErrors();

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            // No refund on record any more, so the question is not asked…
            ->assertSet('giftMode', Coupons::MODE_GIFT)
            ->assertDontSeeHtml('data-give-mode')
            // …and a request that asks anyway is refused.
            ->set('giftMode', Coupons::MODE_INSTEAD)
            ->call('giveCoupon')
            ->assertHasErrors('giftTrip');

        $this->assertSame(1, LimoCoupon::query()->count());
    }

    /* ── A given coupon never moves the trip's money ─────────────────────── */

    public function test_putting_the_trip_back_leaves_a_given_coupon_standing(): void
    {
        $trip = $this->unpaidCancelledTrip();
        $coupon = $this->giveAbout($trip);
        // Part of it already spent: a cancellation's own coupon would stop the trip going back.
        LimoCouponRedemption::query()->create(['limo_coupon_id' => $coupon->id, 'amount' => 5, 'booking_reference' => 'BK/00900']);

        $this->assertNull($this->cancellation()->restore($trip));

        $this->assertSame(LimoLeg::STATUS_QUEUE, $trip->fresh()?->status);
        $kept = LimoCoupon::query()->sole();
        $this->assertSame($coupon->code, $kept->code);
        $this->assertSame(15.0, $kept->remaining());
    }

    public function test_a_given_coupon_is_not_counted_as_money_the_booking_gave_back(): void
    {
        // Two trips, both paid. The first is cancelled early: its 45 goes back.
        $booking = $this->booking($this->customer(), [45.0, 30.0], 75.0);
        $first = $this->cancel($this->trip($booking, 0));
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $first->refund_outcome);

        $this->giveAbout($first, 20.0);

        // The second, cancelled as a coupon, is still worth its whole price:
        // the gift came out of nobody's payment.
        $result = $this->cancellation()->cancel($this->trip($booking, 1), 'Flight cancelled', true);
        $this->assertSame(TripCancellation::OUTCOME_COUPON, $result['outcome']);
        $this->assertSame(30.0, $result['amount']);
    }

    /* ── Where a coupon came from ────────────────────────────────────────── */

    public function test_the_story_of_a_coupon_made_by_a_cancellation(): void
    {
        $trip = $this->cancel($this->trip($this->booking($this->customer(), [45.0], 45.0)), 'Flight cancelled', true);
        $coupon = LimoCoupon::query()->sole();

        $story = CouponStory::for($coupon);

        $this->assertSame(CouponStory::KIND_TRIP, $story['kind']);
        $this->assertSame((string) $trip->reference, $story['trip_reference']);
        $this->assertSame('Demo Owner', $story['by']);
        $this->assertNotNull($story['trip']);
        $this->assertSame($trip->legable_id, $story['trip']['booking_id']);
        $this->assertSame('Demo Hotel', $story['trip']['from']);
        $this->assertSame('Bahrain Airport', $story['trip']['to']);
        $this->assertSame(45.0, $story['trip']['price']);
        $this->assertSame('Flight cancelled', $story['trip']['reason']);
        $this->assertSame(LimoLeg::REFUND_COUPON, $story['trip']['outcome']);
        $this->assertSame(45.0, $story['trip']['amount']);

        $this->assertSame('Made when trip ' . $trip->reference . ' was cancelled.', CouponStory::headline($story));
        $this->assertStringContainsString('was kept as a coupon', CouponStory::moneyLine($story['trip']));
        $this->assertSame('Demo Hotel → Bahrain Airport', CouponStory::route($story['trip']));
        $this->assertSame(
            'Made when trip ' . $trip->reference . ' was cancelled. Reason: Flight cancelled',
            CouponStory::summary($story),
        );
    }

    public function test_the_story_of_a_coupon_given_about_a_trip(): void
    {
        $trip = $this->refundedTrip();
        $story = CouponStory::for($this->giveAbout($trip, 20.0, 'Apology for the flight mix-up'));

        $this->assertSame(CouponStory::KIND_GIFT_TRIP, $story['kind']);
        $this->assertSame('Apology for the flight mix-up', $story['reason']);
        // Found by the trip's number: a given coupon carries nothing else of it.
        $this->assertNotNull($story['trip']);
        $this->assertSame($trip->id, $story['trip']['leg_id']);
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $story['trip']['outcome']);
        $this->assertSame('Given by the owner, about cancelled trip ' . $trip->reference . '.', CouponStory::headline($story));
        $this->assertStringContainsString('A refund of', CouponStory::moneyLine($story['trip']));
    }

    public function test_the_story_of_a_coupon_given_with_no_trip(): void
    {
        $coupon = app(CouponGiver::class)->give($this->customer(), 20.0, now()->addYear(), 'A loyal customer', $this->owner->id);

        $story = CouponStory::for($coupon);

        $this->assertSame(CouponStory::KIND_GIFT, $story['kind']);
        $this->assertNull($story['trip']);
        $this->assertSame('', $story['trip_reference']);
        $this->assertSame('Given by the owner. No trip behind it. Reason: A loyal customer', CouponStory::summary($story));
    }

    public function test_the_story_says_when_the_trip_was_put_back_or_is_gone(): void
    {
        $trip = $this->unpaidCancelledTrip();
        $coupon = $this->giveAbout($trip);

        $this->assertNull($this->cancellation()->restore($trip));
        $back = CouponStory::for($coupon);
        $this->assertNotNull($back['trip']);
        $this->assertFalse($back['trip']['cancelled']);
        $this->assertStringContainsString('put back afterwards', CouponStory::moneyLine($back['trip']));

        LimoLeg::query()->whereKey($trip->id)->delete();
        $gone = CouponStory::for($coupon);
        $this->assertNull($gone['trip']);
        // The number it was given for is still said.
        $this->assertSame((string) $trip->reference, $gone['trip_reference']);
    }

    public function test_the_story_keeps_the_places_back_from_staff_the_trip_rule_names(): void
    {
        $trip = $this->unpaidCancelledTrip();
        $coupon = $this->giveAbout($trip);
        // Back in the queue with no car and no driver: the state the rule covers.
        $this->assertNull($this->cancellation()->restore($trip));

        $locked = User::factory()->create(['is_admin' => false, 'trip_details_locked' => true]);

        $forThem = CouponStory::for($coupon, $locked);
        $this->assertNotNull($forThem['trip']);
        $this->assertStringNotContainsString('Demo Hotel', $forThem['trip']['from']);
        $this->assertStringNotContainsString('Bahrain Airport', $forThem['trip']['to']);
        $this->assertStringContainsString('🔒', $forThem['trip']['from']);

        $forOwner = CouponStory::for($coupon, $this->owner);
        $this->assertNotNull($forOwner['trip']);
        $this->assertSame('Demo Hotel', $forOwner['trip']['from']);
    }

    public function test_the_stories_of_a_page_are_read_in_the_same_number_of_questions(): void
    {
        $one = $this->giveAbout($this->unpaidCancelledTrip($this->customer('Demo Guest One')));
        $count = function (array $coupons): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            CouponStory::forMany($coupons);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $forOne = $count([$one]);

        $more = [$one];
        foreach (['Demo Guest Two', 'Demo Guest Three', 'Demo Guest Four'] as $name) {
            $more[] = $this->giveAbout($this->unpaidCancelledTrip($this->customer($name)));
        }
        $this->cancel($this->trip($this->booking($this->customer('Demo Guest Five'), [45.0], 45.0)), 'Flight cancelled', true);
        $more[] = LimoCoupon::query()->whereNotNull('limo_leg_id')->sole();

        $this->assertSame($forOne, $count($more));
    }

    /* ── On the page ─────────────────────────────────────────────────────── */

    public function test_the_use_box_tells_where_the_coupon_came_from(): void
    {
        $trip = $this->unpaidCancelledTrip();
        $coupon = $this->giveAbout($trip, 20.0, 'Apology for the late car');

        Livewire::test(Coupons::class)
            ->assertDontSeeHtml('data-coupon-story')
            ->call('openUse', $coupon->id)
            ->assertSeeHtml('data-coupon-use-box')
            ->assertSeeHtml('data-coupon-story')
            ->assertSee('Given by the owner, about cancelled trip ' . $trip->reference . '.')
            ->assertSee('Apology for the late car')
            ->assertSee('Our car arrived late')
            ->assertSee('Recorded by Demo Owner');
    }

    public function test_anyone_who_may_open_the_page_reads_a_coupons_details(): void
    {
        $trip = $this->unpaidCancelledTrip();
        $coupon = $this->giveAbout($trip, 20.0, 'Apology for the late car');
        LimoCouponRedemption::query()->create(['limo_coupon_id' => $coupon->id, 'amount' => 5, 'booking_reference' => 'BK/00900']);

        $this->grantEveryone('limousine.booking');
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $line = 'c' . $coupon->customer_id;

        Livewire::test(Coupons::class)
            // The list is one line per customer: a coupon's details are
            // reached through "Customer's coupons".
            ->assertSeeHtml('data-holder-open')
            ->assertDontSeeHtml('data-coupon-details')
            ->call('openHolder', $line)
            ->assertSeeHtml('data-holder-box')
            ->assertSeeHtml('data-coupon-details')
            ->assertDontSeeHtml('data-coupon-details-box')
            ->call('openDetails', $coupon->id)
            // One box at a time.
            ->assertSet('holderKey', null)
            ->assertSeeHtml('data-coupon-details-box')
            ->assertSeeHtml('data-coupon-story')
            ->assertSee('Apology for the late car')
            ->assertSee('BK/00900')
            // And the way back to everything the customer holds.
            ->assertSeeHtml('data-coupon-details-back')
            // From the details straight to spending: the customer's balance, as one.
            ->call('openUseBalance', $line)
            ->assertSet('detailsId', null)
            ->assertSeeHtml('data-coupon-balance-use-box');

        Livewire::test(Coupons::class)
            ->call('openDetails', 999999)
            ->assertSet('detailsId', null)
            ->assertDontSeeHtml('data-coupon-details-box');
    }

    public function test_a_coupon_never_used_says_so_in_its_details(): void
    {
        $coupon = $this->giveAbout($this->unpaidCancelledTrip());

        Livewire::test(Coupons::class)
            ->call('openDetails', $coupon->id)
            ->assertSee('Not used yet.')
            ->assertSeeHtml('data-coupon-details-use');
    }

    public function test_the_list_names_the_trip_a_given_coupon_is_about_and_finds_it_by_that_number(): void
    {
        $trip = $this->unpaidCancelledTrip($this->customer('Demo Guest One'));
        $about = $this->giveAbout($trip);
        $plain = app(CouponGiver::class)->give($this->customer('Demo Guest Two'), 20.0, now()->addYear(), 'A loyal customer', $this->owner->id);

        Livewire::test(Coupons::class)
            ->assertSeeHtml('data-coupon-about')
            ->assertSee('About trip ' . $trip->reference)
            ->assertSeeHtml('/app/limousine/booking/' . $trip->legable_id)
            ->set('search', (string) $trip->reference)
            ->assertSee($about->code)
            ->assertDontSee($plain->code);
    }

    public function test_the_customers_paper_of_a_given_coupon_stays_plain(): void
    {
        $trip = $this->unpaidCancelledTrip();
        $coupon = $this->giveAbout($trip, 20.0, 'Apology for the late car');

        $data = app(CouponVoucherPdf::class)->viewData($coupon);
        $this->assertSame('', $data['fromTrip']);

        $html = view('limousine::coupon-voucher-pdf', $data)->render();
        $this->assertStringNotContainsString('For cancelled trip', $html);
        $this->assertStringNotContainsString('Apology for the late car', $html);
    }
}
