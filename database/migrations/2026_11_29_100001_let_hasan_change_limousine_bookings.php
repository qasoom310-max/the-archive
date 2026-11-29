<?php

declare(strict_types=1);

use App\Erp\Activity\ActivityLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * On 2026-11-29 the owner asked for Hasan Makhlooq to be able to change
 * limousine bookings in the Wanaan database (he could open booking 16338 but
 * not move its trip to the next day).
 *
 * He gets it through a SHARED group ("Limousine booking editors", code
 * `limousine_booking_editors`) with one rule on `limousine.booking`: view and
 * edit, never add or delete. A shared group, not his own, for the same two
 * reasons as the Limousine-expenses grant of 2026-11-23: Settings → Users
 * rebuilds a person's own group on every edit (which would take this away
 * again), and a write rule there reads a Staff member back as a Supervisor.
 * Rules add up across groups, so his role and other apps are unchanged.
 *
 * Matched by his e-mail, or a name starting "Hasan Makhlooq" / "Hassan
 * Makhlooq" (deliberately not every Hassan). An administrator already edits
 * everything and is left alone. Wanaan database only; idempotent.
 */
return new class extends Migration
{
    private const GROUP_CODE = 'limousine_booking_editors';

    private const MODEL = 'limousine.booking';

    private const EMAIL = 'hasan.fuad@hotmail.com';

    private const NAMES = ['hasan makhlooq', 'hassan makhlooq'];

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
                $q->whereRaw('LOWER(email) = ?', [self::EMAIL]);
                foreach (self::NAMES as $name) {
                    $q->orWhereRaw('LOWER(TRIM(name)) LIKE ?', [$name . '%']);
                }
            })
            ->get(['id', 'name', 'is_admin']);

        $staff = $people->filter(static fn (object $u): bool => ! (bool) $u->is_admin);
        foreach ($people->filter(static fn (object $u): bool => (bool) $u->is_admin) as $admin) {
            Log::info("Limousine booking editors: {$admin->name} is an administrator, left as is");
        }

        if ($staff->isEmpty()) {
            Log::info('Limousine booking editors: no matching non-admin account in ' . DB::connection()->getDatabaseName());

            return;
        }

        $now = now();

        $groupId = DB::table('res_groups')->where('code', self::GROUP_CODE)->value('id');
        if ($groupId === null) {
            $groupId = DB::table('res_groups')->insertGetId([
                'name' => 'Limousine booking editors',
                'code' => self::GROUP_CODE,
                'description' => 'View and edit Limousine bookings (no add, no delete). Given on the owner\'s request, 2026-11-29.',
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
                'name' => 'Limousine booking editors: ' . self::MODEL,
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

        Log::info('Limousine booking edit access given to: ' . implode(', ', $added) . ' in ' . DB::connection()->getDatabaseName());

        try {
            app(ActivityLogger::class)->log(
                'user_updated',
                'Limousine bookings',
                'Access to view and edit bookings given to ' . implode(', ', $added) . ' at the owner\'s request',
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
