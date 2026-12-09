<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Limousine\Livewire\CustomerCheck as CheckPage;
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BulkInvoices;
use Modules\Limousine\Support\CustomerCheck;
use Tests\TestCase;

/**
 * Trip 26239: booked under Fursan, billed to Turbo Engineering. Saving the
 * booking must not pull the invoice back to Fursan, and invoices the
 * 2026-12-08 repair moved can be checked and put back.
 */
final class LimoInvoiceCustomerCheckTest extends TestCase
{
    use \Illuminate\Foundation\Testing\DatabaseMigrations;

    private LimoCustomer $fursan;

    private LimoCustomer $turbo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        app(ModuleManager::class)->install('limousine');
        $this->fursan = LimoCustomer::query()->create(['name' => 'Fursan Travel', 'type' => 'company']);
        $this->turbo = LimoCustomer::query()->create(['name' => 'Turbo Engineering', 'type' => 'company']);
    }

    /** @return array{0: LimoBooking, 1: LimoInvoice, 2: LimoReceipt} */
    private function bookingUnder(LimoCustomer $customer): array
    {
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => 50]);
        $invoice = $booking->syncInvoice();
        $receipt = LimoReceipt::query()->create([
            'invoice_id' => $invoice->id, 'booking_id' => $booking->id, 'customer_id' => $customer->id,
            'amount' => 50, 'date' => '2026-11-20',
        ]);

        return [$booking, $invoice, $receipt];
    }

    public function test_an_invoice_put_right_by_hand_stays_when_the_booking_is_saved(): void
    {
        [$booking, $invoice, $receipt] = $this->bookingUnder($this->fursan);

        $invoice->customer_id = $this->turbo->id;
        $invoice->save();
        $this->assertSame($this->turbo->id, (int) $receipt->fresh()?->customer_id, 'its receipt goes with the invoice');

        $booking->fare = 60;
        $booking->save();
        $booking->syncInvoice();

        $this->assertSame($this->turbo->id, (int) $invoice->fresh()?->customer_id);
        $this->assertSame($this->turbo->id, (int) $receipt->fresh()?->customer_id);
    }

    public function test_changing_the_bookings_customer_moves_only_what_was_under_the_old_one(): void
    {
        [$booking, $invoice, $receipt] = $this->bookingUnder($this->fursan);
        $booking->customer_id = $this->turbo->id;
        $booking->save();
        $this->assertSame($this->turbo->id, (int) $invoice->fresh()?->customer_id);
        $this->assertSame($this->turbo->id, (int) $receipt->fresh()?->customer_id);

        $other = LimoCustomer::query()->create(['name' => 'Third Co', 'type' => 'company']);
        [$second, $billed] = $this->bookingUnder($this->fursan);
        $billed->customer_id = $other->id;
        $billed->save();
        $second->customer_id = $this->turbo->id;
        $second->save();
        $this->assertSame($other->id, (int) $billed->fresh()?->customer_id, 'billed elsewhere on purpose: left alone');
    }

    public function test_an_invoice_the_december_repair_moved_can_be_put_back(): void
    {
        // After the repair: everything under Fursan, the log says it was Turbo's.
        [$booking, $invoice, $receipt] = $this->bookingUnder($this->fursan);
        app(ActivityLogger::class)->log('updated', 'Limousine invoices',
            "1 invoice(s) moved to their booking's customer: " . $invoice->reference . ' (customer ' . $this->turbo->id . ' → ' . $this->fursan->id . ')');

        $cases = app(CustomerCheck::class)->cases();
        $this->assertCount(1, $cases);
        $this->assertSame($this->turbo->id, $cases[0]['invoices'][0]['moved_from']);
        $this->assertSame(['Fursan Travel', 'Turbo Engineering'], array_values(collect($cases[0]['customers'])->sort()->all()));

        Livewire::test(CheckPage::class)
            ->assertSee('moved on 8 Dec from Turbo Engineering')
            ->call('putUnder', $booking->id, $this->turbo->id)
            ->assertSet('error', '')
            ->assertSee('Nothing to check');

        $this->assertSame($this->turbo->id, (int) $booking->fresh()?->customer_id);
        $this->assertSame($this->turbo->id, (int) $invoice->fresh()?->customer_id);
        $this->assertSame($this->turbo->id, (int) $receipt->fresh()?->customer_id);
    }

    public function test_correct_as_it_is_hides_it_until_something_changes(): void
    {
        [$booking, $invoice] = $this->bookingUnder($this->fursan);
        $invoice->customer_id = $this->turbo->id;
        $invoice->save();

        $check = app(CustomerCheck::class);
        $this->assertCount(1, $check->cases(), 'booking and invoice name different customers');
        $check->confirm($booking->id);
        $this->assertSame([], $check->cases());

        $other = LimoCustomer::query()->create(['name' => 'Third Co', 'type' => 'company']);
        $invoice->customer_id = $other->id;
        $invoice->save();
        $this->assertCount(1, $check->cases(), 'a later change brings it back');
    }

    public function test_an_invoice_in_another_customers_bulk_invoice_is_refused(): void
    {
        [$booking, $invoice] = $this->bookingUnder($this->fursan);
        app(BulkInvoices::class)->create([$invoice->id]);
        $booking->customer_id = $this->turbo->id;
        $booking->saveQuietly();

        try {
            app(CustomerCheck::class)->putUnder($booking->id, $this->turbo->id);
            $this->fail('should refuse');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Cancel that bulk invoice first', (string) collect($e->errors())->flatten()->first());
        }
        $this->assertSame($this->fursan->id, (int) $invoice->fresh()?->customer_id);
    }

    public function test_only_the_owner_or_an_accountant_moves_them(): void
    {
        [$booking, $invoice] = $this->bookingUnder($this->fursan);
        $invoice->customer_id = $this->turbo->id;
        $invoice->save();

        Livewire::test(Invoices::class)->assertSee('data-customer-check-banner', false);

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(Invoices::class)->assertDontSee('data-customer-check-banner', false);
        Livewire::test(CheckPage::class)
            ->assertSee('Only the owner or an accountant')
            ->call('putUnder', $booking->id, $this->fursan->id)
            ->assertForbidden();
        $this->assertSame($this->turbo->id, (int) $invoice->fresh()?->customer_id);
    }
}
