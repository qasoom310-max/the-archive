<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Exceptions\RecordInUseException;
use App\Erp\Security\Permission;
use App\Erp\Views\ValueFormat;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPayoutTrip;
use Modules\Limousine\Support\PayList;
use Modules\Limousine\Support\TripCommissions;

/**
 * Commissions: each person who brought us jobs, every trip of theirs in the
 * period, and what they are owed now. Seen by the same people as Outside
 * drivers (Administrators, Supervisors, Accountants) with Read on bookings;
 * recording a commission as paid is the owner's and the Accountant's.
 */
#[Layout('components.layouts.app')]
#[Title('Commissions')]
final class Commissions extends Component
{
    use GuardsModelAccess;

    /** Y-m; the month shown when no From/To is typed. */
    #[Url]
    public string $month = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url(except: '')]
    public string $search = '';

    public string $message = '';

    protected function accessModelKey(): string
    {
        return 'limousine.booking';
    }

    public function mount(): void
    {
        $this->guardRole();

        if (! preg_match('/^\d{4}-\d{2}$/', $this->month)) {
            $this->month = Carbon::now()->format('Y-m');
        }
    }

    public function shiftMonth(int $by): void
    {
        $this->guardRole();

        $this->month = $this->monthStart()->addMonthsNoOverflow($by)->format('Y-m');
        $this->from = '';
        $this->to = '';
    }

    /**
     * Record everything this person is owed right now as paid: the same trips
     * the "Owed now" figure beside the button adds up. Accounts only. Paying
     * writes ONE Commission expense for those trips (the owner, 2026-12-03), so
     * the cost reaches Expenses and the reports' net by itself. When the
     * expense was already typed by hand, $enteredByHand records the trips as
     * paid without a second expense.
     */
    public function markPaid(int $agentId, bool $enteredByHand = false): void
    {
        $this->guardRole();
        $this->guardPay();

        $agent = LimoAgent::query()->find($agentId);
        if (! $agent instanceof LimoAgent) {
            return;
        }

        // Asked to wait on Monday's pay list: not paid from this page either.
        $refusal = PayList::refusal(LimoPayout::PAYEE_AGENT, (string) $agent->id);
        if ($refusal !== null) {
            $this->message = $refusal;

            return;
        }

        $user = Auth::user();
        $name = $user instanceof User ? (string) $user->name : null;

        [$count, $total, $refs, $expense] = DB::transaction(function () use ($agent, $name, $enteredByHand): array {
            $legs = TripCommissions::owedQuery()->where('agent_id', $agent->id)->lockForUpdate()->get(['id', 'reference', 'agent_commission', 'legable_type', 'legable_id']);
            if ($legs->isEmpty()) {
                return [0, 0.0, [], null];
            }

            $sum = round((float) $legs->sum('agent_commission'), 3);
            $expense = null;
            if (! $enteredByHand && $sum > 0.0) {
                $bookings = $legs->where('legable_type', (new LimoBooking)->getMorphClass())->pluck('legable_id')->unique()->values();
                $expense = LimoExpense::query()->create([
                    'date' => Carbon::today()->toDateString(),
                    'category' => LimoExpense::CATEGORY_COMMISSION,
                    'amount' => $sum,
                    'net_amount' => $sum,
                    'vat_rate' => 0,
                    'vat_amount' => 0,
                    'payee' => mb_substr((string) $agent->name, 0, 190),
                    'booking_id' => $bookings->count() === 1 ? (int) $bookings->first() : null,
                    'notes' => mb_substr('Commission for trips '.implode(', ', $legs->pluck('reference')->filter()->all()), 0, 1000),
                ]);
            }

            LimoLeg::query()->whereKey($legs->pluck('id')->all())->update([
                'agent_paid_at' => Carbon::now(),
                'agent_paid_by' => $name,
                'agent_expense_id' => $expense?->id,
            ]);

            return [$legs->count(), $sum, $legs->pluck('reference')->filter()->all(), $expense];
        });

        if ($count === 0) {
            $this->message = __('Nothing is owed to :name right now.', ['name' => $agent->name]);

            return;
        }

        app(ActivityLogger::class)->log('updated', __('Commission paid'), $agent->name.': '.ValueFormat::money($total).' · '.implode(', ', $refs));
        $this->message = __(':amount recorded as paid to :name for :count trips.', ['amount' => ValueFormat::money($total), 'name' => $agent->name, 'count' => $count])
            .' '.($expense instanceof LimoExpense
                ? __('Expense :ref added under Commission.', ['ref' => (string) $expense->reference])
                : __('No expense added: it was already entered by hand.'));
    }

    /** A trip recorded as paid by mistake goes back to owed. */
    public function undoPaid(int $legId): void
    {
        $this->guardRole();
        $this->guardPay();

        $leg = LimoLeg::query()->whereKey($legId)->whereNotNull('agent_paid_at')->first();
        if (! $leg instanceof LimoLeg) {
            return;
        }

        // Paid on Money to pay, with its proof: that payment is cancelled
        // there (with a reason), which brings the trip back as owed. Undoing
        // it here would leave a payment on file for a trip shown as unpaid.
        $payout = $this->moneyToPayPayment($leg);
        if ($payout instanceof LimoPayout) {
            $this->message = __('Trip :ref was paid on Money to pay (:payment). Cancel that payment there to bring the trip back.', ['ref' => (string) $leg->reference, 'payment' => (string) $payout->reference]);

            return;
        }

        try {
            DB::transaction(function () use ($leg): void {
                // The trip's share comes off the Commission expense it was paid through.
                $expense = $leg->agent_expense_id !== null ? LimoExpense::query()->lockForUpdate()->find($leg->agent_expense_id) : null;
                if ($expense instanceof LimoExpense) {
                    $left = round((float) $expense->amount - (float) $leg->agent_commission, 3);
                    if ($left <= 0.0005) {
                        $expense->delete();
                    } else {
                        $expense->amount = $left;
                        $expense->net_amount = $left;
                        $expense->save();
                    }
                }

                $leg->forceFill(['agent_paid_at' => null, 'agent_paid_by' => null, 'agent_expense_id' => null])->saveQuietly();
            });
        } catch (RecordInUseException $e) {
            // The commission's expense sits inside a closed petty cash: say why, change nothing.
            $this->message = $e->getMessage();

            return;
        }
        app(ActivityLogger::class)->log('updated', __('Commission paid'), __('Undone for trip :ref', ['ref' => (string) $leg->reference]));
        $this->message = __('Trip :ref is owed again.', ['ref' => (string) $leg->reference]);
    }

    public function render(): View
    {
        [$from, $to] = $this->window();

        return view('limousine::commissions', [
            'report' => (new TripCommissions($from, $to, $this->search))->report(),
            'periodFrom' => $from,
            'periodTo' => $to,
            'isMonth' => $this->from === '' && $this->to === '',
            'mayPay' => self::mayPay(Auth::user()),
        ]);
    }

    public static function mayPay(mixed $user): bool
    {
        return $user instanceof User && $user->canConfirmPayments();
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function window(): array
    {
        $from = $this->date($this->from);
        $to = $this->date($this->to);

        if ($from === null && $to === null) {
            $start = $this->monthStart();

            return [$start, $start->copy()->endOfMonth()];
        }

        $from ??= ($to ?? Carbon::now())->copy()->startOfMonth();
        $to ??= Carbon::now();

        return $from->lte($to) ? [$from, $to] : [$to, $from];
    }

    private function monthStart(): Carbon
    {
        try {
            return Carbon::createFromFormat('Y-m-d', $this->month.'-01')?->startOfDay() ?? Carbon::now()->startOfMonth();
        } catch (\Throwable) {
            return Carbon::now()->startOfMonth();
        }
    }

    private function date(string $value): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)?->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The standing Money to pay payment that paid this trip's commission, if
     * any. Found by the trip alone: the person named on it may have been
     * changed since the payment.
     */
    private function moneyToPayPayment(LimoLeg $leg): ?LimoPayout
    {
        if (! LimoPayout::tableReady()) {
            return null;
        }

        $link = LimoPayoutTrip::query()
            ->where('active_key', LimoPayoutTrip::activeKey(LimoPayout::PAYEE_AGENT, (string) ($leg->agent_id ?? ''), (int) $leg->id))
            ->first();
        $payout = $link?->payout;

        return $payout instanceof LimoPayout && ! $payout->isCancelled() ? $payout : null;
    }

    private function guardRole(): void
    {
        // Re-checked on every action, not only on opening the page.
        $this->guardAccess(Permission::Read);
        abort_unless(OutsideDrivers::roleMayView(Auth::user() instanceof User ? Auth::user() : null), 403);
    }

    private function guardPay(): void
    {
        abort_unless(self::mayPay(Auth::user()), 403);
    }
}
