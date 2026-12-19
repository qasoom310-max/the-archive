<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use App\Erp\Views\ValueFormat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPayoutTrip;

/**
 * Who is waiting for money from us, and for which trips.
 *
 * Three kinds of name:
 *
 * - An OUTSIDE DRIVER, paid per trip. The amount is the one the Driver
 *   payments page shows as owed ({@see DriverBalances}: trips driven from the
 *   start date up to now, less every payment not cancelled), so the two pages
 *   can never disagree.
 * - ANOTHER COMPANY whose car ran the trip: the cost typed as "What we pay
 *   them" on a trip that is driven and not cancelled, from the same start
 *   date. Spellings of one company are read as one name (capitals, spaces and
 *   dots ignored); the text on the trip is never rewritten.
 * - A PERSON WHO BROUGHT THE JOB: exactly the trips the Commissions page
 *   counts as owed now ({@see TripCommissions::owedQuery()}).
 *
 * Drivers and companies keep a running account, because a payment can be
 * recorded without naming its trips (the older Driver payments page does
 * that). Money paid beyond the trips it named is taken off the oldest open
 * trips first; when the trips a payment closed are worth more than was paid
 * for them, the difference shows as one line, "left from before".
 *
 * A trip that names someone but has no amount is never owed: it is listed
 * apart, as "cannot be paid yet", so it is not forgotten.
 *
 * A company trip that a standing payment paid stays with the name that was
 * paid, whatever the trip's company reads today. A spelling corrected after
 * the payment must never make the same trip owed a second time; a payment
 * that went to the wrong company is cancelled, and the trip is owed again.
 *
 * Money is added up in thousandths of a dinar (whole numbers), not floats.
 *
 * @phpstan-type Line array{id: string, leg_id: int|null, at: Carbon|null, date: string, reference: string, booking_id: int|null, booking: string, customer: string, route: string, full: float, amount: float, part: bool, note: string}
 * @phpstan-type Payee array{id: string, kind: string, key: string, name: string, phone: string, amount: float, paid: float, trips: int, since: Carbon|null, days: int|null, lines: list<Line>}
 * @phpstan-type Due array{leg: LimoLeg, fils: int, note: string}
 * @phpstan-type Name array{id: string, kind: string, key: string, name: string, trips: int, earned: float, paid: float, owed: float, ahead: float}
 */
final class MoneyOwed
{
    /** The line that is not one trip: what is left from trips already closed. */
    public const REST = 'rest';

    public function __construct(private readonly DriverBalances $balances) {}

    /**
     * A company's name as one key: capitals, spaces and dots ignored, the way
     * the money-out check counts companies. A name made only of signs keeps
     * its trimmed lower-case text, so it is still one name.
     */
    public static function companyKey(string $name): string
    {
        $name = trim($name);
        $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name));

        return mb_substr($key !== '' ? $key : mb_strtolower($name), 0, 190);
    }

    public static function id(string $kind, string $key): string
    {
        return $kind . ':' . $key;
    }

    /**
     * @return array{0: string, 1: string}|null kind and key, or null when the text is not a name's id
     */
    public static function parseId(string $id): ?array
    {
        $at = strpos($id, ':');
        if ($at === false) {
            return null;
        }

        $kind = substr($id, 0, $at);
        $key = substr($id, $at + 1);
        if (! in_array($kind, LimoPayout::PAYEE_KINDS, true) || $key === '' || mb_strlen($key) > 190) {
            return null;
        }
        if ($kind !== LimoPayout::PAYEE_COMPANY && ! ctype_digit($key)) {
            return null;
        }

        return [$kind, $key];
    }

    public static function fils(float|int|string|null $amount): int
    {
        return (int) round((float) $amount * 1000);
    }

    public static function bd(int $fils): float
    {
        return round($fils / 1000, 3);
    }

    /**
     * Every name owed money now, the one waiting longest first.
     *
     * @return list<Payee>
     */
    public function waiting(?Carbon $now = null, bool $detail = false): array
    {
        $now ??= Carbon::now();
        $closed = $this->closedLegs();

        $rows = [
            ...$this->drivers($now, $detail, $closed[LimoPayout::PAYEE_DRIVER] ?? [], null),
            ...$this->companies($now, $detail, $closed[LimoPayout::PAYEE_COMPANY] ?? [], null),
            ...$this->agents($now, $detail, null),
        ];

        usort($rows, static function (array $a, array $b): int {
            $left = $a['since']?->getTimestamp() ?? PHP_INT_MAX;
            $right = $b['since']?->getTimestamp() ?? PHP_INT_MAX;

            return [$left, $b['amount'], $a['name']] <=> [$right, $a['amount'], $b['name']];
        });

        return $rows;
    }

    /**
     * One name with its open trips, or null when nothing is waiting for it.
     *
     * @return Payee|null
     */
    public function find(string $kind, string $key, ?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();

        $rows = match ($kind) {
            LimoPayout::PAYEE_DRIVER => ctype_digit($key) ? $this->drivers($now, true, $this->closedLegs()[LimoPayout::PAYEE_DRIVER] ?? [], (int) $key) : [],
            LimoPayout::PAYEE_COMPANY => $this->companies($now, true, $this->closedLegs()[LimoPayout::PAYEE_COMPANY] ?? [], $key),
            LimoPayout::PAYEE_AGENT => ctype_digit($key) ? $this->agents($now, true, (int) $key) : [],
            default => [],
        };

        return $rows[0] ?? null;
    }

    /**
     * Every name with a driven trip that has an amount, or a payment, since
     * the list started, owed something now or not: outside drivers, other
     * companies and the people who brought a job, each with what its trips
     * came to, what was paid and what is still owed.
     * The "All names" tab, and the way into a name's history.
     *
     * "Owed" is the figure {@see waiting()} shows for the name, so the two
     * can never disagree. A name paid more than its trips came to carries
     * the difference as `ahead`.
     *
     * @return list<Name> the most owed first, then by name
     */
    public function names(?Carbon $now = null): array
    {
        $now ??= Carbon::now();

        $owed = [];
        foreach ($this->waiting($now) as $row) {
            $owed[$row['id']] = $row['amount'];
        }

        $rows = [];

        // Outside drivers: the figures of the Driver payments page.
        $balances = $this->balances->all($now);
        $driverNames = $balances === [] ? [] : LimoDriver::query()->whereKey(array_keys($balances))->pluck('name', 'id')->all();
        foreach ($balances as $driverId => $balance) {
            $id = self::id(LimoPayout::PAYEE_DRIVER, (string) $driverId);
            // A driver with no driven trip and no payment has no story yet.
            if ($balance['trips'] === 0 && $balance['paid'] <= 0 && ! isset($owed[$id])) {
                continue;
            }
            $rows[] = [
                'id' => $id,
                'kind' => LimoPayout::PAYEE_DRIVER,
                'key' => (string) $driverId,
                'name' => (string) ($driverNames[$driverId] ?? $balance['name']),
                'trips' => $balance['trips'],
                'earned' => $balance['earned'],
                'paid' => $balance['paid'],
                'owed' => $owed[$id] ?? 0.0,
                'ahead' => $balance['owed'] < 0 ? round(-$balance['owed'], 3) : 0.0,
            ];
        }

        // Other companies: every one with a driven trip that has an amount.
        $book = $this->companyBook($now, false, $this->closedLegs()[LimoPayout::PAYEE_COMPANY] ?? [], null);
        foreach ($book['groups'] as $key => $due) {
            $key = (string) $key;
            $id = self::id(LimoPayout::PAYEE_COMPANY, $key);
            $earned = 0;
            foreach ($due as $row) {
                $earned += $row['fils'];
            }
            $paid = $book['paid'][$key] ?? 0;
            $rows[] = [
                'id' => $id,
                'kind' => LimoPayout::PAYEE_COMPANY,
                'key' => $key,
                'name' => $book['names'][$key],
                'trips' => count($due),
                'earned' => self::bd($earned),
                'paid' => self::bd($paid),
                'owed' => $owed[$id] ?? 0.0,
                'ahead' => self::bd(max(0, $paid - $earned)),
            ];
        }

        // People who brought a job: a commission is paid trip by trip, so
        // "paid" is the commission on the trips marked paid.
        $legs = LimoLeg::query()
            ->where('legable_type', LimoBooking::class)
            ->whereNotNull('agent_id')
            ->where('agent_commission', '>', 0)
            ->whereNotNull('start_at')
            ->where(static function (Builder $q) use ($now): void {
                // Driven and not cancelled, or already paid (a paid trip stays, cancelled or not).
                $q->where(static function (Builder $driven) use ($now): void {
                    $driven->where('status', '!=', LimoLeg::STATUS_CANCELLED)->where('start_at', '<=', $now->toDateTimeString());
                })->orWhereNotNull('agent_paid_at');
            })
            ->get(['id', 'agent_id', 'agent_commission', 'agent_paid_at']);
        if ($legs->isNotEmpty()) {
            $agents = LimoAgent::query()->whereKey($legs->pluck('agent_id')->unique()->all())->pluck('name', 'id')->all();
            foreach ($legs->groupBy('agent_id') as $agentId => $mine) {
                if (! isset($agents[$agentId])) {
                    continue;
                }
                $earned = 0;
                $paid = 0;
                foreach ($mine as $leg) {
                    /** @var LimoLeg $leg */
                    $fils = self::fils($leg->agent_commission);
                    $earned += $fils;
                    if ($leg->agent_paid_at !== null) {
                        $paid += $fils;
                    }
                }
                $id = self::id(LimoPayout::PAYEE_AGENT, (string) $agentId);
                $rows[] = [
                    'id' => $id,
                    'kind' => LimoPayout::PAYEE_AGENT,
                    'key' => (string) $agentId,
                    'name' => (string) $agents[$agentId],
                    'trips' => $mine->count(),
                    'earned' => self::bd($earned),
                    'paid' => self::bd($paid),
                    'owed' => $owed[$id] ?? 0.0,
                    'ahead' => 0.0,
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$b['owed'], mb_strtolower($a['name']), $a['id']] <=> [$a['owed'], mb_strtolower($b['name']), $b['id']]);

        return $rows;
    }

    /**
     * Every booking trip that names one person or company and starts between
     * two moments, the oldest first, with its booking and customer. Read with
     * the list's own rules, so a name's history and the list can never show
     * different trips:
     *
     * - a cancelled trip is left out (for a commission it stays when the
     *   commission was already handed over, as on the Commissions page);
     * - drivers and companies are counted from the start date, never before;
     * - a company trip stays with the name it was paid under.
     *
     * A trip is returned whether it has an amount or not, driven or not: the
     * history says which is which.
     *
     * @param int|null $most read no more than this many, the oldest first (a period of years would be too much for one page)
     * @return Collection<int, LimoLeg>
     */
    public function tripsOf(string $kind, string $key, Carbon $from, Carbon $to, ?int $most = null): Collection
    {
        if ($kind === LimoPayout::PAYEE_AGENT) {
            return LimoLeg::query()
                ->where('legable_type', LimoBooking::class)
                ->where('agent_id', (int) $key)
                ->where(static function (Builder $q): void {
                    $q->where('status', '!=', LimoLeg::STATUS_CANCELLED)->orWhereNotNull('agent_paid_at');
                })
                ->where('start_at', '>=', $from->toDateTimeString())
                ->where('start_at', '<=', $to->toDateTimeString())
                ->with('legable.customer')
                ->orderBy('start_at')
                ->orderBy('id')
                ->when($most !== null, static fn (Builder $q): Builder => $q->limit((int) $most))
                ->get();
        }

        $start = DriverBalances::start();
        $query = $this->bookingLegs($start, true)
            ->where('start_at', '>=', ($from->lt($start) ? $start : $from)->toDateTimeString())
            ->where('start_at', '<=', $to->toDateTimeString());

        if ($kind === LimoPayout::PAYEE_DRIVER) {
            return $query
                ->where('driver_id', (int) $key)
                ->when($most !== null, static fn (Builder $q): Builder => $q->limit((int) $most))
                ->get();
        }

        $paidUnder = $this->paidUnder($this->closedLegs()[LimoPayout::PAYEE_COMPANY] ?? []);

        // Whose trip it is is only known once it is read, so the cut comes after.
        $mine = $query
            ->whereNull('car_id')
            ->whereNotNull('outside_company')
            ->get()
            ->filter(static fn (LimoLeg $leg): bool => $leg->hasOutsideCar()
                && ($paidUnder[(int) $leg->id] ?? self::companyKey((string) $leg->outside_company)) === $key)
            ->values();

        return $most !== null ? $mine->take($most)->values() : $mine;
    }

    /**
     * The name to show for a company: the spelling typed most since the
     * start date; for a name no trip carries any more, the one it was last
     * paid under. Null when the key names no company we know.
     */
    public function companyName(string $key): ?string
    {
        $name = $this->companyNames(DriverBalances::start())[$key] ?? null;
        if ($name !== null) {
            return $name;
        }

        // Compared here by the exact key: the database's own comparison
        // reads two keys that differ only by an accent as one.
        $paid = LimoPayout::query()
            ->where('payee_kind', LimoPayout::PAYEE_COMPANY)
            ->where('company_key', $key)
            ->orderByDesc('id')
            ->get(['id', 'company_key', 'payee_name'])
            ->first(static fn (LimoPayout $payout): bool => (string) $payout->company_key === $key);

        return $paid instanceof LimoPayout ? (string) $paid->payee_name : null;
    }

    /**
     * What every other company together is still owed now: the companies of
     * {@see waiting()} added up, for the one figure Profit & Expenses prints.
     */
    public function owedToCompanies(?Carbon $now = null): float
    {
        $now ??= Carbon::now();

        $fils = 0;
        foreach ($this->companies($now, false, $this->closedLegs()[LimoPayout::PAYEE_COMPANY] ?? [], null) as $row) {
            $fils += self::fils($row['amount']);
        }

        return self::bd($fils);
    }

    /**
     * Trips that name someone but carry no amount, so they cannot be paid yet.
     * Each row is one name with those trips, the oldest first.
     *
     * - A company: a trip in its car with no amount for it. On a trip saved
     *   before the Assign box asked, a cost typed in the Commission box shows
     *   under that driver and stays there.
     * - A driver: a trip given to a driver paid per trip with no amount (the
     *   trips the Outside drivers page flags), and a trip answered "not
     *   agreed yet" for its driver, whatever his pay type.
     * - A person who brought the job: named on a trip with no commission.
     *
     * A trip answered "nothing to pay" in the Assign box is not here: nobody
     * is waiting for it ({@see LimoLeg::PAY_ANSWERS}).
     *
     * @return list<Payee>
     */
    public function blocked(?Carbon $now = null, bool $detail = false): array
    {
        $now ??= Carbon::now();
        $start = DriverBalances::start();
        $rows = [];

        // Companies.
        $groups = [];
        $notes = [];
        foreach ($this->outsideLegs($start, $now, $detail) as $leg) {
            // Owed to the company (it is in the list), or answered "nothing
            // to pay": either way nobody is left waiting for an amount.
            if (self::fils($leg->outside_cost) > 0 || $leg->outside_cost_answer === LimoLeg::PAY_NOTHING) {
                continue;
            }
            // Never asked (a trip from before the question), with the cost
            // typed in the Commission box: it shows under that driver.
            if ($leg->outside_cost_answer === null && $leg->driver_id !== null && self::fils($leg->driver_payment) > 0) {
                continue;
            }
            // An amount typed for a driver with no driver chosen names nobody:
            // it is kept in sight here instead of being lost.
            if (self::fils($leg->driver_payment) > 0) {
                $notes[(int) $leg->id] = __(':amount is typed for the driver, but no driver is chosen on the trip.', ['amount' => ValueFormat::money((float) $leg->driver_payment)]);
            }
            $groups[self::companyKey((string) $leg->outside_company)][] = $leg;
        }
        $names = $groups === [] ? [] : $this->companyNames($start);
        foreach ($groups as $key => $legs) {
            $key = (string) $key;
            $rows[] = $this->blockedRow(LimoPayout::PAYEE_COMPANY, $key, $names[$key] ?? trim((string) $legs[0]->outside_company), '', $legs, $now, $notes);
        }

        // Drivers: one paid per trip with no amount on the trip, and anyone
        // whose amount for the trip was answered "not agreed yet". (A driver
        // answered "nothing to pay" is owed nothing, whatever his pay type
        // became since.)
        $perTrip = LimoDriver::query()->where('pay_type', LimoDriver::PAY_TYPE_COMMISSION)->pluck('id')->all();
        $legs = $this->bookingLegs($start, $detail)
            ->whereNotNull('driver_id')
            ->whereNull('driver_payment')
            ->where(static function (Builder $q) use ($perTrip): void {
                $q->where('driver_pay_answer', LimoLeg::PAY_NOT_AGREED);
                if ($perTrip !== []) {
                    $q->orWhereIn('driver_id', $perTrip);
                }
            })
            ->get()
            ->filter(static fn (LimoLeg $leg): bool => $leg->driver_pay_answer !== LimoLeg::PAY_NOTHING
                && $leg->start_at !== null && $leg->start_at->lte($now));
        if ($legs->isNotEmpty()) {
            $drivers = LimoDriver::query()->whereKey($legs->pluck('driver_id')->unique()->all())->get()->keyBy('id');
            foreach ($legs->groupBy('driver_id') as $driverId => $mine) {
                $driver = $drivers->get((int) $driverId);
                if (! $driver instanceof LimoDriver) {
                    continue;
                }
                $rows[] = $this->blockedRow(LimoPayout::PAYEE_DRIVER, (string) $driver->id, (string) $driver->name, (string) ($driver->phone ?? ''), array_values($mine->all()), $now);
            }
        }

        // People who brought the job.
        $legs = $this->bookingLegs($start, $detail)
            ->whereNotNull('agent_id')
            ->whereNull('agent_commission')
            ->whereNull('agent_paid_at')
            ->get()
            ->filter(static fn (LimoLeg $leg): bool => $leg->start_at !== null && $leg->start_at->lte($now));
        if ($legs->isNotEmpty()) {
            $agents = LimoAgent::query()->whereKey($legs->pluck('agent_id')->unique()->all())->get()->keyBy('id');
            foreach ($legs->groupBy('agent_id') as $agentId => $mine) {
                $agent = $agents->get((int) $agentId);
                if (! $agent instanceof LimoAgent) {
                    continue;
                }
                $rows[] = $this->blockedRow(LimoPayout::PAYEE_AGENT, (string) $agent->id, (string) $agent->name, (string) ($agent->phone ?? ''), array_values($mine->all()), $now);
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a['since']?->getTimestamp() ?? PHP_INT_MAX, $a['name']] <=> [$b['since']?->getTimestamp() ?? PHP_INT_MAX, $b['name']]);

        return $rows;
    }

    /**
     * @param array<string, array<int, true>> $closed driver id => trips a standing payment closed
     * @return list<Payee>
     */
    private function drivers(Carbon $now, bool $detail, array $closed, ?int $only): array
    {
        $owing = array_filter($this->balances->all($now), static fn (array $row): bool => $row['owed'] > 0.0005);
        if ($only !== null) {
            $owing = array_intersect_key($owing, [$only => true]);
        }
        if ($owing === []) {
            return [];
        }

        $ids = array_keys($owing);
        $drivers = LimoDriver::query()->whereKey($ids)->get()->keyBy('id');

        // The same trips DriverBalances adds up as earned.
        $legs = $this->bookingLegs(DriverBalances::start(), $detail)
            ->whereIn('driver_id', $ids)
            ->whereNotNull('driver_payment')
            ->get()
            ->filter(static fn (LimoLeg $leg): bool => $leg->start_at !== null && $leg->start_at->lte($now))
            ->groupBy('driver_id');

        $rows = [];
        foreach ($owing as $id => $balance) {
            $due = [];
            foreach ($legs->get($id, collect()) as $leg) {
                /** @var LimoLeg $leg */
                $also = $leg->hasOutsideCar() && self::fils($leg->outside_cost) > 0
                    ? __(':company is also paid :amount for the car on this trip.', ['company' => trim((string) $leg->outside_company), 'amount' => ValueFormat::money((float) $leg->outside_cost)])
                    : '';
                $due[] = ['leg' => $leg, 'fils' => self::fils($leg->driver_payment), 'note' => $also];
            }

            $driver = $drivers->get($id);
            $row = $this->account(
                LimoPayout::PAYEE_DRIVER,
                (string) $id,
                $driver instanceof LimoDriver ? (string) $driver->name : $balance['name'],
                $driver instanceof LimoDriver ? (string) ($driver->phone ?? '') : '',
                $due,
                $closed[(string) $id] ?? [],
                self::fils($balance['paid']),
                $now,
            );
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, array<int, true>> $closed company key => trips a standing payment closed
     * @return list<Payee>
     */
    private function companies(Carbon $now, bool $detail, array $closed, ?string $only): array
    {
        $book = $this->companyBook($now, $detail, $closed, $only);

        $rows = [];
        foreach ($book['groups'] as $key => $due) {
            $key = (string) $key;
            $row = $this->account(
                LimoPayout::PAYEE_COMPANY,
                $key,
                $book['names'][$key],
                '',
                $due,
                $closed[$key] ?? [],
                $book['paid'][$key] ?? 0,
                $now,
            );
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * The other companies' books: each one's driven trips that carry an
     * amount, the name to show for it, and everything paid to it.
     *
     * @param array<string, array<int, true>> $closed company key => trips a standing payment closed
     * @return array{groups: array<string, list<Due>>, names: array<string, string>, paid: array<string, int>}
     */
    private function companyBook(Carbon $now, bool $detail, array $closed, ?string $only): array
    {
        $start = DriverBalances::start();

        // The name each paid trip was paid under: it keeps that name's account.
        $paidUnder = $this->paidUnder($closed);

        $groups = [];
        foreach ($this->outsideLegs($start, $now, $detail) as $leg) {
            $fils = self::fils($leg->outside_cost);
            if ($fils <= 0) {
                continue;
            }
            $key = $paidUnder[(int) $leg->id] ?? self::companyKey((string) $leg->outside_company);
            if ($only !== null && $key !== $only) {
                continue;
            }

            $driverToo = $leg->driver_id !== null && self::fils($leg->driver_payment) > 0
                ? __('The driver :driver is also paid :amount for this trip.', ['driver' => trim((string) ($leg->driver ?? '')), 'amount' => ValueFormat::money((float) $leg->driver_payment)])
                : '';
            $groups[$key][] = ['leg' => $leg, 'fils' => $fils, 'note' => $driverToo];
        }
        if ($groups === []) {
            return ['groups' => [], 'names' => [], 'paid' => []];
        }

        $typed = $this->companyNames($start);

        // Added up here, by the exact key. A GROUP BY in the database follows
        // its collation, and MySQL's reads two keys that differ only by an
        // accent as one, which the grouping above does not.
        $paid = [];
        $paidNames = [];
        $payouts = LimoPayout::query()
            ->whereNull('cancelled_at')
            ->where('payee_kind', LimoPayout::PAYEE_COMPANY)
            ->orderBy('id')
            ->get(['id', 'company_key', 'payee_name', 'amount']);
        foreach ($payouts as $payout) {
            $paidKey = (string) $payout->company_key;
            $paid[$paidKey] = ($paid[$paidKey] ?? 0) + self::fils($payout->amount);
            $paidNames[$paidKey] = (string) $payout->payee_name;
        }

        $names = [];
        foreach ($groups as $key => $due) {
            $key = (string) $key;
            // The spelling typed most; for a name no trip carries any more, the one it was paid under.
            $names[$key] = $typed[$key] ?? $paidNames[$key] ?? trim((string) $due[0]['leg']->outside_company);
        }

        return ['groups' => $groups, 'names' => $names, 'paid' => $paid];
    }

    /**
     * The name each paid company trip was paid under.
     *
     * @param array<string, array<int, true>> $closed company key => trips a standing payment closed
     * @return array<int, string> trip id => company key
     */
    private function paidUnder(array $closed): array
    {
        $paidUnder = [];
        foreach ($closed as $key => $legIds) {
            foreach (array_keys($legIds) as $legId) {
                $paidUnder[(int) $legId] = (string) $key;
            }
        }

        return $paidUnder;
    }

    /**
     * @return list<Payee>
     */
    private function agents(Carbon $now, bool $detail, ?int $only): array
    {
        // Exactly what the Commissions page counts as owed now.
        $legs = TripCommissions::owedQuery($now)
            ->when($only !== null, static fn ($q) => $q->where('agent_id', $only))
            ->when($detail, static fn ($q) => $q->with('legable.customer'))
            ->orderBy('start_at')
            ->orderBy('id')
            ->get();
        if ($legs->isEmpty()) {
            return [];
        }

        $agents = LimoAgent::query()->whereKey($legs->pluck('agent_id')->unique()->all())->get()->keyBy('id');

        $rows = [];
        foreach ($legs->groupBy('agent_id') as $agentId => $mine) {
            $agent = $agents->get((int) $agentId);
            if (! $agent instanceof LimoAgent) {
                continue;
            }

            $due = [];
            foreach ($mine as $leg) {
                /** @var LimoLeg $leg */
                $due[] = ['leg' => $leg, 'fils' => self::fils($leg->agent_commission), 'note' => ''];
            }

            // Commission has no running account: a trip is paid or it is not.
            $row = $this->account(LimoPayout::PAYEE_AGENT, (string) $agent->id, (string) $agent->name, (string) ($agent->phone ?? ''), $due, [], 0, $now);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * One name's open lines from its due trips, the trips already closed by a
     * standing payment, and everything paid to it.
     *
     * @param list<Due> $due the name's trips with an amount, driven, oldest first
     * @param array<int, true> $closed
     * @return Payee|null null when nothing is left to pay
     */
    private function account(string $kind, string $key, string $name, string $phone, array $due, array $closed, int $paid, Carbon $now): ?array
    {
        usort($due, static fn (array $a, array $b): int => [$a['leg']->start_at?->getTimestamp() ?? 0, $a['leg']->id] <=> [$b['leg']->start_at?->getTimestamp() ?? 0, $b['leg']->id]);

        $closedValue = 0;
        $lastClosed = null;
        $open = [];
        foreach ($due as $row) {
            if (isset($closed[(int) $row['leg']->id])) {
                $closedValue += $row['fils'];
                $lastClosed = $row['leg']->start_at;

                continue;
            }
            $open[] = $row;
        }

        // Paid beyond the trips the payments named: taken off the oldest open
        // trips first. A minus amount typed on a trip works the same way.
        $credit = $paid - $closedValue;
        foreach ($open as $row) {
            if ($row['fils'] < 0) {
                $credit += -$row['fils'];
            }
        }

        $rest = 0;
        if ($credit < 0) {
            $rest = -$credit;
            $credit = 0;
        }

        $lines = [];
        $total = 0;
        foreach ($open as $row) {
            $full = $row['fils'];
            if ($full <= 0) {
                continue;
            }

            $covered = min($credit, $full);
            $credit -= $covered;
            $left = $full - $covered;
            if ($left <= 0) {
                continue;
            }

            $lines[] = $this->line($row['leg'], $full, $left, $row['note']);
            $total += $left;
        }

        if ($rest > 0) {
            $lines[] = [
                'id' => self::REST,
                'leg_id' => null,
                'at' => $lastClosed,
                'date' => '',
                'reference' => '',
                'booking_id' => null,
                'booking' => '',
                'customer' => '',
                'route' => __('Left from before: the trips already paid were worth more than the money paid for them.'),
                'full' => self::bd($rest),
                'amount' => self::bd($rest),
                'part' => false,
                'note' => '',
            ];
            $total += $rest;
        }

        if ($total <= 0) {
            return null;
        }

        $since = null;
        foreach ($lines as $line) {
            if ($line['at'] !== null && ($since === null || $line['at']->lt($since))) {
                $since = $line['at'];
            }
        }

        return [
            'id' => self::id($kind, $key),
            'kind' => $kind,
            'key' => $key,
            'name' => $name,
            'phone' => $phone,
            'amount' => self::bd($total),
            // Everything paid to the name so far (nothing for a commission,
            // which has no running account).
            'paid' => self::bd($paid),
            'trips' => count(array_filter($lines, static fn (array $line): bool => $line['leg_id'] !== null)),
            'since' => $since,
            'days' => self::daysSince($since, $now),
            'lines' => $lines,
        ];
    }

    /** Whole calendar days since a trip: one driven late last night is "1 day", not "today". */
    public static function daysSince(?Carbon $since, Carbon $now): ?int
    {
        if ($since === null) {
            return null;
        }

        return max(0, (int) round($since->copy()->startOfDay()->diffInDays($now->copy()->startOfDay(), false)));
    }

    /**
     * @param list<LimoLeg> $legs
     * @param array<int, string> $notes trip id => what is wrong with it, when it is not simply a missing amount
     * @return Payee
     */
    private function blockedRow(string $kind, string $key, string $name, string $phone, array $legs, Carbon $now, array $notes = []): array
    {
        usort($legs, static fn (LimoLeg $a, LimoLeg $b): int => [$a->start_at?->getTimestamp() ?? 0, $a->id] <=> [$b->start_at?->getTimestamp() ?? 0, $b->id]);

        $lines = array_map(fn (LimoLeg $leg): array => $this->line($leg, 0, 0, $notes[(int) $leg->id] ?? ''), $legs);
        $since = $legs[0]->start_at ?? null;

        return [
            'id' => self::id($kind, $key),
            'kind' => $kind,
            'key' => $key,
            'name' => $name,
            'phone' => $phone,
            'amount' => 0.0,
            'paid' => 0.0,
            'trips' => count($lines),
            'since' => $since,
            'days' => self::daysSince($since, $now),
            'lines' => $lines,
        ];
    }

    /**
     * @return Line
     */
    private function line(LimoLeg $leg, int $full, int $left, string $note): array
    {
        // Read only when the caller loaded it ($detail); the list page does not.
        $booking = $leg->relationLoaded('legable') && $leg->legable instanceof LimoBooking ? $leg->legable : null;

        $route = $leg->service_type === LimoLeg::TYPE_CHAUFFEUR
            ? trim(__('Chauffeur') . ' · ' . __(':hours hours', ['hours' => (int) ($leg->hours ?? 0)]) . ' · ' . __('from') . ' ' . (string) ($leg->from_location ?? ''))
            : trim((string) ($leg->from_location ?? '') . ' → ' . (string) ($leg->to_location ?? ''));

        return [
            'id' => 't' . $leg->id,
            'leg_id' => (int) $leg->id,
            'at' => $leg->start_at,
            'date' => $leg->start_at?->format('j-M-Y') ?? '',
            'reference' => (string) ($leg->reference ?? ''),
            'booking_id' => $leg->legable_id !== 0 ? (int) $leg->legable_id : null,
            'booking' => (string) ($booking->reference ?? ''),
            'customer' => (string) ($booking->customer->name ?? ''),
            'route' => $route,
            'full' => self::bd($full),
            'amount' => self::bd($left),
            'part' => $left < $full,
            'note' => $note,
        ];
    }

    /**
     * Booking trips, not cancelled, from the start date. A quotation is not a job.
     *
     * @return Builder<LimoLeg>
     */
    private function bookingLegs(Carbon $start, bool $detail): Builder
    {
        return LimoLeg::query()
            ->where('legable_type', LimoBooking::class)
            ->where('status', '!=', LimoLeg::STATUS_CANCELLED)
            ->where('start_at', '>=', $start)
            ->when($detail, static fn ($q) => $q->with('legable.customer'))
            ->orderBy('start_at')
            ->orderBy('id');
    }

    /**
     * Trips that ran in another company's car and are already driven.
     *
     * @return Collection<int, LimoLeg>
     */
    private function outsideLegs(Carbon $start, Carbon $now, bool $detail): Collection
    {
        return $this->bookingLegs($start, $detail)
            ->whereNull('car_id')
            ->whereNotNull('outside_company')
            ->get()
            ->filter(static fn (LimoLeg $leg): bool => $leg->hasOutsideCar() && $leg->start_at !== null && $leg->start_at->lte($now))
            ->values();
    }

    /**
     * The spelling to show for each company: the one typed most often.
     *
     * @return array<string, string> company key => name
     */
    private function companyNames(Carbon $start): array
    {
        $counts = [];
        $typed = LimoLeg::query()
            ->where('legable_type', LimoBooking::class)
            ->whereNull('car_id')
            ->whereNotNull('outside_company')
            ->where('start_at', '>=', $start)
            ->pluck('outside_company');
        foreach ($typed as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }
            $key = self::companyKey($name);
            $counts[$key][$name] = ($counts[$key][$name] ?? 0) + 1;
        }

        $names = [];
        foreach ($counts as $key => $spellings) {
            $best = '';
            $most = 0;
            foreach ($spellings as $name => $count) {
                $name = (string) $name;
                if ($count > $most || ($count === $most && strcmp($name, $best) < 0)) {
                    $best = $name;
                    $most = $count;
                }
            }
            $names[(string) $key] = $best;
        }

        return $names;
    }

    /**
     * The trips a standing (not cancelled) payment already closed, by kind and name.
     *
     * @return array<string, array<string, array<int, true>>>
     */
    private function closedLegs(): array
    {
        $links = LimoPayoutTrip::query()
            ->whereNotNull('leg_id')
            ->whereNotNull('active_key')
            ->whereHas('payout', static fn ($q) => $q->whereNull('cancelled_at'))
            ->with('payout:id,payee_kind,driver_id,agent_id,company_key')
            ->get(['id', 'payout_id', 'leg_id']);

        $closed = [];
        foreach ($links as $link) {
            $payout = $link->payout;
            if (! $payout instanceof LimoPayout || $link->leg_id === null) {
                continue;
            }
            $closed[$payout->payee_kind][$payout->payeeKey()][(int) $link->leg_id] = true;
        }

        return $closed;
    }
}
