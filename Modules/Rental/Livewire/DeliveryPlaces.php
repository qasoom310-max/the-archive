<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Where a hired car can be delivered or collected, with its fee (Rent Car Fares). The engine's list view carries its own access checks. */
#[Layout('components.layouts.app')]
#[Title('Delivery Places')]
final class DeliveryPlaces extends Component
{
    public function mount(): void
    {
        app(AccessControl::class)->authorize(Auth::user(), 'rental.delivery_place', Permission::Read);
    }

    public function render(): View
    {
        // Only the people who may change Rent Car Fares see New (AccessControl::rentFares()).
        return view('rental::delivery-places', [
            'mayCreate' => app(AccessControl::class)->allows(Auth::user(), 'rental.delivery_place', Permission::Create),
        ]);
    }
}
