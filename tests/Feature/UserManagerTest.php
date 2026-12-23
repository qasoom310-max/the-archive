<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Admin\StaffRole;
use App\Erp\Admin\UserProvisioner;
use App\Erp\Modules\ModuleManager;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Erp\Settings\Setting;
use App\Erp\Tenancy\WorkspaceManager;
use App\Livewire\Settings\UserManager;
use App\Models\Auth\Group;
use App\Models\Auth\ModelAccess;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\WelcomeCredentials;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The admin-only "Users" tab in Settings: create / edit / delete a user with
 * view-only access to chosen apps + databases.
 */
final class UserManagerTest extends TestCase
{
    use DatabaseMigrations;

    private function installPos(): void
    {
        // Installing pos pulls contacts too, so both registries exist.
        app(ModuleManager::class)->install('pos');
    }

    private function mainId(): int
    {
        return (int) app(WorkspaceManager::class)->ensureMain()->id;
    }

    public function test_admin_creates_a_view_only_user_for_the_selected_apps(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->installPos();

        Livewire::test(UserManager::class)
            ->set('name', 'Cashier One')
            ->set('email', 'cashier1@example.com')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'cashier1@example.com')->firstOrFail();
        $this->assertFalse($user->isAdmin());

        $group = Group::query()->where('code', 'user:' . $user->getKey())->firstOrFail();
        $this->assertTrue($user->groups()->whereKey($group->id)->exists());

        $access = app(AccessControl::class);
        $this->assertTrue($access->allows($user, 'pos.order', Permission::Read));
        $this->assertFalse($access->allows($user, 'pos.order', Permission::Write));
        $this->assertFalse($access->allows($user, 'pos.order', Permission::Create));
        $this->assertFalse($access->allows($user, 'pos.order', Permission::Unlink));

        $this->assertSame(0, ModelAccess::query()->where('group_id', $group->id)
            ->where(function ($q): void {
                $q->where('perm_write', true)->orWhere('perm_create', true)->orWhere('perm_unlink', true);
            })->count());
    }

    public function test_user_only_gets_access_to_the_granted_apps(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->installPos();

        Livewire::test(UserManager::class)
            ->set('name', 'Pos Only')
            ->set('email', 'posonly@example.com')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'posonly@example.com')->firstOrFail();
        $access = app(AccessControl::class);

        $this->assertTrue($access->allows($user, 'pos.order', Permission::Read));
        $this->assertFalse($access->allows($user, 'contacts.partner', Permission::Read));
    }

    public function test_create_requires_at_least_one_database(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(UserManager::class)
            ->set('name', 'No DB')
            ->set('email', 'nodb@example.com')
            ->set('workspaces', [])
            ->call('save')
            ->assertHasErrors(['workspaces']);

        $this->assertSame(0, User::query()->where('email', 'nodb@example.com')->count());
    }

    public function test_non_admin_cannot_use_the_manager(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        Livewire::test(UserManager::class)->assertForbidden();
    }

    public function test_validation_requires_name_email_and_password(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(UserManager::class)
            ->set('name', '')
            ->set('email', 'not-an-email')
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasErrors(['name' => 'required', 'email' => 'email']);
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        User::factory()->create(['email' => 'taken@example.com']);

        Livewire::test(UserManager::class)
            ->set('name', 'Dupe')
            ->set('email', 'taken@example.com')
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasErrors(['email']);
    }

    public function test_edit_updates_name_and_rewrites_app_grants(): void
    {
        // Super admin actor: editing is OTP-gated only for regular admins
        // (that path is covered by SuperAdminTest); here we test the edit logic.
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        $this->installPos();

        Livewire::test(UserManager::class)
            ->set('name', 'Editable')
            ->set('email', 'edit@example.com')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId()])
            ->call('save');

        $user = User::query()->where('email', 'edit@example.com')->firstOrFail();
        $access = app(AccessControl::class);
        $this->assertTrue($access->allows($user, 'pos.order', Permission::Read));

        Livewire::test(UserManager::class)
            ->call('editUser', $user->getKey())
            ->assertSet('editingId', $user->getKey())
            ->assertSet('name', 'Editable')
            ->assertSet('apps', ['pos'])
            ->set('name', 'Renamed')
            ->set('apps', []) // drop POS access
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('editingId', null);

        $user->refresh();
        $this->assertSame('Renamed', $user->name);
        $this->assertFalse($access->allows($user->fresh(), 'pos.order', Permission::Read));
    }

    public function test_edit_keeps_password_when_left_blank(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        Livewire::test(UserManager::class)
            ->set('name', 'Keeper')
            ->set('email', 'keep@example.com')
            ->set('workspaces', [$this->mainId()])
            ->call('save');

        $user = User::query()->where('email', 'keep@example.com')->firstOrFail();
        $originalHash = (string) $user->password;

        Livewire::test(UserManager::class)
            ->call('editUser', $user->getKey())
            ->set('name', 'Keeper Two')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($originalHash, (string) $user->fresh()?->password);
    }

    public function test_can_delete_a_non_last_admin_but_not_yourself(): void
    {
        $me = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $other = User::factory()->create(['is_admin' => true]);
        $this->actingAs($me);

        // Deleting myself is blocked.
        Livewire::test(UserManager::class)->call('deleteUser', $me->getKey());
        $this->assertNotNull(User::query()->find($me->getKey()));

        // Deleting another admin (not the last) is allowed.
        Livewire::test(UserManager::class)->call('deleteUser', $other->getKey());
        $this->assertNull(User::query()->find($other->getKey()));
    }

    public function test_delete_removes_a_staff_user_and_their_group(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        $this->installPos();

        Livewire::test(UserManager::class)
            ->set('name', 'Temp Staff')
            ->set('email', 'temp@example.com')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId()])
            ->call('save');

        $user = User::query()->where('email', 'temp@example.com')->firstOrFail();
        $groupId = (int) Group::query()->where('code', 'user:' . $user->getKey())->value('id');

        Livewire::test(UserManager::class)->call('deleteUser', $user->getKey());

        $this->assertNull(User::query()->find($user->getKey()));
        $this->assertNull(Group::query()->find($groupId));
        $this->assertSame(0, ModelAccess::query()->where('group_id', $groupId)->count());
    }

    public function test_pausing_a_user_kills_their_session_and_marks_them_paused(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        $target = User::factory()->create(['is_admin' => false]);

        DB::table('sessions')->insert([
            'id' => 'fake-session-id',
            'user_id' => $target->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => base64_encode('x'),
            'last_activity' => time(),
        ]);

        Livewire::test(UserManager::class)
            ->call('togglePause', $target->getKey())
            ->assertSet('otpOpen', false);

        $target->refresh();
        $this->assertTrue($target->isPaused());
        $this->assertNotNull($target->paused_at);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $target->getKey())->count());
    }

    public function test_unpausing_a_user_restores_their_account(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        $target = User::factory()->create(['is_admin' => false, 'is_paused' => true, 'paused_at' => now()]);

        Livewire::test(UserManager::class)->call('togglePause', $target->getKey());

        $target->refresh();
        $this->assertFalse($target->isPaused());
        $this->assertNull($target->paused_at);
    }

    public function test_an_admin_cannot_pause_themselves(): void
    {
        $me = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($me);

        Livewire::test(UserManager::class)->call('togglePause', $me->getKey());

        $this->assertFalse((bool) $me->fresh()?->is_paused);
    }

    public function test_admin_can_create_a_full_admin_user(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->installPos();

        Livewire::test(UserManager::class)
            ->set('name', 'New Admin')
            ->set('email', 'newadmin@example.com')
            ->set('role', 'admin')
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'newadmin@example.com')->firstOrFail();
        $this->assertTrue($user->isAdmin());
        $this->assertFalse($user->isSuperAdmin());

        // An admin bypasses the ACL — no per-user access group is created.
        $this->assertNull(Group::query()->where('code', 'user:' . $user->getKey())->first());
    }

    /**
     * An Administrator can be narrowed to specific apps instead of every
     * app — still FULL access (incl. delete) to the ones ticked, real
     * denial (not just a hidden menu) outside them.
     */
    public function test_a_scoped_administrator_gets_full_access_to_only_the_ticked_apps(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->installPos();
        app(ModuleManager::class)->install('rental');

        Livewire::test(UserManager::class)
            ->set('name', 'Scoped Admin')
            ->set('email', 'scopedadmin@example.com')
            ->set('role', 'admin')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'scopedadmin@example.com')->firstOrFail();
        $this->assertTrue($user->isAdmin());
        $this->assertSame(['pos'], $user->admin_apps);

        $access = app(AccessControl::class);
        $this->assertTrue($access->allows($user, 'pos.order', Permission::Read));
        $this->assertTrue($access->allows($user, 'pos.order', Permission::Write));
        $this->assertTrue($access->allows($user, 'pos.order', Permission::Create));
        $this->assertTrue($access->allows($user, 'pos.order', Permission::Unlink));
        $this->assertFalse($access->allows($user, 'rental.invoice', Permission::Read));
    }

    /** Leaving the checklist empty for an Administrator keeps today's default: every app. */
    public function test_an_administrator_with_no_ticked_apps_still_gets_every_app(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->installPos();
        app(ModuleManager::class)->install('rental');

        Livewire::test(UserManager::class)
            ->set('name', 'Unscoped Admin')
            ->set('email', 'unscopedadmin@example.com')
            ->set('role', 'admin')
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'unscopedadmin@example.com')->firstOrFail();
        $this->assertNull($user->admin_apps);

        $access = app(AccessControl::class);
        $this->assertTrue($access->allows($user, 'pos.order', Permission::Read));
        $this->assertTrue($access->allows($user, 'rental.invoice', Permission::Read));
    }

    /** Editing a scoped admin's ticked apps replaces the scope, not adds to it. */
    public function test_editing_a_scoped_administrators_apps_replaces_the_scope(): void
    {
        // A regular admin editing another user needs an emailed OTP code
        // (see ConfirmsWithEmailOtp) — a super admin is exempt, so the actor
        // here is one, to exercise the scoping logic directly.
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        $this->installPos();
        app(ModuleManager::class)->install('rental');

        Livewire::test(UserManager::class)
            ->set('name', 'Scope Me')
            ->set('email', 'scopeme@example.com')
            ->set('role', 'admin')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId()])
            ->call('save');

        $user = User::query()->where('email', 'scopeme@example.com')->firstOrFail();
        $this->assertSame(['pos'], $user->fresh()?->admin_apps);

        Livewire::test(UserManager::class)
            ->call('editUser', $user->getKey())
            ->assertSet('apps', ['pos'])
            ->set('apps', ['rental'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['rental'], $user->fresh()?->admin_apps);

        $access = app(AccessControl::class);
        $this->assertFalse($access->allows($user->fresh(), 'pos.order', Permission::Read));
        $this->assertTrue($access->allows($user->fresh(), 'rental.invoice', Permission::Read));
    }

    /** The owner tier is a strict superset — never narrowed, even if the column were set. */
    public function test_a_super_admin_is_never_scoped(): void
    {
        $owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'admin_apps' => ['pos']]);

        $this->assertTrue(app(AccessControl::class)->allows($owner, 'rental.invoice', Permission::Read));
        $this->assertNull($owner->adminAppScope());
    }

    public function test_edit_can_promote_a_staff_user_to_admin(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        $this->installPos();

        Livewire::test(UserManager::class)
            ->set('name', 'Promote Me')
            ->set('email', 'promote@example.com')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId()])
            ->call('save');

        $user = User::query()->where('email', 'promote@example.com')->firstOrFail();
        $this->assertFalse($user->isAdmin());

        Livewire::test(UserManager::class)
            ->call('editUser', $user->getKey())
            ->assertSet('role', 'staff')
            ->set('role', 'admin')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($user->fresh()?->isAdmin());
    }

    public function test_edit_loads_a_super_admins_real_role_and_can_change_it(): void
    {
        $owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $target = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($owner);

        // The role picker now owns every tier — it loads the target's REAL role
        // and another super admin can change it.
        Livewire::test(UserManager::class)
            ->call('editUser', $target->getKey())
            ->assertSet('role', 'super')
            ->set('role', 'staff')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($target->fresh()?->isSuperAdmin());
        $this->assertFalse($target->fresh()?->isAdmin());
    }

    public function test_the_last_super_admin_cannot_be_demoted(): void
    {
        // Only ONE super admin exists — demoting them would lock the owner tier
        // out of the database, so the role change is refused (tier kept).
        $owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($owner);

        // Someone else must be admin so `owner` isn't also the last admin.
        User::factory()->create(['is_admin' => true]);

        Livewire::test(UserManager::class)
            ->call('editUser', $owner->getKey())
            ->set('role', 'staff')
            ->call('save');

        $this->assertTrue($owner->fresh()?->isSuperAdmin());
    }

    public function test_a_supervisor_can_view_add_and_edit_but_not_delete(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->installPos();

        Livewire::test(UserManager::class)
            ->set('name', 'Shift Lead')
            ->set('email', 'lead@example.com')
            ->set('role', 'supervisor')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'lead@example.com')->firstOrFail();
        $acl = app(AccessControl::class);

        $this->assertFalse($user->isAdmin());
        $this->assertTrue($acl->allows($user, 'pos.order', Permission::Read));
        $this->assertTrue($acl->allows($user, 'pos.order', Permission::Write));
        $this->assertTrue($acl->allows($user, 'pos.order', Permission::Create));
        $this->assertFalse($acl->allows($user, 'pos.order', Permission::Unlink), 'A supervisor must never be able to delete.');
    }

    public function test_editing_reads_back_the_supervisor_role_and_can_demote_to_staff(): void
    {
        // Super admin actor: editing is OTP-gated for a regular admin (covered
        // by SuperAdminTest); here we're testing the role logic itself.
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        $this->installPos();

        Livewire::test(UserManager::class)
            ->set('name', 'Shift Lead')
            ->set('email', 'lead@example.com')
            ->set('role', 'supervisor')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId()])
            ->call('save');

        $user = User::query()->where('email', 'lead@example.com')->firstOrFail();

        // Supervisor isn't a column — it's the shape of the ACL rules. The edit
        // form must still read it back correctly.
        Livewire::test(UserManager::class)
            ->call('editUser', $user->getKey())
            ->assertSet('role', 'supervisor')
            ->set('role', 'staff')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse(app(AccessControl::class)->allows($user->fresh(), 'pos.order', Permission::Write));
    }

    public function test_an_accountant_may_confirm_payments_and_is_not_an_admin(): void
    {
        // Owner-only to assign (it was an owner-only toggle before).
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        $this->installPos();

        Livewire::test(UserManager::class)
            ->set('name', 'Book Keeper')
            ->set('email', 'books@example.com')
            ->set('role', 'accountant')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'books@example.com')->firstOrFail();

        $this->assertTrue($user->isAccountant());
        $this->assertTrue($user->canConfirmPayments());
        $this->assertFalse($user->isAdmin());
        // Supervisor-level access to the apps they were granted (add/edit,
        // never delete), plus the payment-confirmation power above.
        $this->assertTrue(app(AccessControl::class)->allows($user, 'pos.order', Permission::Read));
        $this->assertTrue(app(AccessControl::class)->allows($user, 'pos.order', Permission::Write));
        $this->assertTrue(app(AccessControl::class)->allows($user, 'pos.order', Permission::Create));
        $this->assertFalse(app(AccessControl::class)->allows($user, 'pos.order', Permission::Unlink));
    }

    public function test_a_regular_admin_cannot_assign_the_owner_only_roles(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => false]));
        $this->installPos();

        foreach (['accountant', 'super'] as $role) {
            Livewire::test(UserManager::class)
                ->set('name', 'Sneaky ' . $role)
                ->set('email', $role . '@example.com')
                ->set('role', $role)
                ->set('workspaces', [$this->mainId()])
                ->call('save')
                ->assertHasErrors('role');

            $this->assertSame(0, User::query()->where('email', $role . '@example.com')->count());
        }
    }

    public function test_the_roles_a_super_admin_can_assign_include_every_tier(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        $roles = Livewire::test(UserManager::class)->viewData('roleOptions');
        $values = array_map(static fn (StaffRole $r): string => $r->value, $roles);

        $this->assertSame(['staff', 'supervisor', 'accountant', 'admin', 'super'], $values);

        // A regular admin sees only the three they may hand out.
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => false]));
        $roles = Livewire::test(UserManager::class)->viewData('roleOptions');
        $values = array_map(static fn (StaffRole $r): string => $r->value, $roles);

        $this->assertSame(['staff', 'supervisor', 'admin'], $values);
    }

    /**
     * Login always checks Main first — there is no cookie yet to route a
     * brand-new browser session anywhere else. An account granted app access
     * ONLY in a tenant workspace still needs a row on Main to sign in with,
     * even though that row must hold none of Main's own app access. Before
     * the fix, `provision()` skipped Main entirely whenever it wasn't ticked,
     * so an account like this could never authenticate at all — every new
     * hire whose owner (reasonably) ticked only their own business's
     * database got "these credentials do not match our records," forever.
     */
    public function test_user_is_provisioned_into_the_selected_databases_but_still_gets_a_bare_login_row_on_main(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['is_admin' => true, 'email' => 'admin@kaleem.test']);
        $this->actingAs($admin);
        $this->installPos();

        $workspace = app(WorkspaceManager::class)->provision('Branch Two', $admin, ['contacts', 'pos']);

        // Tenant ONLY — Main is NOT ticked as a database to view.
        Livewire::test(UserManager::class)
            ->set('name', 'Branch Cashier')
            ->set('email', 'branch@example.com')
            ->set('apps', ['pos'])
            ->set('workspaces', [$workspace->id])
            ->call('save')
            ->assertHasNoErrors();

        // A row exists on Main — otherwise the account could never sign in —
        // but it carries no admin flag and no Main app grants whatsoever.
        $mainUser = User::query()->where('email', 'branch@example.com')->first();
        $this->assertNotNull($mainUser);
        $this->assertFalse($mainUser->isAdmin());
        $this->assertNull($mainUser->home_workspace_id);
        $this->assertFalse(app(AccessControl::class)->allows($mainUser, 'pos.order', Permission::Read));

        // The password just emailed to them actually signs them in on Main.
        Notification::assertSentOnDemand(WelcomeCredentials::class, function (WelcomeCredentials $mail) use ($mainUser): bool {
            return Hash::check($mail->password, (string) $mainUser->password);
        });

        // And present in the tenant DB with the view-only grant, as before.
        app(WorkspaceManager::class)->withTenant((string) $workspace->databasePath(), function (): void {
            $tenantUser = User::query()->where('email', 'branch@example.com')->first();
            $this->assertNotNull($tenantUser);
            $this->assertFalse($tenantUser->isAdmin());
            $this->assertTrue(app(AccessControl::class)->allows($tenantUser, 'pos.order', Permission::Read));
            $this->assertFalse(app(AccessControl::class)->allows($tenantUser, 'pos.order', Permission::Write));
        });
    }

    // ── The app list follows the database's business type ────────────────────

    public function test_the_app_checklist_only_offers_apps_this_business_type_runs(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('pos');
        app(ModuleManager::class)->install('rental');

        // A café runs POS; it does NOT run Rent A Car.
        Setting::set('company.business_type', 'cafe');

        $apps = Livewire::test(UserManager::class)->viewData('appModules');
        $names = collect($apps)->pluck('name')->all();

        $this->assertContains('pos', $names);
        $this->assertNotContains('rental', $names, 'Rent A Car must not be offered on a café database.');
    }

    /**
     * Ticking a rental workspace in the "Databases this user can access"
     * list must surface ITS apps (Rent A Car) even though Main — a café —
     * never runs them, so the admin can actually grant them.
     */
    public function test_ticking_a_database_surfaces_the_apps_it_runs(): void
    {
        $owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($owner);
        app(ModuleManager::class)->install('pos');
        Setting::set('company.business_type', 'cafe');

        $workspace = app(WorkspaceManager::class)->provision('Rental Co', $owner, ['rental']);
        app(WorkspaceManager::class)->withTenant((string) $workspace->databasePath(), static function (): void {
            Setting::set('company.business_type', 'rental');
        });

        $component = Livewire::test(UserManager::class);

        // Nothing ticked yet: Main's own list only (POS, no Rent A Car).
        $names = collect($component->viewData('appModules'))->pluck('name')->all();
        $this->assertContains('pos', $names);
        $this->assertNotContains('rental', $names);

        // Tick the rental workspace: its apps join the list.
        $names = collect(
            $component->set('workspaces', [$this->mainId(), (int) $workspace->id])
                ->viewData('appModules')
        )->pluck('name')->all();
        $this->assertContains('pos', $names, 'Main is still ticked, so its apps stay offered.');
        $this->assertContains('rental', $names, 'The ticked rental workspace\'s app must now be offered.');

        // Untick Main, keep only the rental workspace: only its own apps.
        $names = collect(
            $component->set('workspaces', [(int) $workspace->id])
                ->viewData('appModules')
        )->pluck('name')->all();
        $this->assertNotContains('pos', $names, 'POS is not installed on the rental workspace.');
        $this->assertContains('rental', $names);
    }

    public function test_a_grant_for_an_app_the_business_type_hides_creates_no_access(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('pos');
        app(ModuleManager::class)->install('rental');
        Setting::set('company.business_type', 'cafe');

        // Even a crafted payload ticking the hidden app grants nothing for it.
        Livewire::test(UserManager::class)
            ->set('name', 'Cafe Staff')
            ->set('email', 'cafestaff@example.com')
            ->set('apps', ['pos', 'rental'])
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'cafestaff@example.com')->firstOrFail();
        $acl = app(AccessControl::class);

        $this->assertTrue($acl->allows($user, 'pos.order', Permission::Read));
        $this->assertFalse($acl->allows($user, 'rental.vehicle', Permission::Read));

        // …and the dine-in models a café DOESN'T use are still granted (they're
        // part of its preset) while a model hidden by feature is not: pos.floor
        // is Restaurant-only, so a RETAIL database would drop it.
        $this->assertTrue($acl->allows($user, 'pos.floor', Permission::Read));
    }

    public function test_grants_are_scoped_per_database_by_each_ones_business_type(): void
    {
        $owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'email' => 'owner@erp.test']);
        $this->actingAs($owner);
        app(ModuleManager::class)->install('pos');

        // Main is a café; the tenant is a rental company. One tick-box, two
        // databases — each gets grants matching ITS OWN type.
        Setting::set('company.business_type', 'cafe');
        $workspace = app(WorkspaceManager::class)->provision('Rental Co', $owner, ['pos']);

        app(WorkspaceManager::class)->withTenant((string) $workspace->databasePath(), static function (): void {
            Setting::set('company.business_type', 'rental');
        });

        Livewire::test(UserManager::class)
            ->set('name', 'Shared Staff')
            ->set('email', 'shared@example.com')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId(), (int) $workspace->id])
            ->call('save')
            ->assertHasNoErrors();

        // Main (café) → POS access.
        $mainUser = User::query()->where('email', 'shared@example.com')->firstOrFail();
        $this->assertTrue(app(AccessControl::class)->allows($mainUser, 'pos.order', Permission::Read));

        // Tenant (rental) → the same tick granted NO POS access, because a
        // rental company doesn't run POS.
        app(WorkspaceManager::class)->withTenant((string) $workspace->databasePath(), function (): void {
            $tenantUser = User::query()->where('email', 'shared@example.com')->firstOrFail();
            $this->assertFalse(app(AccessControl::class)->allows($tenantUser, 'pos.order', Permission::Read));
        });
    }

    // ── Adding users from INSIDE a workspace (no trip back to Main) ──────────

    // ── An existing account can be given (or lose) other databases ──────────

    /** The owner on Main, a POS workspace, and an accountant made for that workspace alone. */
    private function accountantInOneWorkspace(bool $locked): Workspace
    {
        Notification::fake();
        $owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'email' => 'owner@erp.test']);
        $this->actingAs($owner);
        $this->installPos();

        $workspace = app(WorkspaceManager::class)->provision('Kaleem', $owner, ['contacts', 'pos']);

        if ($locked) {
            app(UserProvisioner::class)->provisionLocked(
                'Prejith', 'account@wanaan.test', 'secret-pass', (int) $workspace->id, StaffRole::Accountant, ['pos'],
            );
        } else {
            app(UserProvisioner::class)->provision(
                'Prejith', 'account@wanaan.test', 'secret-pass', ['pos'], [(int) $workspace->id], StaffRole::Accountant,
            );
        }

        return $workspace;
    }

    public function test_editing_on_main_shows_the_databases_role_and_apps_the_account_really_has(): void
    {
        $workspace = $this->accountantInOneWorkspace(locked: false);
        $user = User::query()->where('email', 'account@wanaan.test')->firstOrFail();

        // Main only holds a login row; the real accountant lives in Kaleem.
        Livewire::test(UserManager::class)
            ->call('editUser', $user->id)
            ->assertSet('workspaces', [(int) $workspace->id])
            ->assertSet('role', StaffRole::Accountant->value)
            ->assertSet('apps', ['pos']);
    }

    public function test_an_account_made_for_one_workspace_can_be_given_main_too(): void
    {
        $workspace = $this->accountantInOneWorkspace(locked: false);
        $user = User::query()->where('email', 'account@wanaan.test')->firstOrFail();

        Livewire::test(UserManager::class)
            ->call('editUser', $user->id)
            ->set('workspaces', [$this->mainId(), (int) $workspace->id])
            ->call('save')
            ->assertHasNoErrors();

        $main = User::query()->where('email', 'account@wanaan.test')->firstOrFail();
        $this->assertTrue($main->isAccountant());
        $this->assertTrue(app(AccessControl::class)->allows($main, 'pos.order', Permission::Read));

        // At sign-in they now choose between both databases.
        $ids = app(WorkspaceManager::class)->accessibleFor($main)->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->mainId(), (int) $workspace->id], $ids);

        // Kaleem keeps its copy.
        app(WorkspaceManager::class)->withTenant((string) $workspace->databasePath(), function (): void {
            $this->assertTrue(User::query()->where('email', 'account@wanaan.test')->firstOrFail()->isAccountant());
        });
    }

    public function test_a_locked_account_given_another_database_is_unlocked(): void
    {
        $workspace = $this->accountantInOneWorkspace(locked: true);
        $user = User::query()->where('email', 'account@wanaan.test')->firstOrFail();
        $this->assertSame((int) $workspace->id, $user->homeWorkspaceId());

        Livewire::test(UserManager::class)
            ->call('editUser', $user->id)
            // The role shown is the one it holds in Kaleem, not the Main shell's.
            ->assertSet('role', StaffRole::Accountant->value)
            ->assertSet('workspaces', [(int) $workspace->id])
            ->set('workspaces', [$this->mainId(), (int) $workspace->id])
            ->call('save')
            ->assertHasNoErrors();

        $main = User::query()->where('email', 'account@wanaan.test')->firstOrFail();
        $this->assertNull($main->homeWorkspaceId());
        $this->assertTrue(app(AccessControl::class)->allows($main, 'pos.order', Permission::Read));

        app(WorkspaceManager::class)->withTenant((string) $workspace->databasePath(), function (): void {
            $this->assertNull(User::query()->where('email', 'account@wanaan.test')->firstOrFail()->homeWorkspaceId());
        });
    }

    public function test_a_locked_account_left_on_its_one_database_stays_locked(): void
    {
        $workspace = $this->accountantInOneWorkspace(locked: true);
        $user = User::query()->where('email', 'account@wanaan.test')->firstOrFail();

        Livewire::test(UserManager::class)
            ->call('editUser', $user->id)
            ->call('save')
            ->assertHasNoErrors();

        $main = User::query()->where('email', 'account@wanaan.test')->firstOrFail();
        $this->assertSame((int) $workspace->id, $main->homeWorkspaceId());
        $this->assertFalse($main->isAccountant(), 'Main stays a bare login row.');
    }

    public function test_unticking_a_database_takes_the_account_out_of_it(): void
    {
        $workspace = $this->accountantInOneWorkspace(locked: false);
        $user = User::query()->where('email', 'account@wanaan.test')->firstOrFail();

        // First give them Main as well, then take Kaleem away.
        Livewire::test(UserManager::class)->call('editUser', $user->id)
            ->set('workspaces', [$this->mainId(), (int) $workspace->id])->call('save');

        Livewire::test(UserManager::class)->call('editUser', $user->id)
            ->set('workspaces', [$this->mainId()])->call('save')->assertHasNoErrors();

        app(WorkspaceManager::class)->withTenant((string) $workspace->databasePath(), function (): void {
            $this->assertNull(User::query()->where('email', 'account@wanaan.test')->first());
        });

        // Kaleem again, without Main: Main is left a login row only.
        Livewire::test(UserManager::class)->call('editUser', $user->id)
            ->set('workspaces', [(int) $workspace->id])->call('save')->assertHasNoErrors();

        $main = User::query()->where('email', 'account@wanaan.test')->firstOrFail();
        $this->assertFalse($main->hasGrantedAccess());
        $this->assertFalse(app(AccessControl::class)->allows($main, 'pos.order', Permission::Read));
        $this->assertSame([(int) $workspace->id], app(WorkspaceManager::class)->accessibleFor($main)->pluck('id')->all());
    }

    public function test_editing_needs_at_least_one_database(): void
    {
        $this->accountantInOneWorkspace(locked: false);
        $user = User::query()->where('email', 'account@wanaan.test')->firstOrFail();

        Livewire::test(UserManager::class)->call('editUser', $user->id)
            ->set('workspaces', [])->call('save')
            ->assertHasErrors(['workspaces' => 'min']);
    }

    /**
     * Provision a workspace, then run the callback with the request switched
     * INTO it (default connection = that tenant), acting as its admin — the
     * state an admin is in after picking a database from "My database".
     *
     * @param  Closure(Workspace): void  $callback
     */
    private function insideWorkspace(Closure $callback): Workspace
    {
        $owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'email' => 'owner@erp.test']);
        $this->actingAs($owner);

        $workspace = app(WorkspaceManager::class)->provision('Kaleem', $owner, ['pos']);

        app(WorkspaceManager::class)->withTenant((string) $workspace->databasePath(), function () use ($callback, $workspace, $owner): void {
            // The tenancy middleware rebinds auth to the tenant copy (by email).
            $tenantOwner = User::query()->where('email', $owner->email)->first();
            $this->assertNotNull($tenantOwner);

            // `seedAdmins` copies admins but not the super-admin tier — make the
            // tenant copy the owner it represents, so these tests exercise the
            // workspace user CRUD directly (the regular-admin email-OTP gate on
            // edit/delete is covered by SuperAdminTest).
            $tenantOwner->is_super_admin = true;
            $tenantOwner->save();

            $this->actingAs($tenantOwner);

            $callback($workspace);
        });

        return $workspace;
    }

    protected function tearDown(): void
    {
        $dir = storage_path('app/workspaces');
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.sqlite') ?: [] as $file) {
                @unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_a_shared_accounts_app_access_can_be_set_from_inside_a_workspace(): void
    {
        // The reason this exists: an app the workspace runs but Main does not
        // (Rent A Car in a rental database) can never be ticked on Main - its
        // checklist only offers what Main's own business type runs. So the
        // grant has to be makeable from inside the database it applies to.
        $this->insideWorkspace(function (): void {
            $shared = User::factory()->create([
                'name' => 'Shared Accountant',
                'email' => 'shared@example.com',
                'is_admin' => false,
                'home_workspace_id' => null,   // global: managed on Main
            ]);

            Livewire::test(UserManager::class)
                ->assertSee('Edit access')
                ->call('editUser', $shared->getKey())
                ->assertSet('editingGlobal', true)
                ->set('apps', ['pos'])
                ->call('save')
                ->assertHasNoErrors();

            $group = Group::query()->where('code', 'user:' . $shared->getKey())->first();
            $this->assertNotNull($group, 'The grant is written in THIS database.');
            $this->assertTrue($shared->fresh()?->groups()->whereKey($group->id)->exists());

            $models = ModelAccess::query()->where('group_id', $group->id)->pluck('model');
            $this->assertNotEmpty($models);
            $this->assertTrue($models->every(static fn (string $m): bool => str_starts_with($m, 'pos.')));
            $this->assertTrue(ModelAccess::query()->where('group_id', $group->id)->where('perm_read', true)->exists());
            $this->assertFalse(ModelAccess::query()->where('group_id', $group->id)->where('perm_write', true)->exists());
        });
    }

    public function test_a_shared_accounts_pause_can_be_toggled_from_inside_a_workspace(): void
    {
        // Unlike Edit/Delete, Pause is not an identity edit - it blocks an
        // account's access to THIS database, so it must not require a trip to
        // Main even for a global (shared) account, admin or not.
        $this->insideWorkspace(function (): void {
            $sharedStaff = User::factory()->create([
                'name' => 'Shared Staff',
                'email' => 'shared-staff@example.com',
                'is_admin' => false,
                'home_workspace_id' => null,
            ]);
            $sharedAdmin = User::factory()->create([
                'name' => 'Shared Admin',
                'email' => 'shared-admin@example.com',
                'is_admin' => true,
                'home_workspace_id' => null,
            ]);

            Livewire::test(UserManager::class)
                ->call('togglePause', $sharedStaff->getKey())
                ->assertSet('otpOpen', false);
            $this->assertTrue($sharedStaff->fresh()?->isPaused());

            Livewire::test(UserManager::class)
                ->call('togglePause', $sharedAdmin->getKey())
                ->assertSet('otpOpen', false);
            $this->assertTrue($sharedAdmin->fresh()?->isPaused());

            // Unpause round-trips the same way.
            Livewire::test(UserManager::class)->call('togglePause', $sharedStaff->getKey());
            $this->assertFalse($sharedStaff->fresh()?->isPaused());
        });
    }

    public function test_a_shared_accounts_name_email_and_role_are_left_to_main(): void
    {
        $this->insideWorkspace(function (): void {
            $shared = User::factory()->create([
                'name' => 'Shared Accountant',
                'email' => 'shared@example.com',
                'is_admin' => false,
                'is_accountant' => true,
                'home_workspace_id' => null,
            ]);

            Livewire::test(UserManager::class)
                ->call('editUser', $shared->getKey())
                ->assertSet('editingGlobal', true)
                ->set('name', 'Renamed Here')
                ->set('email', 'elsewhere@example.com')
                ->set('role', StaffRole::SuperAdmin->value)
                ->set('apps', ['pos'])
                ->call('save')
                ->assertHasNoErrors();

            $fresh = $shared->fresh();
            $this->assertSame('Shared Accountant', (string) $fresh?->name);
            $this->assertSame('shared@example.com', (string) $fresh?->email);
            $this->assertFalse((bool) $fresh?->is_super_admin);
            $this->assertTrue((bool) $fresh?->is_accountant);
        });
    }

    public function test_a_shared_accounts_copy_can_be_removed_from_inside_a_workspace(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'email' => 'owner@erp.test']);
        $this->actingAs($owner);
        $this->installPos();

        $workspace = app(WorkspaceManager::class)->provision('Kaleem', $owner, ['pos']);

        Livewire::test(UserManager::class)
            ->set('name', 'Shared Staff')
            ->set('email', 'shared@example.com')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId(), $workspace->id])
            ->call('save')
            ->assertHasNoErrors();

        app(WorkspaceManager::class)->withTenant((string) $workspace->databasePath(), function () use ($owner): void {
            $tenantOwner = User::query()->where('email', $owner->email)->firstOrFail();
            $tenantOwner->is_super_admin = true;
            $tenantOwner->save();
            $this->actingAs($tenantOwner);

            $copy = User::query()->where('email', 'shared@example.com')->firstOrFail();

            Livewire::test(UserManager::class)
                ->assertSeeHtml('data-remove-from-database')
                ->call('deleteUser', $copy->getKey());

            $this->assertNull($copy->fresh(), 'The copy in this database is gone.');
        });

        $this->assertSame(1, User::query()->where('email', 'shared@example.com')->count(), 'The sign-in on Main stays.');
    }

    public function test_a_shared_administrators_copy_is_the_owners_alone_to_remove(): void
    {
        $this->insideWorkspace(function (): void {
            $sharedAdmin = User::factory()->create([
                'email' => 'shared-admin@example.com',
                'is_admin' => true,
                'home_workspace_id' => null,
            ]);
            $regular = User::factory()->create(['is_admin' => true, 'home_workspace_id' => null]);
            $this->actingAs($regular);

            Livewire::test(UserManager::class)->call('deleteUser', $sharedAdmin->getKey());

            $this->assertNotNull($sharedAdmin->fresh());
        });
    }

    public function test_deleting_on_main_removes_the_account_from_every_database(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'email' => 'owner@erp.test']);
        $this->actingAs($owner);
        $this->installPos();

        $workspace = app(WorkspaceManager::class)->provision('Branch Two', $owner, ['pos']);

        Livewire::test(UserManager::class)
            ->set('name', 'Everywhere Staff')
            ->set('email', 'everywhere@example.com')
            ->set('apps', ['pos'])
            ->set('workspaces', [$this->mainId(), $workspace->id])
            ->call('save')
            ->assertHasNoErrors();

        $main = User::query()->where('email', 'everywhere@example.com')->firstOrFail();

        Livewire::test(UserManager::class)->call('deleteUser', $main->getKey());

        $this->assertSame(0, User::query()->where('email', 'everywhere@example.com')->count());

        app(WorkspaceManager::class)->withTenant((string) $workspace->databasePath(), function () use ($owner): void {
            $this->assertSame(0, User::query()->where('email', 'everywhere@example.com')->count(), 'No copy is left behind.');
            $this->assertSame(1, User::query()->where('email', $owner->email)->count(), 'Nobody else is touched.');
        });
    }

    public function test_deleting_a_user_with_no_email_on_main_removes_only_that_one(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        $first = User::factory()->create(['name' => 'cashier-one', 'email' => null]);
        $second = User::factory()->create(['name' => 'cashier-two', 'email' => null]);

        Livewire::test(UserManager::class)->call('deleteUser', $first->getKey());

        $this->assertNull($first->fresh());
        $this->assertNotNull($second->fresh());

        // A row with no email cannot survive the test database's rollback.
        $second->delete();
    }

    public function test_a_user_can_be_added_from_inside_a_workspace(): void
    {
        $workspace = $this->insideWorkspace(function (Workspace $workspace): void {
            // No database picker inside a workspace — the account belongs here.
            Livewire::test(UserManager::class)
                ->set('name', 'Kaleem Cashier')
                ->set('email', 'kcashier@example.com')
                ->set('apps', ['pos'])
                ->call('save')
                ->assertHasNoErrors();

            // The real account lives in THIS database, locked to it, view-only.
            $user = User::query()->where('email', 'kcashier@example.com')->first();
            $this->assertNotNull($user);
            $this->assertFalse($user->isAdmin());
            $this->assertSame((int) $workspace->id, (int) $user->home_workspace_id);
            $this->assertTrue(app(AccessControl::class)->allows($user, 'pos.order', Permission::Read));
            $this->assertFalse(app(AccessControl::class)->allows($user, 'pos.order', Permission::Write));
        });

        // Main got only a login shell — never an admin there, and locked to the
        // workspace so signing in lands them straight inside it.
        $shell = User::query()->where('email', 'kcashier@example.com')->first();
        $this->assertNotNull($shell);
        $this->assertFalse($shell->isAdmin());
        $this->assertSame((int) $workspace->id, (int) $shell->home_workspace_id);
    }

    public function test_an_admin_added_inside_a_workspace_is_an_admin_only_there(): void
    {
        $workspace = $this->insideWorkspace(function (): void {
            Livewire::test(UserManager::class)
                ->set('name', 'Kaleem Manager')
                ->set('email', 'kmanager@example.com')
                ->set('role', 'admin')
                ->call('save')
                ->assertHasNoErrors();

            $user = User::query()->where('email', 'kmanager@example.com')->first();
            $this->assertNotNull($user);
            $this->assertTrue($user->isAdmin());   // full admin in THIS database
        });

        // …but a plain, non-admin login shell on Main — they can't roam.
        $shell = User::query()->where('email', 'kmanager@example.com')->first();
        $this->assertNotNull($shell);
        $this->assertFalse($shell->isAdmin());
        $this->assertFalse($shell->isSuperAdmin());
        $this->assertSame((int) $workspace->id, (int) $shell->home_workspace_id);
    }

    public function test_an_email_owned_by_a_global_account_is_refused_inside_a_workspace(): void
    {
        // A global STAFF account on Main. It isn't copied into the workspace
        // (only admins are), so the tenant's own unique-email rule can't catch
        // the collision — the Main-identity guard is the only thing standing
        // between this and silently overwriting the login they'd sign in with.
        User::factory()->create(['is_admin' => false, 'email' => 'global@example.com', 'name' => 'Global Staff']);

        $this->insideWorkspace(function (): void {
            $this->assertSame(0, User::query()->where('email', 'global@example.com')->count());

            Livewire::test(UserManager::class)
                ->set('name', 'Impostor')
                ->set('email', 'global@example.com')
                ->call('save')
                ->assertHasErrors('email');

            $this->assertSame(0, User::query()->where('email', 'global@example.com')->count());
        });

        // The Main account is untouched — same name, still not locked anywhere.
        $global = User::query()->where('email', 'global@example.com')->first();
        $this->assertNotNull($global);
        $this->assertSame('Global Staff', $global->name);
        $this->assertNull($global->home_workspace_id);
    }

    public function test_a_global_account_stays_read_only_inside_a_workspace(): void
    {
        $this->insideWorkspace(function (): void {
            // The owner's tenant copy is a global ADMIN (no home workspace).
            // A global account's app access can be set here, but an admin
            // bypasses the ACL entirely — so this one stays a no-op.
            $global = User::query()->where('email', 'owner@erp.test')->first();
            $this->assertNotNull($global);
            $this->assertNull($global->home_workspace_id);

            Livewire::test(UserManager::class)
                ->call('editUser', $global->id)
                ->assertSet('editingId', null);
        });
    }

    public function test_deleting_a_workspace_user_removes_their_main_login_too(): void
    {
        $this->insideWorkspace(function (): void {
            $component = Livewire::test(UserManager::class)
                ->set('name', 'Temp Staff')
                ->set('email', 'temp@example.com')
                ->call('save')
                ->assertHasNoErrors();

            $user = User::query()->where('email', 'temp@example.com')->first();
            $this->assertNotNull($user);

            $component->call('deleteUser', $user->id);

            $this->assertSame(0, User::query()->where('email', 'temp@example.com')->count());
        });

        // The Main login shell is gone with them.
        $this->assertSame(0, User::query()->where('email', 'temp@example.com')->count());
    }
    public function test_creating_a_user_emails_them_a_generated_password_that_signs_in(): void
    {
        Notification::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(UserManager::class)
            ->set('name', 'Mailed One')
            ->set('email', 'mailed@example.com')
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'mailed@example.com')->firstOrFail();

        Notification::assertSentOnDemand(WelcomeCredentials::class, function (WelcomeCredentials $mail, array $channels, object $notifiable) use ($user): bool {
            $routes = $notifiable->routes ?? [];

            return ($routes['mail'] ?? null) === 'mailed@example.com'
                && $mail->name === 'Mailed One' // captured before the form resets
                && $mail->email === 'mailed@example.com'
                && strlen($mail->password) >= 16
                && ctype_alnum($mail->password)
                && Hash::check($mail->password, (string) $user->password);
        });
    }

    public function test_the_welcome_mail_carries_the_credentials_and_the_way_to_change_them(): void
    {
        $mail = (new WelcomeCredentials('Mailed One', 'mailed@example.com', 'Abcdef1234567890'))
            ->toMail(new \Illuminate\Notifications\AnonymousNotifiable());

        $text = implode("\n", array_map(
            static fn ($line): string => (string) $line,
            [...$mail->introLines, ...$mail->outroLines],
        ));

        $this->assertStringContainsString('mailed@example.com', $text);
        $this->assertStringContainsString('Abcdef1234567890', $text);
        $this->assertStringContainsString(route('password.request'), $text);
        $this->assertSame(route('login'), $mail->actionUrl);
    }

    public function test_editing_a_user_never_changes_their_password(): void
    {
        Notification::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        Livewire::test(UserManager::class)
            ->set('name', 'Steady')
            ->set('email', 'steady@example.com')
            ->set('workspaces', [$this->mainId()])
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'steady@example.com')->firstOrFail();
        $hash = (string) $user->password;

        Livewire::test(UserManager::class)
            ->call('editUser', $user->getKey())
            ->set('name', 'Steady Renamed')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($hash, (string) $user->fresh()?->password);
        Notification::assertSentOnDemandTimes(WelcomeCredentials::class, 1); // only the creation
    }
}