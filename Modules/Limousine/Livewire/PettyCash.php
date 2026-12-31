<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyTopup;
use Modules\Limousine\Services\PettyCash as PettyCashService;

/**
 * The petty-cash desk: the office cash, one row per driver with what he
 * holds, and the month's expense report.
 *
 * An administrator or the supervisor accountant tops up and gives cash.
 * Everything else for a driver is on his own page ({@see PettyDriverAccount}).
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

        $notes = trim($this->topNotes) !== '' ? trim($this->topNotes) : null;

        // One bank transfer is one top-up: a reference already on another
        // top-up is refused, and the message says which one holds it.
        $problem = $petty->topUpProblem($notes);
        $topup = $problem === null ? $petty->topUp(
            (float) $this->topAmount,
            $this->topDate,
            $notes,
            (string) (Auth::user()->name ?? ''),
        ) : null;

        if ($topup === null) {
            $this->addError('topNotes', $problem ?? __('This top-up could not be added. Check the reference.'));

            return;
        }

        $this->toppingUp = false;
        session()->flash('toast', __('Office cash topped up.'));
    }

    /**
     * The delete dialog for a top-up: which one, and why. Locked: the browser
     * cannot point it at another row.
     */
    #[Locked]
    public ?int $deletingTopUpId = null;

    public string $topDeleteReason = '';

    /** Deleting a top-up: the owner or the accountant, checked on every press. */
    private function guardDeleteTopUp(): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(PettyCashService::mayDeleteCash(Auth::user()), 403);
    }

    public function openDeleteTopUp(int $topupId): void
    {
        $this->guardDeleteTopUp();
        abort_if(LimoPettyTopup::query()->whereKey($topupId)->doesntExist(), 404);

        $this->deletingTopUpId = $topupId;
        $this->topDeleteReason = '';
        $this->resetErrorBag();
    }

    public function closeDeleteTopUp(): void
    {
        $this->deletingTopUpId = null;
    }

    /**
     * Delete a top-up entered by mistake (the owner or the accountant, with a
     * reason). The office cash goes down by its amount. What was deleted, by
     * whom and why stays in the activity log.
     */
    public function deleteTopUp(PettyCashService $petty): void
    {
        $this->guardDeleteTopUp();

        $this->validate(['topDeleteReason' => ['required', 'string', 'min:3', 'max:200']], [], ['topDeleteReason' => __('Reason')]);

        $topup = $this->deletingTopUpId !== null ? LimoPettyTopup::query()->find($this->deletingTopUpId) : null;
        $refused = $topup === null ? (string) __('This top-up was already deleted.') : $petty->deleteTopUp((int) $topup->id);
        if ($topup === null || $refused !== null) {
            $this->addError('topDeleteReason', (string) $refused);

            return;
        }

        $what = sprintf('%s · %s · %s · %s', $topup->date?->toDateString() ?? '', number_format((float) $topup->amount, 3, '.', ''),
            trim((string) $topup->notes) !== '' ? trim((string) $topup->notes) : '—', (string) ($topup->added_by ?? '—'));
        app(\App\Erp\Activity\ActivityLogger::class)->log('petty_topup_deleted', $what, trim($this->topDeleteReason));

        session()->flash('toast', __('The top-up was deleted. Office cash went down by :amount.', [
            'amount' => \App\Erp\Views\ValueFormat::money((float) $topup->amount),
        ]));

        // A fresh page: the message above only shows on one.
        $this->redirect(url('/app/limousine/petty_cash') . '?' . http_build_query(['tab' => 'float', 'floatMonth' => $this->floatMonth]), navigate: true);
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

        $problem = $petty->issueProblem($driver, (float) $this->issueAmount);
        $advance = $problem === null ? $petty->issue(
            $driver,
            (float) $this->issueAmount,
            $this->issueDate,
            $this->issueNotes !== '' ? $this->issueNotes : null,
            (string) (Auth::user()->name ?? ''),
        ) : null;

        // Two refusals: the office cash does not hold it, or it would put
        // the driver over his limit. The message says which.
        if ($advance === null) {
            $this->addError('issueAmount', $problem ?? __('This cash could not be given. Check the amount.'));

            return;
        }

        $this->issuing = false;
        session()->flash('toast', __(':amount given to :driver.', ['amount' => \App\Erp\Views\ValueFormat::money((float) $advance->amount), 'driver' => $driver->name]));
    }

    /**
     * One month, every driver side by side, by the date of each movement:
     * carried in, cash given, bills, cash returned, not collected, and what
     * he held at the end of the month. Plus the month's bills by category.
     *
     * @return array<string, mixed>
     */
    private function report(PettyCashService $petty): array
    {
        $from = preg_match('/^\d{4}-\d{2}$/', $this->month) === 1
            ? Carbon::parse($this->month . '-01')->startOfMonth()
            : now()->startOfMonth();

        return $petty->monthByDriver($from, (clone $from)->endOfMonth()) + ['month' => $from->format('Y-m')];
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

    public function render(PettyCashService $petty): View
    {
        // "Every cash given": the whole history, newest first.
        $query = LimoPettyAdvance::query()->with('driver:id,name')->withSum('lines', 'amount')->orderByDesc('id');

        // The desk opens on the drivers: one row each, with the one figure
        // ("what does Sohail hold"). Few enough to load whole.
        $groups = null;
        if ($this->tab === 'open') {
            $balances = $petty->driverBalances();
            $names = LimoDriver::query()->whereIn('id', array_keys($balances))->pluck('name', 'id');
            $groups = collect($balances)->map(static function (float $holds, int $driverId) use ($petty, $names): array {
                $waiting = $petty->unlinkedExpensesForDriver($driverId);

                return [
                    'key' => $driverId,
                    'name' => (string) ($names[$driverId] ?? '—'),
                    'holds' => $holds,
                    'limit' => $petty->limitFor($driverId),
                    // His bills in Expenses nobody decided yet.
                    'waiting' => $waiting->count(),
                    'waitingTotal' => round((float) $waiting->sum('amount'), 3),
                    'closed' => $petty->lastClosing($driverId)?->closed_at?->isoFormat('DD-MMM-YYYY'),
                ];
            })
                // Whoever needs attention first: bills to decide, then the most cash held.
                ->sortBy(static fn (array $g): array => [$g['waiting'] > 0 ? 0 : 1, -$g['holds'], mb_strtolower($g['name'])])
                ->values();
        }

        $deletingTopUp = $this->deletingTopUpId !== null ? LimoPettyTopup::query()->find($this->deletingTopUpId) : null;

        return view('limousine::petty-cash', [
            'advances' => $this->tab === 'cleared' ? $query->paginate(20) : null,
            'groups' => $groups,
            'balance' => $petty->floatBalance(),
            'outstanding' => $petty->outstanding(),
            'owed' => $petty->owedToDrivers(),
            'openCount' => $groups?->count() ?? 0,
            'drivers' => LimoDriver::query()->where('active', true)->orderBy('name')->get(['id', 'name']),
            'canManage' => PettyCashService::mayManage(Auth::user()),
            'report' => $this->tab === 'report' ? $this->report($petty) : null,
            'statement' => $this->tab === 'float' ? $this->floatStatement($petty) : null,
            // Drivers who were ever given petty cash, or have an opening balance.
            'statementDrivers' => $this->tab === 'driver'
                ? LimoDriver::query()->where(static fn ($q) => $q
                    ->whereIn('id', LimoPettyAdvance::query()->select('driver_id'))
                    ->orWhereIn('id', \Modules\Limousine\Models\LimoPettyMove::query()->whereNull('voided_at')->select('driver_id')))
                    ->orderBy('name')->get(['id', 'name'])
                : collect(),
            // The owner and the accountant see Delete beside each cash given on
            // the statement, and beside each top-up on the office cash history.
            'canDeleteCash' => PettyCashService::mayDeleteCash(\Illuminate\Support\Facades\Auth::user()),
            'deletingTopUp' => $deletingTopUp,
            // Said in the dialog: another top-up carries the same reference, so this one is the repeat.
            'deletingTopUpTwin' => $deletingTopUp !== null ? $petty->topUpWithReference($deletingTopUp->notes, (int) $deletingTopUp->id) : null,
            'driverStatement' => $this->tab === 'driver' && $this->statementDriver > 0
                ? $petty->driverStatement($this->statementDriver, ...\Modules\Limousine\Support\DriverStatementRows::window($this->statementMonth))
                : null,
        ]);
    }
}
