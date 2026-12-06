<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The shared list of extras offered with every Rent Car Fares car. The engine's list view carries its own access checks. */
#[Layout('components.layouts.app')]
#[Title('Extras')]
final class Extras extends Component
{
    public function render(): View
    {
        return view('rental::extras');
    }
}
