<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire\Concerns;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use Illuminate\Support\Facades\Auth;

/**
 * Who may use Rent Car Fares (owner, 2026-12-06). The rule itself lives in
 * {@see AccessControl::rentFares()}: anyone who may open Rent Car Fares only
 * LOOKS; only people ticked "Can change Rent Car Fares" (and admins of Rent A
 * Car) change anything. Every action re-checks through here, server-side.
 */
trait GuardsRentFares
{
    use GuardsModelAccess;

    protected function accessModelKey(): string
    {
        return 'rental.fare_car';
    }

    /** Throws (403) unless this person may do this on Rent Car Fares. */
    protected function guardFares(Permission $permission): void
    {
        $this->guardAccess($permission);
    }

    protected function mayFares(Permission $permission): bool
    {
        return $this->mayAccess($permission);
    }

    /** The supplier side (names, phones, their prices, profit) is for the people who may change fares only. */
    protected function seesSources(): bool
    {
        return app(AccessControl::class)->allows(Auth::user(), 'rental.supplier', Permission::Read);
    }
}
