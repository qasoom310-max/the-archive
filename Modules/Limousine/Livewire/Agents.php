<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The people who bring us jobs for a commission. The engine list does the access check. */
#[Layout('components.layouts.app')]
#[Title('Commission agents')]
final class Agents extends Component
{
    public function render(): View
    {
        return view('limousine::agents');
    }
}
