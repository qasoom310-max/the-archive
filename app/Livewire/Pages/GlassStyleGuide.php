<?php

declare(strict_types=1);

namespace App\Livewire\Pages;

use App\Erp\Branding\GlassUi;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The Glass component kit on one page (/app/_ui) — every token and building
 * block, so a page redesign reuses them instead of inventing new ones. Hidden:
 * not in any menu, and only the owner (super admins) can open it.
 */
#[Layout('components.layouts.app')]
#[Title('Glass components')]
final class GlassStyleGuide extends Component
{
    public string $segment = 'week';

    public function mount(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User && GlassUi::maySeeGuide($user), 404);
    }

    public function render(): View
    {
        return view('livewire.pages.glass-style-guide', [
            'glass' => GlassUi::active(),
        ]);
    }
}
