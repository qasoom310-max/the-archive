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
use Modules\Rental\Livewire\OrderForm;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/** The one-off grant letting Via edit Rent A Car orders in Wanaan. */
final class ViaRentalOrderEditTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_12_06_100001_let_via_change_rental_orders.php';

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
    }

    private function runGrant(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    private function may(User $user, Permission $permission): bool
    {
        return app(AccessControl::class)->allows($user->fresh(), 'rental.order', $permission);
    }

    public function test_via_may_view_and_edit_orders_but_not_delete(): void
    {
        Setting::set('company.name', 'Wanaan Car Rental W.L.L');
        $via = User::factory()->create(['name' => 'Via', 'email' => 'via@example.com']);
        $other = User::factory()->create(['name' => 'Viane', 'email' => 'viane@example.com']);
        $provisioner = app(UserProvisioner::class);
        $provisioner->grantApps($via, ['rental'], StaffRole::Staff);
        $this->assertFalse($this->may($via, Permission::Write));

        $this->runGrant();
        $this->runGrant(); // twice changes nothing

        $this->assertTrue($this->may($via, Permission::Read));
        $this->assertTrue($this->may($via, Permission::Write));
        $this->assertFalse($this->may($via, Permission::Unlink));
        $this->assertFalse($this->may($other, Permission::Write));

        // An edit in Settings → Users neither takes it away nor turns Via into a Supervisor.
        $provisioner->grantApps($via->fresh(), ['rental'], StaffRole::Staff);
        $this->assertTrue($this->may($via, Permission::Write));
        $this->assertSame(StaffRole::Staff, $provisioner->roleOf($via->fresh()));
    }

    public function test_via_can_save_a_change_to_an_open_order(): void
    {
        Setting::set('company.name', 'Wanaan Car Rental W.L.L');
        $via = User::factory()->create(['name' => 'Via', 'email' => 'via@example.com']);
        app(UserProvisioner::class)->grantApps($via, ['rental'], StaffRole::Staff);
        $this->runGrant();

        $order = RentalOrder::query()->create([
            'customer_id' => RentalCustomer::query()->create(['name' => 'Ali'])->id,
            'vehicle_id' => Vehicle::query()->create(['name' => 'Yaris', 'daily_rate' => 10])->id,
            'start_date' => now()->addDay()->toDateString(), 'end_date' => now()->addDays(3)->toDateString(),
            'hired_time' => '10:00', 'rate_type' => 'daily', 'rate' => 10,
        ]);

        $this->actingAs($via->fresh());
        Livewire::test(OrderForm::class, ['id' => $order->id])
            ->set('notes', 'customer asked for a child seat')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('customer asked for a child seat', $order->fresh()?->notes);
    }

    public function test_nothing_happens_outside_wanaan(): void
    {
        Setting::set('company.name', 'Hashtag Limo');
        $via = User::factory()->create(['name' => 'Via', 'email' => 'via@example.com']);

        $this->runGrant();

        $this->assertFalse($this->may($via, Permission::Write));
        $this->assertDatabaseMissing('res_groups', ['code' => 'rental_order_editors']);
    }
}
