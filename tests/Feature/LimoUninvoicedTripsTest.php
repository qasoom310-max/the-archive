<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Limousine\Livewire\CustomerSummary;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Tests\TestCase;

/**
 * Trips owed but never invoiced (old trips imported as unpaid) are counted in
 * the customer page's Outstanding, so it agrees with the bookings list, and
 * can be invoiced from there. Fursan Travel's four 14 Sep trips were 148 BD
 * on the export and missing from the page.
 */
final class LimoUninvoicedTripsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    private function customer(): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => 'Fursan Travel', 'type' => LimoCustomer::TYPE_COMPANY]);
    }

    private function booking(LimoCustomer $customer, float $fare, bool $invoiced, string $status = LimoLeg::STATUS_COMPLETED): LimoBooking
    {
        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'fare' => $fare, 'advance' => 0, 'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ]);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Sar', 'to_location' => 'Khobar',
            'start_at' => '2026-09-14 11:00:00', 'days' => 1, 'rate' => $fare, 'rate_basis' => 'trip',
            'net_amount' => $fare, 'status' => $status,
        ]);
        if ($invoiced) {
            $booking->syncInvoice();
        }

        return $booking;
    }

    public function test_outstanding_counts_owed_trips_that_have_no_invoice(): void
    {
        $customer = $this->customer();
        $this->booking($customer, 37, invoiced: false);
        $this->booking($customer, 37, invoiced: false);
        $this->booking($customer, 60, invoiced: true);

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->assertViewHas('billed', 60.0)
            ->assertViewHas('uninvoicedOwed', 74.0)
            ->assertViewHas('outstanding', 134.0)
            ->assertSee('Trips not invoiced yet');
    }

    public function test_cancelled_paid_and_old_invoice_bookings_are_left_out(): void
    {
        $customer = $this->customer();
        $this->booking($customer, 37, invoiced: false, status: LimoLeg::STATUS_CANCELLED);

        $marked = $this->booking($customer, 37, invoiced: false);
        $marked->forceFill(['payment_status' => LimoBooking::PAYMENT_PAID])->saveQuietly();

        // Billed on an old-system invoice that lists several bookings.
        $named = $this->booking($customer, 37, invoiced: false);
        LimoInvoice::query()->create([
            'customer_id' => $customer->id, 'issue_date' => '2026-09-20', 'subtotal' => 74, 'total' => 74,
            'notes' => 'Invoice #1300 | Bookings: ' . $named->id . ', 999999',
        ]);

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->assertViewHas('uninvoicedOwed', 0.0)
            ->assertDontSee('Trips not invoiced yet');
    }

    public function test_raising_the_invoice_moves_the_trip_onto_the_bills(): void
    {
        $customer = $this->customer();
        $booking = $this->booking($customer, 37, invoiced: false);
        LimoReceipt::query()->create([
            'customer_id' => $customer->id, 'booking_id' => $booking->id, 'date' => '2026-09-15',
            'amount' => 10, 'payment_method' => 'cash',
        ]);

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->call('invoiceTrips', $booking->id)
            ->assertViewHas('uninvoicedOwed', 0.0)
            ->assertViewHas('billed', 37.0)
            ->assertViewHas('outstanding', 27.0);

        $invoice = LimoInvoice::query()->where('booking_id', $booking->id)->sole();
        $this->assertSame(10.0, (float) $invoice->amount_paid);
    }

    public function test_another_customers_booking_is_never_invoiced_from_this_page(): void
    {
        $customer = $this->customer();
        $other = $this->booking(LimoCustomer::query()->create(['name' => 'Other']), 50, invoiced: false);

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])->call('invoiceTrips', $other->id);

        $this->assertFalse(LimoInvoice::query()->where('booking_id', $other->id)->exists());
    }

    public function test_only_people_who_may_create_invoices_can_raise_them(): void
    {
        $customer = $this->customer();
        $booking = $this->booking($customer, 37, invoiced: false);
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->grantEveryone('limousine.customer');

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->assertDontSee('Raise invoice')
            ->call('invoiceTrips', $booking->id)
            ->assertForbidden();
    }
}
