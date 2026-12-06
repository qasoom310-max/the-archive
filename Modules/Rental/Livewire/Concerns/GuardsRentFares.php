<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire\Concerns;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Who may work on Rent Car Fares. The page sits beside Website fares on the
 * dashboard (owner, 2026-12-06) and follows the same rule: anyone who sees that
 * tile ({@see User::seesReportPage()} 'rent_fares': admins, and people given
 * Rent Car Fares or Website fares by name) has full use of it. Anyone else
 * still gets what the per-app access in Settings → Users grants on
 * `rental.fare_car` (e.g. read only).
 */
trait GuardsRentFares
{
    use GuardsModelAccess;

    protected function accessModelKey(): string
    {
        return 'rental.fare_car';
    }

    private function seesRentFares(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->seesReportPage('rent_fares');
    }

    /** Throws (403) unless the person sees Rent Car Fares or the per-app access allows this. */
    protected function guardFares(Permission $permission): void
    {
        if (! $this->seesRentFares()) {
            $this->guardAccess($permission);
        }
    }

    protected function mayFares(Permission $permission): bool
    {
        return $this->seesRentFares() || $this->mayAccess($permission);
    }
}
