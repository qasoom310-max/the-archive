<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a named person edit a CLOSED limousine trip (completed more than two
 * days ago), which until now only the owner and the Accountant could
 * (users.can_edit_closed_trips). Each change needs a written reason, kept in
 * the activity log (BookingForm). A cancelled trip stays theirs alone.
 *
 * The column is added everywhere (core migration). It is switched on for Via
 * at the owner's request on 2026-12-28, in the Wanaan database only: matched
 * by the first word of the name or an e-mail starting "via@", as the closed
 * rental orders grant of 2026-12-06. A non-admin Via is also put in the shared
 * "Limousine booking editors" group (view + edit bookings, no add, no delete),
 * since editing a trip is saving its booking. The owner switches the right
 * per person on Settings → Users → ⋮ → Extra rights.
 */
return new class extends Migration
{
    private const WANAAN_VAT = '220015215500002';

    private const GROUP_CODE = 'limousine_booking_editors';

    private const MODEL = 'limousine.booking';

    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        if (! Schema::hasColumn('users', 'can_edit_closed_trips')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->boolean('can_edit_closed_trips')->default(false);
            });
        }

        if (! $this->isWanaan()) {
            return;
        }

        $granted = [];
        foreach (DB::table('users')->get(['id', 'name', 'email', 'is_admin']) as $user) {
            $first = strtolower((string) strtok(trim((string) $user->name), " \t·-"));
            $email = strtolower((string) $user->email);
            if ($first !== 'via' && ! str_starts_with($email, 'via@')) {
                continue;
            }
            DB::table('users')->where('id', $user->id)->update(['can_edit_closed_trips' => true]);
            if (! (bool) $user->is_admin) {
                $this->letEditBookings((int) $user->id);
            }
            $granted[] = (string) $user->name;
        }

        if ($granted !== []) {
            Log::info('Editing closed limousine trips granted to: ' . implode(', ', $granted) . ' in ' . DB::connection()->getDatabaseName());
        }
    }

    /** The shared group of 2026-11-29: rules add up, so the person's role is unchanged. */
    private function letEditBookings(int $userId): void
    {
        foreach (['res_groups', 'res_group_user', 'ir_model_access'] as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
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

        if (! DB::table('ir_model_access')->where('group_id', $groupId)->where('model', self::MODEL)->exists()) {
            DB::table('ir_model_access')->insert([
                'name' => 'Limousine booking editors: ' . self::MODEL,
                'model' => self::MODEL,
                'group_id' => $groupId,
                'perm_read' => true,
                'perm_write' => true,
                'perm_create' => false,
                'perm_unlink' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (! DB::table('res_group_user')->where('group_id', $groupId)->where('user_id', $userId)->exists()) {
            DB::table('res_group_user')->insert(['group_id' => $groupId, 'user_id' => $userId]);
        }
    }

    private function isWanaan(): bool
    {
        if (! Schema::hasTable('ir_config_parameter')) {
            return false;
        }

        $values = DB::table('ir_config_parameter')
            ->whereIn('key', ['company.name', 'company.vat_number'])
            ->pluck('value', 'key');

        $name = strtolower((string) ($values['company.name'] ?? ''));
        $vat = preg_replace('/\D/', '', (string) ($values['company.vat_number'] ?? ''));

        return str_contains($name, 'wanaan') || $vat === self::WANAAN_VAT;
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'can_edit_closed_trips')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('can_edit_closed_trips');
            });
        }
    }
};
