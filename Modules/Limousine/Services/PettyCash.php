<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoPettyCategory;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyClosing;
use Modules\Limousine\Models\LimoPettyMove;
use Modules\Limousine\Models\LimoPettyTopup;

/**
 * The petty-cash rules, in one place.
 *
 * ONE RUNNING ACCOUNT PER DRIVER (the owner, 2026-12-15). What a driver holds
 * is every cash given to him, less his bills, less cash he handed back, less
 * what the owner decided not to collect. Above zero he holds our cash; below
 * zero we owe him, and that is only SHOWN: nobody is paid from the office
 * cash for it, it comes off the next cash he is given.
 *
 * Both balances are DERIVED, never stored. Office cash is top-ups in, cash
 * given out, cash returned in. So at any moment:
 *
 *     top-ups = office cash + what every driver holds + bills + not collected
 *
 * AN OPENING BALANCE (the owner, 2026-12-31) is what stood between a driver
 * and the office on the day before his account started here: he held our
 * cash, or we owed him. It changes what he holds and nothing else. It is NOT
 * office cash (nothing was handed over on that day), so with openings the sum
 * above reads: top-ups + he-held openings − we-owed openings = the same right
 * side. One per driver, entered by the owner or the accountant.
 *
 * The short / over figures on petty cash settled one by one before this are
 * kept on those rows as history and are NOT movements: 5 over on one and 5
 * short on another is a driver who is exactly even.
 */
final class PettyCash
{
    /**
     * Who may run the desk — top up the float, send cash to a driver, import,
     * add a spending category: an administrator, the supervisor accountant
     * (the Accountant role), or someone granted the desk in full
     * ({@see User::hasFullPettyCash()}). Write on petty cash is required on
     * top, so a scoped administrator stays in their apps.
     */
    public static function mayManage(?Authenticatable $user): bool
    {
        return $user instanceof User
            && ($user->isAdmin() || $user->isAccountant() || $user->hasFullPettyCash())
            && app(AccessControl::class)->allows($user, 'limousine.petty_cash', Permission::Write);
    }

    /**
     * Who may confirm a hand-over and settle an advance: the accountant or a
     * super admin (the payment-confirmation power), or someone granted the
     * desk in full.
     */
    public static function mayConfirm(?Authenticatable $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return $user->canConfirmPayments()
            || ($user->hasFullPettyCash()
                && app(AccessControl::class)->allows($user, 'limousine.petty_cash', Permission::Write));
    }

    /**
     * Who may delete a cash given entered by mistake: the owner, and the
     * accountant (the owner's word, 2026-12-22: she enters the cash, so she
     * corrects a double entry herself). The same two delete an office
     * cash top-up entered by mistake (the owner's word, 2026-12-30). NOT the desk granted in full
     * ({@see User::hasFullPettyCash()}): that grant is for handing cash out.
     * Write on petty cash is required on top. Every delete needs a reason and
     * is kept in the activity log under the name of who pressed it.
     */
    public static function mayDeleteCash(?Authenticatable $user): bool
    {
        return $user instanceof User
            && ($user->isSuperAdmin() || $user->isAccountant())
            && app(AccessControl::class)->allows($user, 'limousine.petty_cash', Permission::Write);
    }

    /**
     * Who may take a bill off a driver's cash: the owner, and the accountant
     * (the owner's word, 2026-12-22). The expense stays in Expenses, marked
     * "not from the cash we gave him" under the name of who did it, and that
     * person can put it back. DELETING the bill from Expenses as well is its
     * own rule: {@see mayDeleteBill()}.
     */
    public static function mayRemoveBill(?Authenticatable $user): bool
    {
        return $user instanceof User
            && ($user->isSuperAdmin() || $user->isAccountant())
            && app(AccessControl::class)->allows($user, 'limousine.petty_cash', Permission::Write);
    }

    /**
     * Who may DELETE a bill: off the driver's cash and out of Expenses in one
     * press, with no way back. The owner. And FOR NOW the accountant: the
     * owner's word of 2026-12-23, while the bills entered twice are cleared,
     * so a double bill does not wait for him one by one. He takes it back
     * when that is done: remove `isAccountant()` here and the button and the
     * action go with it (both pages read this one rule).
     *
     * The accountant holds no delete on the Expenses list, and still does
     * not: this reaches only a bill counted on a driver's cash, never one a
     * closing has locked, and every delete is kept in the activity log under
     * the name of who pressed it, with what the bill was.
     */
    public static function mayDeleteBill(?Authenticatable $user): bool
    {
        return $user instanceof User
            && ($user->isSuperAdmin() || $user->isAccountant())
            && app(AccessControl::class)->allows($user, 'limousine.petty_cash', Permission::Write);
    }

    /**
     * Who may enter a driver's opening balance, and cancel it until his next
     * closing: the owner and the accountant (the owner's word, 2026-12-31).
     * Write on petty cash is required on top. Both are kept in the activity
     * log under the name of who pressed.
     */
    public static function mayEnterOpening(?Authenticatable $user): bool
    {
        return $user instanceof User
            && ($user->isSuperAdmin() || $user->isAccountant())
            && app(AccessControl::class)->allows($user, 'limousine.petty_cash', Permission::Write);
    }

    /** What a driver may hold unless his own limit says otherwise (BHD). */
    public const DEFAULT_LIMIT = 100.0;

    /** The log line of a bill that left a driver's cash because its expense was deleted in Expenses. */
    public const DELETED_IN_EXPENSES = 'Deleted in Expenses: taken off his cash too';

    /** Office cash: top-ups in, cash given out, cash drivers handed back in. */
    public function floatBalance(): float
    {
        return round(
            (float) LimoPettyTopup::query()->sum('amount')
            - (float) LimoPettyAdvance::query()->sum('amount')
            + (float) $this->moves(LimoPettyMove::KIND_RETURNED)->sum('amount'),
            3,
        );
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<LimoPettyMove>
     */
    private function moves(string $kind, ?int $driverId = null): \Illuminate\Database\Eloquent\Builder
    {
        return LimoPettyMove::query()->where('kind', $kind)->whereNull('voided_at')
            ->when($driverId !== null, static fn ($q) => $q->where('driver_id', $driverId));
    }

    /**
     * Where the office cash came from: every movement in a period, oldest
     * first, with the balance after each one.
     *
     * Three kinds of movement, the same three {@see floatBalance()} adds up:
     * a top-up (in), cash given to a driver (out) and cash a driver handed
     * back (in). Null bounds read all time; the opening balance is everything
     * before $from, so opening + in − out always equals the closing balance.
     *
     * @return array{
     *     opening: float, closing: float, in: float, out: float,
     *     rows: list<array{date: string, kind: string, reference: ?string, advance_id: ?int, topup_id: ?int, driver: ?string, by: ?string, notes: ?string, in: float, out: float, balance: float}>,
     *     totals: array{topups: float, topup_count: int, given: float, given_count: int, returned: float, returned_count: int}
     * }
     */
    public function statement(?Carbon $from = null, ?Carbon $to = null): array
    {
        // A date column is "Y-m-d" on MySQL and "Y-m-d 00:00:00" on SQLite,
        // compared as text: a date lower bound and a datetime upper bound
        // catch both.
        $within = static function ($query) use ($from, $to) {
            if ($from !== null) {
                $query->where('date', '>=', $from->toDateString());
            }
            if ($to !== null) {
                $query->where('date', '<=', (clone $to)->endOfDay()->toDateTimeString());
            }

            return $query;
        };

        $opening = 0.0;
        if ($from !== null) {
            $opening = round(
                (float) LimoPettyTopup::query()->where('date', '<', $from->toDateString())->sum('amount')
                - (float) LimoPettyAdvance::query()->where('date', '<', $from->toDateString())->sum('amount')
                + (float) $this->moves(LimoPettyMove::KIND_RETURNED)->where('date', '<', $from->toDateString())->sum('amount'),
                3,
            );
        }

        $rows = [];

        foreach ($within(LimoPettyTopup::query())->get() as $topup) {
            $rows[] = [
                'sort' => ($topup->date?->toDateString() ?? '') . ' 0 ' . sprintf('%010d', $topup->id),
                'date' => (string) $topup->date?->toDateString(),
                'kind' => 'topup', 'reference' => null, 'advance_id' => null, 'topup_id' => (int) $topup->id, 'driver' => null,
                'by' => $topup->added_by, 'notes' => $topup->notes,
                'in' => (float) $topup->amount, 'out' => 0.0,
            ];
        }

        foreach ($within(LimoPettyAdvance::query()->with('driver:id,name'))->get() as $advance) {
            $rows[] = [
                'sort' => ($advance->date?->toDateString() ?? '') . ' 1 ' . sprintf('%010d', $advance->id),
                'date' => (string) $advance->date?->toDateString(),
                'kind' => 'advance', 'reference' => $advance->reference, 'advance_id' => $advance->id, 'topup_id' => null,
                'driver' => $advance->driver?->name, 'by' => $advance->issued_by, 'notes' => $advance->notes,
                'in' => 0.0, 'out' => (float) $advance->amount,
            ];
        }

        $returned = $within($this->moves(LimoPettyMove::KIND_RETURNED))->get();
        $names = LimoDriver::query()->whereIn('id', $returned->pluck('driver_id')->unique()->all())->pluck('name', 'id');
        foreach ($returned as $move) {
            $rows[] = [
                'sort' => ($move->date?->toDateString() ?? '') . ' 2 ' . sprintf('%010d', $move->id),
                'date' => (string) $move->date?->toDateString(),
                'kind' => 'returned', 'reference' => null, 'advance_id' => null, 'topup_id' => null,
                'driver' => $names[$move->driver_id] ?? null, 'by' => $move->by, 'notes' => $move->notes,
                'in' => (float) $move->amount, 'out' => 0.0,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => strcmp($a['sort'], $b['sort']));

        $balance = $opening;
        $in = 0.0;
        $out = 0.0;
        $listed = [];
        foreach ($rows as $row) {
            unset($row['sort']);
            $balance = round($balance + $row['in'] - $row['out'], 3);
            $in += $row['in'];
            $out += $row['out'];
            $row['balance'] = $balance;
            $listed[] = $row;
        }

        return [
            'opening' => $opening,
            'closing' => $balance,
            'in' => round($in, 3),
            'out' => round($out, 3),
            'rows' => $listed,
            'totals' => [
                'topups' => round((float) LimoPettyTopup::query()->sum('amount'), 3),
                'topup_count' => LimoPettyTopup::query()->count(),
                'given' => round((float) LimoPettyAdvance::query()->sum('amount'), 3),
                'given_count' => LimoPettyAdvance::query()->count(),
                'returned' => round((float) $this->moves(LimoPettyMove::KIND_RETURNED)->sum('amount'), 3),
                'returned_count' => $this->moves(LimoPettyMove::KIND_RETURNED)->count(),
            ],
        ];
    }

    /**
     * What every driver with a petty cash account holds right now, by driver
     * id: all cash given, less all bills, less cash returned, less what was
     * not collected, with his opening balance counted its own way. Below
     * zero: we owe him.
     *
     * @return array<int, float>
     */
    public function driverBalances(): array
    {
        $balances = [];
        foreach (LimoPettyAdvance::query()->selectRaw('driver_id, SUM(amount) as total')->groupBy('driver_id')->get() as $row) {
            $balances[(int) $row->driver_id] = (float) $row->getAttribute('total');
        }

        $bills = LimoPettyLine::query()
            ->join('limo_petty_advances', 'limo_petty_advances.id', '=', 'limo_petty_lines.advance_id')
            ->selectRaw('limo_petty_advances.driver_id as driver_id, SUM(limo_petty_lines.amount) as total')
            ->groupBy('limo_petty_advances.driver_id')->get();
        foreach ($bills as $row) {
            $id = (int) $row->getAttribute('driver_id');
            $balances[$id] = ($balances[$id] ?? 0.0) - (float) $row->getAttribute('total');
        }

        foreach (LimoPettyMove::query()->whereNull('voided_at')->selectRaw('driver_id, kind, SUM(amount) as total')->groupBy('driver_id', 'kind')->get() as $row) {
            $id = (int) $row->driver_id;
            $balances[$id] = ($balances[$id] ?? 0.0) + LimoPettyMove::effectOf((string) $row->kind, (float) $row->getAttribute('total'));
        }

        return array_map(static fn (float $v): float => round($v, 3), $balances);
    }

    /** Company cash the drivers hold right now (drivers we owe are not netted in). */
    public function outstanding(): float
    {
        return round(array_sum(array_filter($this->driverBalances(), static fn (float $v): bool => $v > 0)), 3);
    }

    /** What we owe drivers whose bills are more than the cash they were given. */
    public function owedToDrivers(): float
    {
        return round(-array_sum(array_filter($this->driverBalances(), static fn (float $v): bool => $v < 0)), 3);
    }

    /**
     * One driver's account in a few figures, all time. `holds` is the one
     * number: above zero he holds our cash, below zero we owe him.
     *
     * `old_short` and `old_over` are what settling his petty cash one by one
     * recorded before the running account. They are history, not movements:
     * `holds` already nets them.
     *
     * `opening` is his opening balance: above zero he held our cash before
     * the account started here, below zero we owed him, zero when none.
     *
     * @return array{given: float, opening: float, bills: float, returned: float, written_off: float, holds: float, limit: float, old_short: float, old_over: float}
     */
    public function driverAccount(int $driverId): array
    {
        $advances = LimoPettyAdvance::query()->where('driver_id', $driverId);
        $given = round((float) (clone $advances)->sum('amount'), 3);
        $bills = round((float) LimoPettyLine::query()->whereIn('advance_id', (clone $advances)->select('id'))->sum('amount'), 3);
        $returned = round((float) $this->moves(LimoPettyMove::KIND_RETURNED, $driverId)->sum('amount'), 3);
        $writtenOff = round((float) $this->moves(LimoPettyMove::KIND_WRITTEN_OFF, $driverId)->sum('amount'), 3);
        $opening = $this->openingNet($driverId);

        return [
            'given' => $given,
            'opening' => $opening,
            'bills' => $bills,
            'returned' => $returned,
            'written_off' => $writtenOff,
            'holds' => round($given + $opening - $bills - $returned - $writtenOff, 3),
            'limit' => $this->limitFor($driverId),
            'old_short' => round((float) (clone $advances)->whereNull('closing_id')->sum('shortfall'), 3),
            'old_over' => round((float) (clone $advances)->whereNull('closing_id')->sum('excess'), 3),
        ];
    }

    /**
     * The driver's opening balance as one figure: what he held before the
     * account started here, less what we owed him. `$openOnly` counts only
     * what no closing holds yet.
     */
    private function openingNet(int $driverId, bool $openOnly = false): float
    {
        $sum = fn (string $kind): float => (float) $this->moves($kind, $driverId)
            ->when($openOnly, static fn ($q) => $q->whereNull('closing_id'))->sum('amount');

        return round($sum(LimoPettyMove::KIND_OPENING_HELD) - $sum(LimoPettyMove::KIND_OPENING_OWED), 3);
    }

    /** The driver's opening balance entry still standing, or null when he has none. */
    public function openingFor(int $driverId): ?LimoPettyMove
    {
        return LimoPettyMove::query()->where('driver_id', $driverId)->whereIn('kind', LimoPettyMove::OPENING_KINDS)
            ->whereNull('voided_at')->orderBy('id')->first();
    }

    /**
     * The day an opening balance is dated unless the user says otherwise: the
     * day before his first cash given here, or yesterday for a driver who was
     * never given cash.
     */
    public function openingDay(int $driverId): string
    {
        $first = LimoPettyAdvance::query()->where('driver_id', $driverId)->min('date');

        return ($first !== null ? Carbon::parse((string) $first) : Carbon::today())->subDay()->toDateString();
    }

    /**
     * Why this opening balance cannot be entered, in words for the screen, or
     * null when it can. One per driver: a wrong one is cancelled first.
     */
    public function openingProblem(int $driverId, float $amount, string $date): ?string
    {
        if (round($amount, 3) <= 0.0) {
            return __('Enter the amount.');
        }
        if (Carbon::parse($date)->startOfDay()->greaterThan(Carbon::today())) {
            return __('The date is after today. An opening balance is from before we started here.');
        }
        if ($this->openingFor($driverId) !== null) {
            return __('He already has an opening balance. Cancel it first, then enter the right one.');
        }

        return null;
    }

    /**
     * Enter the driver's opening balance: what stood between him and the
     * office on the day before his account started here. `$heHeld` true: he
     * held our cash, which raises what he holds. False: we owed him, which
     * lowers it. The office cash is not touched: nothing was handed over on
     * that day. The caller checks {@see mayEnterOpening()}. Null when refused,
     * see {@see openingProblem()}.
     */
    public function enterOpening(int $driverId, bool $heHeld, float $amount, string $date, ?string $notes, string $byName): ?LimoPettyMove
    {
        $move = DB::transaction(function () use ($driverId, $heHeld, $amount, $date, $notes, $byName): ?LimoPettyMove {
            $this->lockDriver($driverId);
            if ($this->openingProblem($driverId, $amount, $date) !== null) {
                return null;
            }

            return LimoPettyMove::query()->create([
                'driver_id' => $driverId,
                'kind' => $heHeld ? LimoPettyMove::KIND_OPENING_HELD : LimoPettyMove::KIND_OPENING_OWED,
                'date' => $date, 'amount' => round($amount, 3), 'by' => $byName,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
            ]);
        });

        if ($move !== null) {
            app(ActivityLogger::class)->log('petty_opening_entered', $this->openingSubject($move), $move->notes);
        }

        return $move;
    }

    /** One line for the activity log: whose opening balance, which way, how much, as of when. */
    private function openingSubject(LimoPettyMove $move): string
    {
        return sprintf(
            '%s · %s %s · %s',
            trim((string) (LimoDriver::query()->whereKey($move->driver_id)->value('name') ?? ('#' . $move->driver_id))),
            $move->kind === LimoPettyMove::KIND_OPENING_HELD ? 'he held our cash' : 'we owed him',
            number_format((float) $move->amount, 3, '.', ','),
            $move->date?->toDateString() ?? '',
        );
    }

    /** How much this driver may hold at once. */
    public function limitFor(int $driverId): float
    {
        $own = DB::table('limo_petty_limits')->where('driver_id', $driverId)->value('amount');

        return $own !== null ? round((float) $own, 3) : self::DEFAULT_LIMIT;
    }

    public function setLimit(int $driverId, float $amount, string $byName): void
    {
        DB::table('limo_petty_limits')->updateOrInsert(
            ['driver_id' => $driverId],
            ['amount' => round(max(0.0, $amount), 3), 'set_by' => $byName, 'updated_at' => Carbon::now(), 'created_at' => Carbon::now()],
        );
    }

    /**
     * The petty cash a new bill of this driver is filed under: his oldest one
     * still open, or his newest when all are closed (his account runs on).
     * Null for a driver who was never given cash. `$notThis` leaves one cash
     * out of the choice: where its bills go when that cash is deleted.
     */
    public function filingAdvance(int $driverId, ?int $notThis = null): ?LimoPettyAdvance
    {
        $his = static fn () => LimoPettyAdvance::query()->where('driver_id', $driverId)
            ->when($notThis !== null, static fn ($q) => $q->whereKeyNot($notThis));

        return $his()->where('status', '!=', LimoPettyAdvance::STATUS_CLEARED)->orderBy('date')->orderBy('id')->first()
            ?? $his()->orderByDesc('date')->orderByDesc('id')->first();
    }

    /**
     * A bill saved for a driver comes off the cash he holds by itself, when
     * all of this is true: the office holds the original paper (the owner's
     * rule: a photo alone never counts), he holds company cash right now,
     * nobody answered "not from his cash", and it is not on a petty cash
     * already. Anything else waits on his page for a person to decide.
     */
    public function countForDriver(LimoExpense $expense): ?LimoPettyLine
    {
        if ($expense->driver_id === null
            || $expense->getAttribute('original_received_at') === null
            || $expense->getAttribute('petty_excluded_at') !== null
            || $this->driverAccount((int) $expense->driver_id)['holds'] <= 0.0005) {
            return null;
        }

        $advance = $this->filingAdvance((int) $expense->driver_id);

        return $advance !== null ? $this->addExpenseAsReceipt($advance, $expense) : null;
    }

    /**
     * Money put into the office cash. Null when refused, see {@see topUpProblem()}.
     */
    public function topUp(float $amount, string $date, ?string $notes, string $byName): ?LimoPettyTopup
    {
        return DB::transaction(function () use ($amount, $date, $notes, $byName): ?LimoPettyTopup {
            if ($this->topUpProblem($notes) !== null) {
                return null;
            }

            return LimoPettyTopup::query()->create([
                'date' => $date, 'amount' => round($amount, 3),
                'added_by' => $byName, 'notes' => $notes,
            ]);
        });
    }

    /**
     * Why this top-up cannot be added, in words for the screen, or null when
     * it can. One refusal: its bank reference is already on another top-up.
     * One bank transfer is one top-up, and the same transfer typed twice made
     * the office cash read too high (found 2026-12-30). A top-up with nothing
     * typed in the reference box is not checked.
     */
    public function topUpProblem(?string $notes): ?string
    {
        $same = $this->topUpWithReference($notes);
        if ($same === null) {
            return null;
        }

        return __('This reference is already on a top-up: :date, :amount. The same reference cannot be added twice.', [
            'date' => $same->date?->isoFormat('DD-MMM-YYYY') ?? '',
            'amount' => \App\Erp\Views\ValueFormat::money((float) $same->amount),
        ]);
    }

    /**
     * A bank reference as it is compared: its letters and digits, in capitals.
     * "ft26288t0bwj", "FT26288T0BWJ -" and "FT26288 T0BWJ" are one reference.
     */
    public static function referenceKey(?string $notes): string
    {
        return mb_strtoupper((string) preg_replace('/[^\p{L}\p{N}]+/u', '', (string) $notes));
    }

    /**
     * The first top-up that carries this reference, or null. `$exceptId`
     * leaves one top-up out (the one being looked at).
     */
    public function topUpWithReference(?string $notes, ?int $exceptId = null): ?LimoPettyTopup
    {
        $key = self::referenceKey($notes);
        if ($key === '') {
            return null;
        }

        // Compared here, not in the database: the stored text keeps whatever
        // spaces, dashes and small letters were typed. A few hundred rows at most.
        foreach (LimoPettyTopup::query()->whereNotNull('notes')->orderBy('id')->get() as $topup) {
            if ((int) $topup->id !== $exceptId && self::referenceKey($topup->notes) === $key) {
                return $topup;
            }
        }

        return null;
    }

    /**
     * A top-up entered by mistake (the same bank transfer typed twice) is
     * taken out, and the office cash goes down by its amount. The caller
     * checks who asks ({@see mayDeleteCash()}: the owner or the accountant)
     * and keeps what was deleted, by whom and why in the activity log.
     * Returns why it was refused, or null when deleted.
     */
    public function deleteTopUp(int $topupId): ?string
    {
        return DB::transaction(function () use ($topupId): ?string {
            $topup = LimoPettyTopup::query()->lockForUpdate()->find($topupId);
            if ($topup === null) {
                return (string) __('This top-up was already deleted.');
            }

            $topup->delete();

            return null;
        });
    }

    /**
     * Why this cash cannot be given, in words for the screen, or null when it
     * can. Two refusals: the office cash does not hold it, or it would put
     * the driver over his limit.
     */
    public function issueProblem(LimoDriver $driver, float $amount): ?string
    {
        $amount = round($amount, 3);
        if ($amount <= 0.0) {
            return __('Enter the amount.');
        }
        if ($amount > $this->floatBalance() + 0.0005) {
            return __('The office cash does not hold that much. Top it up first.');
        }

        $account = $this->driverAccount((int) $driver->id);
        $room = round($account['limit'] - $account['holds'], 3);
        if ($amount > $room + 0.0005) {
            return __(':driver may hold :limit and holds :holds now. The most he can be given is :room. Change his limit on his page if he needs more.', [
                'driver' => (string) $driver->name,
                'limit' => \App\Erp\Views\ValueFormat::money($account['limit']),
                'holds' => \App\Erp\Views\ValueFormat::money(max(0.0, $account['holds'])),
                'room' => \App\Erp\Views\ValueFormat::money(max(0.0, $room)),
            ]);
        }

        return null;
    }

    /**
     * Give a driver cash from the office. The office record is the truth (the
     * owner, 2026-12-15): nobody confirms it afterwards. Null when refused,
     * see {@see issueProblem()}.
     */
    public function issue(LimoDriver $driver, float $amount, string $date, ?string $notes, string $byName): ?LimoPettyAdvance
    {
        return DB::transaction(function () use ($driver, $amount, $date, $notes, $byName): ?LimoPettyAdvance {
            $this->lockDriver((int) $driver->id);
            if ($this->issueProblem($driver, $amount) !== null) {
                return null;
            }

            return LimoPettyAdvance::query()->create([
                'driver_id' => $driver->id,
                'date' => $date,
                'amount' => round($amount, 3),
                'status' => LimoPettyAdvance::STATUS_CONFIRMED,
                'issued_by' => $byName,
                'notes' => $notes,
            ]);
        });
    }

    /** One action at a time on a driver's account (MySQL; SQLite has one writer anyway). */
    private function lockDriver(int $driverId): void
    {
        LimoDriver::query()->whereKey($driverId)->lockForUpdate()->first();
    }

    /**
     * The driver handed cash back: it goes into the office cash and off what
     * he holds. Never more than he holds. Null when refused.
     */
    public function recordReturn(int $driverId, float $amount, string $date, ?string $notes, string $byName): ?LimoPettyMove
    {
        return $this->move(LimoPettyMove::KIND_RETURNED, $driverId, $amount, $date, $notes, $byName);
    }

    /**
     * The owner decides an amount the driver holds will not be collected. It
     * comes off his account and is never taken from his salary. The caller
     * checks it is the owner. Null when refused.
     */
    public function writeOff(int $driverId, float $amount, string $date, string $reason, string $byName): ?LimoPettyMove
    {
        return trim($reason) === '' ? null : $this->move(LimoPettyMove::KIND_WRITTEN_OFF, $driverId, $amount, $date, $reason, $byName);
    }

    private function move(string $kind, int $driverId, float $amount, string $date, ?string $notes, string $byName): ?LimoPettyMove
    {
        return DB::transaction(function () use ($kind, $driverId, $amount, $date, $notes, $byName): ?LimoPettyMove {
            $this->lockDriver($driverId);
            $amount = round($amount, 3);
            if ($amount <= 0.0 || $amount > $this->driverAccount($driverId)['holds'] + 0.0005) {
                return null;
            }

            return LimoPettyMove::query()->create([
                'driver_id' => $driverId, 'kind' => $kind, 'date' => $date,
                'amount' => $amount, 'by' => $byName, 'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
            ]);
        });
    }

    /**
     * Take back a cash-returned or not-collected entry, or an opening balance,
     * made by mistake. It is kept, marked void, and stops counting. Not once
     * a closing holds it.
     */
    public function voidMove(LimoPettyMove $move, string $byName): bool
    {
        if ($move->voided_at !== null || $move->closing_id !== null) {
            return false;
        }

        $move->forceFill(['voided_at' => Carbon::now(), 'voided_by' => $byName])->save();

        if ($move->isOpening()) {
            app(ActivityLogger::class)->log('petty_opening_cancelled', $this->openingSubject($move), $move->notes);
        }

        return true;
    }

    /**
     * One month, every driver side by side: what he carried in, the cash
     * given, his bills, cash returned and not collected IN that month (by the
     * date of each movement, not by when it was closed), and what he held at
     * the end of it. Drivers with nothing in the month and nothing carried
     * are left out. An opening balance is always part of what he carried in,
     * also in the month it is dated in: it is never a movement of a month.
     *
     * @return array{rows: list<array{driver_id: int, name: string, opening: float, given: float, given_count: int, bills: float, bills_count: int, returned: float, written_off: float, closing: float}>, totals: array{opening: float, given: float, bills: float, returned: float, written_off: float, closing: float}, by_category: array<string, float>}
     */
    public function monthByDriver(Carbon $from, Carbon $to): array
    {
        $fromDay = $from->toDateString();
        $toDay = $to->toDateString();
        $blank = ['opening' => 0.0, 'given' => 0.0, 'given_count' => 0, 'bills' => 0.0, 'bills_count' => 0, 'returned' => 0.0, 'written_off' => 0.0];
        /** @var array<int, array{opening: float, given: float, given_count: int, bills: float, bills_count: int, returned: float, written_off: float}> $per */
        $per = [];
        /** @var array<string, float> $byCategory */
        $byCategory = [];
        /** @var array<int, int> $driverOf */
        $driverOf = [];

        foreach (LimoPettyAdvance::query()->get(['id', 'driver_id', 'date', 'amount']) as $a) {
            $driverId = (int) $a->driver_id;
            $driverOf[(int) $a->id] = $driverId;
            $day = $a->date?->toDateString() ?? '';
            if ($day > $toDay) {
                continue;
            }
            $per[$driverId] ??= $blank;
            if ($day < $fromDay) {
                $per[$driverId]['opening'] += (float) $a->amount;
            } else {
                $per[$driverId]['given'] += (float) $a->amount;
                $per[$driverId]['given_count']++;
            }
        }

        foreach (LimoPettyLine::query()->get(['id', 'advance_id', 'date', 'amount', 'category']) as $l) {
            $driverId = $driverOf[(int) $l->advance_id] ?? null;
            $day = $l->date?->toDateString() ?? '';
            if ($driverId === null || $day > $toDay) {
                continue;
            }
            $per[$driverId] ??= $blank;
            if ($day < $fromDay) {
                $per[$driverId]['opening'] -= (float) $l->amount;
            } else {
                $per[$driverId]['bills'] += (float) $l->amount;
                $per[$driverId]['bills_count']++;
                $byCategory[(string) $l->category] = round(($byCategory[(string) $l->category] ?? 0.0) + (float) $l->amount, 3);
            }
        }

        foreach (LimoPettyMove::query()->whereNull('voided_at')->get(['driver_id', 'kind', 'date', 'amount']) as $m) {
            $driverId = (int) $m->driver_id;
            $day = $m->date?->toDateString() ?? '';
            if ($day > $toDay) {
                continue;
            }
            $per[$driverId] ??= $blank;
            if ($m->isOpening() || $day < $fromDay) {
                $per[$driverId]['opening'] += $m->effect();
            } else {
                $per[$driverId][$m->kind === LimoPettyMove::KIND_RETURNED ? 'returned' : 'written_off'] += (float) $m->amount;
            }
        }

        $names = LimoDriver::query()->whereIn('id', array_keys($per) === [] ? [0] : array_keys($per))->pluck('name', 'id');
        $rows = [];
        $totals = ['opening' => 0.0, 'given' => 0.0, 'bills' => 0.0, 'returned' => 0.0, 'written_off' => 0.0, 'closing' => 0.0];
        foreach ($per as $driverId => $r) {
            $closing = round($r['opening'] + $r['given'] - $r['bills'] - $r['returned'] - $r['written_off'], 3);
            $moved = $r['given_count'] + $r['bills_count'] > 0 || $r['returned'] > 0.0005 || $r['written_off'] > 0.0005;
            if (! $moved && abs($r['opening']) < 0.0005) {
                continue;
            }
            $row = ['driver_id' => $driverId, 'name' => trim((string) ($names[$driverId] ?? '—')),
                'opening' => round($r['opening'], 3), 'given' => round($r['given'], 3), 'given_count' => $r['given_count'],
                'bills' => round($r['bills'], 3), 'bills_count' => $r['bills_count'],
                'returned' => round($r['returned'], 3), 'written_off' => round($r['written_off'], 3), 'closing' => $closing];
            $rows[] = $row;
            foreach (array_keys($totals) as $key) {
                $totals[$key] = round($totals[$key] + $row[$key], 3);
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        arsort($byCategory);

        return ['rows' => $rows, 'totals' => $totals, 'by_category' => $byCategory];
    }

    /**
     * Cash that was recorded on the wrong driver (the same man entered twice
     * under two spellings) goes to the right one. Only cash with no bills on
     * it: bills are decided on the driver's own page. It leaves any closing
     * it was in and shows as open on the new driver, so his next closing
     * takes it; the old closing gets a note saying what left it. Returns why
     * it was refused, or null when moved.
     */
    public function moveAdvance(LimoPettyAdvance $advance, int $toDriverId, string $byName): ?string
    {
        return DB::transaction(function () use ($advance, $toDriverId, $byName): ?string {
            $fromDriverId = (int) $advance->driver_id;
            foreach ([min($fromDriverId, $toDriverId), max($fromDriverId, $toDriverId)] as $id) {
                $this->lockDriver($id);
            }
            $advance->refresh();

            if ($fromDriverId === $toDriverId) {
                return 'It is already on this driver.';
            }
            if (! LimoDriver::query()->whereKey($toDriverId)->exists()) {
                return 'There is no driver ' . $toDriverId . '.';
            }
            if ($advance->lines()->exists()) {
                return (string) $advance->reference . ' has bills on it, so it cannot be moved.';
            }

            if ($advance->closing_id !== null) {
                $closing = LimoPettyClosing::query()->find($advance->closing_id);
                if ($closing !== null) {
                    $note = sprintf('%s (%s) moved to driver %d by %s on %s.', (string) $advance->reference,
                        number_format((float) $advance->amount, 3, '.', ''), $toDriverId, $byName, Carbon::now()->toDateString());
                    $closing->forceFill(['notes' => trim((string) $closing->notes . ' ' . $note)])->save();
                }
            }

            // Cash a closing had cleared opens again; cash cleared the old way
            // (before closings) keeps its record as it is.
            $reopen = $advance->closing_id !== null && $advance->isCleared()
                ? ['status' => LimoPettyAdvance::STATUS_CONFIRMED, 'settled_at' => null, 'settled_by' => null, 'receipts_total' => 0]
                : [];
            $advance->forceFill(['driver_id' => $toDriverId, 'closing_id' => null] + $reopen)->save();

            return null;
        });
    }

    /**
     * Cash that was entered by mistake (the same cash typed twice, or cash
     * that was never handed over) is taken out. The caller checks who asks
     * ({@see mayDeleteCash()}: the owner or the accountant). The office
     * cash goes back up by its amount and the driver holds that much less.
     *
     * Its bills are never deleted with it and never stop counting: they move
     * to another cash of the same driver ({@see filingAdvance()}), each as it
     * is (a bill a closing locked stays locked, in that closing). A bill
     * lands on a driver's oldest open cash by itself, so the cash typed twice
     * is often the one holding his bills. Only a driver's ONLY cash stays
     * while it has bills: they would have no cash to belong to.
     *
     * A closing it was in gets a note saying what left it. Returns why it was
     * refused, or null when deleted. `$moved` then says which bills moved and
     * where to, or stays null when the cash had none.
     *
     * @param  array{count: int, total: float, to: string}|null  $moved
     *
     * @param-out array{count: int, total: float, to: string}|null $moved
     */
    public function deleteAdvance(LimoPettyAdvance $advance, string $byName, string $reason, ?array &$moved = null): ?string
    {
        $moved = null;

        return DB::transaction(function () use ($advance, $byName, $reason, &$moved): ?string {
            $this->lockDriver((int) $advance->driver_id);
            $fresh = LimoPettyAdvance::query()->find($advance->id);
            if ($fresh === null) {
                return (string) __('This cash was already deleted.');
            }

            $bills = $fresh->lines()->count();
            $went = null;
            if ($bills > 0) {
                $home = $this->filingAdvance((int) $fresh->driver_id, (int) $fresh->id);
                if ($home === null) {
                    return (string) __('This is the only cash given to this driver, so its bills have no other cash to go to. It cannot be deleted while it has bills.');
                }
                $went = ['count' => $bills, 'total' => $fresh->linesTotal(), 'to' => (string) $home->reference];
                LimoPettyLine::query()->where('advance_id', $fresh->id)->update(['advance_id' => $home->id]);
            }

            if ($fresh->closing_id !== null) {
                $closing = LimoPettyClosing::query()->find($fresh->closing_id);
                if ($closing !== null) {
                    $note = sprintf('%s (%s) deleted by %s on %s: %s.', (string) $fresh->reference,
                        number_format((float) $fresh->amount, 3, '.', ''), $byName, Carbon::now()->toDateString(), $reason);
                    if ($went !== null) {
                        $note .= sprintf(' Its %d bills (%s) moved to %s.', $went['count'], number_format($went['total'], 3, '.', ''), $went['to']);
                    }
                    $closing->forceFill(['notes' => trim((string) $closing->notes . ' ' . $note)])->save();
                }
            }

            $fresh->delete();
            $moved = $went;

            return null;
        });
    }

    /** The driver's latest closing still standing. */
    public function lastClosing(int $driverId): ?LimoPettyClosing
    {
        return LimoPettyClosing::query()->where('driver_id', $driverId)->whereNull('reversed_at')
            ->orderByDesc('id')->first();
    }

    /**
     * What closing this driver now would record: what he carried in, the
     * movements since, and what he carries out.
     *
     * `opening` holds his opening balance too, so the figures of a closing
     * always add up. `opening_entry` is the part of it no closing holds yet:
     * the screens show that part as its own line.
     *
     * @return array{opening: float, opening_entry: float, given: float, bills: float, returned: float, written_off: float, carried: float, items: int}
     */
    public function closingPlan(int $driverId): array
    {
        $advances = LimoPettyAdvance::query()->where('driver_id', $driverId);
        $given = round((float) (clone $advances)->whereNull('closing_id')->sum('amount'), 3);
        $lines = LimoPettyLine::query()->whereIn('advance_id', (clone $advances)->select('id'))->whereNull('closing_id');
        $bills = round((float) (clone $lines)->sum('amount'), 3);
        $returned = round((float) $this->moves(LimoPettyMove::KIND_RETURNED, $driverId)->whereNull('closing_id')->sum('amount'), 3);
        $writtenOff = round((float) $this->moves(LimoPettyMove::KIND_WRITTEN_OFF, $driverId)->whereNull('closing_id')->sum('amount'), 3);
        $carried = $this->driverAccount($driverId)['holds'];

        return [
            // Derived, so it also absorbs anything recorded before the first closing.
            'opening' => round($carried - $given + $bills + $returned + $writtenOff, 3),
            'opening_entry' => $this->openingNet($driverId, true),
            'given' => $given,
            'bills' => $bills,
            'returned' => $returned,
            'written_off' => $writtenOff,
            'carried' => $carried,
            'items' => (clone $advances)->whereNull('closing_id')->count() + (clone $lines)->count()
                + LimoPettyMove::query()->where('driver_id', $driverId)->whereNull('voided_at')->whereNull('closing_id')->count(),
        ];
    }

    /**
     * Everything on the driver's account since his last closing, oldest
     * first, with what he holds after each: his opening balance, cash given,
     * bills, cash returned, not collected. The first balance starts from what
     * he carried in.
     *
     * @return list<array{kind: string, date: string, reference: string, detail: string, advance_id: int|null, expense_id: int|null, line_id: int|null, move_id: int|null, paper: bool, in: float, out: float, balance: float}>
     */
    public function openItems(int $driverId): array
    {
        $advances = LimoPettyAdvance::query()->where('driver_id', $driverId)->get()->keyBy('id');
        $blank = ['advance_id' => null, 'expense_id' => null, 'line_id' => null, 'move_id' => null, 'paper' => false, 'in' => 0.0, 'out' => 0.0];
        $items = [];

        foreach ($advances->whereNull('closing_id') as $a) {
            $items[] = ['kind' => 'given', 'date' => $a->date?->toDateString() ?? '', 'order' => 1, 'reference' => (string) $a->reference,
                'detail' => trim(__('Given by :name', ['name' => (string) ($a->issued_by ?? '—')]) . ' ' . (string) ($a->notes ?? '')),
                'advance_id' => (int) $a->id, 'in' => (float) $a->amount] + $blank;
        }

        $lines = LimoPettyLine::query()->whereIn('advance_id', $advances->keys()->all() === [] ? [0] : $advances->keys()->all())
            ->whereNull('closing_id')->with('expense:id,reference,original_received_at')->get();
        foreach ($lines as $line) {
            $items[] = ['kind' => 'bill', 'date' => $line->date?->toDateString() ?? '', 'order' => 2,
                'reference' => (string) ($line->expense->reference ?? ''),
                // The description of a scanned bill ends with its reference, already shown beside it.
                'detail' => trim((string) $line->category . ' · ' . str_replace((string) ($line->expense->reference ?? "\0"), '', (string) ($line->description ?? '')), ' ·'),
                'advance_id' => (int) $line->advance_id, 'expense_id' => $line->expense_id, 'line_id' => $line->locked_at === null ? (int) $line->id : null,
                'paper' => $line->expense?->original_received_at !== null, 'out' => (float) $line->amount] + $blank;
        }

        foreach (LimoPettyMove::query()->where('driver_id', $driverId)->whereNull('voided_at')->whereNull('closing_id')->get() as $move) {
            if ($move->isOpening()) {
                $held = $move->kind === LimoPettyMove::KIND_OPENING_HELD;
                $items[] = ['kind' => 'opening', 'date' => $move->date?->toDateString() ?? '', 'order' => 0, 'reference' => '',
                    'detail' => self::openingDetail($move), 'move_id' => (int) $move->id,
                    'in' => $held ? (float) $move->amount : 0.0, 'out' => $held ? 0.0 : (float) $move->amount] + $blank;

                continue;
            }
            $returned = $move->kind === LimoPettyMove::KIND_RETURNED;
            $items[] = ['kind' => $returned ? 'returned' : 'written_off', 'date' => $move->date?->toDateString() ?? '', 'order' => $returned ? 3 : 4,
                'reference' => '', 'detail' => trim((string) ($move->by ?? '') . ' · ' . (string) ($move->notes ?? ''), ' ·'),
                'move_id' => (int) $move->id, 'out' => (float) $move->amount] + $blank;
        }

        usort($items, static fn (array $a, array $b): int => [$a['date'], $a['order']] <=> [$b['date'], $b['order']]);

        // The opening balance is listed as its own row, so it is not in the start.
        $plan = $this->closingPlan($driverId);
        $balance = round($plan['opening'] - $plan['opening_entry'], 3);
        $rows = [];
        foreach ($items as $item) {
            unset($item['order']);
            $balance = round($balance + $item['in'] - $item['out'], 3);
            $rows[] = $item + ['balance' => $balance];
        }

        return $rows;
    }

    /**
     * Close the driver's petty cash as of now: the figures are recorded, every
     * cash and bill up to here is locked, and what he holds (or we owe him)
     * is carried forward. No money moves: cash he hands back is recorded
     * first with {@see recordReturn()}. Null when there is nothing new to close.
     */
    public function close(int $driverId, string $byName, ?string $notes = null): ?LimoPettyClosing
    {
        return DB::transaction(function () use ($driverId, $byName, $notes): ?LimoPettyClosing {
            $this->lockDriver($driverId);
            $plan = $this->closingPlan($driverId);
            if ($plan['items'] === 0) {
                return null;
            }

            $now = Carbon::now();
            $closing = LimoPettyClosing::query()->create([
                'driver_id' => $driverId, 'closed_at' => $now, 'closed_by' => $byName,
                'opening' => $plan['opening'], 'given' => $plan['given'], 'bills' => $plan['bills'],
                'returned' => $plan['returned'], 'written_off' => $plan['written_off'], 'carried' => $plan['carried'],
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
            ]);

            $advances = LimoPettyAdvance::query()->where('driver_id', $driverId)->whereNull('closing_id')->get();
            foreach ($advances as $advance) {
                if (! $advance->isCleared()) {
                    $this->clearAdvance($advance, $byName, $now);
                }
                $advance->forceFill(['closing_id' => $closing->id])->save();
            }

            $lines = LimoPettyLine::query()
                ->whereIn('advance_id', LimoPettyAdvance::query()->where('driver_id', $driverId)->select('id'))
                ->whereNull('closing_id');
            (clone $lines)->whereNull('locked_at')->update(['locked_at' => $now]);
            $lines->update(['closing_id' => $closing->id]);

            LimoPettyMove::query()->where('driver_id', $driverId)->whereNull('voided_at')->whereNull('closing_id')
                ->update(['closing_id' => $closing->id]);

            return $closing;
        });
    }

    /**
     * Undo the driver's LATEST closing (the caller checks it is the owner):
     * everything it locked opens again. Cash returned and bills stay as they
     * are; they were real.
     */
    public function reverseClosing(LimoPettyClosing $closing, string $byName): bool
    {
        return DB::transaction(function () use ($closing, $byName): bool {
            $this->lockDriver((int) $closing->driver_id);
            $latest = $this->lastClosing((int) $closing->driver_id);
            if ($closing->reversed_at !== null || $latest === null || ! $latest->is($closing)) {
                return false;
            }

            $at = $closing->closed_at;
            // Only what THIS closing locked or cleared: older ones keep their state.
            LimoPettyLine::query()->where('closing_id', $closing->id)->where('locked_at', '>=', $at)->update(['locked_at' => null]);
            LimoPettyLine::query()->where('closing_id', $closing->id)->update(['closing_id' => null]);
            LimoPettyAdvance::query()->where('closing_id', $closing->id)->where('settled_at', '>=', $at)
                ->update(['status' => LimoPettyAdvance::STATUS_CONFIRMED, 'settled_at' => null, 'settled_by' => null, 'receipts_total' => 0]);
            LimoPettyAdvance::query()->where('closing_id', $closing->id)->update(['closing_id' => null]);
            LimoPettyMove::query()->where('closing_id', $closing->id)->update(['closing_id' => null]);

            $closing->forceFill(['reversed_at' => Carbon::now(), 'reversed_by' => $byName])->save();

            return true;
        });
    }

    /**
     * Mark one petty cash closed, as part of closing the driver. Its bills
     * total is recorded; no short or over figure, because the driver's account
     * is one running figure. A bill typed on the petty cash page is also
     * written into the expense ledger, so the expense reports read the same
     * money: one truth, not a second book.
     */
    private function clearAdvance(LimoPettyAdvance $advance, string $byName, Carbon $now): void
    {
        $advance->receipts_total = $advance->linesTotal();
        $advance->shortfall = 0;
        $advance->excess = 0;
        $advance->status = LimoPettyAdvance::STATUS_CLEARED;
        $advance->settled_at = $now;
        $advance->settled_by = $byName;
        $advance->save();

        $driverName = (string) ($advance->driver->name ?? '');

        foreach ($advance->lines as $line) {
            // Scanned in Expenses already, against this driver's cash:
            // the expense exists, so it is not written a second time.
            if ($line->expense_id !== null && LimoExpense::query()->whereKey($line->expense_id)->exists()) {
                continue;
            }

            // The line stores the category's NAME (the owner's list); the
            // ledger has fixed slots. An owner-invented category files
            // under "other" but keeps its name in the notes, so nothing
            // is lost in translation.
            $slot = LimoPettyCategory::expenseSlotFor($line->category);

            $written = new LimoExpense();
            // Already a bill on this petty cash: not counted a second time.
            $written->countOnPettyCash = false;
            $written->fill([
                'date' => $line->date,
                'category' => $slot,
                'amount' => $line->amount,
                'payee' => $driverName,
                // Whose bills these are, for the Driver column in Expenses.
                'driver_id' => $advance->driver_id,
                'notes' => trim(
                    $advance->reference
                    . ($slot === 'other' ? ' — ' . $line->category : '')
                    . ($line->vehicle !== null && $line->vehicle !== '' ? ' — ' . $line->vehicle : '')
                    . ' — ' . (string) $line->description,
                    ' —',
                ),
            ]);
            $written->save();

            // Remembered on the bill, so it is never offered or written again.
            $line->forceFill(['expense_id' => $written->id])->saveQuietly();
        }
    }

    /**
     * Put an expense already in Expenses on a driver's petty cash as one of
     * his bills. Only HIS petty cash, and only an expense not already on any,
     * so a bill can never count twice. It may be filed under a closed petty
     * cash: the bill itself stays open until his next closing.
     */
    public function addExpenseAsReceipt(LimoPettyAdvance $advance, LimoExpense $expense): ?LimoPettyLine
    {
        if ($expense->driver_id === null
            || (int) $expense->driver_id !== (int) $advance->driver_id
            || LimoPettyLine::query()->where('expense_id', $expense->id)->exists()) {
            return null;
        }

        $category = LimoPettyCategory::query()->where('expense_category', $expense->category)->value('name');
        if (! is_string($category) || $category === '') {
            $labels = array_column(LimoExpense::categoryOptions(), 'label', 'value');
            $category = (string) ($labels[$expense->category] ?? 'Other');
        }

        if ($expense->getAttribute('petty_excluded_at') !== null) {
            // A person now says it IS from his cash: the earlier "no" is withdrawn.
            $expense->forceFill(['petty_excluded_at' => null, 'petty_excluded_by' => null])->saveQuietly();
        }

        return $advance->lines()->create([
            'date' => $expense->date?->toDateString() ?? Carbon::now()->toDateString(),
            'category' => $category,
            'description' => trim((string) ($expense->payee ?? '') . ' · ' . (string) $expense->reference, ' ·'),
            'amount' => round((float) $expense->amount, 3),
            'expense_id' => $expense->id,
        ]);
    }

    /**
     * The driver's expenses not on any petty cash yet: what can still be added
     * to this one. From a month before the cash was given, oldest first.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, LimoExpense>
     */
    public function unlinkedExpensesFor(LimoPettyAdvance $advance): \Illuminate\Database\Eloquent\Collection
    {
        if ($advance->isCleared() || $advance->driver_id === null) {
            return new \Illuminate\Database\Eloquent\Collection();
        }

        return $this->waitingQuery((int) $advance->driver_id)
            ->when($advance->date !== null, fn ($q) => $q->whereDate('date', '>=', $advance->date->copy()->subMonth()->toDateString()))
            ->limit(100)
            ->get();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<LimoExpense>
     */
    private function waitingQuery(int $driverId): \Illuminate\Database\Eloquent\Builder
    {
        return LimoExpense::query()
            ->where('driver_id', $driverId)
            ->whereNull('petty_excluded_at')
            ->whereNotIn('id', LimoPettyLine::query()->whereNotNull('expense_id')->select('expense_id'))
            ->orderBy('date')
            ->orderBy('id');
    }

    /**
     * A driver's first cash on the running account. His page reads his bills
     * in Expenses from one month before it, and that start never moves
     * forward: a bill left undecided stays listed through every closing until
     * a person decides it. Cash settled the old way, before the running
     * account, does not pull the start back, so bills of that time are not
     * dug up again. Null: he was never given cash, and no bill of his is read.
     */
    private function firstRunningCash(int $driverId): ?LimoPettyAdvance
    {
        $closedAt = LimoPettyClosing::query()->where('driver_id', $driverId)->whereNull('reversed_at')->pluck('closed_at', 'id');

        return LimoPettyAdvance::query()->where('driver_id', $driverId)->orderBy('date')->orderBy('id')->get()
            ->first(static function (LimoPettyAdvance $a) use ($closedAt): bool {
                if (! $a->isCleared()) {
                    return true;
                }
                // Cleared by one of his closings (not settled alone before them).
                $at = $a->closing_id !== null ? ($closedAt[$a->closing_id] ?? null) : null;

                return $at !== null && $a->settled_at !== null && $a->settled_at->greaterThanOrEqualTo($at);
            });
    }

    /**
     * A driver's bills in Expenses that nobody has decided yet: not on his
     * cash, and not answered "not from the cash we gave him". Oldest first,
     * from the start {@see firstRunningCash()} gives. A driver never given
     * cash has nothing waiting.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, LimoExpense>
     */
    public function unlinkedExpensesForDriver(int $driverId): \Illuminate\Database\Eloquent\Collection
    {
        $first = $this->firstRunningCash($driverId);
        if ($first === null) {
            return new \Illuminate\Database\Eloquent\Collection();
        }

        return $this->waitingQuery($driverId)
            ->when($first->date !== null, fn ($q) => $q->whereDate('date', '>=', $first->date->copy()->subMonth()->toDateString()))
            ->limit(300)
            ->get();
    }

    /**
     * A driver's bills answered "not from the cash we gave him": by the
     * three-dots action on his page, by "No" in Scan a bill, or by the owner
     * taking a bill off his cash. The latest answer first.
     *
     * Read from the same start as the waiting bills, so the two lists never
     * overlap and never lose a bill between them: a bill put back
     * ({@see putBackExpense()}) leaves this list and shows up in that one.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, LimoExpense>
     */
    public function excludedExpensesForDriver(int $driverId): \Illuminate\Database\Eloquent\Collection
    {
        $first = $this->firstRunningCash($driverId);
        if ($first === null) {
            return new \Illuminate\Database\Eloquent\Collection();
        }

        return LimoExpense::query()
            ->where('driver_id', $driverId)
            ->whereNotNull('petty_excluded_at')
            ->whereNotIn('id', LimoPettyLine::query()->whereNotNull('expense_id')->select('expense_id'))
            ->when($first->date !== null, fn ($q) => $q->whereDate('date', '>=', $first->date->copy()->subMonth()->toDateString()))
            ->orderByDesc('petty_excluded_at')
            ->orderByDesc('id')
            ->limit(300)
            ->get();
    }

    /**
     * A person says this waiting bill was paid from the driver's cash. The
     * office must hold the original paper: `$paperInHand` is the person saying
     * so now, recorded under their name. Null when refused (no paper, no
     * petty cash account, or already counted).
     */
    public function countWaitingBill(LimoExpense $expense, string $byName, bool $paperInHand = false): ?LimoPettyLine
    {
        if ($expense->driver_id === null) {
            return null;
        }

        return DB::transaction(function () use ($expense, $byName, $paperInHand): ?LimoPettyLine {
            $this->lockDriver((int) $expense->driver_id);
            $advance = $this->filingAdvance((int) $expense->driver_id);
            if ($advance === null) {
                return null;
            }

            if ($expense->getAttribute('original_received_at') === null) {
                if (! $paperInHand) {
                    return null;
                }
                $expense->forceFill(['original_received_at' => Carbon::now(), 'original_received_by' => $byName])->saveQuietly();
            }

            return $this->addExpenseAsReceipt($advance, $expense);
        });
    }

    /**
     * Put ALL of a driver's waiting bills whose paper the office holds on his
     * cash in one press, oldest first. Bills without the paper stay waiting.
     * Returns how many were added.
     */
    public function addDriverBills(int $driverId, string $byName): int
    {
        $added = 0;
        foreach ($this->unlinkedExpensesForDriver($driverId) as $expense) {
            if ($this->countWaitingBill($expense, $byName) !== null) {
                $added++;
            }
        }

        return $added;
    }

    /**
     * "Not from the cash we gave him: the office paid this one". It never
     * counts on his cash and stops being asked about, until somebody puts it
     * back ({@see putBackExpense()}). A bill already answered keeps its first
     * answer: who may put it back hangs on the name recorded here. False when
     * nothing was marked: the bill is already answered, or already on his cash.
     */
    public function excludeExpense(LimoExpense $expense, string $byName): bool
    {
        if ($expense->getAttribute('petty_excluded_at') !== null
            || LimoPettyLine::query()->where('expense_id', $expense->id)->exists()) {
            return false;
        }

        $expense->forceFill(['petty_excluded_at' => Carbon::now(), 'petty_excluded_by' => $byName])->saveQuietly();

        return true;
    }

    /**
     * The way back from "not from the cash we gave him": the answer is
     * withdrawn and the bill waits on his page to be decided again. Nothing is
     * counted and nothing is said about its paper; no money moves. False when
     * the bill does not carry that answer (the caller checks who is asking).
     */
    public function putBackExpense(LimoExpense $expense): bool
    {
        if ($expense->getAttribute('petty_excluded_at') === null) {
            return false;
        }

        $expense->forceFill(['petty_excluded_at' => null, 'petty_excluded_by' => null])->saveQuietly();

        return true;
    }

    /**
     * Take a bill off the driver's cash. The caller checks who asks:
     * {@see mayRemoveBill()}, and the owner alone for `$andExpense`.
     * Only while it is open. The expense stays in Expenses, marked "not from
     * his cash" so it is not swept back; with `$andExpense` it is deleted.
     */
    public function removeBill(LimoPettyLine $line, string $byName, bool $andExpense = false): bool
    {
        if ($line->locked_at !== null) {
            return false;
        }

        // Read before anything is removed: a bill typed on the petty cash page
        // has no expense, so once its line is gone this is its only trace.
        $advance = $line->advance;
        $what = sprintf('%s · %s · %s · %s · %s', (string) ($advance->reference ?? '—'), (string) ($advance->driver->name ?? '—'),
            $line->date?->toDateString() ?? '', trim((string) $line->category . ' ' . (string) ($line->description ?? '')),
            number_format((float) $line->amount, 3, '.', ''));

        $how = DB::transaction(static function () use ($line, $byName, $andExpense): string {
            $expense = $line->expense_id !== null ? LimoExpense::query()->find($line->expense_id) : null;
            $line->delete();
            if ($expense === null) {
                return 'Typed bill removed: it was not in Expenses';
            }
            if ($andExpense) {
                $expense->delete();

                return 'Bill deleted from Expenses too';
            }
            $expense->forceFill(['petty_excluded_at' => Carbon::now(), 'petty_excluded_by' => $byName])->saveQuietly();

            return 'Taken off his cash: the expense stays in Expenses';
        });

        // Who took which bill off, kept where the owner reads it.
        app(ActivityLogger::class)->log('petty_bill_removed', $what, $how);

        return true;
    }

    /**
     * A bill on a driver's cash whose expense has just been deleted in
     * Expenses: it comes off his cash with it, and the log says so. Called
     * from the expense's own delete, and by the one-time clean-up of bills
     * that were deleted before this rule.
     */
    public function dropDeletedExpenseBill(LimoPettyLine $line, string $expenseReference): void
    {
        $advance = $line->advance;
        $what = sprintf('%s · %s · %s · %s · %s', (string) ($advance->reference ?? '—'), (string) ($advance->driver->name ?? '—'),
            $line->date?->toDateString() ?? '', trim((string) $line->category . ' ' . (string) ($line->description ?? '')),
            number_format((float) $line->amount, 3, '.', ''));
        if ($expenseReference !== '' && ! str_contains($what, $expenseReference)) {
            $what .= ' · ' . $expenseReference;
        }

        $line->delete();

        app(ActivityLogger::class)->log('petty_bill_removed', $what, self::DELETED_IN_EXPENSES);
    }

    /**
     * One driver's cash, for the audit: every movement in a period with the
     * balance after each, and the opening balance from everything before.
     *
     *   + cash given     on its date
     *   − bill           on the bill's date, with the expense it was saved as
     *                    (VAT, who received the original paper and when)
     *
     * His opening balance (he held our cash: +, we owed him: −) is not a row:
     * it is in the opening balance the statement starts from.
     *
     *   − cash returned  cash he handed back to the office
     *   − not collected  what the owner decided not to collect
     *
     * The closing balance is what he still holds (below zero: we owe him).
     * Short / over figures from petty cash settled one by one before the
     * running account are not movements and are not listed.
     *
     * @return array{
     *     opening: float, closing: float, in: float, out: float,
     *     rows: list<array{date: string, kind: string, reference: string, advance_id: int|null, detail: string, expense: string, expense_id: int|null, vat: float, original: string, in: float, out: float, balance: float, line_id: int|null, open: bool}>,
     *     rejected: list<array{date: string, trip: string, reason: string, told: string}>
     * }
     */
    public function driverStatement(int $driverId, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $advances = LimoPettyAdvance::query()->where('driver_id', $driverId)->get();
        $advanceIds = $advances->pluck('id')->all();
        $lines = LimoPettyLine::query()->whereIn('advance_id', $advanceIds === [] ? [0] : $advanceIds)
            ->with('expense:id,reference,vat_amount,original_received_at,original_received_by')->get();
        $refs = $advances->pluck('reference', 'id');

        $moves = [];
        $openingEntry = 0.0;
        foreach ($advances as $a) {
            $moves[] = ['date' => $a->date?->toDateString() ?? '', 'order' => 1, 'kind' => 'given', 'reference' => (string) $a->reference, 'advance_id' => (int) $a->id,
                'detail' => trim(__('Given by :name', ['name' => (string) ($a->issued_by ?? '—')]) . ' ' . (string) ($a->notes ?? '')),
                'expense' => '', 'expense_id' => null, 'vat' => 0.0, 'original' => '', 'in' => (float) $a->amount, 'out' => 0.0];

        }

        foreach (LimoPettyMove::query()->where('driver_id', $driverId)->whereNull('voided_at')->get() as $move) {
            if ($move->isOpening()) {
                // Not a movement of any period: it is in the opening balance the
                // statement starts from, from its own date on. So "cash given"
                // and "bills" stay what they say.
                if ($to === null || ($move->date?->toDateString() ?? '') <= $to->toDateString()) {
                    $openingEntry = round($openingEntry + $move->effect(), 3);
                }

                continue;
            }
            $returned = $move->kind === LimoPettyMove::KIND_RETURNED;
            $moves[] = ['date' => $move->date?->toDateString() ?? '', 'order' => $returned ? 3 : 4, 'kind' => $returned ? 'returned' : 'written_off', 'reference' => '', 'advance_id' => null,
                'detail' => trim(($returned ? __('Cash he handed back, received by :name', ['name' => (string) ($move->by ?? '—')]) : __('Not collected, decided by :name (never deducted from salary)', ['name' => (string) ($move->by ?? '—')])) . ' ' . (string) ($move->notes ?? '')),
                'expense' => '', 'expense_id' => null, 'vat' => 0.0, 'original' => '', 'in' => 0.0, 'out' => (float) $move->amount];
        }

        foreach ($lines as $line) {
            $expense = $line->expense;
            $original = '';
            if ($expense?->original_received_at !== null) {
                $original = trim((string) $expense->original_received_by . ' · ' . $expense->original_received_at->format('Y-m-d'), ' ·');
            }
            $moves[] = ['date' => $line->date?->toDateString() ?? '', 'order' => 2, 'kind' => 'bill', 'reference' => (string) ($refs[$line->advance_id] ?? ''), 'advance_id' => (int) $line->advance_id,
                'detail' => trim((string) $line->category . ' · ' . (string) ($line->description ?? ''), ' ·'),
                'expense' => (string) ($expense->reference ?? ''), 'expense_id' => $expense?->id !== null ? (int) $expense->id : null,
                'vat' => round((float) ($expense->vat_amount ?? 0), 3), 'original' => $original, 'in' => 0.0, 'out' => (float) $line->amount,
                'line_id' => (int) $line->id, 'open' => $line->locked_at === null];
        }

        usort($moves, static fn (array $a, array $b): int => [$a['date'], $a['order']] <=> [$b['date'], $b['order']]);

        $fromDay = $from?->toDateString();
        $toDay = $to?->toDateString();
        $opening = $openingEntry;
        $rows = [];
        $in = 0.0;
        $out = 0.0;
        $balance = $opening;

        foreach ($moves as $m) {
            if ($fromDay !== null && $m['date'] < $fromDay) {
                $opening = round($opening + $m['in'] - $m['out'], 3);
                $balance = $opening;

                continue;
            }
            if ($toDay !== null && $m['date'] > $toDay) {
                continue;
            }

            $balance = round($balance + $m['in'] - $m['out'], 3);
            $in = round($in + $m['in'], 3);
            $out = round($out + $m['out'], 3);
            unset($m['order']);
            $rows[] = $m + ['balance' => $balance, 'line_id' => null, 'open' => false];
        }

        $rejected = [];
        if (\Illuminate\Support\Facades\Schema::hasColumn('limo_driver_bills', 'reject_reason')) {
            $rejected = \Modules\Limousine\Models\LimoDriverBill::query()
                ->where('driver_id', $driverId)
                ->where('status', \Modules\Limousine\Models\LimoDriverBill::STATUS_REJECTED)
                ->when($from !== null, fn ($q) => $q->where('handled_at', '>=', $from->copy()->startOfDay()))
                ->when($to !== null, fn ($q) => $q->where('handled_at', '<=', $to->copy()->endOfDay()))
                ->with('leg:id,reference')->orderBy('handled_at')->get()
                ->map(static fn (\Modules\Limousine\Models\LimoDriverBill $b): array => [
                    'date' => $b->handled_at?->toDateString() ?? '',
                    'trip' => (string) ($b->leg->reference ?? ''),
                    'reason' => (string) $b->reject_reason,
                    'told' => $b->told_at !== null ? trim((string) $b->told_by . ' · ' . $b->told_at->format('Y-m-d'), ' ·') : '',
                ])->values()->all();
        }

        return [
            'opening' => $opening,
            'closing' => round($opening + $in - $out, 3),
            'in' => $in,
            'out' => $out,
            'rows' => $rows,
            'rejected' => $rejected,
        ];
    }

    /** The words beside an opening balance in a list: which way, who entered it, his note. */
    private static function openingDetail(LimoPettyMove $move): string
    {
        $way = $move->kind === LimoPettyMove::KIND_OPENING_HELD
            ? __('He held our cash before we started here')
            : __('We owed him before we started here');

        return trim($way . ' · ' . __('entered by :name', ['name' => (string) ($move->by ?? '—')]) . ' · ' . (string) ($move->notes ?? ''), ' ·');
    }
}
