<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Models\LimoAgent;

#[Layout('components.layouts.app')]
#[Title('Commission agent')]
final class AgentForm extends Component
{
    #[Locked]
    public ?int $id = null;

    public function mount(int|string|null $id = null): void
    {
        // A route segment is always a string, and a non-numeric one
        // ("new") means a new record rather than a bad request.
        $this->id = is_numeric($id) ? (int) $id : null;
    }

    public function render(): View
    {
        return view('limousine::agent-form', [
            'agent' => $this->id !== null ? LimoAgent::query()->find($this->id) : null,
        ]);
    }
}
