<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverPayment;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPayoutTrip;

/**
 * One name's whole story on Money to pay: what its trips came to, what was
 * paid, what is still owed, its trips day by day for a period, and every
 * payment made to it, on whichever page the payment was recorded.
 *
 * Nothing about money is decided here. What is owed and which trips are still
 * open come from {@see MoneyOwed}, and the trips are the ones it reads
 * ({@see MoneyOwed::tripsOf()}), so this page and the list can never disagree.
 *
 * The payments are every row that carries money for the name:
 * - a payment saved on Money to pay ({@see LimoPayout}), with its proof;
 * - for a driver, a payment recorded on the older Driver payments page;
 * - for a person who brought a job, a "Mark paid" pressed on the older
 *   Commissions page, which left only a stamp on the trips.
 *
 * @phpstan-type Trip array{id: int, at: Carbon|null, reference: string, booking_id: int|null, booking: string, customer: string, route: string, amount: float|null, left: float, state: string, paid_by: string}
 * @phpstan-type Payment array{at: Carbon|null, sort: string, reference: string, amount: float, method: string, by: string, asked_by: string, note: string, payout_id: int|null, proof: bool, trips: int|null, cancelled: bool, cancelled_by: string, cancel_reason: string, source: string, before_start: bool}
 * @phpstan-type History array{id: string, kind: string, key: string, name: string, phone: string, from: Carbon, to: Carbon, counted_from: Carbon|null, earned: float, paid: float, owed: float, ahead: float, rest: float, earned_trips: int, waiting_trips: int, oldest_waiting: Carbon|null, trips: list<Trip>, cut: bool, period_total: float, payments: list<Payment>}
 */
final class PayeeHistory
{
    /** The most trips one page lists. A longer period is cut at this many, the oldest first, and says so. */
    public const MOST_TRIPS = 1000;

    /** Owed in full. */
    public const WAITING = 'waiting';

    /** Part of the trip is paid, the rest is owed. */
    public const PART = 'part';

    public const PAID = 'paid';

    /** The trip has not happened yet: nothing is owed for it so far. */
    public const AHEAD = 'ahead';

    /** The trip names this person or company with no amount typed. */
    public const NO_AMOUNT = 'none';

    /** Answered "nothing to pay" on the trip, or the amount is zero. */
    public const NOTHING = 'nothing';

    /** Saved on Money to pay. */
    public const SOURCE_HERE = 'here';

    /** Recorded on the older Driver payments page. */
    public const SOURCE_DRIVER_PAGE = 'driver_page';

    /** "Mark paid" pressed on the older Commissions page. */
    public const SOURCE_COMMISSION_PAGE = 'commission_page';

    public function __construct(
        private readonly MoneyOwed $money,
        private readonly DriverBalances $balances,
    ) {}

    /**
     * With no period given the page chooses one itself: from the month of
     * the oldest trip still waiting (this month when nothing waits) to the
     * end of this month, so every trip still owed is in sight when it opens.
     *
     * @param int $most the most trips to list ({@see self::MOST_TRIPS})
     * @return History|null null when the id names nobody we know
     */
    public function of(string $kind, string $key, ?Carbon $from = null, ?Carbon $to = null, ?Carbon $now = null, int $most = self::MOST_TRIPS): ?array
    {
        $now ??= Carbon::now();

        $who = $this->who($kind, $key);
        if ($who === null) {
            return null;
        }

        // What the list itself shows for this name right now.
        $open = $this->money->find($kind, $key, $now);
        $left = [];
        $rest = 0.0;
        $oldest = null;
        foreach ($open['lines'] ?? [] as $line) {
            if ($line['leg_id'] === null) {
                $rest = $line['amount'];

                continue;
            }
            $left[$line['leg_id']] = ['amount' => $line['amount'], 'part' => $line['part']];
            if ($line['at'] !== null && ($oldest === null || $line['at']->lt($oldest))) {
                $oldest = $line['at'];
            }
        }

        $from ??= ($oldest ?? $now)->copy()->startOfMonth();
        $to ??= $now->copy()->endOfMonth();

        $totals = $this->totals($kind, $key, $now);
        $payments = $this->payments($kind, $key);

        // One more than the page lists, to know whether the period holds more.
        $most = max(1, $most);
        $legs = $this->money->tripsOf($kind, $key, $from, $to, $most + 1);
        $cut = $legs->count() > $most;
        if ($cut) {
            $legs = $legs->take($most)->values();
        }
        $paidBy = $this->paidBy($kind, $key, $legs->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all());

        $trips = [];
        $periodFils = 0;
        foreach ($legs as $leg) {
            $trip = $this->trip($kind, $leg, $left, $paidBy, $now, $who['per_trip']);
            $trips[] = $trip;
            if ($trip['amount'] !== null && in_array($trip['state'], [self::WAITING, self::PART, self::PAID], true)) {
                $periodFils += MoneyOwed::fils($trip['amount']);
            }
        }

        return [
            'id' => MoneyOwed::id($kind, $key),
            'kind' => $kind,
            'key' => $key,
            'name' => $who['name'],
            'phone' => $who['phone'],
            'from' => $from,
            'to' => $to,
            // A commission has no start date; drivers and companies are counted from one.
            'counted_from' => $kind === LimoPayout::PAYEE_AGENT ? null : DriverBalances::start(),
            'earned' => $totals['earned'],
            'paid' => $totals['paid'],
            'owed' => (float) ($open['amount'] ?? 0.0),
            'ahead' => $totals['ahead'],
            'rest' => $rest,
            'earned_trips' => $totals['trips'],
            'waiting_trips' => count($left),
            'oldest_waiting' => $oldest,
            'trips' => $trips,
            'cut' => $cut,
            'period_total' => MoneyOwed::bd($periodFils),
            'payments' => $payments,
        ];
    }

    /**
     * @return array{name: string, phone: string, per_trip: bool}|null `per_trip`: a driver paid per trip (not on a salary)
     */
    private function who(string $kind, string $key): ?array
    {
        if ($kind === LimoPayout::PAYEE_DRIVER) {
            $driver = ctype_digit($key) ? LimoDriver::query()->find((int) $key) : null;

            return $driver instanceof LimoDriver
                ? ['name' => (string) $driver->name, 'phone' => trim((string) ($driver->phone ?? '')), 'per_trip' => $driver->pay_type === LimoDriver::PAY_TYPE_COMMISSION]
                : null;
        }

        if ($kind === LimoPayout::PAYEE_AGENT) {
            $agent = ctype_digit($key) ? LimoAgent::query()->find((int) $key) : null;

            return $agent instanceof LimoAgent ? ['name' => (string) $agent->name, 'phone' => trim((string) ($agent->phone ?? '')), 'per_trip' => true] : null;
        }

        if ($kind === LimoPayout::PAYEE_COMPANY) {
            $name = $this->money->companyName($key);

            return $name !== null ? ['name' => $name, 'phone' => '', 'per_trip' => true] : null;
        }

        return null;
    }

    /**
     * What the name's trips came to and what was paid, since the list started.
     *
     * @return array{earned: float, paid: float, ahead: float, trips: int}
     */
    private function totals(string $kind, string $key, Carbon $now): array
    {
        if ($kind === LimoPayout::PAYEE_DRIVER) {
            // The Driver payments figures, so the two pages agree.
            $balance = $this->balances->all($now)[(int) $key] ?? null;

            return [
                'earned' => (float) ($balance['earned'] ?? 0.0),
                'paid' => (float) ($balance['paid'] ?? 0.0),
                'ahead' => $balance !== null && $balance['owed'] < 0 ? round(-$balance['owed'], 3) : 0.0,
                'trips' => (int) ($balance['trips'] ?? 0),
            ];
        }

        $earned = 0;
        $paid = 0;
        $count = 0;

        if ($kind === LimoPayout::PAYEE_COMPANY) {
            foreach ($this->money->tripsOf($kind, $key, DriverBalances::start(), $now) as $leg) {
                $fils = MoneyOwed::fils($leg->outside_cost);
                if ($fils > 0) {
                    $earned += $fils;
                    $count++;
                }
            }
            foreach ($this->payouts($kind, $key) as $payout) {
                if (! $payout->isCancelled()) {
                    $paid += MoneyOwed::fils($payout->amount);
                }
            }

            return ['earned' => MoneyOwed::bd($earned), 'paid' => MoneyOwed::bd($paid), 'ahead' => MoneyOwed::bd(max(0, $paid - $earned)), 'trips' => $count];
        }

        // A person who brought a job: paid trip by trip, so "paid" is the
        // commission on the trips marked paid. Read as MoneyOwed::names() does.
        $legs = LimoLeg::query()
            ->where('legable_type', LimoBooking::class)
            ->where('agent_id', (int) $key)
            ->where('agent_commission', '>', 0)
            ->whereNotNull('start_at')
            ->get(['id', 'agent_commission', 'agent_paid_at', 'start_at', 'status']);
        foreach ($legs as $leg) {
            $isPaid = $leg->agent_paid_at !== null;
            $driven = $leg->status !== LimoLeg::STATUS_CANCELLED && $leg->start_at !== null && $leg->start_at->lte($now);
            if (! $isPaid && ! $driven) {
                continue;
            }
            $fils = MoneyOwed::fils($leg->agent_commission);
            $earned += $fils;
            $count++;
            if ($isPaid) {
                $paid += $fils;
            }
        }

        return ['earned' => MoneyOwed::bd($earned), 'paid' => MoneyOwed::bd($paid), 'ahead' => 0.0, 'trips' => $count];
    }

    /**
     * @param array<int, array{amount: float, part: bool}> $left trip id => what is still open on it
     * @param array<int, string> $paidBy trip id => the payment that paid it
     * @param bool $perTrip a driver paid per trip; false for one on a salary
     * @return Trip
     */
    private function trip(string $kind, LimoLeg $leg, array $left, array $paidBy, Carbon $now, bool $perTrip): array
    {
        $booking = $leg->relationLoaded('legable') && $leg->legable instanceof LimoBooking ? $leg->legable : null;

        [$typed, $answer, $stamped] = match ($kind) {
            LimoPayout::PAYEE_DRIVER => [$leg->driver_payment, $leg->driver_pay_answer, false],
            LimoPayout::PAYEE_COMPANY => [$leg->outside_cost, $leg->outside_cost_answer, false],
            default => [$leg->agent_commission, null, $leg->agent_paid_at !== null],
        };
        $fils = $typed !== null ? MoneyOwed::fils($typed) : null;
        // Another company's cost of zero is "not typed": the list reads it so too.
        if ($kind === LimoPayout::PAYEE_COMPANY && $fils === 0) {
            $fils = null;
        }

        // A trip with no amount is "no amount yet" only where the list itself
        // keeps it as "cannot be paid yet" ({@see MoneyOwed::blocked()}):
        // - a driver on a salary is owed nothing per trip, unless the trip
        //   was answered "not agreed yet";
        // - a company trip never asked about, whose cost was typed for the
        //   driver instead, is that driver's;
        // - a commission is asked for from the start date on, not for the
        //   older trips brought over from the old system.
        $nobodyWaits = match ($kind) {
            LimoPayout::PAYEE_DRIVER => ! $perTrip && $answer !== LimoLeg::PAY_NOT_AGREED,
            LimoPayout::PAYEE_COMPANY => $answer === null && $leg->driver_id !== null && MoneyOwed::fils($leg->driver_payment) > 0,
            default => $leg->start_at !== null && $leg->start_at->lt(DriverBalances::start()),
        };

        $open = $left[(int) $leg->id] ?? null;
        $state = match (true) {
            $open !== null => $open['part'] ? self::PART : self::WAITING,
            $stamped => self::PAID,
            $answer === LimoLeg::PAY_NOTHING => self::NOTHING,
            // Not driven yet: nothing is owed so far, with an amount or without.
            $leg->start_at === null || $leg->start_at->gt($now) => self::AHEAD,
            $fils === null => $nobodyWaits ? self::NOTHING : self::NO_AMOUNT,
            $fils <= 0 => self::NOTHING,
            default => self::PAID,
        };

        $route = $leg->service_type === LimoLeg::TYPE_CHAUFFEUR
            ? trim(__('Chauffeur') . ' · ' . __(':hours hours', ['hours' => (int) ($leg->hours ?? 0)]) . ' · ' . __('from') . ' ' . (string) ($leg->from_location ?? ''))
            : trim((string) ($leg->from_location ?? '') . ' → ' . (string) ($leg->to_location ?? ''));

        return [
            'id' => (int) $leg->id,
            'at' => $leg->start_at,
            'reference' => (string) ($leg->reference ?? ''),
            'booking_id' => $leg->legable_id !== 0 ? (int) $leg->legable_id : null,
            'booking' => (string) ($booking->reference ?? ''),
            'customer' => (string) ($booking->customer->name ?? ''),
            'route' => $route,
            'amount' => $fils !== null ? MoneyOwed::bd($fils) : null,
            'left' => (float) ($open['amount'] ?? 0.0),
            'state' => $state,
            'paid_by' => $state === self::PAID ? ($paidBy[(int) $leg->id] ?? '') : '',
        ];
    }

    /**
     * The payment that paid each trip, where a payment named it. A trip paid
     * by money that named no trips has no entry.
     *
     * @param list<int> $legIds
     * @return array<int, string> trip id => the payment's reference
     */
    private function paidBy(string $kind, string $key, array $legIds): array
    {
        if ($legIds === [] || ! LimoPayout::tableReady()) {
            return [];
        }

        $links = LimoPayoutTrip::query()
            ->whereIn('leg_id', $legIds)
            ->whereNotNull('active_key')
            ->whereHas('payout', static fn ($q) => $q->whereNull('cancelled_at')->where('payee_kind', $kind))
            ->with('payout:id,reference,kind,payee_kind,driver_id,agent_id,company_key')
            ->get(['id', 'payout_id', 'leg_id']);

        $paidBy = [];
        foreach ($links as $link) {
            $payout = $link->payout;
            if (! $payout instanceof LimoPayout || $link->leg_id === null || $payout->payeeKey() !== $key) {
                continue;
            }
            $paidBy[(int) $link->leg_id] = $payout->isBeforeStart() ? __('Before the list started') : (string) $payout->reference;
        }

        return $paidBy;
    }

    /**
     * Every Money to pay row written for the name, cancelled ones included.
     *
     * @return Collection<int, LimoPayout>
     */
    private function payouts(string $kind, string $key): Collection
    {
        if (! LimoPayout::tableReady()) {
            /** @var Collection<int, LimoPayout> $none */
            $none = new Collection();

            return $none;
        }

        return LimoPayout::forPayee($kind, $key)
            ->with(['recordedBy:id,name', 'cancelledBy:id,name'])
            ->withCount('trips')
            ->get()
            // The database's own comparison reads two company keys that differ only by an accent as one.
            ->filter(static fn (LimoPayout $payout): bool => $payout->payeeKey() === $key)
            ->values();
    }

    /**
     * Every payment made to the name, the newest first.
     *
     * @return list<Payment>
     */
    private function payments(string $kind, string $key): array
    {
        $rows = [];
        $payouts = $this->payouts($kind, $key);

        if ($kind === LimoPayout::PAYEE_DRIVER && Schema::hasTable('limo_driver_payments')) {
            // A driver's money all sits on Driver payments: a payment saved on
            // Money to pay writes its row there too. Each is listed once, as
            // the Money to pay payment where there is one.
            $byRow = $payouts->whereNotNull('driver_payment_id')->keyBy('driver_payment_id');
            $listed = [];
            $payments = LimoDriverPayment::query()
                ->where('driver_id', (int) $key)
                ->with(['requestedBy:id,name', 'recordedBy:id,name', 'cancelledBy:id,name'])
                ->get();
            foreach ($payments as $payment) {
                $payout = $byRow->get($payment->id);
                if ($payout instanceof LimoPayout) {
                    $listed[$payout->id] = true;
                    $rows[] = $this->payoutRow($payout);

                    continue;
                }
                $rows[] = [
                    'at' => $payment->paid_on,
                    'sort' => self::order($payment->paid_on, $payment->created_at, (int) $payment->id),
                    'reference' => (string) ($payment->reference ?? ''),
                    'amount' => (float) $payment->amount,
                    'method' => (string) $payment->method,
                    'by' => (string) ($payment->recordedBy->name ?? ''),
                    'asked_by' => (string) ($payment->requestedBy->name ?? ''),
                    'note' => trim((string) ($payment->note ?? '')),
                    'payout_id' => null,
                    'proof' => false,
                    'trips' => null,
                    'cancelled' => $payment->cancelled_at !== null,
                    'cancelled_by' => (string) ($payment->cancelledBy->name ?? ''),
                    'cancel_reason' => (string) ($payment->cancel_reason ?? ''),
                    'source' => self::SOURCE_DRIVER_PAGE,
                    'before_start' => $payment->method === 'before_start',
                ];
            }
            foreach ($payouts as $payout) {
                if (! isset($listed[$payout->id])) {
                    $rows[] = $this->payoutRow($payout);
                }
            }
        } else {
            foreach ($payouts as $payout) {
                $rows[] = $this->payoutRow($payout);
            }
        }

        if ($kind === LimoPayout::PAYEE_AGENT) {
            array_push($rows, ...$this->commissionMarks((int) $key, $payouts));
        }

        usort($rows, static fn (array $a, array $b): int => $b['sort'] <=> $a['sort']);

        return $rows;
    }

    /**
     * What the payments are put in order by: the day paid, then the moment
     * written, then the row's own number, so two payments saved in the same
     * second always list the same way round.
     */
    private static function order(?Carbon $day, ?Carbon $written, int $id): string
    {
        return ($day?->format('Y-m-d') ?? '0000-00-00') . sprintf('-%012d-%010d', (int) ($written?->getTimestamp() ?? 0), $id);
    }

    /**
     * @return Payment
     */
    private function payoutRow(LimoPayout $payout): array
    {
        return [
            'at' => $payout->paid_on,
            'sort' => self::order($payout->paid_on, $payout->created_at, (int) $payout->id),
            'reference' => (string) ($payout->reference ?? ''),
            'amount' => (float) $payout->amount,
            'method' => (string) ($payout->method ?? ''),
            'by' => (string) ($payout->recordedBy->name ?? ''),
            'asked_by' => '',
            // A "Start clean" row's stored note is plain English; the page says it in the reader's language.
            'note' => $payout->isBeforeStart() ? '' : trim((string) ($payout->note ?? '')),
            'payout_id' => (int) $payout->id,
            'proof' => $payout->hasProof(),
            'trips' => (int) ($payout->getAttribute('trips_count') ?? 0),
            'cancelled' => $payout->isCancelled(),
            'cancelled_by' => (string) ($payout->cancelledBy->name ?? ''),
            'cancel_reason' => (string) ($payout->cancel_reason ?? ''),
            'source' => self::SOURCE_HERE,
            'before_start' => $payout->isBeforeStart(),
        ];
    }

    /**
     * "Mark paid" pressed on the older Commissions page: it stamped the trips
     * and wrote no payment row. Trips stamped at the same moment are one
     * payment. The trips a Money to pay payment stamped are not repeated.
     *
     * @param Collection<int, LimoPayout> $payouts the name's Money to pay rows
     * @return list<Payment>
     */
    private function commissionMarks(int $agentId, Collection $payouts): array
    {
        $standing = $payouts->filter(static fn (LimoPayout $payout): bool => ! $payout->isCancelled())->pluck('id')->all();
        $paidHere = $standing === [] ? [] : LimoPayoutTrip::query()
            ->whereIn('payout_id', $standing)
            ->whereNotNull('leg_id')
            ->whereNotNull('active_key')
            ->pluck('leg_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $legs = LimoLeg::query()
            ->where('legable_type', LimoBooking::class)
            ->where('agent_id', $agentId)
            ->whereNotNull('agent_paid_at')
            ->when($paidHere !== [], static fn ($q) => $q->whereNotIn('id', $paidHere))
            ->orderBy('agent_paid_at')
            ->orderBy('id')
            ->get(['id', 'agent_commission', 'agent_paid_at', 'agent_paid_by', 'agent_expense_id']);
        if ($legs->isEmpty()) {
            return [];
        }

        $expenses = LimoExpense::query()
            ->whereKey($legs->pluck('agent_expense_id')->filter()->unique()->all())
            ->pluck('reference', 'id');

        $rows = [];
        foreach ($legs->groupBy(static fn (LimoLeg $leg): string => (string) $leg->agent_paid_at?->format('Y-m-d H:i:s') . '|' . (string) $leg->agent_paid_by) as $mine) {
            /** @var LimoLeg $first */
            $first = $mine->first();
            $fils = 0;
            foreach ($mine as $leg) {
                $fils += MoneyOwed::fils($leg->agent_commission);
            }

            $rows[] = [
                'at' => $first->agent_paid_at,
                'sort' => self::order($first->agent_paid_at, $first->agent_paid_at, (int) $first->id),
                'reference' => (string) ($expenses[$first->agent_expense_id] ?? ''),
                'amount' => MoneyOwed::bd($fils),
                'method' => '',
                'by' => (string) ($first->agent_paid_by ?? ''),
                'asked_by' => '',
                'note' => '',
                'payout_id' => null,
                'proof' => false,
                'trips' => $mine->count(),
                'cancelled' => false,
                'cancelled_by' => '',
                'cancel_reason' => '',
                'source' => self::SOURCE_COMMISSION_PAGE,
                'before_start' => false,
            ];
        }

        return $rows;
    }
}
