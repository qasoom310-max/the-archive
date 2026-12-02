<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Abdullah\Abdullah;
use App\Erp\Activity\ActivityLogger;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\AbdullahWeb\WebSettings;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\AbdullahWebLesson;
use Modules\Limousine\Models\AbdullahWebQuestion;

/**
 * Limousine → Abdullah's chats: the reviewers (owner, Mac, Via) read his
 * website chats, write a comment under any of them — which becomes a lesson
 * he follows at once — answer his open questions, and keep the lessons list.
 * Nobody else can open it.
 */
#[Layout('components.layouts.app')]
#[Title("Abdullah's chats")]
final class AbdullahReview extends Component
{
    /** @var array<int, string> chat id => comment being typed */
    public array $comments = [];

    /** @var array<int, string> question id => answer being typed */
    public array $answers = [];

    /** @var array<int, string> lesson id => text being edited */
    public array $lessons = [];

    public ?int $openChat = null;

    public function mount(): void
    {
        $this->guard();
        foreach (AbdullahWebLesson::query()->get() as $l) {
            $this->lessons[$l->id] = $l->lesson;
        }
        foreach (AbdullahWebQuestion::query()->whereNotNull('answer')->get() as $q) {
            $this->answers[$q->id] = (string) $q->answer;
        }
    }

    private function guard(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && WebSettings::isReviewer($user), 403, __('Only the owner, Mac and Via review Abdullah.'));

        return $user;
    }

    public function showChat(int $id): void
    {
        $this->guard();
        $this->openChat = $this->openChat === $id ? null : $id;
    }

    public function comment(int $chatId, ActivityLogger $activity): void
    {
        $user = $this->guard();
        $text = trim(mb_substr((string) ($this->comments[$chatId] ?? ''), 0, 600));
        if ($text === '' || AbdullahWebChat::query()->whereKey($chatId)->doesntExist()) {
            return;
        }

        $lesson = AbdullahWebLesson::query()->create(['chat_id' => $chatId, 'lesson' => $text, 'author_id' => $user->id, 'active' => true]);
        AbdullahWebChat::query()->whereKey($chatId)->update(['saved' => true]);
        $this->lessons[$lesson->id] = $text;
        unset($this->comments[$chatId]);

        $activity->log('settings_updated', __('Abdullah'), __('New lesson for Abdullah: :lesson', ['lesson' => mb_substr($text, 0, 80)]));
        session()->flash('toast', __('Saved. Abdullah follows this lesson from now on.'));
    }

    public function saveLesson(int $id): void
    {
        $this->guard();
        $text = trim(mb_substr((string) ($this->lessons[$id] ?? ''), 0, 600));
        if ($text !== '') {
            AbdullahWebLesson::query()->whereKey($id)->update(['lesson' => $text]);
            session()->flash('toast', __('Saved.'));
        }
    }

    public function toggleLesson(int $id): void
    {
        $this->guard();
        $lesson = AbdullahWebLesson::query()->find($id);
        $lesson?->forceFill(['active' => ! $lesson->active])->save();
    }

    public function deleteLesson(int $id): void
    {
        $this->guard();
        AbdullahWebLesson::query()->whereKey($id)->delete();
        unset($this->lessons[$id]);
    }

    public function answer(int $id): void
    {
        $user = $this->guard();
        $text = trim(mb_substr((string) ($this->answers[$id] ?? ''), 0, 1000));
        $question = AbdullahWebQuestion::query()->find($id);
        if ($question === null || $text === '') {
            return;
        }
        $question->forceFill(['answer' => $text, 'answered_by' => $user->id, 'answered_at' => Carbon::now(), 'active' => true])->save();
        app(Abdullah::class)->resolve('web:question:' . $id);
        session()->flash('toast', __('Saved. Abdullah uses this answer from now on.'));
    }

    public function toggleAnswer(int $id): void
    {
        $this->guard();
        $question = AbdullahWebQuestion::query()->find($id);
        $question?->forceFill(['active' => ! $question->active])->save();
    }

    public function dropQuestion(int $id): void
    {
        $this->guard();
        AbdullahWebQuestion::query()->whereKey($id)->delete();
        unset($this->answers[$id]);
    }

    public function toggleSaved(int $id): void
    {
        $this->guard();
        $chat = AbdullahWebChat::query()->find($id);
        $chat?->forceFill(['saved' => ! $chat->saved])->save();
    }

    public function render(): View
    {
        return view('limousine::abdullah-review', [
            'questions' => AbdullahWebQuestion::query()->orderByRaw('answer IS NOT NULL')->latest('id')->limit(100)->get(),
            // Newest conversation first, by its last real message — not updated_at, which the
            // chat box's "anything new?" check moves every few seconds while the page is open.
            'chats' => AbdullahWebChat::query()->withMax('messages', 'created_at')
                ->orderByDesc('messages_max_created_at')->orderByDesc('id')->limit(80)->get(),
            'chatLessons' => AbdullahWebLesson::query()->whereNotNull('chat_id')->get()->groupBy('chat_id'),
            'lessonRows' => AbdullahWebLesson::query()->with('author:id,name')->latest('id')->get(),
            'transcript' => $this->openChat !== null ? (AbdullahWebChat::query()->find($this->openChat)?->messages()->get() ?? collect()) : collect(),
            'keepDays' => WebSettings::KEEP_DAYS,
        ]);
    }
}
