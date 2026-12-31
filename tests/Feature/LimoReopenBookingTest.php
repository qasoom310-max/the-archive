<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;
use Tests\TestCase;

/**
 * The one-off reopening of booking BK/16539 (2026-12-31): its last completed
 * trip goes back to Active and the booking follows, in Wanaan only.
 */
final class LimoReopenBookingTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'Modules/Limousine/database/migrations/2026_12_31_950113_reopen_booking_bk_16539.php';

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
    }

    /**
     * @return array{0: LimoBooking, 1: LimoLeg, 2: LimoLeg}
     */
    private function completedBooking(): array
    {
        $booking = LimoBooking::query()->create([
            'fare' => 60, 'pax_name' => 'Mr Demo', 'requested_by' => 'Customer', 'prepared_by' => 'Office',
        ]);
        $booking->forceFill(['reference' => 'BK/16539'])->saveQuietly();

        $legs = [];
        foreach ([0, 1] as $sequence) {
            $legs[] = $booking->legs()->create([
                'sequence' => $sequence, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_COMPLETED,
                'from_location' => 'Hotel', 'to_location' => 'Airport', 'start_at' => now()->subDays(3 - $sequence), 'days' => 1,
                'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'estimated_hours' => 1, 'vehicle_details' => 'Sedan',
            ]);
        }
        foreach ($legs as $leg) {
            $leg->forceFill(['completed_at' => now()->subDay()])->saveQuietly();
        }
        $booking->syncStatusFromLegs();
        $this->assertSame(LimoBooking::STATUS_COMPLETED, $booking->fresh()?->status);

        return [$booking, $legs[0], $legs[1]];
    }

    public function test_the_last_completed_trip_reopens_and_the_booking_is_active(): void
    {
        [$booking, $first, $last] = $this->completedBooking();
        Setting::set('company.name', 'Wanaan Car Rental W.L.L');

        (require base_path(self::MIGRATION))->up();

        $this->assertSame(LimoBooking::STATUS_ACTIVE, $booking->fresh()?->status);
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $last->refresh()->status);
        $this->assertNull($last->completed_at);
        $this->assertSame(LimoLeg::STATUS_COMPLETED, $first->refresh()->status);

        // A second run changes nothing more.
        (require base_path(self::MIGRATION))->up();
        $this->assertSame(LimoLeg::STATUS_COMPLETED, $first->refresh()->status);
    }

    public function test_another_database_is_left_alone(): void
    {
        [$booking] = $this->completedBooking();
        Setting::set('company.name', 'Hashtag Limo');

        (require base_path(self::MIGRATION))->up();

        $this->assertSame(LimoBooking::STATUS_COMPLETED, $booking->fresh()?->status);
    }
}
