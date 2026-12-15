<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Services\PettyCash as PettyCashService;

/**
 * The petty-cash desk: the float, the advances out with drivers, and the
 * month's expense report.
 *
 * An administrator or the supervisor accountant issues and tops up; the
 * accountant (or a super admin) confirms and settles. The owner chose to let
 * the accountant do both (2026-10-03), so one person can now issue and settle.
 */
#[Layout('components.layouts.app')]
#[Title('Petty Cash')]
final class PettyCash extends Component
{
    use GuardsModelAccess;
    use WithPagination;

    protected function accessModelKey(): string
    {
        return 'limousine.petty_cash';
    }

    /** One driver's cash statement: the driver, and the month (Y-m) or "all". */
    #[Url(as: 'driver', except: 0)]
    public int $statementDriver = 0;

    #[Url(as: 'smonth', except: '')]
    public string $statementMonth = '';

    public function shiftStatementMonth(int $by): void
    {
        $base = preg_match('/^\d{4}-\d{2}$/', $this->statementMonth) === 1
            ? Carbon::parse($this->statementMonth . '-01')
            : now()->startOfMonth()->subMonths($by);
        $this->statementMonth = $base->addMonths($by)->format('Y-m');
    }

    /** open · cleared · float · report · driver */
    #[Url(except: '')]
    public string $tab = 'open';

    /** The report's month, as Y-m. */
    #[Url(except: '')]
    public string $month = '';

    /** The float statement's month, as Y-m, or "all" for all time. */
    #[Url(except: '')]
    public string $floatMonth = '';

    public function mount(): void
    {
        $this->guardAccess(Permission::Read);

        if ($this->statementMonth === '') {
            $this->statementMonth = now()->format('Y-m');
        }

        if ($this->floatMonth === '') {
            $this->floatMonth = now()->format('Y-m');
        }

        if ($this->month === '') {
            $this->month = now()->format('Y-m');
        }
    }

    /** Issuing and topping up: an administrator or the supervisor accountant. */
    private function guardManage(): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(PettyCashService::mayManage(Auth::user()), 403);
    }

    public function updatedTab(): void
    {
        $this->resetPage();
    }

    /** Top-up dialog. */
    public bool $toppingUp = false;

    public string $topAmount = '0';

    public string $topDate = '';

    public string $topNotes = '';

    public function openTopUp(): void
    {
        $this->guardManage();
        $this->topAmount = '0';
        $this->topDate = now()->format('Y-m-d');
        $this->topNotes = '';
        $this->resetErrorBag();
        $this->toppingUp = true;
    }

    public function closeTopUp(): void
    {
        $this->toppingUp = false;
    }

    public function saveTopUp(PettyCashService $petty): void
    {
        $this->guardManage();

        $this->validate([
            'topAmount' => ['required', 'numeric', 'min:0.001'],
            'topDate' => ['required', 'date'],
            'topNotes' => ['nullable', 'string', 'max:255'],
        ]);

        $petty->topUp(
            (float) $this->topAmount,
            $this->topDate,
            $this->topNotes !== '' ? $this->topNotes : null,
            (string) (Auth::user()->name ?? ''),
        );

        $this->toppingUp = false;
        session()->flash('toast', __('Float topped up.'));
    }

    /** Issue dialog. */
    public bool $issuing = false;

    public ?int $issueDriverId = null;

    public string $issueAmount = '0';

    public string $issueDate = '';

    public string $issueNotes = '';

    public function openIssue(): void
    {
        $this->guardManage();
        $this->issueDriverId = null;
        $this->issueAmount = '0';
        $this->issueDate = now()->format('Y-m-d');
        $this->issueNotes = '';
        $this->resetErrorBag();
        $this->issuing = true;
    }

    public function closeIssue(): void
    {
        $this->issuing = false;
    }

    public function saveIssue(PettyCashService $petty): void
    {
        $this->guardManage();

        $this->validate([
            'issueDriverId' => ['required', 'integer'],
            'issueAmount' => ['required', 'numeric', 'min:0.001'],
            'issueDate' => ['required', 'date'],
            'issueNotes' => ['nullable', 'string', 'max:255'],
        ]);

        $driver = LimoDriver::query()->find($this->issueDriverId);
        if ($driver === null) {
            $this->addError('issueDriverId', __('Pick a driver.'));

            return;
        }

        $advance = $petty->issue(
            $driver,
            (float) $this->issueAmount,
            $this->issueDate,
            $this->issueNotes !== '' ? $this->issueNotes : null,
            (string) (Auth::user()->name ?? ''),
        );

        // The one refusal that matters: cash that is not in the float cannot
        // be handed out of it.
        if ($advance === null) {
            $this->addError('issueAmount', __('The float does not hold that much. Top it up first.'));

            return;
        }

        $this->issuing = false;
        session()->flash('toast', __('Sent to :driver — waiting for the accountant to confirm.', ['driver' => $driver->name]));
    }

    /**
     * The month's story: what was spent by category and by driver, and what
     * the settlements decided about salaries.
     *
     * @return array<string, mixed>
     */
    private function report(): array
    {
        $from = Carbon::parse($this->month . '-01')->startOfMonth();
        $to = (clone $from)->endOfMonth();

        $cleared = LimoPettyAdvance::query()
            ->with(['driver:id,name', 'lines'])
            ->where('status', LimoPettyAdvance::STATUS_CLEARED)
            ->whereBetween('settled_at', [$from, $to])
            ->orderBy('settled_at')
            ->get();

        $byCategory = [];
        foreach ($cleared as $advance) {
            foreach ($advance->lines as $line) {
                $byCategory[$line->category] = round(($byCategory[$line->category] ?? 0.0) + $line->amount, 3);
            }
        }

        $byDriver = $cleared->groupBy('driver_id')->map(fn ($group) => [
            'name' => (string) ($group->first()?->driver->name ?? '—'),
            'issued' => round((float) $group->sum('amount'), 3),
            'receipts' => round((float) $group->sum('receipts_total'), 3),
            'shortfall' => round((float) $group->sum('shortfall'), 3),
            'excess' => round((float) $group->sum('excess'), 3),
        ])->values();

        return [
            'byCategory' => $byCategory,
            'byDriver' => $byDriver,
            'spent' => round((float) $cleared->sum('receipts_total'), 3),
        ];
    }

    /** Step the float statement a month back or forward (from "all", this month). */
    public function shiftFloatMonth(int $by): void
    {
        $base = $this->floatMonthStart() ?? now()->startOfMonth()->subMonths($by);

        $this->floatMonth = $base->addMonths($by)->format('Y-m');
    }

    private function floatMonthStart(): ?Carbon
    {
        return preg_match('/^\d{4}-\d{2}$/', $this->floatMonth) === 1
            ? Carbon::parse($this->floatMonth . '-01')->startOfMonth()
            : null;
    }

    /**
     * Every movement behind the float balance, for the chosen month or all time.
     *
     * @return array<string, mixed>
     */
    private function floatStatement(PettyCashService $petty): array
    {
        $from = $this->floatMonthStart();

        if ($from === null) {
            return $petty->statement() + ['label' => __('All time'), 'allTime' => true];
        }

        return $petty->statement($from, (clone $from)->endOfMonth())
            + ['label' => $from->translatedFormat('F Y'), 'allTime' => false];
    }

    /**
     * Add ALL of a driver's waiting bills to his open cash in one press,
     * oldest first, filling each amount in turn (the owner, 2026-12-15).
     */
    public function addDriverBills(int $driverId, PettyCashService $petty): void
    {
        $this->guardAccess(Permission::Write);

        session()->flash('toast', __('Bills added to his petty cash: :count', ['count' => $petty->addDriverBills($driverId)]));
    }

    /** The driver whose cash is being settled all at once; the dialog is open when set. */
    #[\Livewire\Attributes\Locked]
    public ?int $settlingDriver = null;

    public function openSettleAll(int $driverId): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(PettyCashService::mayConfirm(Auth::user()), 403);
        $this->settlingDriver = $driverId;
    }

    public function closeSettleAll(): void
    {
        $this->settlingDriver = null;
    }

    /** Settle every confirmed cash the driver holds, as one net figure. */
    public function saveSettleAll(PettyCashService $petty): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(PettyCashService::mayConfirm(Auth::user()), 403);

        $driverId = $this->settlingDriver;
        $this->settlingDriver = null;
        if ($driverId === null) {
            return;
        }

        $name = (string) (LimoDriver::query()->whereKey($driverId)->value('name') ?? '');
        $result = $petty->settleDriver($driverId, (string) (Auth::user()->name ?? ''));
        if ($result === null) {
            return;
        }

        if ($result['shortfall'] > 0.0005) {
            session()->flash('toast', __(':amount short. Not deducted from :driver’s salary.', ['amount' => \App\Erp\Views\ValueFormat::money($result['shortfall']), 'driver' => $name]));
        } elseif ($result['excess'] > 0.0005) {
            session()->flash('toast', __('Pay :driver back :amount from the float.', ['amount' => \App\Erp\Views\ValueFormat::money($result['excess']), 'driver' => $name]));
        } else {
            session()->flash('toast', __('Cleared — receipts match the amount exactly.'));
        }
    }

    public function render(PettyCashService $petty): View
    {
        $query = LimoPettyAdvance::query()->with('driver:id,name')->withSum('lines', 'amount')->orderByDesc('id');

        if ($this->tab === 'open') {
            $query->where('status', '!=', LimoPettyAdvance::STATUS_CLEARED);
        } elseif ($this->tab === 'cleared') {
            $query->where('status', LimoPettyAdvance::STATUS_CLEARED);
        }

        // Open money is read per driver — "what does Sohail still hold" — so
        // the Open tab gathers each driver's advances under one row, with
        // every reference, date and amount inside it. Few enough to load
        // whole; the Cleared history stays a paged list.
        $groups = null;
        if ($this->tab === 'open') {
            $groups = $query->get()
                ->groupBy(static fn (LimoPettyAdvance $a): int => (int) ($a->driver_id ?? 0))
                ->map(static function ($advances) use ($petty): array {
                    $waiting = $petty->unlinkedExpensesForDriver((int) ($advances->first()->driver_id ?? 0));
                    $receipts = static fn (LimoPettyAdvance $a): float => $a->isCleared() ? (float) $a->receipts_total : (float) ($a->lines_sum_amount ?? 0);

                    return [
                        'key' => (int) ($advances->first()->driver_id ?? 0),
                        'name' => (string) ($advances->first()?->driver->name ?? '—'),
                        'advances' => $advances->sortByDesc(static fn (LimoPettyAdvance $a): string => ($a->date?->toDateString() ?? '') . sprintf('%010d', $a->id))->values(),
                        'given' => round((float) $advances->sum('amount'), 3),
                        'receipts' => round((float) $advances->sum($receipts), 3),
                        // His bills in Expenses not on any cash yet: what "Add his bills" takes.
                        'waiting' => $waiting->count(),
                        'waitingTotal' => round((float) $waiting->sum('amount'), 3),
                        // Confirmed cash that "Settle all" would close.
                        'ready' => $advances->where('status', LimoPettyAdvance::STATUS_CONFIRMED)->count(),
                    ];
                })
                ->sortBy(static fn (array $g): string => mb_strtolower($g['name']))
                ->values();
        }

        return view('limousine::petty-cash', [
            'advances' => in_array($this->tab, ['report', 'open', 'float'], true) ? null : $query->paginate(20),
            'groups' => $groups,
            'balance' => $petty->floatBalance(),
            'outstanding' => $petty->outstanding(),
            'toConfirmCount' => LimoPettyAdvance::query()->where('status', LimoPettyAdvance::STATUS_ISSUED)->count(),
            'openCount' => LimoPettyAdvance::query()->where('status', '!=', LimoPettyAdvance::STATUS_CLEARED)->count(),
            'drivers' => LimoDriver::query()->where('active', true)->orderBy('name')->get(['id', 'name']),
            'canManage' => PettyCashService::mayManage(Auth::user()),
            'canEditCash' => $this->mayAccess(Permission::Write),
            'canSettle' => $this->mayAccess(Permission::Write) && PettyCashService::mayConfirm(Auth::user()),
            'settleAll' => $this->settlingDriver !== null ? $petty->driverSettlement($this->settlingDriver) + [
                'name' => (string) (LimoDriver::query()->whereKey($this->settlingDriver)->value('name') ?? '—'),
                'waiting' => $petty->unlinkedExpensesForDriver($this->settlingDriver)->count(),
            ] : null,
            'report' => $this->tab === 'report' ? $this->report() : null,
            'statement' => $this->tab === 'float' ? $this->floatStatement($petty) : null,
            // Drivers who were ever given petty cash.
            'statementDrivers' => $this->tab === 'driver'
                ? LimoDriver::query()->whereIn('id', LimoPettyAdvance::query()->select('driver_id'))->orderBy('name')->get(['id', 'name'])
                : collect(),
            'driverStatement' => $this->tab === 'driver' && $this->statementDriver > 0
                ? $petty->driverStatement($this->statementDriver, ...\Modules\Limousine\Support\DriverStatementRows::window($this->statementMonth))
                : null,
        ]);
    }
}
