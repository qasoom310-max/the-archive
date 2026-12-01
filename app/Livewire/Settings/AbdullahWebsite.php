<?php

declare(strict_types=1);

namespace App\Livewire\Settings;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Settings\Setting;
use App\Http\Controllers\AbdullahChatUploadController;
use App\Models\AbdullahChatSource;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\AbdullahWeb\WebSettings;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\AbdullahWebQuestion;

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

    /** @var array<int, string> question id => the owner's answer being typed */
    public array $answers = [];

    public ?int $openChat = null;

    public function mount(): void
    {
        $this->authorizeOwner();
        $this->webEnabled = WebSettings::enabled();
        $this->teamEmail = (string) Setting::get('abdullah.web.team_email', WebSettings::DEFAULT_TEAM_EMAIL);
        $this->whatsapp = (string) Setting::get('abdullah.web.whatsapp', WebSettings::DEFAULT_WHATSAPP);
        if (self::webReady()) {
            foreach (AbdullahWebQuestion::query()->whereNotNull('answer')->get() as $q) {
                $this->answers[$q->id] = (string) $q->answer;
            }
        }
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

    public function answer(int $id, ActivityLogger $activity): void
    {
        $this->authorizeOwner();
        $text = trim(mb_substr((string) ($this->answers[$id] ?? ''), 0, 1000));
        $question = AbdullahWebQuestion::query()->find($id);
        if ($question === null || $text === '') {
            return;
        }
        $question->forceFill(['answer' => $text, 'answered_by' => Auth::id(), 'answered_at' => Carbon::now(), 'active' => true])->save();
        app(\App\Erp\Abdullah\Abdullah::class)->resolve('web:question:' . $id);
        $activity->log('settings_updated', __('Abdullah'), __('Answered Abdullah\'s question: :q', ['q' => mb_substr($question->question, 0, 80)]));
        session()->flash('toast', __('Saved. Abdullah uses this answer from now on.'));
    }

    public function toggleAnswer(int $id): void
    {
        $this->authorizeOwner();
        $question = AbdullahWebQuestion::query()->find($id);
        $question?->forceFill(['active' => ! $question->active])->save();
    }

    public function dropQuestion(int $id): void
    {
        $this->authorizeOwner();
        AbdullahWebQuestion::query()->whereKey($id)->delete();
        unset($this->answers[$id]);
    }

    public function toggleSaved(int $id): void
    {
        $this->authorizeOwner();
        $chat = AbdullahWebChat::query()->find($id);
        $chat?->forceFill(['saved' => ! $chat->saved])->save();
    }

    public function showChat(int $id): void
    {
        $this->authorizeOwner();
        $this->openChat = $this->openChat === $id ? null : $id;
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
            'questions' => self::webReady() ? AbdullahWebQuestion::query()->orderByRaw('answer IS NOT NULL')->latest('id')->limit(100)->get() : collect(),
            'chats' => self::webReady() ? AbdullahWebChat::query()->latest('updated_at')->limit(60)->get() : collect(),
            'transcript' => self::webReady() && $this->openChat !== null
                ? AbdullahWebChat::query()->find($this->openChat)?->messages()->get() ?? collect()
                : collect(),
            'keepDays' => WebSettings::KEEP_DAYS,
        ]);
    }
}
