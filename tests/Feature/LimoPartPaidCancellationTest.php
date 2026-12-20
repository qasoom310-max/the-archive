<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Vat\VatReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Services\LimoInvoicePdf;
use Modules\Limousine\Services\TripCancellation;
use Modules\Limousine\Support\BookingMoney;
use Tests\TestCase;

/**
 * Cancelling a trip of a booking that is paid only in part.
 *
 * It used to count as "nothing paid": the trip was cancelled, the bill
 * dropped, and the deposit sat on the booking with neither a refund nor a
 * coupon. Now the part that was paid towards the trip follows the same rule
 * as a full payment (refund when cancelled early, coupon inside 48 hours), and
 * the unpaid rest of the trip comes off the bill.
 */
final class LimoPartPaidCancellationTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    /**
     * A booking not marked paid, with money taken on its advance.
     *
     * @param  list<array{0: float, 1?: string, 2?: string}>  $trips  price, when it starts, status
     * @param  array<string, mixed>  $extra
     */
    private function booking(array $trips, float $advance, array $extra = []): LimoBooking
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Guest']);

        $booking = LimoBooking::query()->create(array_merge([
            'customer_id' => $customer->id,
            'pickup_at' => now()->addHours(10),
            'status' => LimoBooking::STATUS_CONFIRMED,
            'advance' => $advance,
            'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ], $extra));

        foreach ($trips as $i => $trip) {
            LimoLeg::query()->create([
                'legable_type' => LimoBooking::class,
                'legable_id' => $booking->id,
                'sequence' => $i,
                'status' => $trip[2] ?? LimoLeg::STATUS_CONFIRMED,
                'service_type' => LimoLeg::TYPE_TRANSFER,
                'start_at' => now()->add($trip[1] ?? '10 hours'),
                'from_location' => 'Demo Hotel',
                'to_location' => 'Bahrain Airport',
                'rate' => $trip[0], 'line_total' => $trip[0], 'net_amount' => $trip[0],
            ]);
        }

        $booking->recalcTotal();
        $booking->save();
        $booking->syncPaymentFromAdvance();
        $booking->syncInvoice();

        return $booking->refresh();
    }

    private function leg(LimoBooking $booking, int $index = 0): LimoLeg
    {
        $leg = $booking->legs()->get()->values()->get($index);
        $this->assertInstanceOf(LimoLeg::class, $leg);

        return $leg;
    }

    private function cancellation(): TripCancellation
    {
        return app(TripCancellation::class);
    }

    public function test_inside_48_hours_the_part_paid_comes_back_as_a_coupon_and_the_rest_leaves_the_bill(): void
    {
        $booking = $this->booking([[100.0]], advance: 40.0);
        $leg = $this->leg($booking);

        $preview = $this->cancellation()->preview($leg);
        $this->assertTrue($preview['paid']);
        $this->assertTrue($preview['part']);
        $this->assertSame(40.0, $preview['amount']);
        $this->assertSame(100.0, $preview['price']);
        $this->assertFalse($preview['refund_due']);

        $result = $this->cancellation()->cancel($leg, 'changed plans');

        $this->assertSame(TripCancellation::OUTCOME_COUPON, $result['outcome']);
        $this->assertSame(40.0, $result['amount']);
        $this->assertTrue($result['part']);
        $coupon = $result['coupon'];
        $this->assertNotNull($coupon);
        $this->assertSame(40.0, $coupon->amount);
        $this->assertSame($booking->customer_id, $coupon->customer_id);

        $leg->refresh();
        $this->assertSame(LimoLeg::STATUS_CANCELLED, $leg->status);
        $this->assertSame(40.0, $leg->charged_amount);
        $this->assertSame(40.0, $leg->refund_amount);
        $this->assertTrue($leg->isPartCharged());
        $this->assertSame(40.0, $leg->billedAmount());

        // The bill is what was kept, so nothing is owed for a car that never came.
        $booking->refresh();
        $this->assertSame(40.0, (float) $booking->fare);
        $this->assertSame(0.0, $booking->amountOwed());
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->paymentState());
        $this->assertSame(40.0, (float) LimoInvoice::query()->where('booking_id', $booking->id)->value('total'));
    }

    public function test_more_than_48_hours_before_the_part_paid_is_refunded(): void
    {
        $booking = $this->booking([[100.0, '5 days']], advance: 40.0);
        $leg = $this->leg($booking);

        $preview = $this->cancellation()->preview($leg);
        $this->assertTrue($preview['refund_due']);
        $this->assertSame(40.0, $preview['amount']);

        $result = $this->cancellation()->cancel($leg);

        $this->assertSame(TripCancellation::OUTCOME_REFUNDED, $result['outcome']);
        $this->assertSame(40.0, $result['amount']);
        $this->assertTrue($result['part']);
        $this->assertSame(0, LimoCoupon::query()->count());

        // Refunded money is no longer held, and the trip is off the bill.
        $booking->refresh();
        $this->assertSame(0.0, (float) $booking->advance);
        $this->assertSame(0.0, (float) $booking->fare);
        $this->assertNull($leg->refresh()->charged_amount);
        $this->assertFalse($leg->isBillable());
    }

    public function test_an_early_refund_of_the_part_can_be_given_as_a_coupon_instead(): void
    {
        $booking = $this->booking([[100.0, '5 days']], advance: 40.0);

        $result = $this->cancellation()->cancel($this->leg($booking), null, refundAsCoupon: true);

        $this->assertSame(TripCancellation::OUTCOME_COUPON, $result['outcome']);
        $this->assertSame(40.0, $result['coupon']?->amount);

        $booking->refresh();
        $this->assertSame(40.0, (float) $booking->advance);
        $this->assertSame(40.0, (float) $booking->fare);
        $this->assertSame(0.0, $booking->amountOwed());
    }

    public function test_with_the_coupon_rule_off_a_late_cancellation_keeps_the_part_paid(): void
    {
        $this->cancellation()->setCouponRule(false);
        $booking = $this->booking([[100.0]], advance: 40.0);
        $leg = $this->leg($booking);

        $result = $this->cancellation()->cancel($leg);

        $this->assertSame(TripCancellation::OUTCOME_FORFEITED, $result['outcome']);
        $this->assertSame(0.0, $result['amount']);
        $this->assertSame(0, LimoCoupon::query()->count());

        // Kept for exactly what was paid: the unpaid 60 is not chased.
        $this->assertSame(40.0, $leg->refresh()->charged_amount);
        $booking->refresh();
        $this->assertSame(40.0, (float) $booking->fare);
        $this->assertSame(0.0, $booking->amountOwed());
    }

    public function test_the_money_pays_the_other_trips_first(): void
    {
        $booking = $this->booking([[50.0], [50.0]], advance: 60.0);

        $first = $this->cancellation()->cancel($this->leg($booking, 1));

        // 60 paid, the trip that still runs needs 50: 10 was paid towards this one.
        $this->assertSame(TripCancellation::OUTCOME_COUPON, $first['outcome']);
        $this->assertSame(10.0, $first['amount']);

        $booking->refresh();
        $this->assertSame(60.0, (float) $booking->fare);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);

        // The other trip is now paid for, so it follows the rule it always did.
        $second = $this->cancellation()->cancel($this->leg($booking, 0));

        $this->assertSame(TripCancellation::OUTCOME_COUPON, $second['outcome']);
        $this->assertSame(50.0, $second['amount']);
        $this->assertFalse($second['part']);

        // One payment of 60, coupons for 60, never more.
        $this->assertSame(60.0, (float) LimoCoupon::query()->sum('amount'));
        $this->assertSame(60.0, (float) $booking->refresh()->fare);
    }

    public function test_nothing_comes_back_when_the_other_trips_need_all_the_money(): void
    {
        $booking = $this->booking([[30.0], [30.0]], advance: 30.0);
        $leg = $this->leg($booking, 1);

        $preview = $this->cancellation()->preview($leg);
        $this->assertFalse($preview['paid']);
        $this->assertFalse($preview['part']);
        $this->assertSame(30.0, $preview['received']);

        $result = $this->cancellation()->cancel($leg);

        $this->assertSame(TripCancellation::OUTCOME_NONE, $result['outcome']);
        $this->assertSame(0, LimoCoupon::query()->count());
        $this->assertNull($leg->refresh()->charged_amount);

        // The trip leaves the bill and the money settles the one that is left.
        $booking->refresh();
        $this->assertSame(30.0, (float) $booking->fare);
        $this->assertSame(30.0, (float) $booking->advance);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
    }

    public function test_three_trips_cancelled_one_after_another_give_back_exactly_what_was_paid(): void
    {
        $booking = $this->booking([[50.0], [50.0], [50.0]], advance: 120.0);

        $amounts = [];
        foreach ([2, 1, 0] as $index) {
            $amounts[] = $this->cancellation()->cancel($this->leg($booking, $index))['amount'];
        }

        $this->assertSame([20.0, 50.0, 50.0], $amounts);
        $this->assertSame(120.0, (float) LimoCoupon::query()->sum('amount'));

        $booking->refresh();
        $this->assertSame(120.0, (float) $booking->fare);
        $this->assertSame(0.0, $booking->amountOwed());
    }

    public function test_a_trip_already_driven_is_paid_for_before_the_cancelled_one(): void
    {
        $booking = $this->booking([[40.0, '-1 day', LimoLeg::STATUS_COMPLETED], [12.0]], advance: 50.0);

        $result = $this->cancellation()->cancel($this->leg($booking, 1));

        $this->assertSame(TripCancellation::OUTCOME_COUPON, $result['outcome']);
        $this->assertSame(10.0, $result['amount']);
        $this->assertSame(50.0, (float) $booking->refresh()->fare);
    }

    public function test_a_deposit_recorded_as_a_receipt_through_the_booking_counts(): void
    {
        $booking = $this->booking([[100.0]], advance: 0.0);
        app(BookingPayments::class)->receive($booking, 40.0, 'cash');
        $booking->refresh();
        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $booking->payment_status);

        $result = $this->cancellation()->cancel($this->leg($booking));

        $this->assertSame(TripCancellation::OUTCOME_COUPON, $result['outcome']);
        $this->assertSame(40.0, $result['amount']);

        $booking->refresh();
        $this->assertSame(40.0, (float) $booking->fare);
        $this->assertSame(40.0, $booking->amountReceived());
        $this->assertSame(0.0, $booking->amountOwed());

        $invoice = LimoInvoice::query()->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame(40.0, (float) $invoice->total);
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->status);
    }

    public function test_money_written_against_the_invoice_alone_counts_too(): void
    {
        $booking = $this->booking([[100.0]], advance: 0.0);
        $invoice = $booking->syncInvoice();
        LimoReceipt::query()->create([
            'invoice_id' => $invoice->id, 'customer_id' => $booking->customer_id,
            'date' => now(), 'amount' => 40.0, 'method' => 'transfer',
        ]);
        $invoice->refresh()->recomputePaid();

        $result = $this->cancellation()->cancel($this->leg($booking->refresh()));

        $this->assertSame(TripCancellation::OUTCOME_COUPON, $result['outcome']);
        $this->assertSame(40.0, $result['amount']);

        $booking->refresh();
        $this->assertSame(40.0, (float) $booking->fare);
        $this->assertSame(0.0, $booking->amountOwed());
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
    }

    public function test_meet_and_greet_is_not_charged_when_only_a_part_paid_cancelled_trip_is_left(): void
    {
        $booking = $this->booking([[100.0]], advance: 50.0, extra: ['meet_greet' => true, 'meet_greet_price' => 5.0]);
        $this->assertSame(105.0, (float) $booking->fare);

        $result = $this->cancellation()->cancel($this->leg($booking));

        // Nobody was met: the coupon is the whole deposit and nothing is owed.
        $this->assertSame(50.0, $result['amount']);
        $booking->refresh();
        $this->assertSame(50.0, (float) $booking->fare);
        $this->assertSame(0.0, $booking->meetGreetBilled());
        $this->assertSame(0.0, $booking->amountOwed());

        $shares = $booking->tripShares();
        $this->assertSame(50.0, array_sum(array_column($shares, 'share')));
    }

    public function test_meet_and_greet_stays_while_another_trip_is_charged_in_full(): void
    {
        $booking = $this->booking([[50.0], [50.0]], advance: 70.0, extra: ['meet_greet' => true, 'meet_greet_price' => 5.0]);
        $this->assertSame(105.0, (float) $booking->fare);

        // 70 paid; the trip that runs and its meet & greet need 55.
        $result = $this->cancellation()->cancel($this->leg($booking, 1));

        $this->assertSame(15.0, $result['amount']);
        $booking->refresh();
        $this->assertSame(70.0, (float) $booking->fare);
        $this->assertSame(5.0, $booking->meetGreetBilled());

        $shares = $booking->tripShares();
        $this->assertSame(55.0, $shares[$this->leg($booking, 0)->id]['share']);
        $this->assertSame(15.0, $shares[$this->leg($booking, 1)->id]['share']);
        $this->assertSame(0.0, array_sum(array_column($shares, 'owed')));
    }

    public function test_restoring_the_trip_puts_it_back_on_the_bill_at_its_price(): void
    {
        $booking = $this->booking([[100.0]], advance: 40.0);
        $leg = $this->leg($booking);
        $this->cancellation()->cancel($leg);

        $this->assertNull($this->cancellation()->restore($leg->refresh()));

        $leg->refresh();
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg->status);
        $this->assertNull($leg->charged_amount);
        $this->assertSame(0, LimoCoupon::query()->count());

        $booking->refresh();
        $this->assertSame(100.0, (float) $booking->fare);
        $this->assertSame(60.0, $booking->amountOwed());
        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $booking->payment_status);
    }

    /**
     * Saving the booking page re-prices every trip from its rate, the
     * cancelled one included. The part charged must survive that.
     */
    public function test_saving_the_booking_again_does_not_bring_the_unpaid_rest_back(): void
    {
        $booking = $this->booking([[100.0], [30.0, '3 days']], advance: 40.0);
        $cancelled = $this->leg($booking, 0);
        $this->cancellation()->cancel($cancelled);
        $this->assertSame(40.0, (float) $booking->refresh()->fare);

        // What a save does to the trip: its own price is written again.
        $cancelled->refresh()->fill(['rate' => 100.0, 'line_total' => 100.0, 'net_amount' => 100.0, 'discount' => 0, 'vat' => 0])->save();
        $booking->recalcTotal();
        $booking->save();

        $this->assertSame(40.0, (float) $booking->refresh()->fare);
        $this->assertSame(10.0, $cancelled->refresh()->charged_amount);
    }

    public function test_cancelling_the_whole_booking_gives_back_what_was_paid_once(): void
    {
        $booking = $this->booking([[50.0], [50.0]], advance: 60.0);

        Livewire::test(BookingForm::class, ['id' => $booking->id])->call('cancelBooking');

        $this->assertSame(2, LimoCoupon::query()->count());
        $this->assertSame(60.0, (float) LimoCoupon::query()->sum('amount'));

        $booking->refresh();
        $this->assertSame(LimoBooking::STATUS_CANCELLED, $booking->status);
        $this->assertSame(60.0, (float) $booking->fare);
        $this->assertSame(0.0, $booking->amountOwed());
    }

    public function test_the_cancel_window_says_what_the_part_paid_becomes(): void
    {
        $late = $this->leg($this->booking([[100.0]], advance: 40.0));

        Livewire::test(Bookings::class)
            ->call('openCancel', $late->id)
            ->assertSeeHtml('data-cancel-outcome="coupon"')
            ->assertSeeHtml('data-cancel-part')
            ->assertSee('a coupon for')
            ->assertDontSee('Nothing has been paid for this trip')
            ->call('confirmCancel')
            ->assertOk();

        $this->assertSame(40.0, (float) LimoCoupon::query()->sum('amount'));

        $early = $this->leg($this->booking([[100.0, '5 days']], advance: 40.0));

        Livewire::test(Bookings::class)
            ->call('openCancel', $early->id)
            ->assertSeeHtml('data-cancel-outcome="refund"')
            ->assertSeeHtml('data-cancel-part')
            ->assertSee('Refund due')
            ->assertDontSee('Full refund due');
    }

    public function test_the_cancel_window_says_when_the_money_stays_for_the_other_trips(): void
    {
        $leg = $this->leg($this->booking([[30.0], [30.0]], advance: 30.0), 1);

        Livewire::test(Bookings::class)
            ->call('openCancel', $leg->id)
            ->assertSeeHtml('data-cancel-outcome="none"')
            ->assertSee('pays for its other trips first')
            ->assertDontSee('Nothing has been paid for this trip');
    }

    public function test_a_trip_with_nothing_paid_and_a_fully_paid_one_read_as_before(): void
    {
        $unpaid = $this->leg($this->booking([[100.0]], advance: 0.0));

        Livewire::test(Bookings::class)
            ->call('openCancel', $unpaid->id)
            ->assertSee('Nothing has been paid for this trip')
            ->assertDontSeeHtml('data-cancel-part');

        $paid = $this->leg($this->booking([[100.0, '5 days']], advance: 100.0));
        $preview = $this->cancellation()->preview($paid);
        $this->assertFalse($preview['part']);
        $this->assertSame(100.0, $preview['amount']);

        Livewire::test(Bookings::class)
            ->call('openCancel', $paid->id)
            ->assertSee('Full refund due')
            ->assertDontSeeHtml('data-cancel-part');
    }

    public function test_the_list_the_money_box_and_the_invoice_all_show_the_part_charged(): void
    {
        $booking = $this->booking([[100.0]], advance: 40.0);
        $leg = $this->leg($booking);
        $leg->forceFill(['extras' => [['name' => 'Child seat', 'price' => 5.0, 'qty' => 1]], 'extras_total' => 5.0])->save();
        $this->cancellation()->cancel($leg->refresh());
        $booking->refresh();

        // Each trip's share of the money.
        $share = $booking->tripShares()[$leg->id];
        $this->assertSame(40.0, $share['share']);
        $this->assertSame(40.0, $share['received']);
        $this->assertSame(0.0, $share['owed']);

        // The booking page's money box.
        $money = BookingMoney::of($booking);
        $this->assertSame(40.0, $money['trips'][0]['amount']);
        $this->assertSame(100.0, $money['trips'][0]['price']);
        $this->assertTrue($money['trips'][0]['billed']);
        $this->assertSame(40.0, $money['total']);
        $this->assertSame(0.0, $money['owed']);

        // The invoice: one line for what is charged, its extras not added on top.
        $invoice = LimoInvoice::query()->where('booking_id', $booking->id)->firstOrFail();
        $data = app(LimoInvoicePdf::class)->viewData($invoice);
        $this->assertCount(1, $data['lines']);
        $this->assertSame(40.0, $data['lines'][0]['amount']);
        $this->assertSame([], $data['lines'][0]['extras']);

        // The cancelled list.
        Livewire::test(Bookings::class)
            ->set('tab', 'cancelled')
            ->assertOk()
            ->assertSee('Coupon');
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->assertOk()
            ->assertSeeHtml('data-money-trip-part');
    }

    public function test_the_collect_payment_window_lists_the_part_charged_not_the_price(): void
    {
        // 70 + 50 with 60 paid: the 50 trip is paid for first, 10 is left for the cancelled one.
        $booking = $this->booking([[70.0], [50.0]], advance: 60.0);
        $this->cancellation()->cancel($this->leg($booking, 0));

        $this->assertSame(60.0, round((float) $booking->refresh()->fare, 3));

        // Its rows must add up to the total under them: 10 + 50, never 70 + 50.
        Livewire::test(Bookings::class)
            ->call('openCollect', $this->leg($booking, 1)->id)
            ->assertOk()
            ->assertSee('10.00')
            ->assertDontSee('70.00');
    }

    public function test_the_vat_return_counts_only_the_part_kept(): void
    {
        Carbon::setTestNow('2026-12-06 10:00:00');

        // 100 + 10 VAT, cancelled in the quarter it was invoiced, 44 kept.
        $same = $this->vatLeg('2026-11-20', 100, 10, cancelled: '2026-11-25 12:00', charged: 44.0);
        LimoInvoice::query()->create(['booking_id' => $same->legable_id, 'issue_date' => '2026-11-01', 'total' => 110]);
        DB::table('limo_legs')->where('id', $same->id)->update(['created_at' => '2026-10-30 10:00:00']);

        $q4 = (new VatReturn(2026, 4))->report();

        $this->assertSame(40.0, $q4['lines'][VatReturn::S_STANDARD]['amount']);
        $this->assertSame(4.0, $q4['lines'][VatReturn::S_STANDARD]['vat']);
        $this->assertSame(0.0, (float) $q4['lines'][VatReturn::S_STANDARD]['adjustment']);
    }

    public function test_a_part_kept_after_an_earlier_quarters_invoice_comes_off_as_an_adjustment(): void
    {
        Carbon::setTestNow('2026-12-06 10:00:00');

        // Invoiced in the third quarter at 100 + 10, cancelled in the fourth with 44 kept.
        $leg = $this->vatLeg('2026-09-20', 100, 10, cancelled: '2026-10-15 12:00', charged: 44.0);
        LimoInvoice::query()->create(['booking_id' => $leg->legable_id, 'issue_date' => '2026-09-15', 'total' => 110]);
        DB::table('limo_legs')->where('id', $leg->id)->update(['created_at' => '2026-09-10 10:00:00']);

        $q3 = (new VatReturn(2026, 3))->report();
        $q4 = (new VatReturn(2026, 4))->report();

        // Reported in full where it was invoiced…
        $this->assertSame(100.0, $q3['lines'][VatReturn::S_STANDARD]['amount']);
        $this->assertSame(10.0, $q3['lines'][VatReturn::S_STANDARD]['vat']);
        // …and the part that came off (60 + 6) is taken back in the quarter of the cancellation.
        $this->assertSame(0.0, (float) $q4['lines'][VatReturn::S_STANDARD]['amount']);
        $this->assertSame(-60.0, $q4['lines'][VatReturn::S_STANDARD]['adjustment']);
        $this->assertSame(-6.0, $q4['lines'][VatReturn::S_STANDARD]['vat']);
    }

    private function vatLeg(string $start, float $gross, float $vat, string $cancelled, float $charged): LimoLeg
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Guest']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id]);

        $leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => LimoLeg::TYPE_TRANSFER, 'status' => LimoLeg::STATUS_CANCELLED,
            'from_location' => 'A', 'from_country' => 'BH', 'to_location' => 'B', 'to_country' => 'BH',
            'start_at' => $start . ' 09:00', 'rate' => $gross, 'rate_basis' => LimoLeg::BASIS_TRIP, 'days' => 1,
            'vat' => $vat, 'net_amount' => $gross + $vat, 'line_total' => $gross + $vat,
            'cancelled_at' => $cancelled, 'refund_outcome' => LimoLeg::REFUND_COUPON, 'refund_amount' => $charged,
        ]);
        $leg->forceFill(['charged_amount' => $charged])->save();

        return $leg->refresh();
    }
}
