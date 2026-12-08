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
use Modules\Limousine\Livewire\Invoices;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoBulkInvoice;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Tests\TestCase;

/** The one-off grant letting Prejitha make bulk invoices in Wanaan. */
final class PrejithaBulkInvoiceAccessTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_12_08_100001_let_prejitha_make_bulk_invoices.php';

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
        return app(AccessControl::class)->allows($user->fresh(), 'limousine.invoice', $permission);
    }

    private function prejitha(): User
    {
        $user = User::factory()->create(['name' => 'Prejitha', 'email' => 'prejitha@example.com']);
        app(UserProvisioner::class)->grantApps($user, ['limousine'], StaffRole::Staff);

        return $user;
    }

    private function invoice(LimoCustomer $customer, float $fare): LimoInvoice
    {
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => $fare, 'pax_name' => 'Helen']);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Airport',
            'to_location' => 'Hotel', 'start_at' => '2026-12-01 09:00:00', 'days' => 1,
            'rate' => $fare, 'rate_basis' => 'trip', 'net_amount' => $fare,
        ]);

        return $booking->syncInvoice();
    }

    public function test_she_may_view_and_edit_invoices_but_not_add_or_delete(): void
    {
        Setting::set('company.name', 'Wanaan Car Rental W.L.L');
        $prejitha = $this->prejitha();
        $other = User::factory()->create(['name' => 'Priya', 'email' => 'priya@example.com']);
        $this->assertFalse($this->may($prejitha, Permission::Write));

        $this->runGrant();
        $this->runGrant(); // twice changes nothing

        $this->assertTrue($this->may($prejitha, Permission::Read));
        $this->assertTrue($this->may($prejitha, Permission::Write));
        $this->assertFalse($this->may($prejitha, Permission::Create));
        $this->assertFalse($this->may($prejitha, Permission::Unlink));
        $this->assertFalse($this->may($other, Permission::Write));

        // An edit in Settings → Users neither takes it away nor changes her role.
        $provisioner = app(UserProvisioner::class);
        $provisioner->grantApps($prejitha->fresh(), ['limousine'], StaffRole::Staff);
        $this->assertTrue($this->may($prejitha, Permission::Write));
        $this->assertSame(StaffRole::Staff, $provisioner->roleOf($prejitha->fresh()));
    }

    public function test_she_can_make_a_bulk_invoice(): void
    {
        Setting::set('company.name', 'Wanaan Car Rental W.L.L');
        $prejitha = $this->prejitha();
        $this->runGrant();

        $customer = LimoCustomer::query()->create(['name' => 'Dadabhai Travel', 'type' => 'company']);
        $a = $this->invoice($customer, 40);
        $b = $this->invoice($customer, 60);

        $this->actingAs($prejitha->fresh());
        Livewire::test(Invoices::class)
            ->set('selected', [$a->id, $b->id])
            ->call('createBulk')
            ->assertHasNoErrors()
            ->assertSet('tab', 'bulk');

        $this->assertSame(2, LimoBulkInvoice::query()->firstOrFail()->invoices()->count());
    }

    public function test_nothing_happens_outside_wanaan(): void
    {
        Setting::set('company.name', 'Hashtag Limo');
        $prejitha = $this->prejitha();

        $this->runGrant();

        $this->assertFalse($this->may($prejitha, Permission::Write));
        $this->assertDatabaseMissing('res_groups', ['code' => 'limousine_invoice_editors']);
    }
}
