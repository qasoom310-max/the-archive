<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Rental\Livewire\WebBookings;
use Modules\Rental\Models\RentalWebBooking;
use Tests\TestCase;

/** Ticking several pending web bookings and marking them complete at once. */
final class WebBookingBulkCompleteTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
    }

    private function booking(string $ref, string $status = RentalWebBooking::STATUS_PENDING, string $service = RentalWebBooking::SERVICE_RENTAL): RentalWebBooking
    {
        return RentalWebBooking::query()->create([
            'source_reference' => $ref, 'service' => $service, 'first_name' => 'Demo', 'last_name' => 'Guest',
            'product' => 'Demo car', 'quantity' => 1, 'total' => 20, 'status' => $status,
        ]);
    }

    public function test_ticked_pending_bookings_are_marked_complete_in_one_press(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $a = $this->booking('100-1');
        $b = $this->booking('100-2');
        $c = $this->booking('100-3');

        Livewire::test(WebBookings::class)
            ->assertSeeHtml('data-web-booking-tick')
            ->set('selected', [(string) $a->id, (string) $b->id])
            ->assertSeeHtml('data-complete-selected')
            ->call('completeSelected')
            ->assertSet('selected', [])
            ->assertSee('2 bookings marked complete.');

        $this->assertSame(RentalWebBooking::STATUS_COMPLETE, $a->refresh()->status);
        $this->assertNotNull($a->completed_at);
        $this->assertSame(RentalWebBooking::STATUS_COMPLETE, $b->refresh()->status);
        $this->assertSame(RentalWebBooking::STATUS_PENDING, $c->refresh()->status);
    }

    public function test_tick_all_takes_every_pending_booking_the_filters_show_across_pages(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        foreach (range(1, 25) as $i) {
            $this->booking('200-' . $i);
        }
        $limo = $this->booking('300-1', service: RentalWebBooking::SERVICE_LIMOUSINE);
        $done = $this->booking('400-1', RentalWebBooking::STATUS_COMPLETE);

        $page = Livewire::test(WebBookings::class)
            ->set('service', RentalWebBooking::SERVICE_RENTAL)
            ->set('selectPage', true);
        $this->assertCount(20, $page->get('selected'), 'The header box ticks the page in view only.');

        $page->assertSeeHtml('data-select-all-pending')->call('selectAllPending');
        $this->assertCount(25, $page->get('selected'));
        $this->assertNotContains($limo->id, $page->get('selected'));
        $this->assertNotContains($done->id, $page->get('selected'));
    }

    public function test_a_booking_converted_meanwhile_is_left_alone(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $a = $this->booking('500-1');

        $page = Livewire::test(WebBookings::class)->set('selected', [(string) $a->id]);
        $a->update(['status' => RentalWebBooking::STATUS_COMPLETE, 'completed_at' => now()->subDay()]);
        $page->call('completeSelected');

        $this->assertTrue($a->refresh()->completed_at?->lt(now()->subHours(12)), 'Its own completion time was kept.');
    }

    public function test_changing_the_tab_drops_the_ticks_and_view_only_staff_cannot_complete(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $a = $this->booking('600-1');

        Livewire::test(WebBookings::class)
            ->set('selected', [(string) $a->id])
            ->set('tab', 'all')
            ->assertSet('selected', [])
            ->set('tab', RentalWebBooking::STATUS_COMPLETE)
            ->assertDontSeeHtml('data-web-booking-tick');

        $staff = User::factory()->create(['is_admin' => false]);
        $this->grantRead($staff);
        $this->actingAs($staff);

        Livewire::test(WebBookings::class)
            ->assertDontSeeHtml('data-web-booking-tick')
            ->set('selected', [(string) $a->id])
            ->call('completeSelected')
            ->assertForbidden();
        $this->assertSame(RentalWebBooking::STATUS_PENDING, $a->refresh()->status);
    }

    private function grantRead(User $user): void
    {
        \App\Models\Auth\ModelAccess::query()->create([
            'name' => 'test:read', 'model' => 'rental.web_booking', 'group_id' => null,
            'perm_read' => true, 'perm_write' => false, 'perm_create' => false, 'perm_unlink' => false,
        ]);
    }
}
