<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Money\Currencies;
use App\Erp\Settings\Setting;
use App\Erp\Views\ValueFormat;
use App\Mail\CustomerDocumentMail;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Models\LimoTripRun;
use Modules\Limousine\Services\TripCancellation;
use Modules\Limousine\Support\CouponBalance;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Cancel booking" says what each trip gets back before anyone presses, and
 * asks the one thing the office can choose: money due back as a refund, or
 * as a coupon instead (2026-12-24).
 *
 * It used to ask Yes or No and nothing else. A booking that lost four days
 * was left with four refunds on record, and each had to be turned into a
 * coupon afterwards. The owner can also give the coupons no last day, here
 * and in the list's box for one trip.
 */
final class LimoCancelCouponChoiceTest extends TestCase
{
    use DatabaseMigrations;

    /** One trip inside 48 hours and two about a week away, 40 each. */
    private const TRIPS = [[24, 40.0], [144, 40.0], [168, 40.0]];

    private const COUPON = TripCancellation::OUTCOME_COUPON;

    private const REFUND = TripCancellation::OUTCOME_REFUNDED;

    protected function setUp(): void
    {
        parent::setUp();
        // Mid-month: trips a week ahead stay inside the month the list shows.
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    /**
     * A booking whose trips start so many hours from now, with `$advance`
     * paid on it (the whole bill unless said).
     *
     * @param  list<array{0: int, 1: float}>  $trips  hours until the trip starts, its price
     */
    private function booking(array $trips = self::TRIPS, ?float $advance = null, ?string $email = null): LimoBooking
    {
        $customer = LimoCustomer::query()->create([
            'name' => 'Demo Guest ' . fake()->unique()->numberBetween(100, 999),
            'email' => $email,
        ]);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id,
            'pickup_at' => now()->addHours($trips[0][0]),
            'status' => LimoBooking::STATUS_CONFIRMED,
            'advance' => $advance ?? array_sum(array_column($trips, 1)),
            'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ]);

        foreach ($trips as $i => [$hours, $price]) {
            LimoLeg::query()->create([
                'legable_type' => LimoBooking::class,
                'legable_id' => $booking->id,
                'sequence' => $i,
                'status' => LimoLeg::STATUS_CONFIRMED,
                'service_type' => LimoLeg::TYPE_TRANSFER,
                'start_at' => now()->addHours($hours),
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

    /** Paid in full by a receipt written against its invoice: nothing on the advance. */
    private function paidByReceipt(): LimoBooking
    {
        $booking = $this->booking(advance: 0.0);
        LimoReceipt::query()->create([
            'customer_id' => $booking->customer_id,
            'booking_id' => $booking->id,
            'invoice_id' => $booking->invoices()->sole()->id,
            'date' => now(), 'amount' => 120, 'method' => 'cash',
        ]);

        $booking->refresh();
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
        $this->assertSame(0.0, (float) $booking->advance);

        return $booking;
    }

    /** Booked fourteen months ago: a coupon with a last day would be out of date at once. */
    private function oldBooking(): LimoBooking
    {
        $booking = $this->booking();
        $booking->forceFill(['created_at' => now()->subMonths(14)])->save();

        return $booking->refresh();
    }

    private function signInAsAccountant(): void
    {
        $this->grantEveryone('limousine.booking');
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_accountant' => true]));
    }

    private function trip(LimoBooking $booking, int $position): LimoLeg
    {
        return $booking->legs()->where('sequence', $position)->firstOrFail();
    }

    /**
     * @return array{state: 'paid'|'part'|'none', received: float, coupons: bool, trips: list<array{leg: LimoLeg, within_window: bool, outcome: string, amount: ?float}>, refund: float, refund_trips: int, coupon: float, coupon_trips: int}
     */
    private function forecast(LimoBooking $booking): array
    {
        return app(TripCancellation::class)->bookingForecast($booking);
    }

    /**
     * What the forecast says about each trip, in the booking's order.
     *
     * @param  array{trips: list<array{outcome: string, amount: ?float}>}  $forecast
     * @return list<array{0: string, 1: ?float}>
     */
    private function said(array $forecast): array
    {
        return array_map(static fn (array $trip): array => [$trip['outcome'], $trip['amount']], $forecast['trips']);
    }

    /**
     * What each trip of the booking got, in its order: the outcome, and the
     * amount that went back (the coupon's, or the refund's).
     *
     * @return list<array{0: ?string, 1: float}>
     */
    private function got(LimoBooking $booking): array
    {
        return $booking->legs()->orderBy('sequence')->get()->map(static fn (LimoLeg $leg): array => [
            $leg->refund_outcome,
            $leg->refund_outcome === LimoLeg::REFUND_COUPON
                ? round((float) LimoCoupon::query()->where('limo_leg_id', $leg->id)->value('amount'), 3)
                : round((float) $leg->refund_amount, 3),
        ])->all();
    }

    /**
     * Everything a forecast must leave as it found it.
     *
     * @return array<string, mixed>
     */
    private function onRecord(LimoBooking $booking): array
    {
        $booking = LimoBooking::query()->findOrFail($booking->id);

        return [
            'booking' => [$booking->status, $booking->payment_status, (float) $booking->fare, (float) $booking->advance],
            'trips' => $booking->legs()->orderBy('sequence')->get()
                ->map(static fn (LimoLeg $leg): array => [$leg->status, $leg->refund_outcome, (float) $leg->refund_amount, $leg->charged_amount])
                ->all(),
            'invoices' => $booking->invoices()->orderBy('id')->get(['total', 'amount_paid', 'status'])->toArray(),
            'coupons' => LimoCoupon::query()->count(),
        ];
    }

    /** The date as the boxes print it: its hyphens do not break across lines. */
    private function day(string $date): string
    {
        return str_replace('-', "\u{2011}", $date);
    }

    private function money(float $amount): string
    {
        return ValueFormat::money($amount);
    }

    public function test_a_paid_bookings_forecast_says_what_each_trip_gets_and_writes_nothing(): void
    {
        $booking = $this->booking();
        $before = $this->onRecord($booking);

        $forecast = $this->forecast($booking);

        $this->assertSame('paid', $forecast['state']);
        $this->assertSame([[self::COUPON, 40.0], [self::REFUND, 40.0], [self::REFUND, 40.0]], $this->said($forecast));
        $this->assertSame(
            ['refund' => 80.0, 'refund_trips' => 2, 'coupon' => 40.0, 'coupon_trips' => 1],
            array_intersect_key($forecast, array_flip(['refund', 'refund_trips', 'coupon', 'coupon_trips'])),
        );
        // Asking changes nothing.
        $this->assertSame($before, $this->onRecord($booking));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paidBookings(): array
    {
        return [
            'paid on the booking' => ['advance'],
            'paid by a receipt on its invoice' => ['receipt'],
            'credit already handed out, so the money runs short' => ['short'],
            'the coupon rule switched off' => ['rule off'],
        ];
    }

    #[DataProvider('paidBookings')]
    public function test_cancelling_a_paid_booking_gives_each_trip_what_the_forecast_said(string $case): void
    {
        $booking = $case === 'receipt' ? $this->paidByReceipt() : $this->booking();
        if ($case === 'short') {
            // Credit given earlier out of this booking's money: 30 of its 120 is spoken for.
            LimoCoupon::query()->create([
                'code' => LimoCoupon::nextCode(),
                'limo_booking_id' => $booking->id,
                'customer_id' => $booking->customer_id,
                'amount' => 30,
                'expires_at' => now()->addYear(),
            ]);
        }
        if ($case === 'rule off') {
            app(TripCancellation::class)->setCouponRule(false);
        }

        $forecast = $this->forecast($booking);
        $this->assertSame('paid', $forecast['state']);
        // Money that is kept goes back to nobody: the trip records no amount.
        $said = array_map(
            static fn (array $trip): array => [$trip[0], $trip[0] === TripCancellation::OUTCOME_FORFEITED ? 0.0 : $trip[1]],
            $this->said($forecast),
        );

        Livewire::test(BookingForm::class, ['id' => $booking->id])->call('cancelBooking');

        $this->assertSame($said, $this->got($booking));
        if ($case === 'short') {
            $this->assertSame([[self::COUPON, 40.0], [self::REFUND, 40.0], [self::REFUND, 10.0]], $said);
        }
        if ($case === 'rule off') {
            $this->assertSame(TripCancellation::OUTCOME_FORFEITED, $said[0][0]);
        }
    }

    public function test_a_booking_paid_in_part_or_marked_paid_by_hand_is_promised_no_amounts(): void
    {
        $forecast = $this->forecast($this->booking(advance: 60.0));

        $this->assertSame(['part', 60.0], [$forecast['state'], $forecast['received']]);
        // What the rule gives each trip IF money was paid towards it; how much is not said.
        $this->assertSame([[self::COUPON, null], [self::REFUND, null], [self::REFUND, null]], $this->said($forecast));
        $this->assertSame([0.0, 2, 0.0, 1], [$forecast['refund'], $forecast['refund_trips'], $forecast['coupon'], $forecast['coupon_trips']]);

        // "Mark paid" with no money written down: the flag falls at the first
        // refund, and the trips after it are worked out as part paid.
        $marked = $this->booking(advance: 0.0);
        $marked->forceFill(['payment_status' => LimoBooking::PAYMENT_PAID])->save();
        $forecast = $this->forecast($marked->refresh());

        $this->assertSame(['part', 0.0], [$forecast['state'], $forecast['received']]);
        $this->assertSame([null, null, null], array_column($forecast['trips'], 'amount'));
    }

    public function test_a_booking_with_nothing_paid_has_nothing_to_give_back(): void
    {
        $forecast = $this->forecast($this->booking(advance: 0.0));

        $this->assertSame('none', $forecast['state']);
        $none = TripCancellation::OUTCOME_NONE;
        $this->assertSame([[$none, 0.0], [$none, 0.0], [$none, 0.0]], $this->said($forecast));
        $this->assertSame(0, $forecast['refund_trips'] + $forecast['coupon_trips']);
    }

    public function test_the_box_says_what_each_trip_gets_before_anyone_presses(): void
    {
        $booking = $this->booking();

        $page = Livewire::test(BookingForm::class, ['id' => $booking->id])->call('openCancelBox');

        $page->assertSee('These 3 trips will be cancelled:')
            ->assertSee('Inside 48 hours: no refund, a coupon instead.')
            ->assertSee('More than 48 hours away: the money is due back.')
            ->assertSee('Refund due')
            ->assertSee($this->money(80.0))
            ->assertSee('Coupon for the customer: ' . $this->money(40.0) . ', valid until ' . $this->day('10-Dec-2027') . '.')
            ->assertSee('The customer\'s coupon balance becomes ' . $this->money(40.0) . '.')
            // Both choices are the owner's to make.
            ->assertSeeHtml('data-cancel-as-coupon')
            ->assertSeeHtml('data-cancel-no-limit');
        foreach ($booking->legs()->pluck('reference') as $reference) {
            $page->assertSee((string) $reference);
        }
        // Looking cancels nothing.
        $this->assertSame(3, $booking->legs()->where('status', LimoLeg::STATUS_CONFIRMED)->count());
    }

    public function test_yes_with_no_tick_does_what_cancel_booking_always_did(): void
    {
        $booking = $this->booking();

        Livewire::test(BookingForm::class, ['id' => $booking->id])->call('openCancelBox')->call('cancelBooking');

        $this->assertSame([[self::COUPON, 40.0], [self::REFUND, 40.0], [self::REFUND, 40.0]], $this->got($booking));
        $booking->refresh();
        $this->assertSame(LimoBooking::STATUS_CANCELLED, $booking->status);
        // The two refunds left the booking; the coupon's money stays on it.
        $this->assertSame(40.0, (float) $booking->advance);
        // A coupon the rule makes keeps its last day: a year from the booking.
        $this->assertSame('2027-12-10', LimoCoupon::query()->sole()->expires_at?->toDateString());
    }

    public function test_the_tick_gives_the_money_due_back_as_coupons_on_the_customers_one_balance(): void
    {
        $booking = $this->booking();

        $page = Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->call('openCancelBox')
            ->set('cancelRefundsAsCoupon', true);
        // The box reads as coupons before the press.
        $page->assertSee('Coupon instead of the refund')
            ->assertSee('More than 48 hours away: a coupon instead of the refund.')
            ->assertDontSee('More than 48 hours away: the money is due back.')
            ->assertSee('Coupon for the customer: ' . $this->money(120.0) . ', valid until ' . $this->day('10-Dec-2027') . '.');

        $page->call('cancelBooking');

        $this->assertSame([[self::COUPON, 40.0], [self::COUPON, 40.0], [self::COUPON, 40.0]], $this->got($booking));
        // No money left the booking, and every coupon keeps its last day.
        $this->assertSame(120.0, (float) $booking->refresh()->advance);
        $this->assertSame(0, LimoCoupon::query()->whereNull('expires_at')->count());
        $this->assertSame(120.0, CouponBalance::ofCustomer((int) $booking->customer_id)?->balance());
        $this->assertStringContainsString(
            'The customer\'s coupon balance is now ' . $this->money(120.0) . '.',
            (string) session('toast'),
        );
    }

    public function test_the_owners_no_limit_tick_gives_the_coupons_of_the_cancellation_no_last_day(): void
    {
        $both = $this->booking();
        Livewire::test(BookingForm::class, ['id' => $both->id])
            ->call('openCancelBox')
            ->set('cancelRefundsAsCoupon', true)
            ->set('cancelNoLimit', true)
            ->assertSee('Coupon for the customer: ' . $this->money(120.0) . ', with no last day.')
            ->call('cancelBooking');

        $this->assertSame(3, LimoCoupon::query()->where('limo_booking_id', $both->id)->whereNull('expires_at')->count());

        // "No limit" alone: the refunds stay refunds, the late trip's coupon has no last day.
        $late = $this->booking();
        Livewire::test(BookingForm::class, ['id' => $late->id])
            ->call('openCancelBox')
            ->set('cancelNoLimit', true)
            ->call('cancelBooking');

        $this->assertSame([[self::COUPON, 40.0], [self::REFUND, 40.0], [self::REFUND, 40.0]], $this->got($late));
        $this->assertNull(LimoCoupon::query()->where('limo_booking_id', $late->id)->sole()->expires_at);
    }

    public function test_no_limit_is_the_owners_alone_in_both_cancel_boxes(): void
    {
        $booking = $this->booking();
        $this->signInAsAccountant();

        // The Accountant may choose the coupon, not its last day.
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->call('openCancelBox')
            ->assertSeeHtml('data-cancel-as-coupon')
            ->assertDontSeeHtml('data-cancel-no-limit')
            ->set('cancelNoLimit', true)
            ->assertForbidden();

        Livewire::test(Bookings::class)
            ->call('openCancel', $this->trip($booking, 1)->id)
            ->set('cancelAsCoupon', true)
            ->assertSeeHtml('data-cancel-coupon-until')
            ->assertDontSeeHtml('data-cancel-no-limit')
            ->set('cancelNoLimit', true)
            ->assertForbidden();

        $this->assertSame(0, LimoCoupon::query()->count());
        $this->assertSame(3, $booking->legs()->where('status', LimoLeg::STATUS_CONFIRMED)->count());
    }

    public function test_on_a_booking_more_than_a_year_old_the_owners_coupons_get_no_last_day(): void
    {
        $booking = $this->oldBooking();

        $page = Livewire::test(BookingForm::class, ['id' => $booking->id])->call('openCancelBox');
        // Decided for them and not theirs to clear: a dated coupon would be out of date at once.
        $page->assertSet('cancelNoLimit', true)
            ->assertSeeHtml('data-cancel-no-limit-fixed')
            ->assertSee('Coupon for the customer: ' . $this->money(40.0) . ', with no last day.')
            ->set('cancelNoLimit', false)
            ->assertSet('cancelNoLimit', true);

        $page->set('cancelRefundsAsCoupon', true)->call('cancelBooking');

        $this->assertSame(3, LimoCoupon::query()->whereNull('expires_at')->count());
    }

    public function test_staff_on_an_old_booking_are_warned_and_their_coupon_choice_is_not_taken(): void
    {
        $booking = $this->oldBooking();
        $this->signInAsAccountant();

        $page = Livewire::test(BookingForm::class, ['id' => $booking->id])->call('openCancelBox');
        $page->assertSeeHtml('data-cancel-booking-out-of-date')
            ->assertDontSeeHtml('data-cancel-as-coupon');

        // A request that ticks it anyway: the money stays due back.
        $page->set('cancelRefundsAsCoupon', true)->call('cancelBooking');

        $this->assertSame([[self::COUPON, 40.0], [self::REFUND, 40.0], [self::REFUND, 40.0]], $this->got($booking));
    }

    public function test_a_booking_paid_in_part_says_the_amounts_come_after_the_press(): void
    {
        $booking = $this->booking(advance: 60.0);

        $page = Livewire::test(BookingForm::class, ['id' => $booking->id])->call('openCancelBox');
        $page->assertSee('This booking is paid in part: ' . $this->money(60.0) . ' received.')
            ->assertSee('More than 48 hours away: what was paid towards it is due back.')
            ->assertSee('If money is due back, give it as a coupon instead of refunding it')
            ->assertDontSeeHtml('data-cancel-booking-money="refund"')
            ->assertDontSeeHtml('data-cancel-booking-money="coupon"');

        $page->set('cancelRefundsAsCoupon', true)->call('cancelBooking');

        // The 60 that was paid comes back once, all of it as coupons.
        $this->assertSame(60.0, round((float) LimoCoupon::query()->sum('amount'), 3));
        $this->assertSame(0, $booking->legs()->where('refund_outcome', LimoLeg::REFUND_REFUNDED)->count());
        $this->assertStringContainsString(
            'The customer\'s coupon balance is now ' . $this->money(60.0) . '.',
            (string) session('toast'),
        );
    }

    public function test_a_booking_marked_paid_with_no_payment_written_says_so(): void
    {
        $booking = $this->booking(advance: 0.0);
        $booking->forceFill(['payment_status' => LimoBooking::PAYMENT_PAID])->save();

        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->call('openCancelBox')
            ->assertSee('This booking is marked paid, but no payment is written on it.')
            ->assertDontSee('This booking is paid in part');
    }

    public function test_a_booking_with_nothing_paid_is_told_there_is_nothing_to_give_back(): void
    {
        $booking = $this->booking(advance: 0.0);

        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->call('openCancelBox')
            ->assertSee('Nothing has been paid on this booking, so there is nothing to give back.')
            ->assertDontSeeHtml('data-cancel-as-coupon')
            ->assertDontSeeHtml('data-cancel-no-limit')
            ->call('cancelBooking');

        $this->assertSame(LimoBooking::STATUS_CANCELLED, $booking->refresh()->status);
        $this->assertSame(0, LimoCoupon::query()->count());
    }

    public function test_a_trip_the_driver_has_started_keeps_the_box_shut_for_staff(): void
    {
        $booking = $this->booking();
        $started = $this->trip($booking, 0);
        $started->forceFill(['status' => LimoLeg::STATUS_ACTIVE])->save();
        LimoTripRun::query()->create(['leg_id' => $started->id, 'driver_id' => 1, 'started_at' => now()]);

        // The owner is asked as for any other booking.
        Livewire::test(BookingForm::class, ['id' => $booking->id])->call('openCancelBox')->assertSet('cancelAsking', true);

        $this->grantEveryone('limousine.booking');
        $this->actingAs(User::factory()->create(['name' => 'Staff']));

        // Said on the page before the box, not after a Yes that then refuses.
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->call('openCancelBox')
            ->assertSet('cancelAsking', false)
            ->assertDontSee('Cancel this booking?')
            ->assertSeeHtml('data-cancel-refused')
            ->assertSee('A driver has started a trip of this booking, so it cannot be cancelled here.')
            // A request that says Yes anyway cancels nothing, and says why.
            ->call('cancelBooking')
            ->assertSeeHtml('data-cancel-refused');
        $this->assertSame(0, $booking->legs()->where('status', LimoLeg::STATUS_CANCELLED)->count());
    }

    public function test_the_lists_box_for_one_trip_lets_the_owner_give_its_coupon_no_last_day(): void
    {
        $booking = $this->booking();

        $box = Livewire::test(Bookings::class)
            ->call('openCancel', $this->trip($booking, 1)->id)
            // Money is due back: no coupon yet, so nothing to give "No limit" to.
            ->assertDontSeeHtml('data-cancel-no-limit')
            ->set('cancelAsCoupon', true)
            ->assertSee('The customer gets a coupon for ' . $this->money(40.0) . ' instead, valid until ' . $this->day('10-Dec-2027') . '.')
            ->assertSeeHtml('data-cancel-no-limit')
            ->set('cancelNoLimit', true)
            ->assertSee('The customer gets a coupon for ' . $this->money(40.0) . ' instead, with no last day.');

        // One balance per customer: the message says what they hold now.
        $box->call('confirmCancel')
            ->assertSee('The customer\'s coupon balance is now ' . $this->money(40.0) . '.');

        $coupon = LimoCoupon::query()->sole();
        $this->assertNull($coupon->expires_at);
        $this->assertSame(40.0, (float) $coupon->amount);

        // A trip inside 48 hours gets its coupon by the rule: the tick is there at once.
        Livewire::test(Bookings::class)
            ->call('openCancel', $this->trip($booking, 0)->id)
            ->assertSeeHtml('data-cancel-no-limit')
            ->call('confirmCancel');

        $this->assertSame('2027-12-10', LimoCoupon::query()->orderByDesc('id')->firstOrFail()->expires_at?->toDateString());
    }

    public function test_an_old_bookings_trip_in_the_list_gives_the_owners_coupon_no_last_day_and_warns_staff(): void
    {
        $booking = $this->oldBooking();

        // The owner: decided for them, whatever a request says.
        Livewire::test(Bookings::class)
            ->call('openCancel', $this->trip($booking, 0)->id)
            ->assertSet('cancelNoLimit', true)
            ->assertSeeHtml('data-cancel-no-limit-fixed')
            ->set('cancelNoLimit', false)
            ->assertSet('cancelNoLimit', true)
            ->call('confirmCancel');
        $this->assertNull(LimoCoupon::query()->sole()->expires_at);

        // Anyone else: told before the press, and no coupon in place of a refund.
        $this->signInAsAccountant();
        Livewire::test(Bookings::class)
            ->call('openCancel', $this->trip($booking, 1)->id)
            ->assertSeeHtml('data-cancel-out-of-date')
            ->assertDontSeeHtml('data-cancel-as-coupon')
            ->set('cancelAsCoupon', true)
            ->call('confirmCancel');

        $this->assertSame(LimoLeg::REFUND_REFUNDED, $this->trip($booking, 1)->refund_outcome);
        $this->assertSame(1, LimoCoupon::query()->count());
    }

    private function emailsOn(): void
    {
        $this->withoutDefer();
        Mail::fake();
        Setting::set('mail.customer_documents', true);
    }

    public function test_the_cancellation_email_carries_one_paper_with_the_customers_whole_balance(): void
    {
        $this->emailsOn();
        $booking = $this->booking(email: 'guest@example.com');
        // Credit the customer held already, never sent to them.
        $earlier = LimoCoupon::query()->create([
            'code' => LimoCoupon::nextCode(),
            'customer_id' => $booking->customer_id,
            'amount' => 15,
            'expires_at' => now()->addYear(),
        ]);

        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->call('openCancelBox')
            ->set('cancelRefundsAsCoupon', true)
            ->call('cancelBooking');

        Mail::assertSent(CustomerDocumentMail::class, 1);
        Mail::assertSent(CustomerDocumentMail::class, static fn (CustomerDocumentMail $mail): bool => $mail->hasTo('guest@example.com')
            // One paper, not one per cancelled trip.
            && array_column($mail->attachmentFiles, 'name') === ['coupon-balance-2026-12-10.pdf']
            && in_array(['Coupon balance', Currencies::format(135.0)], $mail->document->facts, true));
        // The paper shows everything they hold, so every coupon counts as sent.
        $this->assertSame(4, LimoCoupon::query()->where('sent_to', 'guest@example.com')->whereNotNull('sent_at')->count());
        $this->assertNotNull($earlier->refresh()->sent_at);
    }

    public function test_a_booking_with_nobody_on_it_still_sends_a_paper_for_each_coupon(): void
    {
        $this->emailsOn();
        $booking = $this->booking();
        // The customer's record was removed since; the booking kept its own address.
        DB::table($booking->getTable())->where('id', $booking->id)->update(['customer_id' => null, 'email' => 'desk@example.com']);

        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->call('openCancelBox')
            ->set('cancelRefundsAsCoupon', true)
            ->call('cancelBooking');

        $papers = LimoCoupon::query()->orderBy('id')->pluck('code')
            ->map(static fn (string $code): string => 'coupon-' . $code . '.pdf')
            ->all();
        $this->assertCount(3, $papers);
        Mail::assertSent(CustomerDocumentMail::class, static fn (CustomerDocumentMail $mail): bool => $mail->hasTo('desk@example.com')
            && array_column($mail->attachmentFiles, 'name') === $papers
            && ! in_array('Coupon balance', array_column($mail->document->facts, 0), true));
    }
}
