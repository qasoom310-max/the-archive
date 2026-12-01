<?php

declare(strict_types=1);

namespace App\Livewire\Settings;

use App\Erp\Activity\ActivityLogger;
use App\Http\Controllers\AbdullahChatUploadController;
use App\Models\AbdullahChatSource;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Settings → Abdullah → On the website (owner only). Step 1 of putting
 * Abdullah on wanaan-bh.com: the owner uploads Wanaan's WhatsApp chat history
 * here so he can learn how the team answers customers. The files stay
 * private; the next steps are shown so the owner sees where this is going.
 */
#[Layout('components.layouts.app')]
#[Title('Abdullah on the website')]
final class AbdullahWebsite extends Component
{
    public function mount(): void
    {
        $this->authorizeOwner();
    }

    private function authorizeOwner(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->isSuperAdmin(), 403, __('Only the owner can manage Abdullah.'));
    }

    public function remove(int $id, ActivityLogger $activity): void
    {
        $this->authorizeOwner();

        $source = AbdullahChatSource::query()->find($id);
        if ($source === null) {
            return;
        }
        $name = $source->original_name;
        $source->delete();

        $activity->log('settings_updated', __('Abdullah'), __('Chat history deleted: :name', ['name' => $name]));
        session()->flash('toast', __('Deleted.'));
    }

    public function render(): View
    {
        return view('livewire.settings.abdullah-website', [
            'sources' => AbdullahChatSource::query()->with('uploader:id,name')->latest('id')->get(),
            'chunkBytes' => AbdullahChatUploadController::CHUNK_BYTES,
            'maxBytes' => AbdullahChatSource::MAX_BYTES,
        ]);
    }
}
