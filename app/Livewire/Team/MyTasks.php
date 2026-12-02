<?php

declare(strict_types=1);

namespace App\Livewire\Team;

use App\Erp\Team\TeamTasks;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * "My tasks": the signed-in person's own open duties, numbered, each line a
 * link to the record. Read live, so it shrinks as the work gets done. Only
 * ever this person's list; nobody sees another person's from here.
 */
#[Layout('components.layouts.app')]
#[Title('My tasks')]
final class MyTasks extends Component
{
    public function render(TeamTasks $tasks): View
    {
        $user = Auth::user();
        $items = $user instanceof User ? $tasks->for($user) : [];

        return view('livewire.team.my-tasks', [
            'items' => $items,
            'hasDuties' => $user instanceof User && $tasks->dutiesOf($user) !== [],
        ]);
    }
}
