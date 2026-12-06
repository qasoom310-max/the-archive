<?php

declare(strict_types=1);

use App\Erp\Activity\ActivityLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * On 2026-12-06 the owner asked for Via to be able to edit Rent A Car orders
 * in the Wanaan database.
 *
 * Given through a SHARED group ("Rental order editors", code
 * `rental_order_editors`) with one rule on `rental.order`: view and edit,
 * never delete. A shared group, not Via's own, for the same reasons as
 * Hasan's limousine grant of 2026-11-29: Settings → Users rebuilds a person's
 * own group on every edit (which would take this away again), and a write rule
 * there reads a Staff member back as a Supervisor. Rules add up across groups,
 * so Via's role and other apps are unchanged.
 *
 * Matched like the rental backdating grant of 2026-11-16: the username "via"
 * or an e-mail starting "via@". An administrator already edits everything and
 * is left alone. A CLOSED order stays the owner's alone (OrderForm), this does
 * not change that. Wanaan database only; idempotent.
 */
return new class extends Migration
{
    private const GROUP_CODE = 'rental_order_editors';

    private const MODEL = 'rental.order';

    private const USERNAME = 'via';

    private const WANAAN_VAT = '220015215500002';

    public function up(): void
    {
        foreach (['users', 'res_groups', 'res_group_user', 'ir_model_access', 'ir_config_parameter'] as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }

        if (! $this->isWanaan()) {
            return;
        }

        $people = DB::table('users')
            ->where(function ($q): void {
                $q->whereRaw('LOWER(TRIM(name)) = ?', [self::USERNAME])
                    ->orWhereRaw('LOWER(email) LIKE ?', [self::USERNAME . '@%']);
            })
            ->get(['id', 'name', 'is_admin']);

        foreach ($people->filter(static fn (object $u): bool => (bool) $u->is_admin) as $admin) {
            Log::info("Rental order editors: {$admin->name} is an administrator, left as is");
        }
        $staff = $people->filter(static fn (object $u): bool => ! (bool) $u->is_admin);

        if ($staff->isEmpty()) {
            Log::info('Rental order editors: no matching non-admin account in ' . DB::connection()->getDatabaseName());

            return;
        }

        $now = now();

        $groupId = DB::table('res_groups')->where('code', self::GROUP_CODE)->value('id');
        if ($groupId === null) {
            $groupId = DB::table('res_groups')->insertGetId([
                'name' => 'Rental order editors',
                'code' => self::GROUP_CODE,
                'description' => 'View and edit Rent A Car orders (no delete). Given on the owner\'s request, 2026-12-06.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $rule = [
            'perm_read' => true,
            'perm_write' => true,
            'perm_create' => false,
            'perm_unlink' => false,
            'updated_at' => $now,
        ];
        if (DB::table('ir_model_access')->where('group_id', $groupId)->where('model', self::MODEL)->exists()) {
            DB::table('ir_model_access')->where('group_id', $groupId)->where('model', self::MODEL)->update($rule);
        } else {
            DB::table('ir_model_access')->insert($rule + [
                'name' => 'Rental order editors: ' . self::MODEL,
                'model' => self::MODEL,
                'group_id' => $groupId,
                'created_at' => $now,
            ]);
        }

        $added = [];
        foreach ($staff as $user) {
            $linked = DB::table('res_group_user')
                ->where('group_id', $groupId)
                ->where('user_id', $user->id)
                ->exists();
            if (! $linked) {
                DB::table('res_group_user')->insert(['group_id' => $groupId, 'user_id' => $user->id]);
                $added[] = (string) $user->name;
            }
        }

        if ($added === []) {
            return;
        }

        Log::info('Rental order edit access given to: ' . implode(', ', $added) . ' in ' . DB::connection()->getDatabaseName());

        try {
            app(ActivityLogger::class)->log(
                'user_updated',
                'Rental orders',
                'Access to view and edit rental orders given to ' . implode(', ', $added) . ' at the owner\'s request',
            );
        } catch (\Throwable) {
            // The audit line is a courtesy; the access itself is what matters.
        }
    }

    private function isWanaan(): bool
    {
        $values = DB::table('ir_config_parameter')
            ->whereIn('key', ['company.name', 'company.vat_number'])
            ->pluck('value', 'key');

        $name = strtolower((string) ($values['company.name'] ?? ''));
        $vat = preg_replace('/\D/', '', (string) ($values['company.vat_number'] ?? ''));

        return str_contains($name, 'wanaan') || $vat === self::WANAAN_VAT;
    }

    public function down(): void
    {
        // Access given on request is not taken back by a rollback.
    }
};
