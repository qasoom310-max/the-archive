<?php

declare(strict_types=1);

use App\Erp\Activity\ActivityLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * On 2026-12-08 the owner asked for Prejitha (the accountant) to be able to
 * select invoices and make bulk invoices in the Wanaan database. Making,
 * paying, sending and cancelling a bulk invoice all need edit rights on
 * `limousine.invoice`, which her account did not have.
 *
 * She gets it through a SHARED group ("Limousine invoice editors", code
 * `limousine_invoice_editors`) with one rule on `limousine.invoice`: view and
 * edit, never add or delete. A shared group, not her own, for the same two
 * reasons as Hasan's booking grant of 2026-11-29: Settings → Users rebuilds a
 * person's own group on every edit (which would take this away again), and a
 * write rule there reads a Staff member back as a Supervisor. Rules add up
 * across groups, so her role and other apps are unchanged.
 *
 * Matched by a name or e-mail starting "prejit", the same match as her
 * reports access of 2026-11-16. An administrator already edits everything
 * and is left alone. Wanaan database only; idempotent.
 */
return new class extends Migration
{
    private const GROUP_CODE = 'limousine_invoice_editors';

    private const MODEL = 'limousine.invoice';

    private const PREFIX = 'prejit';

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
                $q->whereRaw('LOWER(TRIM(name)) LIKE ?', [self::PREFIX . '%'])
                    ->orWhereRaw('LOWER(email) LIKE ?', [self::PREFIX . '%']);
            })
            ->get(['id', 'name', 'is_admin']);

        $staff = $people->filter(static fn (object $u): bool => ! (bool) $u->is_admin);
        foreach ($people->filter(static fn (object $u): bool => (bool) $u->is_admin) as $admin) {
            Log::info("Limousine invoice editors: {$admin->name} is an administrator, left as is");
        }

        if ($staff->isEmpty()) {
            Log::info('Limousine invoice editors: no matching non-admin account in ' . DB::connection()->getDatabaseName());

            return;
        }

        $now = now();

        $groupId = DB::table('res_groups')->where('code', self::GROUP_CODE)->value('id');
        if ($groupId === null) {
            $groupId = DB::table('res_groups')->insertGetId([
                'name' => 'Limousine invoice editors',
                'code' => self::GROUP_CODE,
                'description' => 'View and edit Limousine invoices, bulk invoices included (no add, no delete). Given on the owner\'s request, 2026-12-08.',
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
                'name' => 'Limousine invoice editors: ' . self::MODEL,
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

        Log::info('Limousine invoice edit access given to: ' . implode(', ', $added) . ' in ' . DB::connection()->getDatabaseName());

        try {
            app(ActivityLogger::class)->log(
                'user_updated',
                'Limousine invoices',
                'Access to view and edit invoices (bulk invoices) given to ' . implode(', ', $added) . ' at the owner\'s request',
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
