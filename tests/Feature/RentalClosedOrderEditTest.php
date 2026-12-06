<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Livewire\Settings\UserManager;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Rental\Livewire\OrderForm;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/** A closed rental order: the owner edits it, a named person edits it with a reason, nobody else. */
final class RentalClosedOrderEditTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_12_06_100002_add_can_edit_closed_rentals_to_users.php';

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
        $this->grantEveryone('rental.order');
    }

    private function closedOrder(): RentalOrder
    {
        $order = RentalOrder::query()->create([
            'customer_id' => RentalCustomer::query()->create(['name' => 'Ali'])->id,
            'vehicle_id' => Vehicle::query()->create(['name' => 'Yaris', 'daily_rate' => 10])->id,
            'start_date' => now()->addDay()->toDateString(), 'end_date' => now()->addDays(3)->toDateString(),
            'hired_time' => '10:00', 'rate_type' => 'daily', 'rate' => 10,
        ]);
        $order->forceFill(['state' => RentalOrder::STATE_CLOSED])->save();

        return $order;
    }

    public function test_a_named_person_edits_a_closed_order_only_with_a_reason(): void
    {
        $order = $this->closedOrder();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'can_edit_closed_rentals' => true]));

        $form = Livewire::test(OrderForm::class, ['id' => $order->id])
            ->assertSeeHtml('data-closed-edit-reason')
            ->assertDontSee('only a super-admin can edit it')
            ->set('notes', 'fixed the KM')
            ->call('save')
            ->assertHasErrors(['closedEditReason']);
        $this->assertNull($order->fresh()?->notes);

        $form->set('closedEditReason', 'return KM was typed wrong')->call('save')->assertHasNoErrors();

        $this->assertSame('fixed the KM', $order->fresh()?->notes);
        $this->assertSame(RentalOrder::STATE_CLOSED, $order->fresh()->state);
        $this->assertTrue(ActivityLog::query()->where('description', 'like', '%return KM was typed wrong%')->exists());
    }

    public function test_an_admin_without_the_right_still_cannot(): void
    {
        $order = $this->closedOrder();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->assertSee('only a super-admin can edit it')
            ->set('notes', 'x')
            ->set('closedEditReason', 'just because')
            ->call('save')
            ->assertForbidden();
    }

    public function test_the_owner_edits_without_a_reason(): void
    {
        $order = $this->closedOrder();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->assertDontSeeHtml('data-closed-edit-reason')
            ->set('notes', 'owner note')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('owner note', $order->fresh()?->notes);
    }

    public function test_the_migration_names_via_in_wanaan_only(): void
    {
        $via = User::factory()->create(['name' => 'Via', 'email' => 'v@example.com']);
        $other = User::factory()->create(['name' => 'Vian Ali', 'email' => 'vian@example.com']);

        Setting::set('company.name', 'Hashtag Limo');
        (require base_path(self::MIGRATION))->up();
        $this->assertFalse((bool) $via->fresh()?->can_edit_closed_rentals);

        Setting::set('company.name', 'Wanaan Car Rental W.L.L');
        (require base_path(self::MIGRATION))->up();
        $this->assertTrue((bool) $via->fresh()?->can_edit_closed_rentals);
        $this->assertFalse((bool) $other->fresh()?->can_edit_closed_rentals);
    }

    public function test_the_owner_switches_it_per_person(): void
    {
        $staff = User::factory()->create(['is_admin' => true]);
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        Livewire::test(UserManager::class)->call('toggleClosedRentals', $staff->id);
        $this->assertTrue($staff->fresh()?->canEditClosedRentals());

        $this->actingAs($staff->fresh());
        Livewire::test(UserManager::class)->call('toggleClosedRentals', $staff->id)->assertForbidden();
    }
}
