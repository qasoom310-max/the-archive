<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;

/**
 * Commission owed to the people who bring us jobs ({@see LimoAgent}), from the
 * figure kept on each trip (`limo_legs.agent_commission`).
 *
 * The rules, in one place:
 * - Booking trips only; a quotation is not a job yet.
 * - A cancelled trip earns nothing, unless its commission was already paid
 *   (then it stays listed, so the money handed over is still seen).
 * - A commission is OWED once the trip's time has come. A trip still ahead is
 *   "upcoming": it may yet be cancelled, so it is not added to what is owed.
 * - A trip with a person but no amount is listed and counted as missing, so a
 *   forgotten figure is seen instead of silently dropping out of the total.
 *
 * @phpstan-type Trip array{id: int, date: string, reference: string, booking: string, booking_id: int|null, customer: string, route: string, status: string, amount: float|null, paid: bool, paid_on: string, upcoming: bool}
 * @phpstan-type AgentRow array{id: int, name: string, phone: string, trips: list<Trip>, due: float, upcoming: float, paid: float, missing: int, owed_now: float, owed_trips: int}
 */
final class TripCommissions
{
    public function __construct(
        private readonly Carbon $from,
        private readonly Carbon $to,
        private readonly string $search = '',
        private readonly ?Carbon $now = null,
    ) {}

    /**
     * @return array{agents: list<AgentRow>, due: float, upcoming: float, paid: float, owed_now: float, trips: int, missing: int}
     */
    public function report(): array
    {
        $now = $this->now ?? Carbon::now();

        $legs = self::bookingLegs()
            ->whereNotNull('agent_id')
            ->whereBetween('start_at', [$this->from->copy()->startOfDay(), $this->to->copy()->endOfDay()])
            ->where(static function (Builder $q): void {
                $q->where('status', '!=', LimoLeg::STATUS_CANCELLED)->orWhereNotNull('agent_paid_at');
            })
            ->with('legable.customer')
            ->orderBy('start_at')
            ->orderBy('id')
            ->get();

        // What each person is owed today, from every month, not just the one shown.
        $owed = self::owedQuery($now)
            ->selectRaw('agent_id, SUM(agent_commission) as total, COUNT(*) as trips')
            ->groupBy('agent_id')
            ->get()
            ->keyBy('agent_id');

        $ids = array_values(array_unique([
            ...$legs->pluck('agent_id')->map(static fn (mixed $id): int => (int) $id)->all(),
            ...$owed->keys()->map(static fn (mixed $id): int => (int) $id)->all(),
        ]));

        $agents = $ids === [] ? collect() : LimoAgent::query()
            ->whereKey($ids)
            ->when(trim($this->search) !== '', fn ($q) => $q->where('name', 'like', '%' . trim($this->search) . '%'))
            ->orderBy('name')
            ->get();

        $byAgent = $legs->groupBy('agent_id');
        $rows = [];

        foreach ($agents as $agent) {
            $trips = [];
            $due = $upcoming = $paid = 0.0;
            $missing = 0;

            foreach ($byAgent->get($agent->id, collect()) as $leg) {
                /** @var LimoLeg $leg */
                $trip = $this->trip($leg, $now);
                $trips[] = $trip;

                if ($trip['paid']) {
                    $paid += (float) $trip['amount'];
                } elseif ($trip['amount'] === null) {
                    $missing++;
                } elseif ($trip['upcoming']) {
                    $upcoming += $trip['amount'];
                } else {
                    $due += $trip['amount'];
                }
            }

            $owedRow = $owed->get($agent->id);

            $rows[] = [
                'id' => (int) $agent->id,
                'name' => (string) $agent->name,
                'phone' => (string) ($agent->phone ?? ''),
                'trips' => $trips,
                'due' => round($due, 3),
                'upcoming' => round($upcoming, 3),
                'paid' => round($paid, 3),
                'missing' => $missing,
                'owed_now' => round((float) ($owedRow->total ?? 0), 3),
                'owed_trips' => (int) ($owedRow->trips ?? 0),
            ];
        }

        // Who is owed the most first.
        usort($rows, static fn (array $a, array $b): int => [$b['owed_now'], $b['due'], $a['name']] <=> [$a['owed_now'], $a['due'], $b['name']]);

        return [
            'agents' => $rows,
            'due' => round(array_sum(array_column($rows, 'due')), 3),
            'upcoming' => round(array_sum(array_column($rows, 'upcoming')), 3),
            'paid' => round(array_sum(array_column($rows, 'paid')), 3),
            'owed_now' => round(array_sum(array_column($rows, 'owed_now')), 3),
            'trips' => array_sum(array_map(static fn (array $r): int => count($r['trips']), $rows)),
            'missing' => array_sum(array_column($rows, 'missing')),
        ];
    }

    /**
     * Every trip whose commission is owed right now: a booking trip, not
     * cancelled, its time come, with an amount, not yet paid. "Mark paid"
     * pays exactly these, so the button and the figure beside it agree.
     *
     * @return Builder<LimoLeg>
     */
    public static function owedQuery(?Carbon $now = null): Builder
    {
        return self::bookingLegs()
            ->whereNotNull('agent_id')
            ->whereNull('agent_paid_at')
            ->whereNotNull('agent_commission')
            ->where('agent_commission', '>', 0)
            ->where('status', '!=', LimoLeg::STATUS_CANCELLED)
            ->whereNotNull('start_at')
            ->where('start_at', '<=', ($now ?? Carbon::now())->toDateTimeString());
    }

    /**
     * @return Builder<LimoLeg>
     */
    private static function bookingLegs(): Builder
    {
        return LimoLeg::query()->where('legable_type', (new LimoBooking())->getMorphClass());
    }

    /**
     * @return Trip
     */
    private function trip(LimoLeg $leg, Carbon $now): array
    {
        $booking = $leg->legable instanceof LimoBooking ? $leg->legable : null;

        $route = $leg->service_type === LimoLeg::TYPE_CHAUFFEUR
            ? trim(__('Chauffeur') . ' · ' . __(':hours hours', ['hours' => (int) ($leg->hours ?? 0)]) . ' · ' . __('from') . ' ' . (string) ($leg->from_location ?? ''))
            : trim((string) ($leg->from_location ?? '') . ' → ' . (string) ($leg->to_location ?? ''));

        return [
            'id' => (int) $leg->id,
            'date' => $leg->start_at?->format('j-M-Y g:i A') ?? '',
            'reference' => (string) ($leg->reference ?? ''),
            'booking' => (string) ($booking->reference ?? ''),
            'booking_id' => $booking?->id !== null ? (int) $booking->id : null,
            'customer' => (string) ($booking->customer->name ?? ''),
            'route' => $route,
            'status' => (string) $leg->status,
            'amount' => $leg->agent_commission !== null ? round((float) $leg->agent_commission, 3) : null,
            'paid' => $leg->agent_paid_at !== null,
            'paid_on' => $leg->agent_paid_at !== null ? trim($leg->agent_paid_at->format('j-M-Y') . ' ' . ($leg->agent_paid_by !== null ? __('by :name', ['name' => $leg->agent_paid_by]) : '')) : '',
            'upcoming' => $leg->start_at === null || $leg->start_at->gt($now),
        ];
    }
}
