<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Rental\Models\DeliveryPlace;

/** One delivery place and its fee (Rent Car Fares). The engine's form view carries its own access checks. */
#[Layout('components.layouts.app')]
#[Title('Delivery Places')]
final class DeliveryPlaceForm extends Component
{
    #[Locked]
    public ?int $id = null;

    public function mount(int|string|null $id = null): void
    {
        $this->id = is_numeric($id) ? (int) $id : null;
    }

    public function render(): View
    {
        return view('rental::delivery-place-form', [
            'record' => $this->id !== null ? DeliveryPlace::query()->find($this->id) : null,
        ]);
    }
}
