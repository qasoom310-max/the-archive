<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * The Start / Complete buttons at the top of a booking act on the next trip
 * only (the owner, 2026-12-12: completing the first trip of booking 26529
 * closed the trips still to run).
 */
final class LimoBookingOneTripAtATimeTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    /** @param list<array{string, string}> $legs [status, starts in] per trip, in booking order */
    private function make(array $legs): LimoBooking
    {
        $car = new Vehicle();
        $car->forceFill(['name' => 'Lexus ES', 'plate_no' => '11111', 'status' => 'available', 'active' => true])->save();
        $booking = LimoBooking::query()->create([
            'customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co'])->id,
            'fare' => 30 * count($legs), 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $booking->forceFill(['pax_name' => 'Mr Demo', 'requested_by' => 'Office', 'prepared_by' => 'Office'])->saveQuietly();
        foreach ($legs as $i => [$status, $in]) {
            LimoLeg::query()->create([
                'legable_type' => LimoBooking::class, 'legable_id' => $booking->id,
                'sequence' => $i, 'reference' => (string) (26529 + $i), 'status' => $status,
                'start_at' => now()->add($in), 'from_location' => 'Airport', 'to_location' => 'Seef',
                'car_id' => $car->id, 'rate' => 30, 'net_amount' => 30, 'estimated_hours' => 2, 'vehicle_details' => 'Sedan',
            ]);
        }
        $booking->syncStatusFromLegs();

        return $booking->refresh();
    }

    /** @return list<string> */
    private function statuses(LimoBooking $booking): array
    {
        return $booking->legs()->orderBy('sequence')->pluck('status')->all();
    }

    public function test_completing_closes_only_the_running_trip(): void
    {
        $booking = $this->make([
            [LimoLeg::STATUS_ACTIVE, '-2 hours'],
            [LimoLeg::STATUS_ACTIVE, '2 days'],
            [LimoLeg::STATUS_ACTIVE, '4 days'],
        ]);

        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->assertSeeHtml('data-next-step="complete"')
            ->assertSee('Complete trip 26529')
            ->call('complete')
            ->assertSee('Complete trip 26530');

        $this->assertSame([LimoLeg::STATUS_COMPLETED, LimoLeg::STATUS_ACTIVE, LimoLeg::STATUS_ACTIVE], $this->statuses($booking));
        $this->assertSame(LimoBooking::STATUS_ACTIVE, $booking->refresh()->status);
        $this->assertNotNull($booking->legs()->where('reference', '26529')->value('completed_at'));
    }

    public function test_the_earliest_trip_goes_first_even_if_listed_later(): void
    {
        $booking = $this->make([
            [LimoLeg::STATUS_ACTIVE, '3 days'],
            [LimoLeg::STATUS_ACTIVE, '-1 hour'],
        ]);

        Livewire::test(BookingForm::class, ['id' => $booking->id])->call('complete');

        $this->assertSame([LimoLeg::STATUS_ACTIVE, LimoLeg::STATUS_COMPLETED], $this->statuses($booking));
    }

    public function test_starting_starts_only_the_next_trip(): void
    {
        $booking = $this->make([
            [LimoLeg::STATUS_CONFIRMED, '1 hour'],
            [LimoLeg::STATUS_CONFIRMED, '2 days'],
        ]);

        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->assertSee('Start trip 26529')
            ->call('start')
            ->assertHasNoErrors();

        $this->assertSame([LimoLeg::STATUS_ACTIVE, LimoLeg::STATUS_CONFIRMED], $this->statuses($booking));
    }

    public function test_the_repair_reopens_trips_closed_before_their_pick_up(): void
    {
        $booking = $this->make([
            [LimoLeg::STATUS_ACTIVE, '-3 hours'],
            [LimoLeg::STATUS_ACTIVE, '2 days'],
        ]);
        // What the old button did: every open trip completed at once.
        DB::table('limo_legs')->where('legable_id', $booking->id)->update(['status' => 'completed', 'completed_at' => now()]);
        DB::table('limo_legs')->where('reference', '26530')->update(['driver_id' => 7]);

        $migration = require base_path('Modules/Limousine/database/migrations/2026_12_12_950093_reopen_trips_closed_early_on_26529.php');
        $migration->up();

        // The first ran (its time had passed); the second goes back to Active.
        $this->assertSame([LimoLeg::STATUS_COMPLETED, LimoLeg::STATUS_ACTIVE], $this->statuses($booking));
        $this->assertNull($booking->legs()->where('reference', '26530')->value('completed_at'));
        $this->assertSame(LimoBooking::STATUS_ACTIVE, $booking->refresh()->status);
    }
}
