<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Who may give a Rent A Car order a date in the past.
 *
 * On 2026-12-17 it was opened to everyone; on 2026-12-19 the owner took that
 * back: only Hasan may, everyone else starts from today. (The owner himself
 * always may; that is a role, not this tick.)
 *
 * So the tick (users.can_backdate_rentals) is cleared from everyone who held
 * it from the 2026-11-16 grant, and set for Hasan Makhlooq alone, matched by
 * his e-mail or a name starting "Hasan Makhlooq" / "Hassan Makhlooq"
 * (deliberately not every Hassan). Core migration, so it reaches Main and
 * every workspace; where he has no account the tick is simply cleared. The
 * owner changes it afterwards in Settings -> Users -> Extra rights.
 */
return new class extends Migration
{
    private const EMAIL = 'hasan.fuad@hotmail.com';

    private const NAMES = ['hasan makhlooq', 'hassan makhlooq'];

    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'can_backdate_rentals')) {
            return;
        }

        $removed = DB::table('users')->where('can_backdate_rentals', true)->pluck('name')->all();
        DB::table('users')->where('can_backdate_rentals', true)->update(['can_backdate_rentals' => false]);

        $hasan = DB::table('users')->where(function ($q): void {
            $q->whereRaw('LOWER(email) = ?', [self::EMAIL]);
            foreach (self::NAMES as $name) {
                $q->orWhereRaw('LOWER(TRIM(name)) LIKE ?', [$name . '%']);
            }
        });

        $granted = (clone $hasan)->pluck('name')->all();
        $hasan->update(['can_backdate_rentals' => true]);

        Log::info(sprintf(
            'Past dates on rental orders in %s: cleared from [%s], given to [%s]',
            DB::connection()->getDatabaseName(),
            implode(', ', $removed),
            implode(', ', $granted),
        ));
    }

    public function down(): void
    {
        // Who held the tick before is not kept, so there is nothing to put back.
    }
};
