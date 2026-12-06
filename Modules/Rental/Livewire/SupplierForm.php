<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Rental\Models\RentalSupplier;

/** One car supplier (Rent Car Fares, staff only). The engine's form view carries its own access checks. */
#[Layout('components.layouts.app')]
#[Title('Car Suppliers')]
final class SupplierForm extends Component
{
    #[Locked]
    public ?int $id = null;

    public function mount(int|string|null $id = null): void
    {
        $this->id = is_numeric($id) ? (int) $id : null;
        // Checked before the record is loaded, so nothing of it shows to someone who may not see it.
        app(AccessControl::class)->authorize(Auth::user(), 'rental.supplier', $this->id === null ? Permission::Create : Permission::Read);
    }

    public function render(): View
    {
        return view('rental::supplier-form', [
            'record' => $this->id !== null ? RentalSupplier::query()->find($this->id) : null,
        ]);
    }
}
