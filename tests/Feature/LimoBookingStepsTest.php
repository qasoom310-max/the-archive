<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\LimoQueueRows;
use Tests\TestCase;

/**
 * The steps of a trip as the owner asked for them (2026-12-20).
 *
 * "Confirmed" was a step nobody needed: it cost a press, and 349 old trips sat
 * under it unseen. Now a waiting trip is started in one press, Queue holds only
 * what is still to come, and a trip whose day passed without a car and driver
 * stays under All and under Needs car & driver until somebody deals with it.
 */
final class LimoBookingStepsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function trip(string $startAt, string $status): LimoLeg
    {
        $customer = LimoCustomer::query()->create(['name' => 'Travel Desk', 'phone' => '17000000']);
        $booking = LimoBooking::query()->create([
            'reference' => 'BK/' . random_int(10000, 99999),
            'customer_id' => $customer->id,
            'pickup_at' => $startAt,
            'status' => $status,
        ]);

        return LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $booking->id,
            'sequence' => 0,
            'reference' => (string) random_int(10000, 99999),
            'status' => $status,
            'start_at' => $startAt,
            'from_location' => 'Hotel',
            'to_location' => 'Bahrain Airport',
            'rate' => 12, 'net_amount' => 12,
        ]);
    }

    public function test_queue_holds_only_trips_still_to_come(): void
    {
        $earlierToday = $this->trip('2026-12-20 06:00:00', LimoLeg::STATUS_QUEUE);
        $tomorrow = $this->trip('2026-12-21 09:00:00', LimoLeg::STATUS_QUEUE);
        $oldConfirmed = $this->trip('2026-10-14 09:00:00', LimoLeg::STATUS_CONFIRMED);
        $lastWeek = $this->trip('2026-12-12 09:00:00', LimoLeg::STATUS_QUEUE);
        // A trip still carrying the old step, and still to come, is waiting like any other.
        $confirmedAhead = $this->trip('2026-12-25 09:00:00', LimoLeg::STATUS_CONFIRMED);

        $rows = app(LimoQueueRows::class);
        $queued = $rows->query('queue')->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$earlierToday->id, $tomorrow->id, $confirmedAhead->id], $queued);
        $this->assertSame(3, $rows->queueCount());

        // Nothing is lost: the passed ones are still under All.
        $all = $rows->query('all')->pluck('id')->all();
        $this->assertContains($oldConfirmed->id, $all);
        $this->assertContains($lastWeek->id, $all);
    }

    public function test_a_missed_trip_without_car_and_driver_stays_on_the_office_list_but_not_on_the_phone(): void
    {
        $october = $this->trip('2026-10-14 09:00:00', LimoLeg::STATUS_CONFIRMED);

        $rows = app(LimoQueueRows::class);
        $this->assertContains($october->id, $rows->query(LimoQueueRows::TAB_NEEDS_CREW)->pluck('id')->all());
        $this->assertSame(1, $rows->needsCrewCount());

        $rows->everyPastTrip = false;
        $this->assertNotContains($october->id, $rows->query(LimoQueueRows::TAB_NEEDS_CREW)->pluck('id')->all());
    }

    public function test_the_list_has_no_confirmed_tab_and_starts_a_waiting_trip_in_one_press(): void
    {
        $leg = $this->trip('2026-12-21 09:00:00', LimoLeg::STATUS_QUEUE);

        $page = Livewire::test(Bookings::class)->set('tab', 'queue');
        $page->assertDontSee("openTab('confirmed')", false)
            ->assertSee("advanceLeg({$leg->id}, 'active')", false)
            ->assertDontSee("advanceLeg({$leg->id}, 'confirmed')", false);

        // No car or driver yet: the press opens the box that asks for them,
        // and the trip does not move to a step called Confirmed on the way.
        $page->call('advanceLeg', $leg->id, LimoLeg::STATUS_ACTIVE);
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg->fresh()?->status);
        $page->assertSet('assigningId', $leg->id);
    }
}
