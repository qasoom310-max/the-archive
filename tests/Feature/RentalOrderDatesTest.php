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
 * Booking date rules: the return date must be a later day than pick-up; a
 * past date is for the owner and the people he ticked, and is noted in the
 * activity log.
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
     * A past date is for the owner and the people he ticked (the owner's call,
     * 2026-12-19, taking back the 2026-12-17 opening). Everyone else, the
     * accountant and other admins included, starts from today.
     */
    public function test_only_the_owner_and_a_ticked_person_can_use_a_past_pickup_date(): void
    {
        $may = [
            'owner' => ['is_admin' => true, 'is_super_admin' => true],
            'ticked staff' => ['is_admin' => false, 'can_backdate_rentals' => true],
        ];
        $mayNot = [
            'staff' => ['is_admin' => false],
            'plain admin' => ['is_admin' => true],
            'accountant' => ['is_admin' => true, 'is_accountant' => true],
        ];

        foreach ($may + $mayNot as $who => $attributes) {
            RentalOrder::query()->delete();
            $this->actingAs(User::factory()->create($attributes));
            [$customer, $vehicle] = $this->bookingTargets();

            $form = Livewire::test(OrderForm::class)
                ->set('customer_id', $customer->id)
                ->set('vehicle_id', $vehicle->id)
                ->set('start_date', now()->subDay()->toDateString())
                ->set('end_date', now()->addDay()->toDateString())
                ->set('hired_time', '10:00')
                ->call('save');

            if (isset($may[$who])) {
                $form->assertHasNoErrors();
                $this->assertSame(1, RentalOrder::query()->count(), $who);
            } else {
                $form->assertHasErrors(['start_date']);
                $this->assertSame(0, RentalOrder::query()->count(), $who);
            }
        }
    }

    /** The order's own Date box follows the same rule. */
    public function test_the_order_date_cannot_be_in_the_past_for_staff(): void
    {
        [$customer, $vehicle] = $this->bookingTargets();
        $fill = fn (string $orderDate) => Livewire::test(OrderForm::class)
            ->set('customer_id', $customer->id)
            ->set('vehicle_id', $vehicle->id)
            ->set('order_date', $orderDate)
            ->set('start_date', now()->toDateString())
            ->set('end_date', now()->addDay()->toDateString())
            ->set('hired_time', '10:00')
            ->call('save');

        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $fill(now()->subDay()->toDateString())->assertHasErrors(['order_date']);
        $this->assertSame(0, RentalOrder::query()->count());
        $fill(now()->toDateString())->assertHasNoErrors();
        RentalOrder::query()->delete();

        $this->actingAs(User::factory()->create(['is_admin' => false, 'can_backdate_rentals' => true]));
        $fill(now()->subDay()->toDateString())->assertHasNoErrors();
    }

    /**
     * Keeping a date is not backdating. An order that began last week must
     * still be editable by ordinary staff today; only MOVING a date into the
     * past is held back.
     */
    public function test_an_order_that_already_began_can_still_be_edited_by_staff(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        [$customer, $vehicle] = $this->bookingTargets();

        $began = now()->subDays(5)->toDateString();
        $order = RentalOrder::query()->create([
            'customer_id' => $customer->id, 'vehicle_id' => $vehicle->id,
            'order_date' => $began,
            'start_date' => $began, 'end_date' => now()->addDays(2)->toDateString(),
            'hired_time' => '10:00', 'rate_type' => 'daily', 'rate' => 10,
        ]);

        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->set('notes', 'customer asked for a child seat')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->set('start_date', now()->subDays(9)->toDateString())
            ->call('save')
            ->assertHasErrors(['start_date']);

        $this->assertSame($began, $order->refresh()->start_date->toDateString());
    }

    /** The calendar stops at today for staff, and has no limit for a ticked person. */
    public function test_the_pickup_date_box_starts_at_today_for_staff(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->assertMatchesRegularExpression(
            '/wire:model\.live="start_date"[^>]*\smin="' . now()->toDateString() . '"/',
            Livewire::test(OrderForm::class)->html(),
        );

        $this->actingAs(User::factory()->create(['is_admin' => false, 'can_backdate_rentals' => true]));
        $this->assertDoesNotMatchRegularExpression(
            '/wire:model\.live="start_date"[^>]*\smin="/',
            Livewire::test(OrderForm::class)->html(),
        );
    }

    /** A past pick-up date is written down with who set it. */
    public function test_a_past_pickup_date_is_noted_in_the_activity_log(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'name' => 'Desk Staff', 'can_backdate_rentals' => true]));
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

    /** 2026-12-19: the tick is cleared from everyone and left with Hasan alone. */
    public function test_the_migration_leaves_the_tick_with_hasan_only(): void
    {
        $via = User::factory()->create(['name' => 'via', 'can_backdate_rentals' => true]);
        $hasan = User::factory()->create(['name' => 'Hasan Makhlooq', 'email' => 'someone@wanaan-bh.com']);
        $byMail = User::factory()->create(['name' => 'H. M.', 'email' => 'hasan.fuad@hotmail.com']);
        $otherHassan = User::factory()->create(['name' => 'Hassan Ali']);

        $migration = require base_path('database/migrations/2026_12_19_100001_keep_past_rental_dates_to_hasan.php');
        $migration->up();
        $migration->up();

        $this->assertFalse($via->refresh()->canBackdateRentals());
        $this->assertTrue($hasan->refresh()->canBackdateRentals());
        $this->assertTrue($byMail->refresh()->canBackdateRentals());
        $this->assertFalse($otherHassan->refresh()->canBackdateRentals());
    }

    /** The owner ticks and unticks a person in Settings, nobody else can. */
    public function test_the_owner_switches_the_right_in_settings(): void
    {
        $staff = User::factory()->create(['is_admin' => false]);

        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        Livewire::test(\App\Livewire\Settings\UserManager::class)
            ->assertSeeHtml('data-past-rental-dates')
            ->call('togglePastRentalDates', $staff->id);
        $this->assertTrue($staff->refresh()->canBackdateRentals());

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(\App\Livewire\Settings\UserManager::class)->call('togglePastRentalDates', $staff->id)->assertForbidden();
        $this->assertTrue($staff->refresh()->canBackdateRentals());
    }

    public function test_the_return_time_and_place_are_kept_and_shown(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        [$customer, $vehicle] = $this->bookingTargets();

        Livewire::test(OrderForm::class)
            ->assertSee('Return time')
            ->assertSee('Return location')
            ->set('customer_id', $customer->id)
            ->set('vehicle_id', $vehicle->id)
            ->set('start_date', now()->addDay()->toDateString())
            ->set('end_date', now()->addDays(3)->toDateString())
            ->set('hired_time', '10:00')
            ->set('return_time', '18:30')
            ->set('return_location', 'Airport')
            ->call('save')
            ->assertHasNoErrors();

        $order = RentalOrder::query()->sole();
        $this->assertSame('18:30', $order->getAttribute('return_time'));
        $this->assertSame('Airport', $order->getAttribute('return_location'));

        // Read back on the form, and on the summary the desk sends the customer.
        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->assertSet('return_time', '18:30')
            ->assertSet('return_location', 'Airport');
        $lines = implode("\n", \Modules\Rental\Support\OrderConfirmation::lines($order->refresh()));
        $this->assertStringContainsString('18:30', $lines);
        $this->assertStringContainsString('Return location: Airport', $lines);

        // Both stay optional, but a time must be a time.
        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->set('return_time', 'soon')
            ->call('save')
            ->assertHasErrors(['return_time']);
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
