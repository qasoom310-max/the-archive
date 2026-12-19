<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use App\Models\ExpensePayment;
use App\Models\Payslip;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBankAmount;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriverPayment;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPettyTopup;

/**
 * What is in the bank today, as far as the system can tell: the amount a
 * person typed, less everything written down as paid after it was typed.
 *
 * The system does not see the bank. A typed amount is believed only on the
 * day it was typed, and between two readings it can only go down: a payment
 * saved after the typing has left the bank, so it is taken off. Money that
 * arrived is not added; it shows when the amount is typed again.
 *
 * Without this, saving a payment made the business look richer: the name
 * left the list of people waiting while the typed amount stayed as it was.
 *
 * Counted as paid since the typing (saved at that moment or after it, and
 * dated today; a payment saved in the very second of the typing counts, the
 * careful side):
 *
 *  - payments on Money to pay and on Driver payments, except cash, which
 *    does not come out of the bank;
 *  - commission marked paid on the Commissions page (it keeps no "how");
 *  - monthly bills marked paid, and salary slips;
 *  - money put into the petty cash box.
 *
 * A payment dated before today was in the bank's own figure when it was
 * read, so it is left alone. Money is added up in thousandths of a dinar.
 *
 * @phpstan-type Bank array{amount: float, at: Carbon|null, by: string, today: bool, paid_since: float, now: float}
 */
final class BankToday
{
    /** How a payment leaves the bank. Cash does not. */
    private const FROM_THE_BANK = ['transfer', 'benefit'];

    /**
     * @return Bank|null null: nobody has ever typed it
     */
    public static function read(?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();

        $bank = LimoBankAmount::newest();
        if (! $bank instanceof LimoBankAmount) {
            return null;
        }

        $today = $bank->isFromToday($now);
        // An older amount is not "in the bank today": nothing is worked out from it.
        $paid = $today && $bank->created_at !== null ? self::paidSince($bank->created_at, $now) : 0;

        return [
            'amount' => (float) $bank->amount,
            'at' => $bank->created_at,
            'by' => (string) ($bank->typedBy->name ?? ''),
            'today' => $today,
            'paid_since' => MoneyOwed::bd($paid),
            'now' => MoneyOwed::bd(MoneyOwed::fils($bank->amount) - $paid),
        ];
    }

    /**
     * Everything written down as paid from `$since` on and dated today, in
     * thousandths of a dinar.
     */
    public static function paidSince(Carbon $since, ?Carbon $now = null): int
    {
        $today = ($now ?? Carbon::now())->toDateString();
        $payouts = LimoPayout::tableReady();
        $fils = 0;

        // Money to pay. A "Start clean" answer is not a payment made now.
        if ($payouts) {
            $fils += MoneyOwed::fils(LimoPayout::query()
                ->where('kind', LimoPayout::KIND_PAYMENT)
                ->whereNull('cancelled_at')
                ->whereIn('method', self::FROM_THE_BANK)
                ->where('created_at', '>=', $since)
                ->whereDate('paid_on', '>=', $today)
                ->sum('amount'));
        }

        // Driver payments saved on their own page. One written by Money to
        // pay is the same money as its row above.
        if (Schema::hasTable('limo_driver_payments')) {
            $fils += MoneyOwed::fils(LimoDriverPayment::query()
                ->whereNull('cancelled_at')
                ->whereIn('method', self::FROM_THE_BANK)
                ->where('created_at', '>=', $since)
                ->whereDate('paid_on', '>=', $today)
                ->when($payouts, static fn (Builder $q) => $q->whereNotIn('id', LimoPayout::query()->whereNotNull('driver_payment_id')->select('driver_payment_id')))
                ->sum('amount'));
        }

        $fils += self::commissionMarkedPaid($since, $payouts);

        if (Schema::hasTable('expense_payments')) {
            $fils += MoneyOwed::fils(ExpensePayment::query()
                ->where('created_at', '>=', $since)
                ->whereDate('paid_on', '>=', $today)
                ->sum('amount'));
        }

        if (Schema::hasTable('payslips')) {
            $fils += MoneyOwed::fils(Payslip::query()
                ->where('created_at', '>=', $since)
                ->where(static fn (Builder $q) => $q->whereNull('paid_on')->orWhereDate('paid_on', '>=', $today))
                ->sum('net'));
        }

        if (Schema::hasTable('limo_petty_topups')) {
            $fils += MoneyOwed::fils(LimoPettyTopup::query()
                ->where('created_at', '>=', $since)
                ->whereDate('date', '>=', $today)
                ->sum('amount'));
        }

        return $fils;
    }

    /**
     * Commission stamped as paid on the Commissions page since `$since`. A
     * stamp Money to pay wrote itself belongs to a payment counted with the
     * others (or paid in cash), so it is not counted a second time here.
     */
    private static function commissionMarkedPaid(Carbon $since, bool $payouts): int
    {
        $marked = LimoLeg::query()
            ->where('legable_type', LimoBooking::class)
            ->whereNotNull('agent_id')
            ->where('agent_commission', '>', 0)
            ->where('agent_paid_at', '>=', $since)
            ->get(['id', 'agent_id', 'agent_commission', 'agent_paid_at']);
        if ($marked->isEmpty()) {
            return 0;
        }

        $ours = [];
        if ($payouts) {
            $stamps = LimoPayout::query()
                ->where('payee_kind', LimoPayout::PAYEE_AGENT)
                ->where('paid_mark_at', '>=', $since)
                ->get(['id', 'agent_id', 'paid_mark_at']);
            foreach ($stamps as $payout) {
                $ours[$payout->agent_id . '|' . $payout->paid_mark_at?->getTimestamp()] = true;
            }
        }

        $fils = 0;
        foreach ($marked as $leg) {
            if (! isset($ours[$leg->agent_id . '|' . $leg->agent_paid_at?->getTimestamp()])) {
                $fils += MoneyOwed::fils($leg->agent_commission);
            }
        }

        return $fils;
    }
}
