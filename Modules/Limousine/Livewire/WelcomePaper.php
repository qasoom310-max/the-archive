<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\DriverPapers;

/**
 * The office's welcome paper: opens with the trip's passenger name and flight
 * number, both can be typed over, then it makes the PDF. Typing here changes
 * the paper only; the booking is corrected on the booking.
 */
#[Layout('components.layouts.app')]
#[Title('Welcome paper')]
final class WelcomePaper extends Component
{
    public string $pax = '';

    public string $flight = '';

    public string $reference = '';

    public function mount(DriverPapers $papers, ?int $leg = null): void
    {
        app(AccessControl::class)->authorize(Auth::user(), 'limousine.booking', Permission::Read);

        if ($leg !== null) {
            $trip = LimoLeg::query()->findOrFail($leg);
            ['pax' => $this->pax, 'flight' => $this->flight] = $papers->welcomeFor($trip);
            $this->reference = (string) ($trip->reference ?? '');
        }
    }

    public function render(): View
    {
        return view('limousine::welcome-paper');
    }
}
