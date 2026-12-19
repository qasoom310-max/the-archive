<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBankAmount;
use Modules\Limousine\Models\LimoPayApproval;
use Modules\Limousine\Models\LimoPayApprovalName;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPayWait;

/**
 * Monday's pay list: the names on Money to pay, sorted by what the owner has
 * decided about each.
 *
 * - WAITING FOR THE YES: owed, and the owner has not said yes to it.
 * - YES GIVEN, NOT PAID YET: the owner said yes and no payment is saved yet.
 * - WAITING UNTIL A DAY: the owner asked to wait, with a reason.
 * - START CLEAN FIRST: a name "Start clean" has not settled yet. Money handed
 *   over before the list existed was never written down, so part of what it
 *   shows may be paid already. Such a name is never offered for a yes: a yes
 *   to it would be an order to pay somebody twice.
 *
 * A yes is given to the trips the owner saw, each up to the amount it showed
 * that day. A trip driven later, or the part of a trip whose amount went up
 * later, was never seen: it waits for the next yes. So a yes can never grow
 * by itself, and one name can stand in the first two groups at once.
 *
 * Money that reached a trip after the yes uses the yes up, whether the
 * payment named the trip or not: a trip paid and then raised is owed the
 * difference, and that difference was never seen either. "Left from before"
 * is not one trip, so it is held to the name as a whole: no more than the
 * name was owed at the yes, less what was paid to it since.
 *
 * What is in the bank is typed by a person, and is believed only on the day
 * it was typed. "Left after paying" is that amount less the first two groups.
 * It is not money free to spend: monthly bills, salaries and the petty cash
 * are not on this list.
 *
 * @phpstan-import-type Payee from MoneyOwed
 * @phpstan-import-type Line from MoneyOwed
 * @phpstan-type Wait array{id: int, until: Carbon, reason: string, by: string}
 * @phpstan-type Row array{id: string, kind: string, key: string, name: string, phone: string, amount: float, full: float, trips: int, since: Carbon|null, days: int|null, lines: list<Line>, yes_at: Carbon|null, yes_last: Carbon|null, wait: Wait|null}
 * @phpstan-type Bank array{amount: float, at: Carbon|null, by: string, today: bool}
 * @phpstan-type Picture array{pay_day: Carbon, pay_day_is_today: bool, bank: Bank|null, to_pay: list<Row>, approved: list<Row>, held: list<Row>, unanswered: list<Row>, to_pay_fils: int, to_pay_mark: string, approved_fils: int, held_fils: int, unanswered_fils: int, left: float|null, last_yes: LimoPayApproval|null}
 * @phpstan-type Yes array{at: Carbon|null, lines: array<string, array{left: int, full: int}>, ceiling: int}
 */
final class PayList
{
    /** The pay day of the week. The owner's rule so far (2026-12-19): Monday. */
    public const PAY_WEEKDAY = Carbon::MONDAY;

    /** "Wait until (day)" reaches this far ahead, no further: a wrong year is not a wait. */
    public const MAX_WAIT_DAYS = 90;

    public const TO_PAY = 'to_pay';

    public const APPROVED = 'approved';

    public const HELD = 'held';

    public const UNANSWERED = 'unanswered';

    /** @var list<string> */
    public const GROUPS = [self::TO_PAY, self::APPROVED, self::HELD, self::UNANSWERED];

    public function __construct(
        private readonly MoneyOwed $money,
        private readonly StartClean $startClean,
    ) {}

    /**
     * False until the module's migration has run (a deploy copies the code
     * first), so the pages that look here keep working meanwhile.
     */
    public static function tablesReady(): bool
    {
        return Schema::hasTable('limo_bank_amounts')
            && Schema::hasTable('limo_pay_approvals')
            && Schema::hasTable('limo_pay_approval_names')
            && Schema::hasTable('limo_pay_waits');
    }

    /** The pay day this list is for: today when today is the day, else the next one. */
    public static function payDay(?Carbon $now = null): Carbon
    {
        $day = ($now ?? Carbon::now())->copy()->startOfDay();

        return $day->dayOfWeek === self::PAY_WEEKDAY ? $day : $day->next(self::PAY_WEEKDAY);
    }

    /**
     * The whole page, worked out from the list as it stands now.
     *
     * @param list<Payee>|null $waiting the names owed now, when the caller already worked them out
     * @return Picture
     */
    public function picture(?Carbon $now = null, ?array $waiting = null): array
    {
        $now ??= Carbon::now();
        $waiting ??= $this->money->waiting($now);

        $waits = $this->waits($now);
        $yeses = $this->standing($waiting);
        $unsettled = $this->unsettled($waiting, $now);

        $toPay = [];
        $approved = [];
        $held = [];
        $unanswered = [];
        foreach ($waiting as $payee) {
            $wait = $waits[$payee['id']] ?? null;
            if ($wait !== null) {
                $held[] = self::row($payee, $payee['lines'], $now, null, null, $wait);

                continue;
            }
            if (isset($unsettled[$payee['id']])) {
                $unanswered[] = self::row($payee, $payee['lines'], $now, null, null, null);

                continue;
            }

            $parts = self::split($payee, $yeses[$payee['id']] ?? []);
            if ($parts['approved'] !== []) {
                $approved[] = self::row($payee, $parts['approved'], $now, $parts['at'], $parts['last'], null);
            }
            if ($parts['fresh'] !== []) {
                $toPay[] = self::row($payee, $parts['fresh'], $now, null, null, null);
            }
        }

        // Each group: the one waiting longest first.
        $longest = static function (array $a, array $b): int {
            $left = $a['since']?->getTimestamp() ?? PHP_INT_MAX;
            $right = $b['since']?->getTimestamp() ?? PHP_INT_MAX;

            return [$left, $b['amount'], $a['name']] <=> [$right, $a['amount'], $b['name']];
        };
        usort($toPay, $longest);
        usort($approved, $longest);
        usort($held, $longest);
        usort($unanswered, $longest);

        $sum = static fn (array $rows): int => array_sum(array_map(static fn (array $row): int => MoneyOwed::fils($row['amount']), $rows));
        $toPayFils = $sum($toPay);
        $approvedFils = $sum($approved);

        $bank = $this->bank($now);

        $payDay = self::payDay($now);

        return [
            'pay_day' => $payDay,
            'pay_day_is_today' => $payDay->isSameDay($now),
            'bank' => $bank,
            'to_pay' => $toPay,
            'approved' => $approved,
            'held' => $held,
            'unanswered' => $unanswered,
            'to_pay_fils' => $toPayFils,
            'to_pay_mark' => self::mark($toPay),
            'approved_fils' => $approvedFils,
            'held_fils' => $sum($held),
            'unanswered_fils' => $sum($unanswered),
            // Only against an amount typed today: an older one is not "in the bank today".
            'left' => $bank !== null && $bank['today']
                ? MoneyOwed::bd(MoneyOwed::fils($bank['amount']) - $toPayFils - $approvedFils)
                : null,
            'last_yes' => LimoPayApproval::query()->with('approvedBy:id,name')->orderByDesc('id')->first(),
        ];
    }

    /**
     * A mark of exactly what is waiting for the yes: every name, every line
     * and its amount. The yes is kept only for the list that carries the mark
     * the owner's page showed, so it can never land on a list nobody read
     * (the same total made of other trips included).
     *
     * @param list<Row> $rows
     */
    public static function mark(array $rows): string
    {
        $parts = [];
        foreach ($rows as $row) {
            foreach ($row['lines'] as $line) {
                $parts[] = $row['id'] . '|' . $line['id'] . '|' . MoneyOwed::fils($line['amount']);
            }
        }
        sort($parts);

        return hash('sha256', implode("\n", $parts));
    }

    /**
     * One name's lines in one group, with the booking and the customer of
     * each: what "See the trips" opens. Null when the name is not in that
     * group (any more).
     *
     * @return Row|null
     */
    public function part(string $kind, string $key, string $group, ?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();

        $payee = $this->money->find($kind, $key, $now);
        if ($payee === null) {
            return null;
        }

        $wait = $this->waits($now)[$payee['id']] ?? null;
        if ($wait !== null) {
            return $group === self::HELD ? self::row($payee, $payee['lines'], $now, null, null, $wait) : null;
        }
        if (isset($this->unsettled([$payee], $now)[$payee['id']])) {
            return $group === self::UNANSWERED ? self::row($payee, $payee['lines'], $now, null, null, null) : null;
        }

        $parts = self::split($payee, $this->standing([$payee])[$payee['id']] ?? []);

        return match (true) {
            $group === self::APPROVED && $parts['approved'] !== [] => self::row($payee, $parts['approved'], $now, $parts['at'], $parts['last'], null),
            $group === self::TO_PAY && $parts['fresh'] !== [] => self::row($payee, $parts['fresh'], $now, null, null, null),
            default => null,
        };
    }

    /** The wait in force for one name, or null. */
    public static function waitFor(string $kind, string $key, ?Carbon $now = null): ?LimoPayWait
    {
        if (! self::tablesReady()) {
            return null;
        }

        $newest = null;
        // The exact key is matched here: a database may read two company
        // keys that differ only by an accent as one.
        foreach (LimoPayWait::forPayee($kind, $key)->whereNull('ended_at')->orderBy('id')->get() as $wait) {
            if ($wait->payeeKey() === $key && $wait->isActive($now)) {
                $newest = $wait;
            }
        }

        return $newest;
    }

    /**
     * Why a name cannot be paid right now, in words for the person at the
     * desk, or null when nothing stops it. Every place that records a payment
     * asks here first, the two older pages included: a wait that another
     * page walks around is not a wait.
     */
    public static function refusal(string $kind, string $key, ?Carbon $now = null): ?string
    {
        $wait = self::waitFor($kind, $key, $now);
        if ($wait === null) {
            return null;
        }

        return __('The owner asked to wait with this name until :day. Reason: :reason', [
            'day' => $wait->until->translatedFormat('D j M'),
            'reason' => $wait->reason,
        ]);
    }

    /**
     * The names "Start clean" has not settled yet, by name ("driver:12").
     *
     * @param list<Payee> $waiting
     * @return array<string, true>
     */
    private function unsettled(array $waiting, Carbon $now): array
    {
        $unsettled = [];
        foreach ($this->startClean->state($waiting, $now)['pending'] as $payee) {
            $unsettled[$payee['id']] = true;
        }

        return $unsettled;
    }

    /**
     * @return Bank|null null: nobody has ever typed it
     */
    private function bank(Carbon $now): ?array
    {
        $bank = LimoBankAmount::newest();
        if (! $bank instanceof LimoBankAmount) {
            return null;
        }

        return [
            'amount' => (float) $bank->amount,
            'at' => $bank->created_at,
            'by' => (string) ($bank->typedBy->name ?? ''),
            'today' => $bank->isFromToday($now),
        ];
    }

    /**
     * The waits in force, by name ("driver:12").
     *
     * @return array<string, Wait>
     */
    private function waits(Carbon $now): array
    {
        $waits = [];
        foreach (LimoPayWait::inForce($now)->with('heldBy:id,name')->orderBy('id')->get() as $wait) {
            // A newer wait for the same name replaces the older one.
            $waits[MoneyOwed::id($wait->payee_kind, $wait->payeeKey())] = [
                'id' => (int) $wait->id,
                'until' => $wait->until,
                'reason' => (string) $wait->reason,
                'by' => (string) ($wait->heldBy->name ?? ''),
            ];
        }

        return $waits;
    }

    /**
     * Every yes that still stands (not taken back) for the names given, by
     * name, the oldest first.
     *
     * @param list<Payee> $payees
     * @return array<string, list<Yes>>
     */
    private function standing(array $payees): array
    {
        $drivers = [];
        $agents = [];
        $companies = [];
        foreach ($payees as $payee) {
            match ($payee['kind']) {
                LimoPayout::PAYEE_DRIVER => $drivers[] = (int) $payee['key'],
                LimoPayout::PAYEE_AGENT => $agents[] = (int) $payee['key'],
                default => $companies[] = $payee['key'],
            };
        }
        if ($drivers === [] && $agents === [] && $companies === []) {
            return [];
        }

        $rows = LimoPayApprovalName::query()
            ->whereNull('withdrawn_at')
            ->where(static function (Builder $q) use ($drivers, $agents, $companies): void {
                $q->where(static fn (Builder $q) => $q->where('payee_kind', LimoPayout::PAYEE_DRIVER)->whereIn('driver_id', $drivers))
                    ->orWhere(static fn (Builder $q) => $q->where('payee_kind', LimoPayout::PAYEE_AGENT)->whereIn('agent_id', $agents))
                    ->orWhere(static fn (Builder $q) => $q->where('payee_kind', LimoPayout::PAYEE_COMPANY)->whereIn('company_key', $companies));
            })
            ->orderBy('id')
            ->get();

        $standing = [];
        foreach ($rows as $row) {
            $lines = [];
            foreach ($row->lines as $lineId => $seen) {
                $lines[(string) $lineId] = ['left' => (int) $seen['left'], 'full' => (int) $seen['full']];
            }
            // Keyed by the exact name: a database may hand back a company
            // whose key differs only by an accent, and it lands on no name.
            $standing[MoneyOwed::id($row->payee_kind, $row->payeeKey())][] = [
                'at' => $row->created_at,
                'lines' => $lines,
                'ceiling' => MoneyOwed::fils($row->paid_before) + MoneyOwed::fils($row->owed),
            ];
        }

        return $standing;
    }

    /**
     * A name's open lines, cut in two: what a standing yes covers, and what
     * came after it. A trip whose amount went up after the yes is in both,
     * the yes holding the old amount and the difference waiting.
     *
     * @param Payee $payee
     * @param list<Yes> $yeses
     * @return array{approved: list<Line>, fresh: list<Line>, at: Carbon|null, last: Carbon|null} `at`: the oldest yes still waiting for a payment, `last`: the newest one
     */
    private static function split(array $payee, array $yeses): array
    {
        $approved = [];
        $fresh = [];
        $at = null;
        $last = null;

        // The most the name may have been paid in all under a yes: what had
        // been paid when it was given, and everything owed that day.
        $ceiling = 0;
        foreach ($yeses as $yes) {
            $ceiling = max($ceiling, $yes['ceiling']);
        }
        $onTrips = 0;

        foreach ($payee['lines'] as $line) {
            $owed = MoneyOwed::fils($line['amount']);
            $isRest = $line['leg_id'] === null;
            // Money that has gone to this trip already, a payment that did
            // not name it included.
            $gone = MoneyOwed::fils($line['full']) - $owed;

            $covered = 0;
            foreach ($yeses as $yes) {
                $seen = $yes['lines'][$line['id']] ?? null;
                if ($seen === null) {
                    continue;
                }

                $covers = $isRest
                    // Not one trip: held to the name as a whole, after its trips.
                    ? min($owed, $seen['left'], $ceiling - MoneyOwed::fils($payee['paid']) - $onTrips)
                    // No more than was left on it then, and no more in all
                    // than the trip was worth then.
                    : min($owed, $seen['left'], $seen['full'] - $gone);
                if ($covers <= 0) {
                    continue;
                }

                $covered = max($covered, $covers);
                if ($yes['at'] !== null && ($at === null || $yes['at']->lt($at))) {
                    $at = $yes['at'];
                }
                if ($yes['at'] !== null && ($last === null || $yes['at']->gt($last))) {
                    $last = $yes['at'];
                }
            }
            if (! $isRest) {
                $onTrips += $covered;
            }

            if ($covered > 0) {
                $part = $line;
                $part['amount'] = MoneyOwed::bd($covered);
                $approved[] = $part;
            }
            if ($owed - $covered > 0) {
                $part = $line;
                $part['amount'] = MoneyOwed::bd($owed - $covered);
                if ($covered > 0) {
                    $part['note'] = trim($part['note'] . ' ' . __('The amount went up after the yes. This is the difference.'));
                }
                $fresh[] = $part;
            }
        }

        return ['approved' => $approved, 'fresh' => $fresh, 'at' => $approved !== [] ? $at : null, 'last' => $approved !== [] ? $last : null];
    }

    /**
     * @param Payee $payee
     * @param list<Line> $lines the lines of the name that belong to this group
     * @param Wait|null $wait
     * @return Row
     */
    private static function row(array $payee, array $lines, Carbon $now, ?Carbon $yesAt, ?Carbon $yesLast, ?array $wait): array
    {
        $fils = 0;
        $trips = 0;
        $since = null;
        foreach ($lines as $line) {
            $fils += MoneyOwed::fils($line['amount']);
            $trips += $line['leg_id'] !== null ? 1 : 0;
            if ($line['at'] !== null && ($since === null || $line['at']->lt($since))) {
                $since = $line['at'];
            }
        }

        return [
            'id' => $payee['id'],
            'kind' => $payee['kind'],
            'key' => $payee['key'],
            'name' => $payee['name'],
            'phone' => $payee['phone'],
            'amount' => MoneyOwed::bd($fils),
            'full' => $payee['amount'],
            'trips' => $trips,
            'since' => $since,
            'days' => MoneyOwed::daysSince($since, $now),
            'lines' => $lines,
            'yes_at' => $yesAt,
            'yes_last' => $yesLast,
            'wait' => $wait,
        ];
    }
}
