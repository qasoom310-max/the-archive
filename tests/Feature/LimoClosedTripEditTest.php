<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Livewire\Settings\UserManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Support\TripLock;
use Tests\TestCase;

/**
 * A closed limousine trip: a person the owner named (Via, 2026-12-28) edits
 * it with a reason; a cancelled trip and everyone else stay locked out.
 */
final class LimoClosedTripEditTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_12_28_100001_add_can_edit_closed_trips_to_users.php';

    private LimoBooking $booking;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
        $this->grantEveryone('limousine.booking');

        $this->booking = LimoBooking::query()->create([
            'customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co'])->id,
            'fare' => 30, 'pax_name' => 'Mr Demo', 'status' => LimoBooking::STATUS_COMPLETED,
            'requested_by' => 'Customer', 'prepared_by' => 'Office',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function trip(string $status, int $sequence = 0): LimoLeg
    {
        $leg = $this->booking->legs()->create([
            'sequence' => $sequence, 'service_type' => 'transfer', 'status' => $status,
            'from_location' => 'Hotel', 'to_location' => 'Airport', 'start_at' => now()->subDays(5), 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'estimated_hours' => 1, 'vehicle_details' => 'Sedan',
        ]);
        // Completed before the time was kept: closed already.
        $leg->forceFill(['completed_at' => null])->saveQuietly();

        return $leg;
    }

    public function test_a_named_person_edits_a_closed_trip_only_with_a_reason(): void
    {
        $leg = $this->trip(LimoLeg::STATUS_COMPLETED);
        $this->assertSame('full', TripLock::of($leg->fresh() ?? $leg));
        $this->actingAs(User::factory()->create(['name' => 'Via', 'can_edit_closed_trips' => true]));

        $form = Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertSeeHtml('data-booking-locked')
            ->assertSeeHtml('data-closed-trip-editor')
            ->assertSeeHtml('data-correction-reason')
            ->set('legs.0.to_location', 'Causeway')
            ->set('pax_name', 'Mrs Demo')
            ->call('save')
            ->assertHasErrors('correctionReason');
        $this->assertSame('Airport', $leg->fresh()?->to_location);

        $form->set('correctionReason', 'drop-off was typed wrong')->call('save')->assertHasNoErrors();

        $this->assertSame('Causeway', LimoLeg::query()->whereKey($leg->id)->value('to_location'));
        $this->assertSame('Mrs Demo', LimoBooking::query()->whereKey($this->booking->id)->value('pax_name'));
        $this->assertTrue(DB::table('activity_logs')->where('description', 'like', '%drop-off was typed wrong%')->exists());
    }

    public function test_a_cancelled_trip_stays_locked_for_the_named_person(): void
    {
        $this->trip(LimoLeg::STATUS_CANCELLED);
        $this->actingAs(User::factory()->create(['name' => 'Via', 'can_edit_closed_trips' => true]));

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->set('legs.0.to_location', 'Causeway')
            ->set('correctionReason', 'just because')
            ->call('save')
            ->assertHasErrors('correctionReason');
        $this->assertSame('Airport', $this->booking->legs()->first()?->to_location);
    }

    public function test_staff_without_the_right_still_cannot(): void
    {
        $this->trip(LimoLeg::STATUS_COMPLETED);
        $this->actingAs(User::factory()->create(['name' => 'Staff']));

        Livewire::test(BookingForm::class, ['id' => $this->booking->id])
            ->assertDontSeeHtml('data-correction-reason')
            ->set('legs.0.to_location', 'Causeway')
            ->set('correctionReason', 'just because')
            ->call('save')
            ->assertHasErrors('correctionReason');
        $this->assertSame('Airport', $this->booking->legs()->first()?->to_location);
    }

    public function test_the_migration_names_via_in_wanaan_only(): void
    {
        $via = User::factory()->create(['name' => 'Via', 'email' => 'v@example.com']);
        $other = User::factory()->create(['name' => 'Vian Ali', 'email' => 'vian@example.com']);

        Setting::set('company.name', 'Hashtag Limo');
        (require base_path(self::MIGRATION))->up();
        $this->assertFalse((bool) $via->fresh()?->can_edit_closed_trips);

        Setting::set('company.name', 'Wanaan Car Rental W.L.L');
        (require base_path(self::MIGRATION))->up();
        $this->assertTrue((bool) $via->fresh()?->can_edit_closed_trips);
        $this->assertFalse((bool) $other->fresh()?->can_edit_closed_trips);
        $this->assertTrue(DB::table('res_group_user')
            ->join('res_groups', 'res_groups.id', '=', 'res_group_user.group_id')
            ->where('res_groups.code', 'limousine_booking_editors')
            ->where('res_group_user.user_id', $via->id)
            ->exists());
    }

    public function test_the_owner_switches_it_per_person(): void
    {
        $staff = User::factory()->create(['is_admin' => true]);
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        Livewire::test(UserManager::class)
            ->assertSeeHtml('data-closed-trips')
            ->call('toggleClosedTrips', $staff->id);
        $this->assertTrue($staff->fresh()?->canEditClosedTrips());

        $this->actingAs($staff->fresh());
        Livewire::test(UserManager::class)->call('toggleClosedTrips', $staff->id)->assertForbidden();
    }
}
