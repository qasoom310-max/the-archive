<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Modules\Rental\Console\CheckOrderCommand;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalInvoice;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalReceipt;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * The read-only order check its GitHub run prints in public: it explains how
 * an order, its invoice and receipts agree, and never prints an amount or a name.
 */
final class RentalCheckOrderCommandTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
        Artisan::registerCommand(app(CheckOrderCommand::class));
    }

    public function test_it_explains_an_order_paid_by_receipt_without_amounts_or_names(): void
    {
        $customer = RentalCustomer::query()->create(['name' => 'Sam Hire', 'phone' => '+973 3999 1234']);
        $order = RentalOrder::query()->create([
            'customer_id' => $customer->id,
            'vehicle_id' => Vehicle::query()->create(['name' => 'Nissan Sunny', 'daily_rate' => 17])->id,
            'order_date' => '2026-06-01', 'start_date' => '2026-06-01', 'end_date' => '2026-06-03',
            'rate_type' => 'daily', 'rate' => 17, 'state' => RentalOrder::STATE_ACTIVE, 'advance_amount' => 0,
        ]);
        $order->recalcTotals();
        $order->save();
        $invoice = RentalInvoice::query()->create(['order_id' => $order->id, 'customer_id' => $customer->id, 'issue_date' => now(), 'total' => $order->total]);
        RentalReceipt::query()->create(['invoice_id' => $invoice->id, 'customer_id' => $customer->id, 'date' => now(), 'amount' => $order->total, 'method' => 'cash']);

        Artisan::call('rental:check-order', ['reference' => $order->reference]);
        $out = Artisan::output();

        $this->assertStringContainsString('Order '.$order->reference, $out);
        $this->assertStringContainsString('receipts vs invoice total: equal', $out);
        $this->assertStringContainsString('Received compared with the total: less', $out);
        foreach (['Sam Hire', '3999', 'Nissan', (string) $order->total, number_format((float) $order->total, 2)] as $secret) {
            $this->assertStringNotContainsString($secret, $out);
        }
    }
}
