<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Security\Permission;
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
use Modules\Limousine\Models\LimoLeg;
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
     * the "Owed now" figure beside the button adds up.
     */
    public function markPaid(int $agentId): void
    {
        $this->guardRole();
        $this->guardPay();

        $agent = LimoAgent::query()->find($agentId);
        if (! $agent instanceof LimoAgent) {
            return;
        }

        $user = Auth::user();
        $name = $user instanceof User ? (string) $user->name : null;

        [$count, $total, $refs] = DB::transaction(function () use ($agent, $name): array {
            $legs = TripCommissions::owedQuery()->where('agent_id', $agent->id)->lockForUpdate()->get(['id', 'reference', 'agent_commission']);
            if ($legs->isEmpty()) {
                return [0, 0.0, []];
            }

            LimoLeg::query()->whereKey($legs->pluck('id')->all())->update([
                'agent_paid_at' => Carbon::now(),
                'agent_paid_by' => $name,
            ]);

            return [$legs->count(), round((float) $legs->sum('agent_commission'), 3), $legs->pluck('reference')->filter()->all()];
        });

        if ($count === 0) {
            $this->message = __('Nothing is owed to :name right now.', ['name' => $agent->name]);

            return;
        }

        app(ActivityLogger::class)->log('updated', __('Commission paid'), $agent->name . ': ' . \App\Erp\Views\ValueFormat::money($total) . ' · ' . implode(', ', $refs));
        $this->message = __(':amount recorded as paid to :name for :count trips.', ['amount' => \App\Erp\Views\ValueFormat::money($total), 'name' => $agent->name, 'count' => $count]);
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

        $leg->forceFill(['agent_paid_at' => null, 'agent_paid_by' => null])->saveQuietly();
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
            return Carbon::createFromFormat('Y-m-d', $this->month . '-01')?->startOfDay() ?? Carbon::now()->startOfMonth();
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
