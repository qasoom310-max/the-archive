<?php

declare(strict_types=1);

namespace App\Erp\Team;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The duties the ERP can check by itself, from its own data.
 *
 * Each duty is a question about the records ("which receipts are not confirmed
 * yet?"). The answer is the list of undone items, each linking to the record
 * where it gets done; once the work is done the item drops off by itself.
 * Nobody ticks anything.
 *
 * Every duty is team-wide: whoever owns it sees all of that work. A duty whose
 * app is not installed in this database has no table and simply finds nothing.
 * Work older than the day the team page was switched on is not chased, so the
 * first day is not a flood of old history.
 *
 * One instance per database pass: it remembers which tables exist.
 */
final class DutyCatalog
{
    /** The most items one duty lists at a time; the rest show once these are done. */
    public const LIMIT = 50;

    /** A sent quotation is followed up after this many days without an answer. */
    public const QUOTE_FOLLOW_UP_DAYS = 2;

    /** A trip counts as left open this long after its time is over. */
    public const TRIP_CLOSE_GRACE_HOURS = 2;

    /**
     * key => what the owner sees, who it usually fits, the line for each item,
     * the permission that record needs, and the table it reads.
     *
     * @var array<string, array{name: string, fits: string, item: string, model: string, table: string}>
     */
    public const DUTIES = [
        'limo.receipts_confirm' => ['name' => 'Confirm payments received (limousine)', 'fits' => 'Accounts', 'item' => 'Confirm the payment received: :ref', 'model' => 'limousine.receipt', 'table' => 'limo_receipts'],
        'limo.driver_bills' => ['name' => "Handle drivers' bill photos", 'fits' => 'Accounts', 'item' => "Handle the driver's bill photo #:ref", 'model' => 'limousine.expense', 'table' => 'limo_driver_bills'],
        'rental.deposit_refund' => ['name' => 'Settle deposits when the hold ends', 'fits' => 'Accounts', 'item' => 'Return or settle the deposit: :ref', 'model' => 'rental.order', 'table' => 'rental_orders'],
        'rental.fines_check' => ['name' => 'Check traffic fines on returned cars', 'fits' => 'Rent a car', 'item' => 'Record the traffic fines (or none): :ref', 'model' => 'rental.order', 'table' => 'rental_orders'],
        'rental.returns_due' => ['name' => 'Take back cars that are due', 'fits' => 'Rent a car', 'item' => 'Take the car back or extend the rental: :ref', 'model' => 'rental.order', 'table' => 'rental_orders'],
        'rental.web_bookings' => ['name' => 'Turn website bookings into orders', 'fits' => 'Rent a car, Customer service', 'item' => 'Website booking waiting: :ref', 'model' => 'rental.web_booking', 'table' => 'rental_web_bookings'],
        'limo.web_approvals' => ['name' => "Approve Abdullah's website sales", 'fits' => 'Customer service', 'item' => "Approve or refuse Abdullah's website sale: :ref", 'model' => 'limousine.booking', 'table' => 'limo_bookings'],
        'limo.trip_additions_seen' => ['name' => 'See what operations added after a trip', 'fits' => 'Customer service', 'item' => 'See what was added after the trip: :ref', 'model' => 'limousine.booking', 'table' => 'limo_trip_additions'],
        'limo.quote_followup' => ['name' => 'Follow up sent quotations (limousine)', 'fits' => 'Customer service', 'item' => 'Follow up the quotation: :ref', 'model' => 'limousine.quotation', 'table' => 'limo_quotations'],
        'rental.quote_followup' => ['name' => 'Follow up sent quotations (rent a car)', 'fits' => 'Rent a car', 'item' => 'Follow up the quotation: :ref', 'model' => 'rental.quotation', 'table' => 'rental_quotations'],
        'limo.trip_close' => ['name' => 'Close trips the drivers left open', 'fits' => 'Operations', 'item' => 'Close the trip the driver left open: :ref', 'model' => 'limousine.booking', 'table' => 'limo_legs'],
        'limo.crew_assign' => ['name' => "Put a car and a driver on the next day's trips", 'fits' => 'Operations', 'item' => 'Give the trip a car and a driver: :ref', 'model' => 'limousine.booking', 'table' => 'limo_legs'],
        'limo.trip_photos' => ['name' => "Check the drivers' trip photos, KM and fuel", 'fits' => 'Operations', 'item' => 'Check the trip photos, KM and fuel: :ref', 'model' => 'limousine.booking', 'table' => 'limo_trip_runs'],
        'rental.maintenance_approve' => ['name' => 'Approve or refuse car maintenance', 'fits' => 'Operations', 'item' => 'Approve or refuse the maintenance: :ref', 'model' => 'rental.maintenance', 'table' => 'rental_maintenance'],
    ];

    /** @var array<string, bool> */
    private array $tables = [];

    /** Whether this duty can be checked in this database (its app is installed). */
    public function available(string $duty): bool
    {
        return isset(self::DUTIES[$duty])
            && ($this->tables[self::DUTIES[$duty]['table']] ??= Schema::hasTable(self::DUTIES[$duty]['table']));
    }

    /**
     * The undone items for one duty, oldest first.
     *
     * @return list<DutyItem>
     */
    public function items(string $duty, Carbon $now, ?Carbon $since = null): array
    {
        if (! $this->available($duty)) {
            return [];
        }

        $rows = match ($duty) {
            'limo.receipts_confirm' => $this->since(DB::table('limo_receipts')->whereNull('confirmed_at'), 'created_at', $since)
                ->orderBy('id')->limit(self::LIMIT)->get(['id', 'reference'])
                ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->id), '/app/limousine/receipt/' . $r->id]),

            'limo.driver_bills' => $this->since(DB::table('limo_driver_bills')->where('status', 'new'), 'created_at', $since)
                ->orderBy('id')->limit(self::LIMIT)->get(['id'])
                ->map(static fn (object $r): array => [(int) $r->id, (string) $r->id, '/app/limousine/expense/driver-bills']),

            // Cut by the return date: every old order carries "held" by default.
            'rental.deposit_refund' => $this->since(DB::table('rental_orders')->where('deposit', '>', 0)->where('deposit_status', 'held'), 'returned_at', $since)
                ->whereNotNull('returned_at')->where('returned_at', '<=', $now->copy()->subDays(14))
                ->orderBy('returned_at')->limit(self::LIMIT)->get(['id', 'reference'])
                ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->id), '/app/rental/order/' . $r->id]),

            'rental.fines_check' => $this->hasColumn('rental_orders', 'fines_checked_at')
                ? $this->since(DB::table('rental_orders')->where('deposit', '>', 0)->where('deposit_status', 'held'), 'returned_at', $since)
                    ->whereNotNull('returned_at')->whereNull('fines_checked_at')
                    ->orderBy('returned_at')->limit(self::LIMIT)->get(['id', 'reference'])
                    ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->id), '/app/rental/order/' . $r->id])
                : collect(),

            'rental.returns_due' => $this->since(DB::table('rental_orders')->where('state', 'active')->whereNull('returned_at'), 'end_date', $since?->toDateString())
                ->whereNotNull('end_date')->where('end_date', '<', $now->copy()->setTimezone(\App\Erp\Settings\CompanyTimezone::current())->toDateString())
                ->orderBy('end_date')->limit(self::LIMIT)->get(['id', 'reference'])
                ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->id), '/app/rental/order/' . $r->id]),

            'rental.web_bookings' => $this->since(DB::table('rental_web_bookings')->where('status', 'pending'), 'created_at', $since)
                ->orderBy('id')->limit(self::LIMIT)->get(['id', 'source_reference'])
                ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->source_reference ?? $r->id), '/app/rental/web_booking']),

            'limo.web_approvals' => $this->hasColumn('limo_bookings', 'abdullah_state')
                ? DB::table('limo_bookings')->where('abdullah_state', 'pending')
                    ->orderBy('id')->limit(self::LIMIT)->get(['id', 'reference'])
                    ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->id), '/app/limousine/booking/' . $r->id])
                : collect(),

            'limo.trip_additions_seen' => $this->since(DB::table('limo_trip_additions')->whereNull('limo_trip_additions.seen_at'), 'limo_trip_additions.created_at', $since)
                ->leftJoin('limo_legs', 'limo_legs.id', '=', 'limo_trip_additions.leg_id')
                ->orderBy('limo_trip_additions.id')->limit(self::LIMIT)
                ->get(['limo_trip_additions.id', 'limo_trip_additions.booking_id', 'limo_legs.reference'])
                ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->id), '/app/limousine/booking/' . $r->booking_id]),

            'limo.quote_followup' => $this->hasColumn('limo_quotations', 'sent_at')
                ? $this->since(DB::table('limo_quotations')->where('status', 'sent'), 'created_at', $since)
                    ->whereNotNull('sent_at')->where('sent_at', '<=', $now->copy()->subDays(self::QUOTE_FOLLOW_UP_DAYS))
                    ->where(static fn (Builder $q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $now->toDateString()))
                    ->orderBy('sent_at')->limit(self::LIMIT)->get(['id', 'reference'])
                    ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->id), '/app/limousine/quotation/' . $r->id])
                : collect(),

            // No "sent at" on rent-a-car quotations: the last change stands in for it.
            'rental.quote_followup' => $this->since(DB::table('rental_quotations')->where('status', 'sent'), 'created_at', $since)
                ->where('updated_at', '<=', $now->copy()->subDays(self::QUOTE_FOLLOW_UP_DAYS))
                ->where(fn (Builder $q) => $this->hasColumn('rental_quotations', 'valid_until')
                    ? $q->whereNull('valid_until')->orWhere('valid_until', '>=', $now->toDateString())
                    : $q)
                ->orderBy('updated_at')->limit(self::LIMIT)->get(['id', 'reference'])
                ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->id), '/app/rental/quotation/' . $r->id]),

            'limo.crew_assign' => $this->crewLegs($now),

            'limo.trip_close' => $this->openTrips($now, $since),

            // Ended trips nobody has checked yet. Trips ended before the check
            // existed are marked before_review by its migration, never chased.
            'limo.trip_photos' => $this->hasColumn('limo_trip_runs', 'review_state')
                ? $this->since(DB::table('limo_trip_runs')->whereNotNull('limo_trip_runs.ended_at')->whereNull('limo_trip_runs.review_state'), 'limo_trip_runs.ended_at', $since)
                    ->leftJoin('limo_legs', 'limo_legs.id', '=', 'limo_trip_runs.leg_id')
                    ->orderBy('limo_trip_runs.ended_at')->limit(self::LIMIT)->get(['limo_trip_runs.id', 'limo_legs.reference', 'limo_trip_runs.leg_id'])
                    ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->leg_id), '/app/limousine/trip-photo-checks?run=' . $r->id])
                : collect(),

            'rental.maintenance_approve' => $this->since(DB::table('rental_maintenance')->where('status', 'pending'), 'created_at', $since)
                ->orderBy('id')->limit(self::LIMIT)->get(['id', 'reference'])
                ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->id), '/app/rental/maintenance/' . $r->id]),

            default => collect(),
        };

        return array_values($rows->map(static fn (array $r): DutyItem => new DutyItem($duty, (string) $r[0], $r[1], $r[2]))->all());
    }

    /**
     * Trips in the next 24 hours still missing a car or a driver. Trips later
     * today are also chased by Abdullah's own trip reminders; this one makes
     * sure tomorrow morning is ready before the day closes.
     *
     * @return \Illuminate\Support\Collection<int, array{0: int, 1: string, 2: string}>
     */
    private function crewLegs(Carbon $now): \Illuminate\Support\Collection
    {
        if (! Schema::hasTable('limo_bookings') || ! class_exists(\Modules\Limousine\Models\LimoLeg::class)) {
            return collect();
        }

        $query = DB::table('limo_legs')
            ->join('limo_bookings', 'limo_bookings.id', '=', 'limo_legs.legable_id')
            ->where('limo_legs.legable_type', \Modules\Limousine\Models\LimoBooking::class)
            ->whereIn('limo_legs.status', \Modules\Limousine\Models\LimoLeg::OPEN_STATUSES)
            ->where('limo_bookings.status', '!=', \Modules\Limousine\Models\LimoBooking::STATUS_CANCELLED)
            ->where('limo_legs.start_at', '>', $now)
            ->where('limo_legs.start_at', '<=', $now->copy()->addDay());
        if ($this->hasColumn('limo_bookings', 'abdullah_state')) {
            $query->where(static fn (Builder $q) => $q->whereNull('limo_bookings.abdullah_state')->orWhere('limo_bookings.abdullah_state', 'approved'));
        }
        \Modules\Limousine\Models\LimoLeg::whereMissingCrew($query, 'limo_legs.');

        return $query->orderBy('limo_legs.start_at')->limit(self::LIMIT)
            ->get(['limo_legs.id', 'limo_legs.reference', 'limo_bookings.reference as booking_ref', 'limo_bookings.id as booking_id'])
            ->map(static fn (object $r): array => [(int) $r->id, (string) ($r->reference ?? $r->booking_ref ?? $r->id), '/app/limousine/booking/' . $r->booking_id]);
    }

    /** Only rows on or after the switch-on day (a date column gets the day as Y-m-d). */
    /**
     * Trips whose time is over but which nobody closed. The driver closes his
     * trip from his trip link when it ends; when he does not, operations closes
     * it: "End this trip for the driver" on the trip page when he started it,
     * else on the booking. A trip is over at its start plus its hours (or its
     * days, for a chauffeur over several days), with two hours' grace.
     *
     * @return \Illuminate\Support\Collection<int, array{0: int, 1: string, 2: string}>
     */
    private function openTrips(Carbon $now, ?Carbon $since): \Illuminate\Support\Collection
    {
        if (! Schema::hasTable('limo_bookings') || ! class_exists(\Modules\Limousine\Models\LimoLeg::class)) {
            return collect();
        }

        $grace = self::TRIP_CLOSE_GRACE_HOURS;
        $columns = ['limo_legs.id', 'limo_legs.reference', 'limo_legs.start_at', 'limo_legs.hours', 'limo_legs.days', 'limo_bookings.reference as booking_ref', 'limo_bookings.id as booking_id'];
        if ($this->hasColumn('limo_legs', 'estimated_hours')) {
            $columns[] = 'limo_legs.estimated_hours';
        }
        $query = $this->since(DB::table('limo_legs'), 'limo_legs.start_at', $since)
            ->join('limo_bookings', 'limo_bookings.id', '=', 'limo_legs.legable_id')
            ->where('limo_legs.legable_type', \Modules\Limousine\Models\LimoBooking::class)
            ->whereIn('limo_legs.status', \Modules\Limousine\Models\LimoLeg::OPEN_STATUSES)
            ->where('limo_bookings.status', '!=', \Modules\Limousine\Models\LimoBooking::STATUS_CANCELLED)
            ->where('limo_legs.start_at', '<=', $now->copy()->subHours($grace + 1));
        if ($this->hasColumn('limo_bookings', 'abdullah_state')) {
            $query->where(static fn (Builder $q) => $q->whereNull('limo_bookings.abdullah_state')->orWhere('limo_bookings.abdullah_state', 'approved'));
        }

        $legs = $query->orderBy('limo_legs.start_at')->limit(self::LIMIT * 4)->get($columns)
            ->filter(static function (object $r) use ($now, $grace): bool {
                $hours = max((float) ($r->hours ?? 0), (float) ($r->estimated_hours ?? 0));
                if ($hours <= 0) {
                    $hours = (int) ($r->days ?? 1) > 1 ? (int) $r->days * 24 : 1;
                }

                return Carbon::parse((string) $r->start_at)->addMinutes((int) round(($hours + $grace) * 60))->lessThanOrEqualTo($now);
            })
            ->take(self::LIMIT)->values();

        $started = Schema::hasTable('limo_trip_runs') && $legs->isNotEmpty()
            ? DB::table('limo_trip_runs')->whereIn('leg_id', $legs->pluck('id'))->whereNotNull('started_at')->pluck('leg_id')->map(static fn ($id): int => (int) $id)->all()
            : [];

        return $legs->map(static fn (object $r): array => [
            (int) $r->id,
            (string) ($r->reference ?? $r->booking_ref ?? $r->id),
            in_array((int) $r->id, $started, true) ? '/app/limousine/trip-record/' . $r->id : '/app/limousine/booking/' . $r->booking_id,
        ]);
    }

    private function since(Builder $query, string $column, Carbon|string|null $since): Builder
    {
        return $since === null ? $query : $query->where($column, '>=', $since);
    }

    /** @var array<string, bool> */
    private array $columns = [];

    private function hasColumn(string $table, string $column): bool
    {
        return $this->columns[$table . '.' . $column] ??= Schema::hasColumn($table, $column);
    }
}
