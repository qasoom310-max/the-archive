<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Models\LimoExpense;

#[Layout('components.layouts.app')]
#[Title('Expenses')]
final class Expenses extends Component
{
    public function render(): View
    {
        $user = Auth::user();

        return view('limousine::expenses', [
            'total' => (float) LimoExpense::query()->sum('amount'),
            'canManage' => $user instanceof User && $user->canApproveMaintenance(),
            'driverBills' => ($hasBills = \Illuminate\Support\Facades\Schema::hasTable('limo_driver_bills'))
                ? \Modules\Limousine\Models\LimoDriverBill::query()->where('status', \Modules\Limousine\Models\LimoDriverBill::STATUS_NEW)->count()
                : 0,
            // The page that lists them stays one press away when nothing waits.
            'driverBillsPage' => $hasBills,
        ]);
    }
}
