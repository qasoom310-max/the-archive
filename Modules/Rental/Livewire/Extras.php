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

/** The shared list of extras offered with every Rent Car Fares car. The engine's list view carries its own access checks. */
#[Layout('components.layouts.app')]
#[Title('Extras')]
final class Extras extends Component
{
    public function mount(): void
    {
        app(AccessControl::class)->authorize(Auth::user(), 'rental.extra', Permission::Read);
    }

    public function render(): View
    {
        // Only the people who may change Rent Car Fares see New (AccessControl::rentFares()).
        return view('rental::extras', [
            'mayCreate' => app(AccessControl::class)->allows(Auth::user(), 'rental.extra', Permission::Create),
        ]);
    }
}
