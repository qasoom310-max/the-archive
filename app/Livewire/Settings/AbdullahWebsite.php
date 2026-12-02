<?php

declare(strict_types=1);

namespace App\Livewire\Settings;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Settings\Setting;
use App\Http\Controllers\AbdullahChatUploadController;
use App\Models\AbdullahChatSource;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\AbdullahWeb\WebSettings;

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
    public bool $webEnabled = false;

    public string $teamEmail = '';

    public string $whatsapp = '';


    /** @var list<int|string> */
    public array $reviewers = [];

    public function mount(): void
    {
        $this->authorizeOwner();
        $this->webEnabled = WebSettings::enabled();
        $this->teamEmail = (string) Setting::get('abdullah.web.team_email', WebSettings::DEFAULT_TEAM_EMAIL);
        $this->whatsapp = (string) Setting::get('abdullah.web.whatsapp', WebSettings::DEFAULT_WHATSAPP);
        $this->reviewers = array_map('strval', WebSettings::reviewerIds());
    }

    public static function webReady(): bool
    {
        return Schema::hasTable('abdullah_web_chats') && Schema::hasTable('abdullah_web_questions');
    }

    public function saveWeb(ActivityLogger $activity): void
    {
        $this->authorizeOwner();
        $this->validate([
            'teamEmail' => ['required', 'email', 'max:190'],
            'whatsapp' => ['required', 'regex:/^\+?[0-9 ]{8,20}$/'],
        ], [], ['teamEmail' => __('Team email'), 'whatsapp' => __('Office WhatsApp')]);

        Setting::setMany([
            'abdullah.web.enabled' => $this->webEnabled,
            'abdullah.web.team_email' => trim($this->teamEmail),
            'abdullah.web.whatsapp' => preg_replace('/\D+/', '', $this->whatsapp) ?? '',
        ]);
        $activity->log('settings_updated', __('Abdullah'), $this->webEnabled ? __('Abdullah on the website: on') : __('Abdullah on the website: off'));
        session()->flash('toast', __('Saved.'));
    }

    public function saveReviewers(ActivityLogger $activity): void
    {
        $this->authorizeOwner();
        $ids = User::query()->whereIn('id', array_map('intval', $this->reviewers))->pluck('id')->map(fn ($id): int => (int) $id)->all();
        Setting::set('abdullah.web.reviewers', (string) json_encode(array_values($ids)));
        $activity->log('settings_updated', __('Abdullah'), __('Abdullah reviewers changed'));
        session()->flash('toast', __('Saved.'));
    }

    /**
     * What Abdullah's website chats cost, in BD (the AI usage feature
     * `website`), with the chats behind it and the day's safety limit.
     *
     * @return array{today: float, month: float, last_month: float, chats: int, per_chat: float, cap: float, cap_used: int}
     */
    private function cost(): array
    {
        $bd = static fn (array $spend): float => round((float) ($spend['features']['website']['cost'] ?? 0.0) * \App\Erp\Ai\AiUsage::BHD_PER_USD, 3);
        $now = \Illuminate\Support\Carbon::now();
        $today = $bd(\App\Erp\Ai\AiUsage::between($now->copy()->startOfDay(), $now));
        $month = $bd(\App\Erp\Ai\AiUsage::between($now->copy()->startOfMonth(), $now));
        $last = $bd(\App\Erp\Ai\AiUsage::between($now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()));
        $chats = WebSettings::chatsThisMonth();
        $cap = WebSettings::dailyCapBhd();

        return [
            'today' => $today,
            'month' => $month,
            'last_month' => $last,
            'chats' => $chats,
            'per_chat' => $chats > 0 ? round($month / $chats, 3) : 0.0,
            'cap' => $cap,
            'cap_used' => $cap > 0 ? (int) min(100, round($today / $cap * 100)) : 0,
        ];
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
            'webReady' => self::webReady(),
            'keepDays' => WebSettings::KEEP_DAYS,
            'cost' => self::webReady() ? $this->cost() : null,
            'staff' => User::query()->orderByDesc('is_super_admin')->orderBy('name')->get(['id', 'name', 'is_super_admin']),
        ]);
    }
}
