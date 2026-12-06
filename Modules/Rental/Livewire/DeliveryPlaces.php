<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Where a hired car can be delivered or collected, with its fee (Rent Car Fares). The engine's list view carries its own access checks. */
#[Layout('components.layouts.app')]
#[Title('Delivery Places')]
final class DeliveryPlaces extends Component
{
    public function render(): View
    {
        return view('rental::delivery-places');
    }
}
