<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Limousine\Livewire\CustomerSummary;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\AccountPayment;
use Modules\Limousine\Services\BulkInvoices;
use Tests\TestCase;

/**
 * A payment spread over an account lands only on what is really owed.
 *
 * Bills brought over from the old system still showed a balance for trips that
 * were paid there. "Receive payment" spread a lump over bill balances, oldest
 * first, so the money went onto those paid trips (some ended up holding twice
 * their price) and the trips that really owed stayed on the Unpaid list.
 */
final class LimoPaymentLandsOnWhatIsOwedTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Carbon::setTestNow('2026-09-01 08:00:00');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    private function company(): LimoCustomer
    {
        return LimoCustomer::query()->create([
            'name' => 'Sample Travel', 'type' => LimoCustomer::TYPE_COMPANY, 'phone' => '17000000',
        ]);
    }

    /** A trip, with nothing billed yet. */
    private function trip(LimoCustomer $customer, float $fare, float $advance = 0, string $flag = LimoBooking::PAYMENT_UNPAID, string $status = LimoBooking::STATUS_COMPLETED): LimoBooking
    {
        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'fare' => $fare, 'advance' => $advance,
            'payment_status' => $flag, 'status' => $status,
        ]);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Airport',
            'to_location' => 'Hotel', 'start_at' => '2026-08-05 09:00:00', 'days' => 1,
            'rate' => $fare, 'rate_basis' => 'trip', 'net_amount' => $fare,
            'status' => $status === LimoBooking::STATUS_CANCELLED ? LimoLeg::STATUS_CANCELLED : LimoLeg::STATUS_COMPLETED,
        ]);

        return $booking;
    }

    /** A bill as the old system's import left it: full balance, nothing received on it. */
    private function bill(LimoCustomer $customer, float $total, string $date, ?LimoBooking $booking = null, ?string $notes = null): LimoInvoice
    {
        $invoice = new LimoInvoice();
        $invoice->customer_id = $customer->id;
        $invoice->booking_id = $booking?->id;
        $invoice->issue_date = \Illuminate\Support\Carbon::parse($date);
        $invoice->subtotal = $total;
        $invoice->total = $total;
        $invoice->notes = $notes;
        $invoice->save();

        return $invoice;
    }

    public function test_a_bill_whose_trip_is_already_paid_takes_no_money(): void
    {
        $customer = $this->company();
        // Paid in the old system: the trip came over marked paid, its bill did not.
        $old = $this->trip($customer, fare: 100, flag: LimoBooking::PAYMENT_PAID);
        $oldBill = $this->bill($customer, 100, '2026-03-01', $old);
        // The work really owed, billed later.
        $new = $this->trip($customer, fare: 80);
        $newBill = $this->bill($customer, 80, '2026-08-20', $new);

        $account = app(AccountPayment::class);
        $this->assertSame([$newBill->id], $account->settleable($customer)->pluck('id')->all());
        $this->assertEqualsWithDelta(80.0, $account->owed($customer), 0.001);

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->call('openPay')
            ->assertSet('payAmount', '80')
            ->call('savePay')
            ->assertHasNoErrors();

        // The money is on the trip that owed it, and nowhere else.
        $this->assertSame(1, LimoReceipt::query()->count());
        $this->assertEqualsWithDelta(80.0, (float) LimoReceipt::query()->where('booking_id', $new->id)->sum('amount'), 0.001);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $new->fresh()?->payment_status);
        $this->assertEqualsWithDelta(0.0, (float) $old->fresh()?->advance, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $oldBill->fresh()?->amount_paid, 0.001);
    }

    public function test_money_that_would_only_reach_paid_trips_is_kept_as_credit(): void
    {
        $customer = $this->company();
        $old = $this->trip($customer, fare: 100, flag: LimoBooking::PAYMENT_PAID);
        $oldBill = $this->bill($customer, 100, '2026-03-01', $old);
        $new = $this->trip($customer, fare: 80);
        $this->bill($customer, 80, '2026-08-20', $new);

        // 180 once put 100 onto the paid trip. Now the 80 owed is paid and the
        // rest is kept as the customer's credit — never on the paid trip.
        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->call('openPay')
            ->set('payAmount', '180')
            ->call('savePay')
            ->assertHasNoErrors()
            ->assertViewHas('customerCredit', 100.0);

        $this->assertEqualsWithDelta(80.0, (float) LimoReceipt::query()->where('booking_id', $new->id)->sum('amount'), 0.001);
        $this->assertEqualsWithDelta(100.0, (float) LimoReceipt::query()->whereNull('booking_id')->whereNull('invoice_id')->sum('amount'), 0.001);
        $this->assertSame(0, LimoReceipt::query()->where('booking_id', $old->id)->count());
        $this->assertEqualsWithDelta(0.0, (float) $oldBill->fresh()?->amount_paid, 0.001);
    }

    public function test_no_trip_takes_more_than_it_still_owes(): void
    {
        $customer = $this->company();
        // 60 already on the trip, with no receipt on the bill.
        $booking = $this->trip($customer, fare: 100, advance: 60);
        $this->bill($customer, 100, '2026-08-01', $booking);

        $account = app(AccountPayment::class);
        $this->assertEqualsWithDelta(40.0, $account->owed($customer), 0.001);

        $plan = $account->plan($customer, 100);
        $this->assertCount(1, $plan);
        $this->assertEqualsWithDelta(40.0, $plan[0]['amount'], 0.001);
        $this->assertTrue($plan[0]['settles']);

        $result = $account->settle($customer, 100);
        $this->assertEqualsWithDelta(40.0, $result['allocated'], 0.001);
        $this->assertEqualsWithDelta(60.0, $result['unallocated'], 0.001);
        // Exactly its price, not a dinar above it.
        $this->assertEqualsWithDelta(100.0, (float) $booking->fresh()?->advance, 0.001);
        $this->assertEqualsWithDelta(0.0, $account->owed($customer), 0.001);
    }

    public function test_two_bills_of_one_trip_share_what_it_owes(): void
    {
        $customer = $this->company();
        $booking = $this->trip($customer, fare: 100);
        $this->bill($customer, 100, '2026-03-01', $booking);
        $this->bill($customer, 100, '2026-08-01', $booking);

        $account = app(AccountPayment::class);
        // 100 owed once, not 200.
        $this->assertEqualsWithDelta(100.0, $account->owed($customer), 0.001);
        $this->assertCount(1, $account->settleable($customer)->all());

        $account->settle($customer, 200);
        $this->assertEqualsWithDelta(100.0, (float) $booking->fresh()?->advance, 0.001);
        $this->assertEqualsWithDelta(100.0, (float) LimoReceipt::query()->sum('amount'), 0.001);
    }

    public function test_an_old_bill_for_several_trips_takes_nothing_once_they_are_paid(): void
    {
        $customer = $this->company();
        $a = $this->trip($customer, fare: 120, flag: LimoBooking::PAYMENT_PAID);
        $b = $this->trip($customer, fare: 80, advance: 80, flag: LimoBooking::PAYMENT_PAID);
        // A cancelled trip keeps the price it was brought over with; nobody owes it.
        $c = $this->trip($customer, fare: 500, status: LimoBooking::STATUS_CANCELLED);
        $this->bill($customer, 700, '2026-03-01', null, sprintf('Invoice #1327 | Bookings: %d, %d, %d', $a->id, $b->id, $c->id));

        $account = app(AccountPayment::class);
        $this->assertCount(0, $account->settleable($customer)->all());
        $this->assertEqualsWithDelta(700.0, $account->position($customer)['paidElsewhere'], 0.001);

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->assertViewHas('outstanding', 0.0)
            ->assertViewHas('paidElsewhere', 700.0)
            ->assertSeeHtml('data-outstanding-paid-elsewhere')
            ->assertViewHas('payRows', []);
    }

    public function test_an_old_bill_stays_payable_while_one_of_its_trips_still_owes(): void
    {
        $customer = $this->company();
        $paid = $this->trip($customer, fare: 120, flag: LimoBooking::PAYMENT_PAID);
        $owing = $this->trip($customer, fare: 80);
        $shared = $this->bill($customer, 200, '2026-03-01', null, sprintf('Invoice #1328 | Bookings: %d, %d', $paid->id, $owing->id));

        $this->assertSame([$shared->id], app(AccountPayment::class)->settleable($customer)->pluck('id')->all());
    }

    public function test_a_bill_that_names_a_trip_not_on_file_is_left_as_it_was(): void
    {
        $customer = $this->company();
        $paid = $this->trip($customer, fare: 120, flag: LimoBooking::PAYMENT_PAID);
        // 999999 was never brought over: nothing says it is paid.
        $shared = $this->bill($customer, 200, '2026-03-01', null, sprintf('Invoice #1329 | Bookings: %d, 999999', $paid->id));
        // A charge with no journey behind it is owed by the account itself.
        $charge = $this->bill($customer, 15, '2026-08-01');

        $account = app(AccountPayment::class);
        $this->assertSame([$shared->id, $charge->id], $account->settleable($customer)->pluck('id')->all());
        $this->assertEqualsWithDelta(215.0, $account->owed($customer), 0.001);
    }

    public function test_the_page_counts_only_what_can_be_paid(): void
    {
        $customer = $this->company();
        $old = $this->trip($customer, fare: 100, flag: LimoBooking::PAYMENT_PAID);
        $this->bill($customer, 100, '2026-03-01', $old);
        $new = $this->trip($customer, fare: 80);
        $this->bill($customer, 80, '2026-08-20', $new);

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->assertViewHas('billed', 180.0)
            ->assertViewHas('outstanding', 80.0)
            ->assertViewHas('paidElsewhere', 100.0)
            ->assertSee(__('Not counted: :amount on bills whose trips are already paid.', ['amount' => \App\Erp\Views\ValueFormat::money(100.0)]));
    }

    public function test_an_account_with_nothing_left_out_says_nothing(): void
    {
        $customer = $this->company();
        $this->bill($customer, 80, '2026-08-20', $this->trip($customer, fare: 80));

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->assertViewHas('outstanding', 80.0)
            ->assertViewHas('paidElsewhere', 0.0)
            ->assertDontSeeHtml('data-outstanding-paid-elsewhere');
    }

    public function test_a_bulk_invoice_takes_only_what_its_trips_still_owe(): void
    {
        $customer = $this->company();
        $old = $this->trip($customer, fare: 100, flag: LimoBooking::PAYMENT_PAID);
        $oldBill = $this->bill($customer, 100, '2026-03-01', $old);
        $new = $this->trip($customer, fare: 80);
        $newBill = $this->bill($customer, 80, '2026-08-20', $new);

        $bulks = app(BulkInvoices::class);
        $bulk = $bulks->create([$oldBill->id, $newBill->id]);

        $this->assertEqualsWithDelta(80.0, $bulks->payableBalance($bulk), 0.001);

        $refused = false;
        try {
            $bulks->pay($bulk, 180);
        } catch (ValidationException) {
            $refused = true;
        }
        $this->assertTrue($refused, 'More than the trips owe must be refused.');

        $bulks->pay($bulk, 80);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $new->fresh()?->payment_status);
        $this->assertEqualsWithDelta(0.0, (float) $old->fresh()?->advance, 0.001);
        $this->assertEqualsWithDelta(0.0, $bulks->payableBalance($bulk->refresh()), 0.001);
    }
}
