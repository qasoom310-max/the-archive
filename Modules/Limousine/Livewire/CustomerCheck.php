<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Support\CustomerCheck as Check;

/**
 * "Check invoice customers": bookings whose invoice or receipts may be under
 * the wrong customer ({@see Check}). Anyone who can read invoices may look;
 * only the owner or an accountant moves money records between customers.
 */
#[Layout('components.layouts.app')]
#[Title('Check invoice customers')]
final class CustomerCheck extends Component
{
    use GuardsModelAccess;

    public string $message = '';

    public string $error = '';

    protected function accessModelKey(): string
    {
        return 'limousine.invoice';
    }

    public function mount(): void
    {
        $this->guardAccess(Permission::Read);
    }

    public function putUnder(int $bookingId, int $customerId): void
    {
        $this->guardFix();
        $this->reset('message', 'error');

        try {
            app(Check::class)->putUnder($bookingId, $customerId);
            $this->message = (string) __('Done. The booking, its invoice and its receipts are now under one customer.');
        } catch (ValidationException $e) {
            $this->error = (string) collect($e->errors())->flatten()->first();
        }
    }

    public function keep(int $bookingId): void
    {
        $this->guardFix();
        $this->reset('message', 'error');
        app(Check::class)->confirm($bookingId);
        $this->message = (string) __('Marked as checked.');
    }

    private function mayFix(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->canConfirmPayments() && $this->mayAccess(Permission::Write);
    }

    private function guardFix(): void
    {
        $this->guardAccess(Permission::Read);
        abort_unless($this->mayFix(), 403);
    }

    public function render(): View
    {
        return view('limousine::customer-check', [
            'cases' => app(Check::class)->cases(),
            'mayFix' => $this->mayFix(),
        ]);
    }
}
