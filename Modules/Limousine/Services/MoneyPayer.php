<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Views\ValueFormat;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriverPayment;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPayoutTrip;
use Modules\Limousine\Models\LimoStartCleanAnswer;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\PayList;
use Modules\Limousine\Support\StartClean;

/**
 * Writes what the Money to pay page decides: a payment with its proof, the
 * cancelling of a wrong one, and the one-time "Start clean" answers.
 *
 * Every amount is worked out here again, from the trips as they stand at the
 * moment of saving, never taken from the browser. Nothing is deleted: a wrong
 * payment is cancelled with a reason, an answer given again is marked as
 * replaced.
 *
 * What a payment does besides its own row:
 * - an outside driver: one row on Driver payments for the same amount, so that
 *   page and this one count the same money;
 * - a person who brought the job: the trips are stamped paid, and one
 *   Commission expense is written, exactly as "Mark paid" on the Commissions
 *   page does;
 * - another company: nothing else. The payment row is the record.
 *
 * Cash is recorded as the way it was paid, no more: the petty cash float is
 * not touched.
 *
 * @phpstan-import-type Payee from MoneyOwed
 * @phpstan-import-type Line from MoneyOwed
 */
final class MoneyPayer
{
    /** How a "paid before the list started" row reads on Driver payments. */
    public const BEFORE_START_METHOD = 'before_start';

    public const NOTE_BEFORE_START = 'Paid before the list started, not written down.';

    public function __construct(
        private readonly MoneyOwed $money,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * Pay the ticked lines of one name.
     *
     * @param list<string> $lineIds the ticked lines ("t12" for a trip, "rest")
     * @param int $expectedFils the total the person saw, in thousandths: a saving that would record another amount is refused
     * @param array{method: string, paid_on: string, proof_path: string, proof_name: string, proof_mime: string, note?: string|null} $how
     *
     * @throws ValidationException
     */
    public function pay(User $by, string $kind, string $key, array $lineIds, int $expectedFils, array $how): LimoPayout
    {
        if (! in_array($how['method'], LimoPayout::METHODS, true)) {
            throw ValidationException::withMessages(['method' => __('Choose how it was paid.')]);
        }

        $paidOn = $this->day($how['paid_on']);
        if ($paidOn === null) {
            throw ValidationException::withMessages(['paidOn' => __('Choose the day it was paid.')]);
        }
        if ($paidOn->gt(Carbon::today())) {
            throw ValidationException::withMessages(['paidOn' => __('A payment cannot be dated in the future.')]);
        }

        // No proof, no payment: the file must be one this page stored, and still there.
        $path = trim($how['proof_path']);
        if ($path === '' || ! str_starts_with($path, LimoPayout::PROOF_FOLDER . '/') || ! Storage::disk(LimoPayout::PROOF_DISK)->exists($path)) {
            throw ValidationException::withMessages(['proof' => __('Add a photo or file of the transfer first. No proof, no payment.')]);
        }

        $lineIds = array_values(array_unique($lineIds));
        if ($lineIds === []) {
            throw ValidationException::withMessages(['ticked' => __('Tick at least one trip to pay.')]);
        }

        try {
            $payout = $this->atOnce('ticked', function () use ($by, $kind, $key, $lineIds, $expectedFils, $how, $paidOn, $path): LimoPayout {
                $this->lock($kind, $key, $lineIds);

                // The owner asked to wait with this name (Monday's pay list):
                // no payment until its day comes or the owner ends the wait.
                $refusal = PayList::refusal($kind, $key);
                if ($refusal !== null) {
                    throw ValidationException::withMessages(['ticked' => $refusal]);
                }

                $payee = $this->money->find($kind, $key);
                if ($payee === null) {
                    throw ValidationException::withMessages(['ticked' => __('Nothing is waiting for this name any more.')]);
                }

                $open = [];
                foreach ($payee['lines'] as $line) {
                    $open[$line['id']] = $line;
                }

                $chosen = [];
                $total = 0;
                foreach ($lineIds as $id) {
                    if (! isset($open[$id])) {
                        throw ValidationException::withMessages(['ticked' => __('The list changed while this page was open. Check the trips and save again.')]);
                    }
                    $chosen[] = $open[$id];
                    $total += MoneyOwed::fils($open[$id]['amount']);
                }

                if ($total <= 0 || $total !== $expectedFils) {
                    throw ValidationException::withMessages(['ticked' => __('The amounts changed while this page was open. The total is now :amount. Check and save again.', ['amount' => ValueFormat::money(MoneyOwed::bd($total))])]);
                }

                $note = trim((string) ($how['note'] ?? ''));

                return $this->record($by, $payee, $chosen, $total, LimoPayout::KIND_PAYMENT, $how['method'], $paidOn, [
                    'proof_path' => $path,
                    'proof_name' => mb_substr(trim($how['proof_name']), 0, 190),
                    'proof_mime' => mb_substr(trim($how['proof_mime']), 0, 100),
                ], $note !== '' ? mb_substr($note, 0, 500) : null);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['ticked' => __('One of these trips was paid a moment ago by someone else. Check the list again.')]);
        }

        $this->activity->logFor($payout, 'created', __('Paid :amount to :name', [
            'amount' => ValueFormat::money($payout->amount),
            'name' => $payout->payee_name,
        ]), $by);

        return $payout;
    }

    /**
     * Cancel a wrong payment. It stays on file, crossed out, with the reason;
     * its trips come back as waiting.
     *
     * @return bool false when it was already cancelled
     */
    public function cancel(?User $by, LimoPayout $payout, string $reason): bool
    {
        $reason = mb_substr(trim($reason), 0, 500);

        $done = $this->atOnce('cancelReason', function () use ($by, $payout, $reason): bool {
            $row = LimoPayout::query()->lockForUpdate()->find($payout->id);
            if (! $row instanceof LimoPayout || $row->isCancelled()) {
                return false;
            }

            $now = Carbon::now();
            $row->forceFill([
                'cancelled_at' => $now,
                'cancelled_by_user_id' => $by?->id,
                'cancel_reason' => $reason,
            ])->save();

            // The trips are free to be paid again; the rows stay as the record.
            LimoPayoutTrip::query()->where('payout_id', $row->id)->update(['active_key' => null]);

            if ($row->driver_payment_id !== null) {
                $payment = LimoDriverPayment::query()->find($row->driver_payment_id);
                if ($payment instanceof LimoDriverPayment && ! $payment->isCancelled()) {
                    $payment->forceFill([
                        'cancelled_at' => $now,
                        'cancelled_by_user_id' => $by?->id,
                        'cancel_reason' => $reason,
                    ])->save();
                }
            }

            if ($row->payee_kind === LimoPayout::PAYEE_AGENT) {
                $this->releaseCommission($row);
            }

            // A "Start clean" answer goes with the row it wrote.
            LimoStartCleanAnswer::query()
                ->where('payout_id', $row->id)
                ->whereNull('withdrawn_at')
                ->update(['withdrawn_at' => $now, 'withdrawn_by_user_id' => $by?->id]);

            return true;
        });

        if ($done) {
            $this->activity->logFor($payout, 'updated', __('Payment cancelled: :reason', ['reason' => $reason]), $by);
        }

        return $done;
    }

    /**
     * A payment cancelled on the Driver payments page takes the Money to pay
     * row that wrote it along, so its trips come back as waiting here too.
     */
    public function driverPaymentCancelled(LimoDriverPayment $payment): void
    {
        $payout = LimoPayout::query()->where('driver_payment_id', $payment->id)->whereNull('cancelled_at')->first();
        if (! $payout instanceof LimoPayout) {
            return;
        }

        $by = $payment->cancelled_by_user_id !== null ? User::query()->find($payment->cancelled_by_user_id) : null;
        $this->cancel($by instanceof User ? $by : null, $payout, (string) ($payment->cancel_reason ?? ''));
    }

    /**
     * One "Start clean" answer for one name.
     *
     * - all paid: everything the list shows was handed over before the list
     *   started. One "paid before the list started" row closes those trips.
     * - still waiting an amount: the rest was handed over before. A driver's
     *   or company's oldest trips are covered first; commission is paid trip
     *   by trip, so its amount must come out at whole trips.
     * - not sure: only the answer is kept; the name is asked again.
     *
     * An answer speaks only for the trips from before the list started
     * ({@see StartClean::before()}). A trip driven after that day is never
     * closed here, whatever the browser sends: it is paid from the list, with
     * its proof. A name with nothing older cannot be answered at all.
     *
     * @param int|null $expectedFils the amount the person was shown, in thousandths: an answer for another amount is refused
     *
     * @throws ValidationException
     */
    public function answer(User $by, string $kind, string $key, string $answer, ?float $stillWaiting = null, ?int $expectedFils = null): LimoStartCleanAnswer
    {
        if (! in_array($answer, [LimoStartCleanAnswer::ALL_PAID, LimoStartCleanAnswer::STILL_WAITING, LimoStartCleanAnswer::NOT_SURE], true)) {
            throw ValidationException::withMessages(['answer' => __('Choose one of the three answers.')]);
        }

        try {
            $row = $this->atOnce('answer', function () use ($by, $kind, $key, $answer, $stillWaiting, $expectedFils): LimoStartCleanAnswer {
                $this->lock($kind, $key, []);

                $everything = $this->money->find($kind, $key);
                if ($everything === null) {
                    throw ValidationException::withMessages(['answer' => __('Nothing is waiting for this name, so there is nothing to answer.')]);
                }

                // Matched again here by the exact key: the database's own
                // comparison can read two company keys that differ only by
                // an accent as one.
                $standing = LimoStartCleanAnswer::forPayee($kind, $key)->whereNull('withdrawn_at')->lockForUpdate()->get()
                    ->filter(static fn (LimoStartCleanAnswer $old): bool => $old->payeeKey() === $key)
                    ->values();
                foreach ($standing as $old) {
                    if ($old->isFinal()) {
                        throw ValidationException::withMessages(['answer' => __('This name is already answered. Only the owner can set that answer aside, with "Answer again".')]);
                    }
                }

                $payee = StartClean::before($everything, StartClean::startedAt());
                if ($payee === null) {
                    throw ValidationException::withMessages(['answer' => __('Everything waiting for this name is from after the list started, so there is nothing to answer. Pay it from Money to pay.')]);
                }

                $system = MoneyOwed::fils($payee['amount']);
                if ($expectedFils !== null && $expectedFils !== $system) {
                    throw ValidationException::withMessages(['answer' => __('The amounts changed while this page was open. The list now shows :amount for this name. Check and answer again.', ['amount' => ValueFormat::money(MoneyOwed::bd($system))])]);
                }

                // An earlier "not sure" is replaced by this answer, and kept.
                foreach ($standing as $old) {
                    $old->forceFill(['withdrawn_at' => Carbon::now(), 'withdrawn_by_user_id' => $by->id])->save();
                }

                $payout = null;
                $waiting = null;

                if ($answer === LimoStartCleanAnswer::ALL_PAID) {
                    $payout = $this->record($by, $payee, $payee['lines'], $system, LimoPayout::KIND_BEFORE_START, null, Carbon::today(), null, self::NOTE_BEFORE_START);
                } elseif ($answer === LimoStartCleanAnswer::STILL_WAITING) {
                    $waitingFils = $stillWaiting !== null ? MoneyOwed::fils($stillWaiting) : 0;
                    if ($waitingFils <= 0) {
                        throw ValidationException::withMessages(['stillWaiting' => __('Type the amount still waiting. If nothing is waiting, choose "All paid".')]);
                    }
                    if ($waitingFils > $system) {
                        throw ValidationException::withMessages(['stillWaiting' => __('That is more than the :amount the list shows. Type :amount or less.', ['amount' => ValueFormat::money(MoneyOwed::bd($system))])]);
                    }

                    $waiting = MoneyOwed::bd($waitingFils);
                    $before = $system - $waitingFils;
                    if ($before > 0) {
                        // A driver or a company keeps a running account: the
                        // amount comes off the oldest trips by itself. The
                        // trips it covers in full are named all the same, so
                        // they stay paid whatever is changed on them later.
                        $lines = $kind === LimoPayout::PAYEE_AGENT ? $this->commissionTripsPaidBefore($payee, $before) : $this->oldestTripsCovered($payee, $before);
                        $payout = $this->record($by, $payee, $lines, $before, LimoPayout::KIND_BEFORE_START, null, Carbon::today(), null,
                            self::NOTE_BEFORE_START . ' Still waiting ' . ValueFormat::money($waiting) . '.');
                    }
                }

                return LimoStartCleanAnswer::query()->create([
                    'payee_kind' => $payee['kind'],
                    'driver_id' => $payee['kind'] === LimoPayout::PAYEE_DRIVER ? (int) $payee['key'] : null,
                    'agent_id' => $payee['kind'] === LimoPayout::PAYEE_AGENT ? (int) $payee['key'] : null,
                    'company_key' => $payee['kind'] === LimoPayout::PAYEE_COMPANY ? $payee['key'] : null,
                    'payee_name' => mb_substr($payee['name'], 0, 190),
                    'answer' => $answer,
                    'system_amount' => $payee['amount'],
                    'system_trips' => $payee['trips'],
                    'still_waiting' => $waiting,
                    'payout_id' => $payout?->id,
                    'answered_by_user_id' => $by->id,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['answer' => __('One of these trips was paid a moment ago by someone else. Check the list again.')]);
        }

        $this->activity->log('created', __('Start clean'), $row->payee_name . ': ' . $row->answer
            . ($row->still_waiting !== null ? ' ' . ValueFormat::money($row->still_waiting) : ''), $by);

        return $row;
    }

    /**
     * Take an answer back so the name can be answered again. The old answer
     * and the row it wrote both stay on file, marked.
     *
     * This cancels the "paid before the list started" row, and with it the
     * row on Driver payments: cancelling a payment is the owner's, so the
     * page lets only the owner in here.
     */
    public function withdrawAnswer(User $by, LimoStartCleanAnswer $answer): void
    {
        $this->atOnce('answer', function () use ($by, $answer): void {
            $row = LimoStartCleanAnswer::query()->lockForUpdate()->find($answer->id);
            if (! $row instanceof LimoStartCleanAnswer || $row->withdrawn_at !== null) {
                return;
            }

            $row->forceFill(['withdrawn_at' => Carbon::now(), 'withdrawn_by_user_id' => $by->id])->save();

            $payout = $row->payout_id !== null ? LimoPayout::query()->find($row->payout_id) : null;
            if ($payout instanceof LimoPayout && ! $payout->isCancelled()) {
                $this->cancel($by, $payout, 'Answered again in Start clean');
            }
        });

        $this->activity->log('updated', __('Start clean'), $answer->payee_name . ': ' . __('Answer again'), $by);
    }

    /**
     * The payment row, the trips it closes, and what follows for its kind.
     *
     * @param Payee $payee
     * @param list<Line> $lines the lines this row closes; empty when an amount is recorded with no trips named
     * @param array{proof_path: string, proof_name: string, proof_mime: string}|null $proof
     */
    private function record(User $by, array $payee, array $lines, int $fils, string $kind, ?string $method, Carbon $paidOn, ?array $proof, ?string $note): LimoPayout
    {
        $payout = LimoPayout::query()->create([
            'payee_kind' => $payee['kind'],
            'driver_id' => $payee['kind'] === LimoPayout::PAYEE_DRIVER ? (int) $payee['key'] : null,
            'agent_id' => $payee['kind'] === LimoPayout::PAYEE_AGENT ? (int) $payee['key'] : null,
            'company_key' => $payee['kind'] === LimoPayout::PAYEE_COMPANY ? $payee['key'] : null,
            'payee_name' => mb_substr($payee['name'], 0, 190),
            'kind' => $kind,
            'amount' => MoneyOwed::bd($fils),
            'paid_on' => $paidOn->toDateString(),
            'method' => $method,
            'proof_path' => $proof['proof_path'] ?? null,
            'proof_name' => $proof['proof_name'] ?? null,
            'proof_mime' => $proof['proof_mime'] ?? null,
            'recorded_by_user_id' => $by->id,
            'note' => $note,
        ]);

        foreach ($lines as $line) {
            LimoPayoutTrip::query()->create([
                'payout_id' => $payout->id,
                'leg_id' => $line['leg_id'],
                'amount' => $line['amount'],
                'label' => mb_substr(trim(implode(' · ', array_filter([
                    $line['date'],
                    $line['reference'] !== '' ? '#' . $line['reference'] : '',
                    $line['route'],
                ], static fn (string $part): bool => $part !== ''))), 0, 190),
                // Unique while the payment stands: the same trip cannot be paid twice.
                'active_key' => $line['leg_id'] !== null ? LimoPayoutTrip::activeKey($payee['kind'], $payee['key'], $line['leg_id']) : null,
            ]);
        }

        if ($payee['kind'] === LimoPayout::PAYEE_DRIVER) {
            // The same money on Driver payments, so the two pages always agree.
            $payment = LimoDriverPayment::query()->create([
                'driver_id' => (int) $payee['key'],
                'amount' => MoneyOwed::bd($fils),
                'paid_on' => $paidOn->toDateString(),
                'method' => $method ?? self::BEFORE_START_METHOD,
                'requested_by_user_id' => null,
                'recorded_by_user_id' => $by->id,
                'note' => mb_substr(trim('Money to pay ' . (string) $payout->reference . ($note !== null ? ' · ' . $note : '')), 0, 500),
            ]);
            $payout->forceFill(['driver_payment_id' => $payment->id])->save();
        }

        if ($payee['kind'] === LimoPayout::PAYEE_AGENT) {
            $this->markCommissionPaid($by, $payout, $payee, $lines, $kind === LimoPayout::KIND_PAYMENT);
        }

        return $payout;
    }

    /**
     * Stamp the trips paid, the way "Mark paid" on the Commissions page does.
     * A payment made now also writes the one Commission expense that page
     * writes, so the cost reaches Expenses whichever page was used. Money
     * handed over before the list started writes none: whether it was ever
     * entered as an expense is not known.
     *
     * @param Payee $payee
     * @param list<Line> $lines
     */
    private function markCommissionPaid(User $by, LimoPayout $payout, array $payee, array $lines, bool $withExpense): void
    {
        $legIds = array_values(array_filter(array_map(static fn (array $line): ?int => $line['leg_id'], $lines), static fn (?int $id): bool => $id !== null));
        if ($legIds === []) {
            return;
        }

        $expense = null;
        if ($withExpense && $payout->amount > 0.0) {
            $legs = LimoLeg::query()->whereKey($legIds)->get(['id', 'reference', 'legable_type', 'legable_id']);
            $bookings = $legs->where('legable_type', (new LimoBooking())->getMorphClass())->pluck('legable_id')->unique()->values();
            $expense = LimoExpense::query()->create([
                'date' => $payout->paid_on->toDateString(),
                'category' => LimoExpense::CATEGORY_COMMISSION,
                'amount' => $payout->amount,
                'net_amount' => $payout->amount,
                'vat_rate' => 0,
                'vat_amount' => 0,
                'payee' => mb_substr($payee['name'], 0, 190),
                'booking_id' => $bookings->count() === 1 ? (int) $bookings->first() : null,
                'notes' => mb_substr('Commission for trips ' . implode(', ', $legs->pluck('reference')->filter()->all()) . ' · ' . (string) $payout->reference, 0, 1000),
            ]);
        }

        // Whole seconds: the stamp is compared again when the payment is cancelled.
        $stamp = Carbon::now()->startOfSecond();
        LimoLeg::query()->whereKey($legIds)->update([
            'agent_paid_at' => $stamp,
            'agent_paid_by' => (string) $by->name,
            'agent_expense_id' => $expense?->id,
        ]);

        $payout->forceFill(['paid_mark_at' => $stamp, 'expense_id' => $expense?->id])->save();
    }

    /**
     * A cancelled commission payment: its trips are owed again and their share
     * comes off the Commission expense. The expense row stays, at what is left.
     */
    private function releaseCommission(LimoPayout $payout): void
    {
        $stamp = $payout->paid_mark_at;
        if ($stamp === null) {
            return;
        }

        $links = LimoPayoutTrip::query()->where('payout_id', $payout->id)->whereNotNull('leg_id')->get()->keyBy('leg_id');
        // Found by the trip and its stamp alone. The person named on a trip
        // may have been changed since: its "paid" came from this payment all
        // the same, and goes with it.
        $legs = LimoLeg::query()
            ->whereKey($links->keys()->all())
            ->whereNotNull('agent_paid_at')
            ->lockForUpdate()
            ->get();

        $released = 0;
        foreach ($legs as $leg) {
            // Only a trip still carrying THIS payment's stamp. One recorded as
            // paid again some other way since then is left alone.
            if ($leg->agent_paid_at?->getTimestamp() !== $stamp->getTimestamp()) {
                continue;
            }

            $leg->forceFill(['agent_paid_at' => null, 'agent_paid_by' => null, 'agent_expense_id' => null])->saveQuietly();
            $released += MoneyOwed::fils($links->get($leg->id)->amount ?? 0);
        }

        if ($payout->expense_id === null || $released <= 0) {
            return;
        }

        $expense = LimoExpense::query()->lockForUpdate()->find($payout->expense_id);
        if ($expense instanceof LimoExpense) {
            $left = MoneyOwed::bd(max(0, MoneyOwed::fils($expense->amount) - $released));
            $expense->amount = $left;
            $expense->net_amount = $left;
            $expense->notes = mb_substr(trim((string) $expense->notes . ' · Payment ' . (string) $payout->reference . ' cancelled'), 0, 1000);
            $expense->save();
        }
    }

    /**
     * The commission trips that were paid before the list started when
     * $before of the total was: the oldest ones, as long as they add up
     * exactly. Commission is paid trip by trip, so an amount that would split
     * a trip is refused, with the two amounts that do fit.
     *
     * @param Payee $payee
     * @return list<Line>
     *
     * @throws ValidationException
     */
    private function commissionTripsPaidBefore(array $payee, int $before): array
    {
        $system = MoneyOwed::fils($payee['amount']);
        $sum = 0;
        $chosen = [];

        foreach ($payee['lines'] as $line) {
            if ($sum === $before) {
                break;
            }

            $next = $sum + MoneyOwed::fils($line['amount']);
            if ($next > $before) {
                throw ValidationException::withMessages(['stillWaiting' => __('Commission is paid trip by trip, so the amount still waiting has to be whole trips: :lower or :upper.', [
                    'lower' => ValueFormat::money(MoneyOwed::bd($system - $next)),
                    'upper' => ValueFormat::money(MoneyOwed::bd($system - $sum)),
                ])]);
            }

            $chosen[] = $line;
            $sum = $next;
        }

        return $chosen;
    }

    /**
     * The lines that $before of a driver's or a company's money covers in
     * full: what is "left from before" first (the oldest debt of all), then
     * the trips, the oldest first, as far as the money goes. What is left
     * over comes off the next trip by itself.
     *
     * @param Payee $payee
     * @return list<Line>
     */
    private function oldestTripsCovered(array $payee, int $before): array
    {
        $chosen = [];
        $left = $before;

        foreach ($payee['lines'] as $line) {
            if ($line['leg_id'] !== null) {
                continue;
            }
            $fils = MoneyOwed::fils($line['amount']);
            if ($fils > $left) {
                return [];
            }
            $chosen[] = $line;
            $left -= $fils;
        }

        foreach ($payee['lines'] as $line) {
            if ($line['leg_id'] === null) {
                continue;
            }
            $fils = MoneyOwed::fils($line['amount']);
            if ($fils > $left) {
                break;
            }
            $chosen[] = $line;
            $left -= $fils;
        }

        return $chosen;
    }

    /**
     * One saving, all of it or none of it.
     *
     * Two people saving for the same name in the same moment: the database
     * stops one of them. That one is run again from the start, and then sees
     * what the other saved. If it still cannot get in, the person is told to
     * try again in a moment, on the page, not shown an error page.
     *
     * Public for the Driver payments page: cancelling a payment there cancels
     * the row here with it (LimoDriverPayment's hook), and the two must be one
     * saving.
     *
     * @template T
     *
     * @param string $field the field of the page the "try again" message is shown under
     * @param \Closure(): T $work reads what it changes afresh: it may be run more than once
     * @return T
     *
     * @throws ValidationException
     * @throws \PDOException any other refusal of the database, a trip already paid among them
     */
    public function atOnce(string $field, \Closure $work): mixed
    {
        // Already inside a saving: that one is run again as a whole, so a
        // busy database is its to answer, not this part's.
        if (DB::transactionLevel() > 0) {
            return DB::transaction($work);
        }

        try {
            return DB::transaction($work, 3);
        } catch (\PDOException $e) {
            // A trip paid a moment ago by someone else has its own message.
            if ($e instanceof UniqueConstraintViolationException || ! self::busy($e)) {
                throw $e;
            }

            throw ValidationException::withMessages([$field => __('Someone else is saving for this name right now. Wait a moment and try again.')]);
        }
    }

    /**
     * The database refused because another saving held the rows (MySQL) or
     * the file (SQLite). The framework's own list of such refusals, kept in
     * step with the ones it runs a saving again for.
     */
    private static function busy(\PDOException $e): bool
    {
        if ($e->getCode() === 40001 || $e->getCode() === '40001') {
            return true;
        }

        return Str::contains($e->getMessage(), [
            'Deadlock found when trying to get lock',
            'deadlock detected',
            'has been chosen as the deadlock victim',
            'Lock wait timeout exceeded',
            'database is locked',
            'database table is locked',
            'The database file is locked',
            'A table in the database is locked',
        ]);
    }

    /**
     * Two people saving for the same name at once wait for each other here.
     * (The unique key on each paid trip is the hard stop behind it.)
     *
     * @param list<string> $lineIds
     */
    private function lock(string $kind, string $key, array $lineIds): void
    {
        LimoPayout::forPayee($kind, $key)->whereNull('cancelled_at')->lockForUpdate()->get(['id']);

        $legIds = [];
        foreach ($lineIds as $id) {
            if (preg_match('/^t(\d+)$/', $id, $m) === 1) {
                $legIds[] = (int) $m[1];
            }
        }
        if ($legIds !== []) {
            LimoLeg::query()->whereKey($legIds)->lockForUpdate()->get(['id']);
        }
    }

    private function day(string $value): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $day = Carbon::createFromFormat('Y-m-d', $value)?->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        // 31 February would otherwise roll over into March without a word.
        return $day !== null && $day->toDateString() === $value ? $day : null;
    }
}
