<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire\Concerns;

use App\Erp\Security\Permission;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Services\PettyCash as PettyCashService;

/**
 * The two things done for a driver's cash as a whole, shared by the Petty
 * Cash desk and the driver's account page: add all his waiting bills, and
 * settle all his confirmed cash as one net figure. The host uses
 * GuardsModelAccess on `limousine.petty_cash`.
 */
trait SettlesDriverCash
{
    /** The driver whose cash is being settled all at once; the dialog is open when set. */
    #[Locked]
    public ?int $settlingDriver = null;

    /**
     * Add ALL of a driver's waiting bills to his open cash in one press,
     * oldest first, filling each amount in turn (the owner, 2026-12-15).
     */
    public function addDriverBills(int $driverId, PettyCashService $petty): void
    {
        $this->guardAccess(Permission::Write);

        session()->flash('toast', __('Bills added to his petty cash: :count', ['count' => $petty->addDriverBills($driverId)]));
    }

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

    /**
     * What the open "Settle all" dialog shows, or null when it is closed.
     *
     * @return array<string, mixed>|null
     */
    protected function settleAllPlan(PettyCashService $petty): ?array
    {
        if ($this->settlingDriver === null) {
            return null;
        }

        return $petty->driverSettlement($this->settlingDriver) + [
            'name' => (string) (LimoDriver::query()->whereKey($this->settlingDriver)->value('name') ?? '—'),
            'waiting' => $petty->unlinkedExpensesForDriver($this->settlingDriver)->count(),
        ];
    }
}
