<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Livewire\Pages\DailySummary;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Rental\Livewire\ReceiptForm;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalInvoice;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalOrderPayment;
use Modules\Rental\Models\RentalReceipt;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\CustomerPayments;
use Tests\TestCase;

/**
 * A receipt taken for a CUSTOMER is shared over every order of theirs that
 * still owes (reservations, active orders, closed orders left unpaid), oldest
 * first, and each order's balance and payment status follow.
 */
final class RentalCustomerPaymentTest extends TestCase
{
    use DatabaseMigrations;

    private RentalCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('purchases');
        app(ModuleManager::class)->install('rental');
        $this->customer = RentalCustomer::query()->create(['name' => 'Sam Hire']);
    }

    /** A 3-day hire at 10 a day with no VAT: total 30. */
    private function order(string $state, int $startsInDays, float $received = 0.0, ?RentalCustomer $customer = null): RentalOrder
    {
        $start = now()->addDays($startsInDays);
        $order = RentalOrder::query()->create([
            'customer_id' => ($customer ?? $this->customer)->id,
            'vehicle_id' => Vehicle::query()->create(['name' => 'Nissan Sunny '.$startsInDays, 'daily_rate' => 10])->id,
            'order_date' => now()->toDateString(), 'start_date' => $start->toDateString(), 'end_date' => $start->copy()->addDays(3)->toDateString(),
            'rate_type' => 'daily', 'rate' => 10, 'vat_rate' => 0, 'state' => $state, 'advance_amount' => 0,
        ]);
        $order->advance_amount = $received;
        $order->recalcTotals();
        $order->save();

        return $order;
    }

    /** @return \Livewire\Features\SupportTesting\Testable<ReceiptForm> */
    private function pay(string $amount, ?string $date = null): \Livewire\Features\SupportTesting\Testable
    {
        $form = Livewire::test(ReceiptForm::class)
            ->set('mode', 'customer')
            ->set('customer_id', $this->customer->id);
        if ($date !== null) {
            $form->set('date', $date);
        }

        return $form->set('amount', $amount)->set('method', 'card')->call('save');
    }

    public function test_one_payment_is_shared_over_closed_active_and_reserved_orders_oldest_first(): void
    {
        $closed = $this->order(RentalOrder::STATE_CLOSED, -20, 10);   // owes 20
        $active = $this->order(RentalOrder::STATE_ACTIVE, -2);        // owes 30
        $reserved = $this->order(RentalOrder::STATE_DRAFT, 5);        // owes 30
        $cancelled = $this->order(RentalOrder::STATE_CANCELLED, -1);  // never paid for

        $this->assertSame(80.0, app(CustomerPayments::class)->outstanding($this->customer->id));

        $this->pay('60')->assertHasNoErrors();

        $this->assertSame(RentalOrder::PAYMENT_PAID, $closed->refresh()->payment_status);
        $this->assertSame(0.0, $closed->balance);
        $this->assertSame(RentalOrder::PAYMENT_PAID, $active->refresh()->payment_status);
        $this->assertSame(RentalOrder::PAYMENT_PARTIAL, $reserved->refresh()->payment_status);
        $this->assertSame(10.0, $reserved->advance_amount);
        $this->assertSame(20.0, $reserved->balance);
        $this->assertSame(0.0, $cancelled->refresh()->advance_amount);

        // One receipt per order, each on that order's own invoice.
        $receipts = RentalReceipt::query()->orderBy('id')->get();
        $this->assertSame([20.0, 30.0, 10.0], $receipts->pluck('amount')->all());
        $this->assertSame([20.0, 30.0, 10.0], $receipts->pluck('new_money')->all());
        $this->assertSame(
            [$closed->id, $active->id, $reserved->id],
            $receipts->map(fn (RentalReceipt $r): ?int => $r->invoice?->order_id)->all(),
        );
        $this->assertSame(0, RentalInvoice::query()->where('order_id', $cancelled->id)->count());

        $this->assertSame(20.0, app(CustomerPayments::class)->outstanding($this->customer->id));
    }

    public function test_more_than_the_customer_owes_is_refused_and_nothing_is_written(): void
    {
        $order = $this->order(RentalOrder::STATE_ACTIVE, -2);

        $this->pay('31')->assertHasErrors('amount');

        $this->assertSame(0, RentalReceipt::query()->count());
        $this->assertSame(0, RentalInvoice::query()->count());
        $this->assertSame(0.0, $order->refresh()->advance_amount);
    }

    public function test_the_receipt_date_is_the_day_chosen_and_never_a_future_day(): void
    {
        $order = $this->order(RentalOrder::STATE_ACTIVE, -6);
        $paidOn = now()->subDays(3)->toDateString();

        $this->pay('30', now()->addDay()->toDateString())->assertHasErrors('date');
        $this->assertSame(0, RentalReceipt::query()->count());

        $this->pay('30', $paidOn)->assertHasNoErrors();

        $this->assertSame($paidOn, RentalReceipt::query()->firstOrFail()->date?->toDateString());
        // The line on the order carries the same day, not the day it was typed.
        $line = RentalOrderPayment::query()->where('order_id', $order->id)->where('kind', RentalOrderPayment::KIND_RECEIPT)->firstOrFail();
        $this->assertSame($paidOn, $line->date?->toDateString());
        $this->assertSame(30.0, $line->amount);
    }

    public function test_the_money_is_counted_once_on_the_day_it_was_received(): void
    {
        $this->order(RentalOrder::STATE_CLOSED, -20);
        $this->order(RentalOrder::STATE_ACTIVE, -2);

        $this->pay('45')->assertHasNoErrors();

        Livewire::test(DailySummary::class)->assertViewHas('today', fn (array $t): bool => abs((float) $t['rental'] - 45.0) < 0.001);
    }

    public function test_an_invoice_raised_before_the_hire_changed_is_brought_to_the_order_and_reused(): void
    {
        $order = $this->order(RentalOrder::STATE_ACTIVE, -2);
        $invoice = $order->createInvoice();
        $order->end_date = $order->start_date?->copy()->addDays(5);   // extended: 50
        $order->recalcTotals();
        $order->save();

        $this->pay('50')->assertHasNoErrors();

        $this->assertSame(1, RentalInvoice::query()->where('order_id', $order->id)->count());
        $this->assertSame(50.0, $invoice->refresh()->total);
        $this->assertSame(RentalInvoice::STATUS_PAID, $invoice->status);
        $this->assertSame(RentalOrder::PAYMENT_PAID, $order->refresh()->payment_status);
    }

    public function test_only_customers_who_owe_are_offered_and_another_customers_orders_are_untouched(): void
    {
        $this->order(RentalOrder::STATE_ACTIVE, -2);
        $other = RentalCustomer::query()->create(['name' => 'Other Person']);
        $theirs = $this->order(RentalOrder::STATE_ACTIVE, -3, 0.0, $other);
        $settled = RentalCustomer::query()->create(['name' => 'All Paid']);
        $this->order(RentalOrder::STATE_CLOSED, -9, 30.0, $settled);

        $names = array_column(app(CustomerPayments::class)->customersOwing(), 'name');
        $this->assertSame(['Other Person', 'Sam Hire'], $names);

        $this->pay('30')->assertHasNoErrors();

        $this->assertSame(0.0, $theirs->refresh()->advance_amount);
    }

    public function test_the_form_shows_how_the_payment_will_be_shared(): void
    {
        $closed = $this->order(RentalOrder::STATE_CLOSED, -20);
        $reserved = $this->order(RentalOrder::STATE_DRAFT, 5);

        Livewire::test(ReceiptForm::class)
            ->set('mode', 'customer')
            ->set('customer_id', $this->customer->id)
            ->assertSet('amount', '60')
            ->assertSee((string) $closed->reference)
            ->assertSee((string) $reserved->reference)
            ->assertSee('Unpaid order')
            ->assertSee('Reservation');
    }

    public function test_a_receipt_on_one_invoice_still_works_as_before(): void
    {
        $order = $this->order(RentalOrder::STATE_ACTIVE, -2);
        $invoice = $order->createInvoice();

        Livewire::test(ReceiptForm::class)
            ->set('invoice_id', $invoice->id)
            ->set('amount', '30')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(RentalOrder::PAYMENT_PAID, $order->refresh()->payment_status);
        $this->assertSame(RentalInvoice::STATUS_PAID, $invoice->refresh()->status);
    }
}
