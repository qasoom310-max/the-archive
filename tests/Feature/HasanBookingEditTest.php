<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Admin\StaffRole;
use App\Erp\Admin\UserProvisioner;
use App\Erp\Modules\ModuleManager;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Erp\Settings\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Tests\TestCase;

/** The one-off grant letting Hasan Makhlooq change limousine bookings in Wanaan. */
final class HasanBookingEditTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_11_29_100001_let_hasan_change_limousine_bookings.php';

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
    }

    private function runGrant(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    private function may(User $user, Permission $permission): bool
    {
        return app(AccessControl::class)->allows($user->fresh(), 'limousine.booking', $permission);
    }

    public function test_hasan_may_view_and_edit_bookings_but_not_add_or_delete(): void
    {
        Setting::set('company.name', 'Wanaan Car Rental W.L.L');
        $hasan = User::factory()->create(['name' => 'Hasan Makhlooq', 'email' => 'hasan.fuad@hotmail.com']);
        $otherHassan = User::factory()->create(['name' => 'Hassan Ali', 'email' => 'h.ali@example.com']);
        $provisioner = app(UserProvisioner::class);
        $provisioner->grantApps($hasan, ['limousine'], StaffRole::Staff);

        $this->runGrant();
        $this->runGrant(); // twice changes nothing

        $this->assertTrue($this->may($hasan, Permission::Read));
        $this->assertTrue($this->may($hasan, Permission::Write));
        $this->assertFalse($this->may($hasan, Permission::Create));
        $this->assertFalse($this->may($hasan, Permission::Unlink));
        $this->assertFalse($this->may($otherHassan, Permission::Write));

        // An edit in Settings → Users neither takes it away nor turns him into a Supervisor.
        $provisioner->grantApps($hasan->fresh(), ['limousine'], StaffRole::Staff);
        $this->assertTrue($this->may($hasan, Permission::Write));
        $this->assertSame(StaffRole::Staff, $provisioner->roleOf($hasan->fresh()));
    }

    public function test_he_can_move_an_active_trip_to_the_next_day(): void
    {
        Setting::set('company.name', 'Wanaan Car Rental W.L.L');
        $hasan = User::factory()->create(['name' => 'Hasan Makhlooq', 'email' => 'hasan.fuad@hotmail.com']);
        app(UserProvisioner::class)->grantApps($hasan, ['limousine'], StaffRole::Staff);
        $this->runGrant();

        $booking = LimoBooking::query()->create([
            'customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co'])->id,
            'fare' => 30, 'status' => LimoBooking::STATUS_ACTIVE, 'requested_by' => 'Customer', 'prepared_by' => 'Office',
        ]);
        $leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_ACTIVE,
            'from_location' => 'Airport', 'to_location' => 'Stadium', 'start_at' => '2026-11-29 08:40:00', 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'estimated_hours' => 1, 'vehicle_details' => 'Sedan',
            'driver_id' => LimoDriver::query()->create(['name' => 'Sam'])->id,
        ]);

        $this->actingAs($hasan->fresh());
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->assertSeeHtml('data-retime-leg')
            ->call('openRetime', $leg->id)
            ->set('retimeStartAt', '2026-11-30T08:40')
            ->call('saveRetime')
            ->assertHasNoErrors();

        $this->assertSame('2026-11-30 08:40', $leg->fresh()?->start_at?->format('Y-m-d H:i'));
    }

    public function test_nothing_happens_outside_wanaan(): void
    {
        Setting::set('company.name', 'Hashtag Limo');
        $hasan = User::factory()->create(['name' => 'Hasan Makhlooq', 'email' => 'hasan.fuad@hotmail.com']);

        $this->runGrant();

        $this->assertFalse($this->may($hasan, Permission::Write));
        $this->assertDatabaseMissing('res_groups', ['code' => 'limousine_booking_editors']);
    }
}
