<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Services\BillLookAlikes;
use Livewire\Attributes\Locked;

#[Layout('components.layouts.app')]
#[Title('Expense')]
final class ExpenseForm extends Component
{
    #[Locked]
    public ?int $id = null;

    public function mount(int|string|null $id = null): void
    {
        // A route segment is always a string, and a non-numeric one
        // ("new") means a new record rather than a bad request.
        $id = is_numeric($id) ? (int) $id : null;

        $this->id = $id;
    }

    /** The form below saved: drawing the page again compares the bill as it now reads. */
    #[On('record-saved')]
    public function recheck(): void
    {
    }

    public function render(): View
    {
        return view('limousine::expense-form', [
            'expense' => $expense = $this->id !== null ? LimoExpense::query()->find($this->id) : null,
            // Other expenses that may be the same paper: a hint, nothing is blocked.
            'lookAlikes' => $expense !== null ? app(BillLookAlikes::class)->forExpense($expense) : [],
            // Shown on a new expense so the number can be written on the paper
            // bill before saving. It is the next one in line, not a promise:
            // two people saving at once each get their own.
            'nextReference' => $expense === null ? LimoExpense::nextReference() : null,
        ]);
    }
}
