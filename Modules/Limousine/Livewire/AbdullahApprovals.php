<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use Modules\Limousine\AbdullahWeb\WebBooking;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\LimoBooking;

/**
 * "Abdullah's sale — needs approval": the website bookings waiting for the
 * team, at the top of Limousine → Bookings and the Limousine home. Approve
 * sends the customer the Tap link; Decline cancels it and tells the customer.
 * Shown only to staff who may change bookings; hidden when nothing waits.
 */
final class AbdullahApprovals extends Component
{
    use GuardsModelAccess;

    public string $notice = '';

    public ?int $declining = null;

    public string $reason = '';

    protected function accessModelKey(): string
    {
        return 'limousine.booking';
    }

    public function approve(int $id, WebBooking $web): void
    {
        $this->guardAccess(Permission::Write);
        $booking = $this->pending($id);
        $user = Auth::user();
        if ($booking === null || ! $user instanceof User) {
            return;
        }

        $result = $web->approve($booking, $user);
        $this->notice = $result['message'];
    }

    public function startDecline(int $id): void
    {
        $this->guardAccess(Permission::Write);
        $this->declining = $id;
        $this->reason = '';
    }

    public function decline(WebBooking $web): void
    {
        $this->guardAccess(Permission::Write);
        $booking = $this->declining !== null ? $this->pending($this->declining) : null;
        $user = Auth::user();
        if ($booking !== null && $user instanceof User) {
            $web->reject($booking, $user, mb_substr(trim($this->reason), 0, 190));
            $this->notice = __('Declined. The customer was told and given the WhatsApp number.');
        }
        $this->declining = null;
        $this->reason = '';
    }

    private function pending(int $id): ?LimoBooking
    {
        return LimoBooking::query()->whereKey($id)->where('abdullah_state', WebBooking::PENDING)->first();
    }

    public function render(): View
    {
        $rows = collect();
        if (Schema::hasColumn('limo_bookings', 'abdullah_state') && $this->mayAccess(Permission::Write)) {
            $rows = LimoBooking::query()
                ->where('abdullah_state', WebBooking::PENDING)
                ->with(['legs' => fn ($q) => $q->orderBy('sequence')])
                ->orderBy('pickup_at')
                ->get();
        }

        $chats = $rows->isEmpty() ? collect() : AbdullahWebChat::query()
            ->whereIn('id', $rows->pluck('abdullah_chat_id')->filter()->all())
            ->get()
            ->keyBy('id');

        $reviewer = Schema::hasTable('abdullah_web_chats') && \Modules\Limousine\AbdullahWeb\WebSettings::isReviewer(Auth::user() instanceof User ? Auth::user() : null);

        return view('limousine::abdullah-approvals', [
            'rows' => $rows,
            'chats' => $chats,
            'reviewer' => $reviewer,
            'openQuestions' => $reviewer && Schema::hasTable('abdullah_web_questions') ? \Modules\Limousine\Models\AbdullahWebQuestion::query()->whereNull('answer')->count() : 0,
        ]);
    }
}
