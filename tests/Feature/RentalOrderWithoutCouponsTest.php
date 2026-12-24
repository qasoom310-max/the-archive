<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Limousine\Livewire\CouponBalanceSend;
use Modules\Limousine\Services\CouponRedeemer;
use Modules\Limousine\Support\CouponBalance;
use Modules\Rental\Livewire\OrderForm;
use Modules\Rental\Livewire\Orders;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * Rent a Car in a database that does NOT run the Limousine app.
 *
 * Coupons belong to Limousine: their tables are not there. The rental order
 * form now looks up the customer's coupon balance each time it opens, so it
 * must find "no coupons" here and carry on, never an error page (caught
 * before it shipped, 2026-12-24).
 */
final class RentalOrderWithoutCouponsTest extends TestCase
{
    use DatabaseMigrations;

    private RentalCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        app(ModuleManager::class)->install('rental');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->customer = RentalCustomer::query()->create(['name' => 'Ali Hasan', 'email' => 'guest@example.com']);
    }

    /**
     * @param  array<string, string>  $address  what the page was opened with
     */
    private function form(array $address = []): \Livewire\Features\SupportTesting\Testable
    {
        $vehicle = Vehicle::query()->create([
            'name' => 'Ecosport', 'make' => 'Ford', 'model' => 'Ecosport',
            'color' => 'White', 'plate_no' => '998877', 'daily_rate' => 20,
        ]);

        $form = $address === []
            ? Livewire::test(OrderForm::class)
            : Livewire::withQueryParams($address)->test(OrderForm::class);

        return $form
            ->set('customer_id', $this->customer->id)
            ->set('vehicle_id', $vehicle->id)
            ->set('start_date', now()->addDay()->toDateString())
            ->set('end_date', now()->addDays(4)->toDateString())
            ->set('hired_time', '10:00');
    }

    /** Otherwise every test below would pass for the wrong reason. */
    public function test_this_database_really_has_no_coupons(): void
    {
        $this->assertFalse(Schema::hasTable('limo_coupons'));
        $this->assertFalse(CouponBalance::installed());
    }

    public function test_an_order_is_taken_as_before_with_no_coupon_offer(): void
    {
        $this->form()
            ->assertOk()
            ->assertDontSeeHtml('data-coupon-balance=')
            ->assertViewHas('customerCouponBalance', 0.0)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect('/app/rental/order');

        $this->assertSame(1, RentalOrder::query()->count());
        $this->assertNull(session('coupon_balance_customer'));
    }

    public function test_asking_for_a_balance_switches_nothing_on(): void
    {
        $this->form(['customer' => (string) $this->customer->id, 'balance' => '1'])
            ->assertSet('couponBalanceOn', false)
            ->call('useCouponBalance')
            ->assertSet('couponBalanceOn', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(1, RentalOrder::query()->count());
    }

    /** It used to fail AFTER the order was saved, so pressing Save again made a second order. */
    public function test_a_coupon_code_in_the_address_is_refused_plainly_and_the_order_is_saved_once(): void
    {
        $this->form(['coupon' => 'CPN-0001', 'customer' => (string) $this->customer->id])
            ->assertSet('couponCode', 'CPN-0001')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect('/app/rental/order');

        $this->assertSame(1, RentalOrder::query()->count());
        $this->assertStringContainsString('Coupon CPN-0001 not applied — No coupon with that code.', (string) session('order_status'));
        $this->assertSame(0.0, (float) RentalOrder::query()->sole()->advance_amount);
    }

    public function test_the_orders_list_opens_and_its_send_box_stays_shut(): void
    {
        $this->form()->call('save')->assertHasNoErrors();

        Livewire::test(Orders::class)
            ->assertOk()
            ->assertSeeHtml('data-order-saved')
            ->assertDontSeeHtml('data-banner-send-balance');

        Livewire::test(CouponBalanceSend::class)
            ->call('open', $this->customer->id)
            ->assertOk()
            ->assertSet('customerId', null)
            ->assertDontSeeHtml('data-coupon-balance-send-box');
    }

    public function test_spending_answers_that_there_is_nothing_to_spend(): void
    {
        $this->form()->call('save')->assertHasNoErrors();
        $order = RentalOrder::query()->sole();

        $redeemer = app(CouponRedeemer::class);
        $this->assertSame(['ok' => false, 'error' => CouponRedeemer::ERROR_NO_BALANCE], $redeemer->applyBalance((int) $this->customer->id, $order));
        $this->assertSame(['ok' => false, 'error' => CouponRedeemer::ERROR_NOT_FOUND], $redeemer->apply('CPN-0001', $order));
    }
}
