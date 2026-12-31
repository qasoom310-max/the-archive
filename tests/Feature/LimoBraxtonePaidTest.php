<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\LimoQueueRows;
use Tests\TestCase;

/** The one-off marking paid of Braxtone Plus's old-system trips (2026-12-31). */
final class LimoBraxtonePaidTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'Modules/Limousine/database/migrations/2026_12_31_950115_mark_braxtone_old_system_trips_paid.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    /** @param list<string> $trips */
    private function booking(LimoCustomer $customer, array $trips, float $fare, float $advance = 0.0): LimoBooking
    {
        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'status' => LimoBooking::STATUS_COMPLETED,
            'advance' => $advance, 'payment_status' => $advance > 0 ? LimoBooking::PAYMENT_PARTIAL : LimoBooking::PAYMENT_UNPAID,
        ]);
        foreach ($trips as $i => $ref) {
            LimoLeg::query()->create([
                'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => $i,
                'reference' => $ref, 'status' => LimoLeg::STATUS_COMPLETED, 'from_location' => 'Demo',
                'start_at' => now()->subMonths(4),
                'rate' => $fare / count($trips), 'net_amount' => $fare / count($trips),
            ]);
        }
        // Fare and advance written straight, so no hook re-prices or re-flags the booking.
        DB::table('limo_bookings')->where('id', $booking->id)->update([
            'fare' => $fare, 'advance' => $advance,
            'payment_status' => $advance > 0 ? LimoBooking::PAYMENT_PARTIAL : LimoBooking::PAYMENT_UNPAID,
        ]);

        return $booking->refresh();
    }

    /** @return list<int> */
    private function unpaidBookingIds(): array
    {
        return collect(app(LimoQueueRows::class)->all(LimoQueueRows::TAB_UNPAID, '', ''))
            ->pluck('booking_id')->map(static fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }

    private function runFix(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    public function test_the_listed_braxtone_trips_leave_the_unpaid_tab_without_a_receipt(): void
    {
        $brax = LimoCustomer::query()->create(['name' => 'BRAXTONE PLUS W.L.L.']);
        $other = LimoCustomer::query()->create(['name' => 'Demo Trading']);

        $unpaid = $this->booking($brax, ['10253'], 8);
        $partial = $this->booking($brax, ['10289'], 15.5, 7.5);
        $notListed = $this->booking($brax, ['10400'], 14);
        $otherCustomer = $this->booking($other, ['10258'], 14);
        $shared = $this->booking($brax, ['10260', '10401'], 22);

        $this->assertContains($unpaid->id, $this->unpaidBookingIds());
        $this->assertContains($partial->id, $this->unpaidBookingIds());
        Setting::set('company.name', 'Wanaan Car Rental W.L.L');

        $this->runFix();

        $ids = $this->unpaidBookingIds();
        $this->assertNotContains($unpaid->id, $ids);
        $this->assertNotContains($partial->id, $ids);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $unpaid->refresh()->payment_status);
        $this->assertEqualsWithDelta(15.5, (float) $partial->refresh()->advance, 0.001);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $partial->payment_status);

        // Not on the list, another customer's, or a booking with an unlisted trip: untouched.
        $this->assertContains($notListed->id, $ids);
        $this->assertContains($otherCustomer->id, $ids);
        $this->assertContains($shared->id, $ids);
        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $otherCustomer->refresh()->payment_status);

        // No receipt and no invoice payment.
        $this->assertSame(0, DB::table('limo_receipts')->count());
        $this->assertSame(0.0, (float) DB::table('limo_invoices')->sum('amount_paid'));
        $this->assertTrue(DB::table('activity_logs')->where('description', 'like', '%paid in the old system%')->exists());
    }

    public function test_wanaan_ksa_and_other_databases_are_left_alone(): void
    {
        $brax = LimoCustomer::query()->create(['name' => 'Braxtone Plus W.L.L']);
        $booking = $this->booking($brax, ['10253'], 8);

        foreach (['Wanaan KSA', 'Hashtag Limo'] as $company) {
            Setting::set('company.name', $company);
            $this->runFix();
            $this->assertSame(LimoBooking::PAYMENT_UNPAID, $booking->refresh()->payment_status);
        }
        $this->assertContains($booking->id, $this->unpaidBookingIds());
    }
}
