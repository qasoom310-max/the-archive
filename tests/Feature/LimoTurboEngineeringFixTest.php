<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Support\CustomerCheck;
use Tests\TestCase;

/** The one-off move of Turbo Engineering's work back from Fursan (trip 26239 and others). */
final class LimoTurboEngineeringFixTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'Modules/Limousine/database/migrations/2026_12_09_950092_put_turbo_engineering_work_back_from_fursan.php';

    private LimoCustomer $fursan;

    private LimoCustomer $turbo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        app(ModuleManager::class)->install('limousine');
        $this->fursan = LimoCustomer::query()->create(['name' => 'Fursan Travel', 'type' => 'company']);
        $this->turbo = LimoCustomer::query()->create(['name' => 'TURBO ENGINEERING W.L.L', 'type' => 'company']);
    }

    /** @return array{0: LimoBooking, 1: LimoInvoice, 2: LimoReceipt} */
    private function allUnderFursan(string $trip): array
    {
        $booking = LimoBooking::query()->create(['customer_id' => $this->fursan->id, 'fare' => 50]);
        LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => 0,
            'reference' => $trip, 'status' => LimoLeg::STATUS_QUEUE, 'from_location' => 'Airport',
            'rate' => 50, 'net_amount' => 50,
        ]);
        $invoice = $booking->syncInvoice();
        $receipt = LimoReceipt::query()->create([
            'invoice_id' => $invoice->id, 'booking_id' => $booking->id, 'customer_id' => $this->fursan->id,
            'amount' => 50, 'date' => '2026-11-20',
        ]);

        return [$booking, $invoice, $receipt];
    }

    private function runFix(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    private function assertUnder(LimoCustomer $customer, LimoBooking $booking, LimoInvoice $invoice, LimoReceipt $receipt): void
    {
        $this->assertSame($customer->id, (int) $booking->fresh()?->customer_id);
        $this->assertSame($customer->id, (int) $invoice->fresh()?->customer_id);
        $this->assertSame($customer->id, (int) $receipt->fresh()?->customer_id);
    }

    public function test_trip_26239_goes_under_turbo_engineering_with_its_invoice_and_receipt(): void
    {
        [$booking, $invoice, $receipt] = $this->allUnderFursan('26239');

        $this->runFix();

        $this->assertUnder($this->turbo, $booking, $invoice, $receipt);
        $this->assertTrue(DB::table('activity_logs')->where('description', 'like', '%put back under Turbo Engineering%')->exists());
    }

    public function test_invoices_the_december_8_repair_moved_from_turbo_go_back(): void
    {
        [$booking, $invoice, $receipt] = $this->allUnderFursan('26400');
        app(ActivityLogger::class)->log('updated', 'Limousine invoices',
            "1 invoice(s) moved to their booking's customer: " . $invoice->reference
            . ' (customer ' . $this->turbo->id . ' → ' . $this->fursan->id . ')');

        $this->runFix();

        $this->assertUnder($this->turbo, $booking, $invoice, $receipt);
        $this->assertSame([], app(CustomerCheck::class)->cases(), 'settled, so off the check page');
    }

    public function test_other_fursan_work_is_left_alone(): void
    {
        [$booking, $invoice, $receipt] = $this->allUnderFursan('26500');
        // A move from someone else to Fursan is not Turbo Engineering's.
        $other = LimoCustomer::query()->create(['name' => 'Someone Else']);
        app(ActivityLogger::class)->log('updated', 'Limousine invoices',
            "1 invoice(s) moved to their booking's customer: " . $invoice->reference
            . ' (customer ' . $other->id . ' → ' . $this->fursan->id . ')');

        $this->runFix();

        $this->assertUnder($this->fursan, $booking, $invoice, $receipt);
    }

    public function test_an_invoice_in_a_fursan_bulk_invoice_leaves_the_booking_whole(): void
    {
        [$booking, $invoice, $receipt] = $this->allUnderFursan('26239');
        $bulk = DB::table('limo_bulk_invoices')->insertGetId([
            'reference' => 'BINV/00001', 'customer_id' => $this->fursan->id, 'issue_date' => '2026-12-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('limo_invoices')->where('id', $invoice->id)->update(['bulk_invoice_id' => $bulk]);

        $this->runFix();

        $this->assertUnder($this->fursan, $booking, $invoice, $receipt);
    }

    public function test_nothing_moves_when_turbo_engineering_is_not_one_customer(): void
    {
        LimoCustomer::query()->create(['name' => 'Turbo Engineering Services']);
        [$booking, $invoice, $receipt] = $this->allUnderFursan('26239');

        $this->runFix();

        $this->assertUnder($this->fursan, $booking, $invoice, $receipt);
    }
}
