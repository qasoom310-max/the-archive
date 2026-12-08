<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BulkInvoices;
use Tests\TestCase;

/**
 * A booking's invoice stays where the office looks for it: under the booking's
 * customer, and in the month its billed trips ran.
 */
final class LimoInvoiceFollowsBookingTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'Modules/Limousine/database/migrations/2026_12_08_950091_invoices_follow_their_booking_customer.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    private function booking(LimoCustomer $customer, string $day = '2026-11-10'): LimoBooking
    {
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => 50]);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Airport',
            'to_location' => 'Hotel', 'start_at' => $day . ' 09:00:00', 'days' => 1,
            'rate' => 50, 'rate_basis' => 'trip', 'net_amount' => 50,
        ]);

        return $booking;
    }

    public function test_changing_the_bookings_customer_moves_its_invoice_and_receipts(): void
    {
        $person = LimoCustomer::query()->create(['name' => 'Walk In Person', 'type' => 'individual']);
        $company = LimoCustomer::query()->create(['name' => 'Gulf Energy Co', 'type' => 'company']);
        $booking = $this->booking($person);
        $invoice = $booking->syncInvoice();
        $receipt = LimoReceipt::query()->create([
            'invoice_id' => $invoice->id, 'booking_id' => $booking->id, 'customer_id' => $person->id,
            'date' => '2026-11-10', 'amount' => 20, 'method' => 'cash',
        ]);

        Livewire::test(Invoices::class)->set('search', 'Gulf Energy')->assertDontSee((string) $invoice->reference);

        $booking->customer_id = $company->id;
        $booking->save();
        $booking->syncInvoice();

        $this->assertSame($company->id, (int) $invoice->fresh()?->customer_id);
        $this->assertSame($company->id, (int) $receipt->fresh()?->customer_id);
        Livewire::test(Invoices::class)->set('search', 'Gulf Energy')->assertSee((string) $invoice->reference);
    }

    public function test_an_invoice_in_a_bulk_invoice_keeps_its_customer(): void
    {
        $person = LimoCustomer::query()->create(['name' => 'Walk In Person', 'type' => 'individual']);
        $company = LimoCustomer::query()->create(['name' => 'Gulf Energy Co', 'type' => 'company']);
        $booking = $this->booking($person);
        $invoice = $booking->syncInvoice();
        app(BulkInvoices::class)->create([$invoice->id], '', '', (int) auth()->id());

        $booking->customer_id = $company->id;
        $booking->save();
        $booking->syncInvoice();

        $this->assertSame($person->id, (int) $invoice->fresh()?->customer_id);
    }

    public function test_a_cancelled_first_trip_does_not_date_the_invoice(): void
    {
        $company = LimoCustomer::query()->create(['name' => 'Gulf Energy Co', 'type' => 'company']);
        $booking = $this->booking($company, '2026-10-30');
        $booking->legs()->create([
            'sequence' => 1, 'service_type' => 'transfer', 'from_location' => 'Hotel',
            'to_location' => 'Airport', 'start_at' => '2026-11-05 09:00:00', 'days' => 1,
            'rate' => 50, 'rate_basis' => 'trip', 'net_amount' => 50,
        ]);
        $invoice = $booking->syncInvoice();
        $this->assertSame('2026-10-30', substr((string) LimoInvoice::query()->whereKey($invoice->id)->value('service_date'), 0, 10));

        $first = $booking->legs()->orderBy('start_at')->firstOrFail();
        $first->status = LimoLeg::STATUS_CANCELLED;
        $first->save();

        $this->assertSame('2026-11-05', substr((string) LimoInvoice::query()->whereKey($invoice->id)->value('service_date'), 0, 10));
        Livewire::test(Invoices::class)
            ->set('from', '2026-11-01')->set('to', '2026-11-30')
            ->assertSee((string) $invoice->reference);
    }

    public function test_the_repair_moves_invoices_already_out_of_step(): void
    {
        $person = LimoCustomer::query()->create(['name' => 'Walk In Person', 'type' => 'individual']);
        $company = LimoCustomer::query()->create(['name' => 'Gulf Energy Co', 'type' => 'company']);
        $booking = $this->booking($person);
        $invoice = $booking->syncInvoice();
        // How live data got here: the customer changed with no invoice follow-up.
        DB::table('limo_bookings')->where('id', $booking->id)->update(['customer_id' => $company->id]);

        $imported = $this->booking($person);
        $old = $imported->syncInvoice();
        DB::table('limo_bookings')->where('id', $imported->id)->update(['customer_id' => $company->id, 'imported_at' => now()]);

        (require base_path(self::MIGRATION))->up();

        $this->assertSame($company->id, (int) $invoice->fresh()?->customer_id);
        $this->assertSame($person->id, (int) $old->fresh()?->customer_id, 'imported history is left alone');
    }
}
