<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Rental\Livewire\OrderForm;
use Modules\Rental\Livewire\Orders;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Support\OrderConfirmation;
use Tests\TestCase;

/**
 * Saving an order lands on the orders list with the same yellow bar a
 * limousine booking gets: the reference and the order's details, ready to
 * forward to the customer.
 */
final class RentalOrderSavedBarTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
        $this->grantEveryone('rental.order');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    private function saveNewOrder(): RentalOrder
    {
        $customer = RentalCustomer::query()->create(['name' => 'Ali Hasan']);
        $vehicle = Vehicle::query()->create([
            'name' => 'Ecosport', 'make' => 'Ford', 'model' => 'Ecosport',
            'color' => 'White', 'plate_no' => '998877', 'daily_rate' => 10,
        ]);

        Livewire::test(OrderForm::class)
            ->set('customer_id', $customer->id)
            ->set('vehicle_id', $vehicle->id)
            ->set('start_date', now()->addDay()->toDateString())
            ->set('end_date', now()->addDays(4)->toDateString())
            ->set('hired_time', '10:00')
            ->set('delivery', true)
            ->set('delivery_location', 'Seef Mall')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect('/app/rental/order');

        return RentalOrder::query()->sole();
    }

    public function test_a_new_order_shows_the_bar_with_its_details(): void
    {
        $order = $this->saveNewOrder();

        Livewire::test(Orders::class)
            ->assertSeeHtml('data-order-saved')
            ->assertSee('Order done successfully. Ref. # ' . $order->reference)
            ->assertSee('Customer: Ali Hasan')
            ->assertSee('Car: Ford Ecosport (White)')
            ->assertSee('Pick-up: ' . now()->addDay()->isoFormat('DD-MMM-YY') . ' · 10:00')
            ->assertSee('Rental period: 3 days')
            ->assertSee('Car delivered to: Seef Mall')
            ->assertSeeHtml('data-banner-open-order');
    }

    public function test_the_details_carry_no_plate_and_no_money(): void
    {
        $order = $this->saveNewOrder();
        $text = implode("\n", OrderConfirmation::lines($order->load(['customer', 'vehicle'])));

        $this->assertStringNotContainsString('998877', $text);
        $this->assertStringNotContainsString('BD', $text);
    }

    public function test_the_bar_stays_while_working_the_page_until_closed(): void
    {
        $order = $this->saveNewOrder();

        Livewire::test(Orders::class)
            ->set('tab', 'draft')
            ->assertSee('Order done successfully. Ref. # ' . $order->reference)
            ->call('closeSaved')
            ->assertDontSeeHtml('data-order-saved');
    }

    public function test_an_edit_says_updated(): void
    {
        $order = $this->saveNewOrder();
        session()->forget(['order_status', 'order_status_id']);

        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->call('save')
            ->assertHasNoErrors();

        Livewire::test(Orders::class)
            ->assertSee('Order has been updated successfully. Ref. # ' . $order->reference);
    }

    public function test_no_bar_without_a_saved_order(): void
    {
        Livewire::test(Orders::class)->assertDontSeeHtml('data-order-saved');
    }
}
