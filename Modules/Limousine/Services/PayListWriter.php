<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Views\ValueFormat;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Modules\Limousine\Models\LimoBankAmount;
use Modules\Limousine\Models\LimoPayApproval;
use Modules\Limousine\Models\LimoPayApprovalName;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPayWait;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\PayList;

/**
 * Writes what Monday's pay list decides: the bank amount a person typed, the
 * owner's yes, and "wait until a day" for one name.
 *
 * The yes and the wait are the owner's alone, which is checked here as well
 * as on the page. Every amount is worked out here again, from the list as it
 * stands at the moment of saving, never taken from the browser. Nothing is
 * deleted: a yes taken back and a wait ended are marked on their rows.
 */
final class PayListWriter
{
    /** A bank amount past this is a slip of the finger, not a balance. */
    public const MAX_BANK = 99999999.999;

    public function __construct(
        private readonly PayList $list,
        private readonly MoneyOwed $money,
        private readonly MoneyPayer $payer,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * What a person typed as an amount, read strictly: plain digits with up
     * to three decimals, or the same with a comma at every thousand. Arabic
     * digits are read as well. Anything else is null, never a guess: "1,5"
     * could be one and a half or fifteen.
     */
    public static function amount(string $typed): ?float
    {
        $text = strtr(trim($typed), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => ',',
        ]);
        $text = (string) preg_replace('/\s+/u', '', $text);

        if (preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,3})?$/', $text) === 1) {
            $text = str_replace(',', '', $text);
        }
        if (preg_match('/^\d{1,11}(\.\d{1,3})?$/', $text) !== 1) {
            return null;
        }

        return (float) $text;
    }

    /**
     * Keep what is in the bank today. The owner or the accountant; a new row
     * each time, so every amount typed stays with who typed it and when.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function typeBank(User $by, string $typed): LimoBankAmount
    {
        if (! $by->canConfirmPayments()) {
            throw new AuthorizationException('Only the owner and the accountant type the bank amount.');
        }

        $amount = self::amount($typed);
        if ($amount === null) {
            throw ValidationException::withMessages(['bankAmount' => __('Type the amount in numbers only, like 6930 or 6930.500.')]);
        }
        if ($amount > self::MAX_BANK) {
            throw ValidationException::withMessages(['bankAmount' => __('That amount is too large. Check it and type it again.')]);
        }

        $row = LimoBankAmount::query()->create(['amount' => $amount, 'typed_by_user_id' => $by->id]);

        // The figure itself stays out of the activity list: every admin reads
        // that list, and the bank balance is for the owner and the accountant.
        $this->activity->logFor($row, 'created', __('Typed the bank amount for the pay list'), $by);

        return $row;
    }

    /**
     * The owner's yes to every name waiting for it.
     *
     * The yes is kept line by line: each trip the owner saw, up to the amount
     * it showed. What comes later waits for the next yes.
     *
     * @param string $seen the mark of the list the owner's page showed ({@see PayList::mark()}): a yes to any other list is refused
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function sayYes(User $by, string $seen): LimoPayApproval
    {
        if (! $by->isSuperAdmin()) {
            throw new AuthorizationException('Only the owner says yes to the pay list.');
        }

        $approval = $this->payer->atOnce('yes', function () use ($by, $seen): LimoPayApproval {
            // One yes at a time: a second one waits here, then finds the
            // names already answered.
            LimoPayApproval::query()->orderByDesc('id')->limit(1)->lockForUpdate()->get(['id']);

            $now = Carbon::now();
            $waiting = $this->money->waiting($now);
            $picture = $this->list->picture($now, $waiting);

            $rows = $picture['to_pay'];
            if ($rows === []) {
                throw ValidationException::withMessages(['yes' => __('Nobody is waiting for your yes right now.')]);
            }
            if (! hash_equals($picture['to_pay_mark'], $seen)) {
                throw ValidationException::withMessages(['yes' => __('The list changed while this page was open. Read it again, then press yes.')]);
            }

            $names = [];
            foreach ($waiting as $payee) {
                $names[$payee['id']] = $payee;
            }

            $bank = $picture['bank'];
            $approval = LimoPayApproval::query()->create([
                'pay_day' => $picture['pay_day']->toDateString(),
                'total' => MoneyOwed::bd($picture['to_pay_fils']),
                'names' => count($rows),
                'bank_amount' => $bank !== null && $bank['today'] ? $bank['amount'] : null,
                'approved_by_user_id' => $by->id,
            ]);

            foreach ($rows as $row) {
                // The name as it stands in whole: a row here holds only the
                // part still waiting for a yes.
                $payee = $names[$row['id']];
                $asked = array_flip(array_column($row['lines'], 'id'));

                // What the owner saw on each line the yes is for: everything
                // left on it now (the part an earlier yes covered included),
                // and what the whole trip is worth.
                $lines = [];
                foreach ($payee['lines'] as $line) {
                    if (isset($asked[$line['id']])) {
                        $lines[$line['id']] = ['left' => MoneyOwed::fils($line['amount']), 'full' => MoneyOwed::fils($line['full'])];
                    }
                }

                LimoPayApprovalName::query()->create([
                    'approval_id' => $approval->id,
                    'payee_kind' => $row['kind'],
                    'driver_id' => $row['kind'] === LimoPayout::PAYEE_DRIVER ? (int) $row['key'] : null,
                    'agent_id' => $row['kind'] === LimoPayout::PAYEE_AGENT ? (int) $row['key'] : null,
                    'company_key' => $row['kind'] === LimoPayout::PAYEE_COMPANY ? $row['key'] : null,
                    'payee_name' => mb_substr($row['name'], 0, 190),
                    'amount' => $row['amount'],
                    'trips' => $row['trips'],
                    'owed' => $payee['amount'],
                    'paid_before' => $payee['paid'],
                    'lines' => $lines,
                ]);
            }

            return $approval;
        });

        $this->activity->logFor($approval, 'created', __('Said yes to pay :count names, :amount', [
            'count' => $approval->names,
            'amount' => ValueFormat::money($approval->total),
        ]), $by);

        return $approval;
    }

    /**
     * "Wait until (day)" for one name, with the reason. The owner's alone.
     *
     * The name leaves the yes it had: when its day comes it is asked again.
     * A wait already in force for the name is ended and this one replaces it.
     *
     * @param string $until the day the name is back on the list, as Y-m-d
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function wait(User $by, string $kind, string $key, string $until, string $reason): LimoPayWait
    {
        if (! $by->isSuperAdmin()) {
            throw new AuthorizationException('Only the owner asks a name to wait.');
        }

        $day = self::day($until);
        $today = Carbon::today();
        $reason = trim($reason);

        // Both fields are checked before anything is refused, so the form
        // names everything that is missing in one go.
        $missing = [];
        if ($day === null) {
            $missing['waitUntil'] = __('Choose the day to wait until.');
        } elseif (! $day->gt($today)) {
            $missing['waitUntil'] = __('Choose a day after today.');
        } elseif ($day->gt($today->copy()->addDays(PayList::MAX_WAIT_DAYS))) {
            $missing['waitUntil'] = __('Choose a day within the next :count days. When it comes, you can ask to wait again.', ['count' => PayList::MAX_WAIT_DAYS]);
        }
        if ($reason === '') {
            $missing['waitReason'] = __('Say why this name waits.');
        }
        if ($day === null || $missing !== []) {
            throw ValidationException::withMessages($missing);
        }

        $wait = $this->payer->atOnce('waitUntil', function () use ($by, $kind, $key, $day, $reason): LimoPayWait {
            $payee = $this->money->find($kind, $key);
            if ($payee === null) {
                throw ValidationException::withMessages(['waitUntil' => __('Nothing is waiting for this name any more.')]);
            }

            $now = Carbon::now();

            // The exact key is matched in each loop: a database may read two
            // company keys that differ only by an accent as one.
            foreach (LimoPayWait::forPayee($kind, $key)->whereNull('ended_at')->lockForUpdate()->get() as $old) {
                if ($old->payeeKey() === $key && $old->isActive($now)) {
                    $old->forceFill(['ended_at' => $now, 'ended_by_user_id' => $by->id])->save();
                }
            }
            foreach (LimoPayApprovalName::forPayee($kind, $key)->whereNull('withdrawn_at')->lockForUpdate()->get() as $yes) {
                if ($yes->payeeKey() === $key) {
                    $yes->forceFill(['withdrawn_at' => $now, 'withdrawn_by_user_id' => $by->id])->save();
                }
            }

            return LimoPayWait::query()->create([
                'payee_kind' => $kind,
                'driver_id' => $kind === LimoPayout::PAYEE_DRIVER ? (int) $key : null,
                'agent_id' => $kind === LimoPayout::PAYEE_AGENT ? (int) $key : null,
                'company_key' => $kind === LimoPayout::PAYEE_COMPANY ? $key : null,
                'payee_name' => mb_substr($payee['name'], 0, 190),
                'until' => $day->toDateString(),
                'reason' => mb_substr($reason, 0, 500),
                'amount' => $payee['amount'],
                'held_by_user_id' => $by->id,
            ]);
        });

        $this->activity->logFor($wait, 'created', __(':name waits until :day: :reason', [
            'name' => $wait->payee_name,
            'day' => $wait->until->format('j-M-Y'),
            'reason' => $wait->reason,
        ]), $by);

        return $wait;
    }

    /**
     * End a wait before its day: the name is back on the list, waiting for a
     * yes. The owner's alone. A wait already over is left as it is.
     *
     * @throws AuthorizationException
     */
    public function stopWaiting(User $by, int $waitId): ?LimoPayWait
    {
        if (! $by->isSuperAdmin()) {
            throw new AuthorizationException('Only the owner ends a wait.');
        }

        $wait = LimoPayWait::query()->find($waitId);
        if (! $wait instanceof LimoPayWait || ! $wait->isActive()) {
            return null;
        }

        $wait->forceFill(['ended_at' => Carbon::now(), 'ended_by_user_id' => $by->id])->save();

        $this->activity->logFor($wait, 'updated', __(':name no longer waits: back on the pay list', ['name' => $wait->payee_name]), $by);

        return $wait;
    }

    /** A day typed as Y-m-d, or null when it is not a real day. */
    public static function day(string $value): ?Carbon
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
