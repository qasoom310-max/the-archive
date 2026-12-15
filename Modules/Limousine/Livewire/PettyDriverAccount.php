<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Services\PettyCash as PettyCashService;

/**
 * One driver's petty cash on one page (the owner, 2026-12-15): the one figure
 * first (he owes us / we owe him), then the next step as a single button, his
 * open cash, and every hand-over and bill with the balance after each.
 */
#[Layout('components.layouts.app')]
#[Title('Driver petty cash')]
final class PettyDriverAccount extends Component
{
    use Concerns\SettlesDriverCash;
    use GuardsModelAccess;

    #[Locked]
    public int $driverId = 0;

    protected function accessModelKey(): string
    {
        return 'limousine.petty_cash';
    }

    public function mount(int $driver): void
    {
        $this->guardAccess(Permission::Read);
        abort_unless(LimoDriver::query()->whereKey($driver)->exists(), 404);
        $this->driverId = $driver;
    }

    public function render(PettyCashService $petty): View
    {
        $driver = LimoDriver::query()->findOrFail($this->driverId);
        $open = LimoPettyAdvance::query()->where('driver_id', $driver->id)
            ->where('status', '!=', LimoPettyAdvance::STATUS_CLEARED)
            ->withSum('lines', 'amount')->orderBy('date')->orderBy('id')->get();
        $waiting = $petty->unlinkedExpensesForDriver((int) $driver->id);

        return view('limousine::petty-driver-account', [
            'driver' => $driver,
            'account' => $petty->driverAccount((int) $driver->id),
            'open' => $open,
            'ready' => $open->where('status', LimoPettyAdvance::STATUS_CONFIRMED)->count(),
            'unconfirmed' => $open->where('status', LimoPettyAdvance::STATUS_ISSUED)->count(),
            'waiting' => $waiting->count(),
            'waitingTotal' => round((float) $waiting->sum('amount'), 3),
            'statement' => $petty->driverStatement((int) $driver->id),
            'canEditCash' => $this->mayAccess(Permission::Write),
            'canSettle' => $this->mayAccess(Permission::Write) && PettyCashService::mayConfirm(Auth::user()),
            'settleAll' => $this->settleAllPlan($petty),
        ]);
    }
}
