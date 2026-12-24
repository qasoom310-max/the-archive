<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Views\ValueFormat;
use App\Models\Auth\Group;
use App\Models\Auth\ModelAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCouponRedemption;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Support\CouponBalance;
use Modules\Rental\Livewire\OrderForm;
use Modules\Rental\Livewire\Orders;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalOrderPayment;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * A customer's coupon balance on a rental order (2026-12-24).
 *
 * The credit comes from the limousine side, but it is the customer's money
 * and they may want a car with it. The order form offers what they hold as
 * ONE amount, takes it off when the order is saved, and the orders list then
 * offers to send the customer the figure that is left.
 */
final class RentalOrderCouponBalanceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('rental');
    }

    private function customer(string $name = 'Helen Friberg'): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => $name, 'phone' => '+973 3900 1234', 'email' => 'guest@example.com']);
    }

    /**
     * @param  Carbon|null|false  $until  the last day; null = no limit; false = a year from now
     */
    private function coupon(?LimoCustomer $customer, string $code, float $amount, Carbon|null|false $until = false): LimoCoupon
    {
        return LimoCoupon::query()->create([
            'code' => $code,
            'customer_id' => $customer?->id,
            'leg_reference' => '7' . substr($code, -4),
            'amount' => $amount,
            'expires_at' => $until === false ? now()->addMonths(12) : $until,
        ]);
    }

    private function car(): Vehicle
    {
        return Vehicle::query()->create([
            'name' => 'Ecosport', 'make' => 'Ford', 'model' => 'Ecosport',
            'color' => 'White', 'plate_no' => '998877', 'daily_rate' => 20,
        ]);
    }

    /** Three days at 20 a day, plus the 10% VAT every rental order carries. */
    private const OWED = 66.0;

    /**
     * The order form filled in for three days at 20 a day: 66 owed with VAT.
     *
     * @param  array<string, string>  $address  what the page was opened with
     */
    private function form(?LimoCustomer $customer, array $address = []): \Livewire\Features\SupportTesting\Testable
    {
        $form = $address === []
            ? Livewire::test(OrderForm::class)
            : Livewire::withQueryParams($address)->test(OrderForm::class);

        if ($customer !== null) {
            $form->set('customer_id', $customer->id);
        }

        return $form
            ->set('vehicle_id', $this->car()->id)
            ->set('start_date', now()->addDay()->toDateString())
            ->set('end_date', now()->addDays(4)->toDateString())
            ->set('hired_time', '10:00')
            ->set('rate', '20');
    }

    /** A member of staff whose own group holds rental orders: to read, and to write and add when $write. */
    private function staff(bool $write): User
    {
        $user = User::factory()->create(['is_admin' => false]);
        $group = Group::query()->create(['name' => 'Group of ' . $user->id, 'code' => 'user:' . $user->id]);
        $user->groups()->attach($group);
        ModelAccess::query()->create([
            'name' => 'test:rental.order:' . $user->id,
            'model' => 'rental.order',
            'group_id' => $group->id,
            'perm_read' => true,
            'perm_write' => $write,
            'perm_create' => $write,
            'perm_unlink' => false,
        ]);

        return $user;
    }

    /* ── The offer ───────────────────────────────────────────────────────── */

    public function test_the_order_form_offers_what_the_customer_holds_as_one_amount(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34, Carbon::parse('2027-09-20 23:59:59'));
        $this->coupon($helen, 'CPN-0002', 52, Carbon::parse('2027-09-20 23:59:59'));

        $this->form($helen)
            ->assertSet('couponBalanceOn', false)
            ->assertSeeHtml('data-coupon-balance="offer"')
            ->assertSee('Helen Friberg has a coupon balance of ' . ValueFormat::money(86.0) . '.')
            ->assertSee('It must be used by 20-Sep-2027.')
            ->assertSeeHtml('data-coupon-balance-use')
            // Offered, not taken: nothing comes off until somebody says so.
            ->assertDontSeeHtml('data-summary-coupon-balance')
            ->assertViewHas('couponCredit', 0.0);
    }

    public function test_a_balance_with_no_last_day_and_one_that_ends_in_parts_say_so(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34, null);

        $this->form($helen)->assertSee('It has no last day.');

        $omar = $this->customer('Omar Demo');
        $this->coupon($omar, 'CPN-0002', 30, Carbon::parse('2027-03-01 23:59:59'));
        $this->coupon($omar, 'CPN-0003', 25, Carbon::parse('2027-09-01 23:59:59'));

        $this->form($omar)->assertSee(ValueFormat::money(30.0) . ' of it must be used by 01-Mar-2027.');
    }

    public function test_a_customer_with_nothing_to_spend_is_offered_nothing(): void
    {
        $nobody = $this->customer('No Coupons Demo');
        $ranOut = $this->customer('Ran Out Demo');
        $this->coupon($ranOut, 'CPN-0001', 40, now()->subDay());

        $this->form($nobody)->assertDontSeeHtml('data-coupon-balance=');
        $this->form($ranOut)
            ->assertDontSeeHtml('data-coupon-balance=')
            // Asked for anyway: there is nothing to switch on.
            ->call('useCouponBalance')
            ->assertSet('couponBalanceOn', false);

        // No customer on the form yet: nobody's balance to offer.
        $this->form(null)->assertDontSeeHtml('data-coupon-balance=');
    }

    /* ── Using it ────────────────────────────────────────────────────────── */

    public function test_use_it_shows_what_comes_off_and_what_stays_with_the_customer(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->coupon($helen, 'CPN-0002', 52);

        $this->form($helen)
            ->call('useCouponBalance')
            ->assertSet('couponBalanceOn', true)
            ->assertSeeHtml('data-coupon-balance="on"')
            ->assertDontSeeHtml('data-coupon-balance="offer"')
            ->assertSee(ValueFormat::money(self::OWED) . ' comes off this order from the coupon balance.')
            ->assertSee(ValueFormat::money(20.0) . ' stays with Helen Friberg for next time.')
            ->assertSeeHtml('data-summary-coupon-balance')
            ->assertViewHas('couponCredit', self::OWED)
            // Nothing has been taken yet: that happens when the order is saved.
            ->assertSet('advance_amount', '0');

        $this->assertSame(0, LimoCouponRedemption::query()->count());
        $this->assertSame(86.0, CouponBalance::ofCustomer((int) $helen->id)?->balance());
    }

    public function test_do_not_use_goes_back_to_the_offer(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);

        $this->form($helen)
            ->call('useCouponBalance')
            ->assertSeeHtml('data-coupon-balance-drop')
            ->call('dropCouponBalance')
            ->assertSet('couponBalanceOn', false)
            ->assertSeeHtml('data-coupon-balance="offer"')
            ->assertDontSeeHtml('data-summary-coupon-balance')
            ->call('save')
            ->assertHasNoErrors();

        // Saved without it: the customer still holds all of it.
        $this->assertSame(34.0, CouponBalance::ofCustomer((int) $helen->id)?->balance());
        $this->assertSame(0, RentalOrderPayment::query()->where('kind', RentalOrderPayment::KIND_CREDIT)->count());
    }

    public function test_saving_takes_the_balance_off_the_order_as_one_credit_line(): void
    {
        $helen = $this->customer();
        $first = $this->coupon($helen, 'CPN-0001', 34, Carbon::parse('2027-03-01 23:59:59'));
        $second = $this->coupon($helen, 'CPN-0002', 52, Carbon::parse('2027-09-01 23:59:59'));

        $this->form($helen)
            ->call('useCouponBalance')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect('/app/rental/order');

        $order = RentalOrder::query()->sole();
        $this->assertSame(self::OWED, (float) $order->total);
        $this->assertSame(self::OWED, (float) $order->advance_amount);
        $this->assertSame(0.0, (float) $order->balance);

        // One line on the order, however many coupons it came from, and it is not money.
        $line = RentalOrderPayment::query()->where('order_id', $order->id)->sole();
        $this->assertSame(RentalOrderPayment::KIND_CREDIT, $line->kind);
        $this->assertSame(self::OWED, (float) $line->amount);

        // The coupon that runs out first went first, and all of it: 34, then 32 of the other.
        $this->assertSame(0.0, (float) $first->fresh()?->remaining());
        $this->assertSame(20.0, (float) $second->fresh()?->remaining());
        $this->assertSame(2, LimoCouponRedemption::query()->where('booking_reference', $order->reference)->count());

        $said = 'Coupon balance used: ' . ValueFormat::money(self::OWED) . ' off. ' . ValueFormat::money(20.0) . ' left for the customer.';
        $this->assertStringContainsString($said, (string) session('order_status'));
        $this->assertSame((int) $helen->id, session('coupon_balance_customer'));
    }

    public function test_a_balance_smaller_than_the_bill_takes_all_of_it_and_the_rest_stays_owed(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 25);

        $this->form($helen)
            ->call('useCouponBalance')
            ->assertViewHas('couponCredit', 25.0)
            ->call('save')
            ->assertHasNoErrors();

        $order = RentalOrder::query()->sole();
        $this->assertSame(25.0, (float) $order->advance_amount);
        $this->assertSame(self::OWED - 25.0, (float) $order->balance);
        $this->assertSame(0.0, CouponBalance::ofCustomer((int) $helen->id)?->balance());
    }

    /* ── Sent here from the Coupons page ─────────────────────────────────── */

    public function test_the_form_opens_with_the_balance_in_use_when_sent_from_the_coupons_page(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);

        Livewire::withQueryParams(['customer' => (string) $helen->id, 'balance' => '1'])
            ->test(OrderForm::class)
            ->assertSet('customer_id', $helen->id)
            ->assertSet('couponBalanceOn', true)
            ->assertSeeHtml('data-coupon-balance="on"')
            // No price on the form yet: it says the balance will be used, with no figure.
            ->assertSee('The coupon balance will be used on this order.');
    }

    public function test_the_address_cannot_switch_on_a_balance_the_customer_does_not_have(): void
    {
        $nobody = $this->customer('No Coupons Demo');

        Livewire::withQueryParams(['customer' => (string) $nobody->id, 'balance' => '1'])
            ->test(OrderForm::class)
            ->assertSet('customer_id', $nobody->id)
            ->assertSet('couponBalanceOn', false);

        // A customer who is not on file is not put on the form at all.
        Livewire::withQueryParams(['customer' => '999', 'balance' => '1'])
            ->test(OrderForm::class)
            ->assertSet('customer_id', null)
            ->assertSet('couponBalanceOn', false);
    }

    public function test_the_browser_cannot_switch_the_balance_on(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->form($helen)->set('couponBalanceOn', true);
    }

    public function test_another_customer_chosen_on_the_form_does_not_get_the_first_ones_balance(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $omar = $this->customer('Omar Demo');

        $this->form($helen)
            ->call('useCouponBalance')
            ->assertSet('couponBalanceOn', true)
            ->set('customer_id', $omar->id)
            ->assertSet('couponBalanceOn', false)
            ->assertDontSeeHtml('data-coupon-balance=')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame((int) $omar->id, (int) RentalOrder::query()->sole()->customer_id);
        $this->assertSame(34.0, CouponBalance::ofCustomer((int) $helen->id)?->balance());
    }

    /* ── One coupon carried in by its code ───────────────────────────────── */

    public function test_a_code_carried_in_is_said_on_the_form_and_can_be_set_aside(): void
    {
        $nobody = $this->coupon(null, 'CPN-0009', 15);
        $omar = $this->customer('Omar Demo');

        $this->form($omar, ['coupon' => 'CPN-0009', 'customer' => (string) $omar->id])
            ->assertSet('couponCode', 'CPN-0009')
            ->assertSeeHtml('data-coupon-carried')
            ->assertSee('Coupon CPN-0009 comes off this order when you save.')
            ->call('dropCouponCode')
            ->assertSet('couponCode', '')
            ->assertDontSeeHtml('data-coupon-carried')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(15.0, (float) $nobody->fresh()?->remaining());
    }

    /** One or the other, so the same credit is never counted twice. */
    public function test_a_code_and_the_balance_are_never_both_in_use(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->coupon(null, 'CPN-0009', 15);

        // A code in the address wins over "balance=1": the page was opened for that coupon.
        $form = $this->form($helen, ['coupon' => 'CPN-0009', 'customer' => (string) $helen->id, 'balance' => '1'])
            ->assertSet('couponCode', 'CPN-0009')
            ->assertSet('couponBalanceOn', false)
            ->assertSeeHtml('data-coupon-carried');

        // Choosing the balance sets the code aside.
        $form->call('useCouponBalance')
            ->assertSet('couponBalanceOn', true)
            ->assertSet('couponCode', '')
            ->assertDontSeeHtml('data-coupon-carried')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(15.0, (float) LimoCoupon::query()->where('code', 'CPN-0009')->sole()->remaining());
        $this->assertSame(0.0, CouponBalance::ofCustomer((int) $helen->id)?->balance());
    }

    /* ── Who may ─────────────────────────────────────────────────────────── */

    public function test_whoever_cannot_save_the_order_is_not_offered_the_balance(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->actingAs($this->staff(write: false));

        Livewire::withQueryParams(['customer' => (string) $helen->id, 'balance' => '1'])
            ->test(OrderForm::class)
            ->assertOk()
            ->assertSet('customer_id', $helen->id)
            ->assertSet('couponBalanceOn', false)
            ->assertDontSeeHtml('data-coupon-balance=');

        Livewire::test(OrderForm::class)
            ->set('customer_id', $helen->id)
            ->call('useCouponBalance')
            ->assertForbidden();
    }

    public function test_staff_who_take_orders_can_use_the_balance(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->actingAs($this->staff(write: true));

        $this->form($helen)
            ->assertSeeHtml('data-coupon-balance="offer"')
            ->call('useCouponBalance')
            ->assertSet('couponBalanceOn', true);
    }

    /* ── The "saved" bar on the orders list ──────────────────────────────── */

    public function test_an_order_that_used_the_balance_offers_to_send_the_customer_the_new_figure(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 100);

        $this->form($helen)->call('useCouponBalance')->call('save')->assertHasNoErrors();

        Livewire::test(Orders::class)
            ->assertSet('savedBalanceCustomerId', $helen->id)
            ->assertSee('Coupon balance used: ' . ValueFormat::money(self::OWED) . ' off. ' . ValueFormat::money(34.0) . ' left for the customer.')
            ->assertSeeHtml('data-banner-send-balance')
            // The button names the customer whose paper it sends; nothing is sent by itself.
            ->assertSeeHtml('customerId: ' . $helen->id . ' }')
            ->assertSee('Email the customer their new balance')
            // Closing the bar takes the button with it.
            ->call('closeSaved')
            ->assertSet('savedBalanceCustomerId', null)
            ->assertDontSeeHtml('data-banner-send-balance');
    }

    public function test_an_order_that_used_no_credit_has_no_send_button(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 100);

        // Offered on the form, not taken.
        $this->form($helen)->call('save')->assertHasNoErrors();

        Livewire::test(Orders::class)
            ->assertSeeHtml('data-order-saved')
            ->assertSet('savedBalanceCustomerId', null)
            ->assertDontSeeHtml('data-banner-send-balance');
    }

    /** A coupon of theirs spent by its code moves their balance too. */
    public function test_a_coupon_of_the_customer_spent_by_its_code_offers_the_send_button_as_well(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 100);

        $this->form($helen, ['coupon' => 'CPN-0001', 'customer' => (string) $helen->id])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertStringContainsString('Coupon CPN-0001 applied', (string) session('order_status'));
        Livewire::test(Orders::class)->assertSeeHtml('data-banner-send-balance');
    }

    /** Somebody else's coupon, or one with nobody on it: no customer's paper went out of date. */
    public function test_a_coupon_that_is_not_the_customers_own_offers_no_send_button(): void
    {
        $omar = $this->customer('Omar Demo');
        $this->coupon(null, 'CPN-0009', 100);

        $this->form($omar, ['coupon' => 'CPN-0009', 'customer' => (string) $omar->id])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertStringContainsString('Coupon CPN-0009 applied', (string) session('order_status'));
        Livewire::test(Orders::class)->assertDontSeeHtml('data-banner-send-balance');
    }

    public function test_the_browser_cannot_name_another_customer_for_the_send_button(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(Orders::class)->set('savedBalanceCustomerId', 1);
    }
}
