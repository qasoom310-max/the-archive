<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Rental\Livewire\OrderForm;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * Booking date rules: the return date must be a later day than pick-up; the
 * pick-up date may be any day, and a past one is noted in the activity log.
 */
final class RentalOrderDatesTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');

        // Bespoke rental screens are ACL-gated; these tests are about the role
        // rules on top of that, so put the user where a granted staff account is.
        $this->grantEveryone('rental.order');
    }

    /** @return array{0: RentalCustomer, 1: Vehicle} */
    private function bookingTargets(): array
    {
        return [
            RentalCustomer::query()->create(['name' => 'Ali']),
            Vehicle::query()->create(['name' => 'Yaris', 'daily_rate' => 10]),
        ];
    }

    /**
     * Anyone who may make an order may give it a past pick-up date (the
     * owner's call, 2026-12-17, reversing the 2026-11-16 limit): orders are
     * often typed in the day after the car went out.
     */
    public function test_anyone_who_makes_orders_can_use_a_past_pickup_date(): void
    {
        $who = [
            'staff' => ['is_admin' => false],
            'plain admin' => ['is_admin' => true],
            'super admin' => ['is_admin' => true, 'is_super_admin' => true],
        ];

        foreach ($who as $label => $attributes) {
            RentalOrder::query()->delete();
            $this->actingAs(User::factory()->create($attributes));
            [$customer, $vehicle] = $this->bookingTargets();

            Livewire::test(OrderForm::class)
                ->set('customer_id', $customer->id)
                ->set('vehicle_id', $vehicle->id)
                ->set('start_date', now()->subDay()->toDateString())
                ->set('end_date', now()->addDay()->toDateString())
                ->set('hired_time', '10:00')
                ->call('save')
                ->assertHasNoErrors();

            $order = RentalOrder::query()->sole();
            $this->assertSame(now()->subDay()->toDateString(), $order->start_date->toDateString(), $label);
        }
    }

    /** The picker no longer stops at today. */
    public function test_the_pickup_date_box_has_no_earliest_day(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $html = Livewire::test(OrderForm::class)->html();

        $this->assertDoesNotMatchRegularExpression('/wire:model\.live="start_date"[^>]*\smin="/', $html);
    }

    /** A past pick-up date is written down with who set it. */
    public function test_a_past_pickup_date_is_noted_in_the_activity_log(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'name' => 'Desk Staff']));
        [$customer, $vehicle] = $this->bookingTargets();
        $past = now()->subDays(2)->toDateString();

        $form = Livewire::test(OrderForm::class)
            ->set('customer_id', $customer->id)
            ->set('vehicle_id', $vehicle->id)
            ->set('start_date', now()->addDay()->toDateString())
            ->set('end_date', now()->addDays(3)->toDateString())
            ->set('hired_time', '10:00')
            ->call('save')
            ->assertHasNoErrors();

        // A pick-up date from today on leaves no such note.
        $this->assertSame(0, ActivityLog::query()->where('description', 'like', 'Pick-up date set in the past%')->count());

        $order = RentalOrder::query()->sole();
        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->set('start_date', $past)
            ->call('save')
            ->assertHasNoErrors();

        $note = ActivityLog::query()->where('description', 'like', 'Pick-up date set in the past%')->sole();
        $this->assertStringContainsString($past, (string) $note->description);
        $this->assertSame('Desk Staff', $note->user_name);

        // Saving again with the same date adds no second note.
        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->set('notes', 'child seat')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(1, ActivityLog::query()->where('description', 'like', 'Pick-up date set in the past%')->count());
    }

    public function test_the_migration_grants_the_via_account_only(): void
    {
        $via = User::factory()->create(['name' => 'via', 'email' => 'someone@wanaan-bh.com']);
        $viaMail = User::factory()->create(['name' => 'Office', 'email' => 'via@wanaan-bh.com']);
        $other = User::factory()->create(['name' => 'Olivia', 'email' => 'olivia@wanaan-bh.com']);

        $migration = require base_path('database/migrations/2026_11_16_100001_add_can_backdate_rentals_to_users.php');
        $migration->up();

        $this->assertTrue($via->refresh()->canBackdateRentals());
        $this->assertTrue($viaMail->refresh()->canBackdateRentals());
        $this->assertFalse($other->refresh()->canBackdateRentals());
    }

    public function test_return_date_must_be_after_pickup(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        [$customer, $vehicle] = $this->bookingTargets();

        // Same day → rejected (return must be a LATER day).
        Livewire::test(OrderForm::class)
            ->set('customer_id', $customer->id)
            ->set('vehicle_id', $vehicle->id)
            ->set('start_date', now()->addDay()->toDateString())
            ->set('end_date', now()->addDay()->toDateString())
            ->set('hired_time', '10:00')
            ->call('save')
            ->assertHasErrors(['end_date']);

        // Return before pick-up → rejected.
        Livewire::test(OrderForm::class)
            ->set('customer_id', $customer->id)
            ->set('vehicle_id', $vehicle->id)
            ->set('start_date', now()->addDays(2)->toDateString())
            ->set('end_date', now()->addDay()->toDateString())
            ->set('hired_time', '10:00')
            ->call('save')
            ->assertHasErrors(['end_date']);

        $this->assertSame(0, RentalOrder::query()->count());
    }

    public function test_a_valid_future_range_saves_for_anyone(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        [$customer, $vehicle] = $this->bookingTargets();

        Livewire::test(OrderForm::class)
            ->set('customer_id', $customer->id)
            ->set('vehicle_id', $vehicle->id)
            ->set('start_date', now()->addDay()->toDateString())
            ->set('end_date', now()->addDays(3)->toDateString())
            ->set('hired_time', '10:00')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(1, RentalOrder::query()->count());
    }
}
