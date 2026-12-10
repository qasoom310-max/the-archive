<?php

declare(strict_types=1);

namespace App\Erp\Team;

use App\Models\Team\TeamDuty;
use App\Models\Team\TeamMember;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * For the owner's team page: who has really been doing each duty lately, what
 * each person has been doing that no duty covers, and work waiting that nobody
 * owns. Read from the records' own "done by" fields and the activity log.
 *
 * Some work does not record who did it (the ERP only knows it was done); that
 * duty then says so instead of guessing.
 */
final class TeamInsights
{
    /** How far back "lately" looks. */
    public const DAYS = 30;

    /** Duties read from any edit of the record: a rough sign of who does them. */
    public const ROUGH = ['limo.crew_assign', 'limo.quote_followup', 'rental.quote_followup'];

    public function __construct(private readonly DutyCatalog $catalog) {}

    /**
     * Who did this duty's work since $from: user id => times. Null when the
     * ERP does not record who did it.
     *
     * @return array<int, int>|null
     */
    public function doneBy(string $duty, Carbon $from): ?array
    {
        if (! $this->catalog->available($duty)) {
            return [];
        }

        try {
            return match ($duty) {
                'limo.receipts_confirm' => $this->byName(DB::table('limo_receipts')->where('confirmed_at', '>=', $from)->whereNotNull('confirmed_by')
                    ->groupBy('confirmed_by')->pluck(DB::raw('count(*) as n'), 'confirmed_by')->all()),
                'limo.driver_bills' => $this->byId(DB::table('limo_driver_bills')->where('handled_at', '>=', $from), 'handled_by_user_id'),
                'rental.deposit_refund' => $this->byId(DB::table('rental_orders')->where('deposit_resolved_at', '>=', $from), 'deposit_resolved_by_user_id'),
                'rental.fines_check' => Schema::hasColumn('rental_orders', 'fines_checked_by_user_id')
                    ? $this->byId(DB::table('rental_orders')->where('fines_checked_at', '>=', $from), 'fines_checked_by_user_id') : null,
                'rental.returns_due' => $this->logged(\Modules\Rental\Models\RentalOrder::class, ['returned'], $from),
                'limo.web_approvals' => $this->logged(\Modules\Limousine\Models\LimoBooking::class, ['updated'], $from, ["Abdullah's sale approved", "Abdullah's sale declined%"]),
                'limo.trip_additions_seen' => $this->byId(DB::table('limo_trip_additions')->where('seen_at', '>=', $from), 'seen_by_id'),
                'limo.quote_followup' => $this->logged(\Modules\Limousine\Models\LimoQuotation::class, ['emailed', 'updated'], $from),
                'rental.quote_followup' => $this->logged(\Modules\Rental\Models\RentalQuotation::class, ['emailed', 'updated'], $from),
                'limo.crew_assign' => $this->logged(\Modules\Limousine\Models\LimoBooking::class, ['updated'], $from),
                'limo.trip_close' => Schema::hasTable('limo_trip_runs') && Schema::hasColumn('limo_trip_runs', 'ended_by')
                    ? $this->byName(DB::table('limo_trip_runs')->where('ended_at', '>=', $from)->whereNotNull('ended_by')
                        ->groupBy('ended_by')->pluck(DB::raw('count(*) as n'), 'ended_by')->all())
                    : null,
                'rental.maintenance_approve' => $this->byId(DB::table('rental_maintenance')->where('approved_at', '>=', $from), 'approved_by_user_id'),
                default => null, // e.g. website bookings: the ERP does not record who handled them
            };
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Each available duty: who owns it, who really did it lately, and how
     * much is waiting now.
     *
     * @return list<array{duty: string, owners: list<int>, doneBy: array<int, int>|null, waiting: int}>
     */
    public function duties(Carbon $now, ?Carbon $since): array
    {
        $from = $now->copy()->subDays(self::DAYS);
        $active = TeamMember::query()->where('active', true)->pluck('user_id')->all();
        $owners = TeamDuty::query()->whereIn('user_id', $active)->get()->groupBy('duty_key');

        $out = [];
        foreach (array_keys(DutyCatalog::DUTIES) as $duty) {
            if (! $this->catalog->available($duty)) {
                continue;
            }
            try {
                $waiting = count($this->catalog->items($duty, $now, $since));
            } catch (Throwable) {
                $waiting = 0;
            }
            $out[] = [
                'duty' => $duty,
                'owners' => array_values(array_map('intval', ($owners[$duty] ?? collect())->pluck('user_id')->all())),
                'doneBy' => $this->doneBy($duty, $from),
                'waiting' => $waiting,
            ];
        }

        return $out;
    }

    /**
     * What this person did lately, from the activity log: the kind of record,
     * the action and how often, most frequent first. Sign-ins are left out.
     *
     * @return list<array{what: string, action: string, count: int}>
     */
    public function activity(int $userId, Carbon $now, int $limit = 8): array
    {
        if (! Schema::hasTable('activity_logs') || ! Schema::hasColumn('activity_logs', 'subject_type')) {
            return [];
        }

        return DB::table('activity_logs')->where('user_id', $userId)
            ->where('created_at', '>=', $now->copy()->subDays(self::DAYS))
            ->whereNotIn('action', ['login', 'logout', 'logout_idle', 'login_failed'])
            ->whereNotNull('subject_type')
            ->groupBy('subject_type', 'action')
            ->orderByDesc(DB::raw('count(*)'))
            ->limit($limit)
            ->get(['subject_type', 'action', DB::raw('count(*) as n')])
            ->map(static fn (object $r): array => [
                'what' => self::recordName((string) $r->subject_type),
                'action' => (string) (\App\Models\ActivityLog::LABELS[(string) $r->action] ?? $r->action),
                'count' => (int) $r->n,
            ])->values()->all();
    }

    /** "Modules\Rental\Models\RentalOrder" → "Rental order". */
    public static function recordName(string $class): string
    {
        $base = class_basename($class);
        $base = (string) preg_replace('/^(Limo|Pos)(?=[A-Z])/', '', $base);
        $words = trim((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $base));

        return ucfirst(strtolower($words));
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return array<int, int>
     */
    private function byId($query, string $column): array
    {
        return $query->whereNotNull($column)->groupBy($column)->pluck(DB::raw('count(*) as n'), $column)
            ->mapWithKeys(static fn ($n, $id): array => [(int) $id => (int) $n])->all();
    }

    /**
     * Names written on the record ("Confirmed by: Prej") matched to people.
     * A name nobody has (an import, "System") is left out.
     *
     * @param  array<string, int|string>  $counts
     * @return array<int, int>
     */
    private function byName(array $counts): array
    {
        $users = User::query()->get(['id', 'name'])
            ->mapWithKeys(static fn (User $u): array => [mb_strtolower(trim((string) $u->name)) => (int) $u->id]);
        $out = [];
        foreach ($counts as $name => $n) {
            $id = $users[mb_strtolower(trim((string) $name))] ?? null;
            if ($id !== null) {
                $out[$id] = ($out[$id] ?? 0) + (int) $n;
            }
        }

        return $out;
    }

    /**
     * From the activity log: who did these actions on this kind of record.
     *
     * @param  list<string>  $actions
     * @param  list<string>  $descriptions  only rows whose detail matches one of these (LIKE)
     * @return array<int, int>|null
     */
    private function logged(string $class, array $actions, Carbon $from, array $descriptions = []): ?array
    {
        if (! Schema::hasTable('activity_logs') || ! Schema::hasColumn('activity_logs', 'subject_type')) {
            return null;
        }

        $query = DB::table('activity_logs')->where('subject_type', $class)->whereIn('action', $actions)
            ->where('created_at', '>=', $from);
        if ($descriptions !== []) {
            $query->where(static function ($q) use ($descriptions): void {
                foreach ($descriptions as $d) {
                    $q->orWhere('description', 'like', $d);
                }
            });
        }

        return $this->byId($query, 'user_id');
    }

    /** @return Collection<int, string> user id => name */
    public static function names(): Collection
    {
        return User::query()->pluck('name', 'id')->map(static fn ($n): string => (string) $n);
    }
}
