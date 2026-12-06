<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The companies we rent cars in from (Rent Car Fares). The engine's list view carries its own access checks. */
#[Layout('components.layouts.app')]
#[Title('Car Suppliers')]
final class Suppliers extends Component
{
    public function render(): View
    {
        return view('rental::suppliers');
    }
}
