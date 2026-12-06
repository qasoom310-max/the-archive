<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a named person edit a CLOSED Rent A Car order, which until now only the
 * owner (super admin) could (users.can_edit_closed_rentals). Each such change
 * needs a written reason, kept in the activity log (OrderForm).
 *
 * The column is added everywhere (core migration). It is switched on for Via
 * at the owner's request on 2026-12-06, in the Wanaan database only: matched
 * by the first word of the name or an e-mail starting "via@". The owner
 * switches it per person on Settings → Users → ⋮ → Extra rights.
 */
return new class extends Migration
{
    private const WANAAN_VAT = '220015215500002';

    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        if (! Schema::hasColumn('users', 'can_edit_closed_rentals')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->boolean('can_edit_closed_rentals')->default(false);
            });
        }

        if (! $this->isWanaan()) {
            return;
        }

        $granted = [];
        foreach (DB::table('users')->get(['id', 'name', 'email']) as $user) {
            $first = strtolower((string) strtok(trim((string) $user->name), " \t·-"));
            $email = strtolower((string) $user->email);
            if ($first === 'via' || str_starts_with($email, 'via@')) {
                DB::table('users')->where('id', $user->id)->update(['can_edit_closed_rentals' => true]);
                $granted[] = (string) $user->name;
            }
        }

        if ($granted !== []) {
            Log::info('Editing closed rental orders granted to: ' . implode(', ', $granted) . ' in ' . DB::connection()->getDatabaseName());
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
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'can_edit_closed_rentals')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('can_edit_closed_rentals');
            });
        }
    }
};
