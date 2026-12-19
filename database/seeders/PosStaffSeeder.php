<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Auth\Group;
use App\Models\Auth\ModelAccess;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Real POS cashier accounts: username-only (no email), scoped to the
 * "POS / User" group so they can operate the Point of Sale and nothing
 * else. Idempotent — keyed by name. Run manually, not part of the
 * default seed chain (these are real people, not demo fixtures).
 *
 * It holds no passwords and never changes the password of an account that
 * already exists.
 */
final class PosStaffSeeder extends Seeder
{
    public function run(): void
    {
        $posGroup = Group::query()->updateOrCreate(
            ['code' => 'pos_user'],
            ['name' => 'POS / User', 'description' => 'Operate the Point of Sale'],
        );

        /** @var list<string> $staff */
        $staff = ['ramadan', 'faraj', 'osama'];

        // Inventory data-entry role. Members can browse Inventory and
        // create stock moves, but every move they submit lands in Draft
        // state ("Awaiting approval") — only an admin can click Validate
        // to actually move stock. Currently scoped to Osama (per the
        // request "for osama only not all pos users"); ramadan / faraj
        // intentionally stay POS-only.
        $inventoryGroup = Group::query()->updateOrCreate(
            ['code' => \Modules\Inventory\Services\InventoryAccess::GROUP_USER],
            ['name' => 'Inventory / Data Entry', 'description' => 'Create inventory entries (admin approves)'],
        );

        foreach ($staff as $name) {
            // No password is written in this file. This seeder runs on every
            // upload, so a password kept here was put back over the one the
            // cashier had chosen, each time. An account that exists keeps its
            // own password; a new one starts with a random password that
            // nobody knows, until an admin gives that person one.
            $user = User::query()->firstOrNew(['name' => $name]);
            if (! $user->exists) {
                $user->password = Hash::make(Str::password(32));
            }
            $user->email = null;
            $user->is_admin = false;
            $user->save();

            $user->groups()->syncWithoutDetaching([$posGroup->id]);

            // Osama additionally gets the inventory data-entry group.
            // syncWithoutDetaching → idempotent (re-running the seeder
            // doesn't bump anyone else into the group).
            if ($name === 'osama') {
                $user->groups()->syncWithoutDetaching([$inventoryGroup->id]);
            } else {
                // Defensive: if osama was renamed or this list changed,
                // ensure stale inventory_user grants are revoked from
                // non-osama cashiers on every seed run.
                $user->groups()->detach($inventoryGroup->id);
            }
        }

        // Cashier policy: operate the POS for ORDERS ONLY — sessions +
        // orders. No product-catalogue access at all (deny-by-default):
        // they cannot view, add, edit or delete products in the back
        // office. Selling still works (the terminal isn't ACL-gated on
        // products). Drop any stale pos.product grant from this group.
        ModelAccess::query()
            ->where('group_id', $posGroup->id)
            ->where('model', 'pos.product')
            ->delete();

        // [read, write, create, unlink]
        $rules = [
            'pos.session' => [true, true, true, false],
            'pos.order' => [true, true, true, false],
        ];

        foreach ($rules as $model => [$read, $write, $create, $unlink]) {
            ModelAccess::query()->updateOrCreate(
                ['model' => $model, 'group_id' => $posGroup->id],
                [
                    'name' => $model . ': POS cashier',
                    'perm_read' => $read,
                    'perm_write' => $write,
                    'perm_create' => $create,
                    'perm_unlink' => $unlink,
                ],
            );
        }
    }
}
