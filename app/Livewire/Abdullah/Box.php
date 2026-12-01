<?php

declare(strict_types=1);

namespace App\Livewire\Abdullah;

use App\Erp\Abdullah\Abdullah;
use App\Models\AbdullahAlert;
use App\Models\AbdullahMessage;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * Abdullah's box, on every screen: he pops up when he has something to say,
 * and the person can answer him.
 *
 * Every 30 seconds it writes any message waiting for this person (at most two
 * a time, so a slow answer never holds the page) and opens itself when one is
 * new. Only this person's own messages are ever loaded.
 */
final class Box extends Component
{
    public bool $open = false;

    public string $text = '';

    /** The newest message id this box has already shown, so it pops only for new ones. */
    public int $seenId = 0;

    /** @var array<int, string> box message id => answer being typed to a website question */
    public array $answers = [];

    private function me(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    public function mount(Abdullah $abdullah): void
    {
        $user = $this->me();
        if ($user === null || ! $abdullah->isOnFor($user)) {
            return;
        }

        $this->seenId = (int) AbdullahMessage::query()->where('user_id', $user->id)->where('channel', 'box')->whereNotNull('read_at')->max('id');
    }

    /** The 30-second beat: write what is waiting, pop up for anything new. */
    public function tick(Abdullah $abdullah): void
    {
        $user = $this->me();
        if ($user === null || ! $abdullah->isOnFor($user)) {
            return;
        }

        AbdullahMessage::query()
            ->where('user_id', $user->id)
            ->where('channel', 'box')
            ->whereNull('body')
            ->orderBy('id')
            ->limit(2)
            ->get()
            ->each(static fn (AbdullahMessage $m) => $abdullah->writePending($m));

        $newest = (int) AbdullahMessage::query()
            ->where('user_id', $user->id)
            ->where('channel', 'box')
            ->where('role', 'abdullah')
            ->whereNotNull('body')
            ->whereNull('read_at')
            ->max('id');

        if ($newest > $this->seenId) {
            $this->seenId = $newest;
            $this->openBox();
        }
    }

    public function openBox(): void
    {
        $this->open = true;
        $user = $this->me();
        if ($user !== null) {
            AbdullahMessage::query()->where('user_id', $user->id)->whereNotNull('body')->whereNull('read_at')->update(['read_at' => Carbon::now()]);
        }
    }

    public function closeBox(): void
    {
        $this->open = false;
    }

    public function send(Abdullah $abdullah): void
    {
        $user = $this->me();
        if ($user === null || ! $abdullah->isOnFor($user)) {
            return;
        }

        $this->validate(['text' => ['required', 'string', 'max:1000']]);

        $answer = $abdullah->reply($user, $this->text);
        $this->seenId = max($this->seenId, (int) $answer->id);
        $this->text = '';
    }

    public function setLanguage(string $code): void
    {
        $user = $this->me();
        if ($user === null || ! array_key_exists($code, Abdullah::LANGUAGES)) {
            return;
        }

        $user->forceFill(['abdullah_language' => $code])->save();
    }

    /**
     * "I'm handling it" on a trip reminder: the emails for that trip stop,
     * and who said so is kept for the owner to see.
     */
    public function handling(int $messageId, Abdullah $abdullah): void
    {
        $user = $this->me();
        if ($user === null) {
            return;
        }

        $message = AbdullahMessage::query()->where('user_id', $user->id)->find($messageId);
        $keys = is_array($message?->facts['keys'] ?? null) ? array_values(array_filter($message->facts['keys'], 'is_string')) : [];
        if ($message === null || $message->kind !== 'trip' || $keys === []) {
            return;
        }

        AbdullahAlert::query()->whereIn('key', $keys)->whereNull('resolved_at')->whereNull('acknowledged_at')
            ->update(['acknowledged_at' => Carbon::now(), 'acknowledged_by' => $user->id]);

        AbdullahMessage::query()->create([
            'user_id' => $user->id,
            'role' => 'user',
            'kind' => 'trip',
            'channel' => 'box',
            'language' => $abdullah->languageFor($user),
            'body' => (string) __("I'm handling it."),
            'read_at' => Carbon::now(),
        ]);
    }

    /**
     * A reviewer answers a website customer's question right in the box. The
     * answer is what Abdullah tells customers from then on; the question then
     * shows as answered for the other reviewers too.
     */
    public function answerQuestion(int $messageId, Abdullah $abdullah): void
    {
        $user = $this->me();
        if ($user === null || ! class_exists(\Modules\Limousine\AbdullahWeb\WebSettings::class)
            || ! \Illuminate\Support\Facades\Schema::hasTable('abdullah_web_questions')
            || ! \Modules\Limousine\AbdullahWeb\WebSettings::isReviewer($user)) {
            return;
        }

        $message = AbdullahMessage::query()->where('user_id', $user->id)->where('kind', 'web_question')->find($messageId);
        $questionId = (int) ($message?->facts['question_id'] ?? 0);
        $text = trim(mb_substr((string) ($this->answers[$messageId] ?? ''), 0, 1000));
        $question = $questionId > 0 ? \Modules\Limousine\Models\AbdullahWebQuestion::query()->find($questionId) : null;
        if ($question === null || $text === '') {
            return;
        }

        $question->forceFill(['answer' => $text, 'answered_by' => $user->id, 'answered_at' => Carbon::now(), 'active' => true])->save();
        $abdullah->resolve('web:question:' . $question->id);
        unset($this->answers[$messageId]);

        AbdullahMessage::query()->create([
            'user_id' => $user->id,
            'role' => 'user',
            'kind' => 'web_question',
            'channel' => 'box',
            'language' => $abdullah->languageFor($user),
            'body' => $text,
            'read_at' => Carbon::now(),
        ]);
        AbdullahMessage::query()->create([
            'user_id' => $user->id,
            'role' => 'abdullah',
            'kind' => 'web_question',
            'channel' => 'box',
            'language' => $abdullah->languageFor($user),
            'body' => (string) __('Thank you! I will answer customers like that from now on.'),
            'read_at' => Carbon::now(),
        ]);
    }

    public function render(Abdullah $abdullah): View
    {
        $user = $this->me();
        $on = $user !== null && $abdullah->isOnFor($user);

        $messages = $on
            ? AbdullahMessage::query()->where('user_id', $user->id)->where('channel', 'box')->whereNotNull('body')
                ->latest('id')->limit(30)->get()->reverse()->values()
            : collect();

        // Trip reminders still open, so their "I'm handling it" button shows.
        $openKeys = $on
            ? AbdullahAlert::query()->where('kind', 'trip')->whereNull('resolved_at')->whereNull('acknowledged_at')->pluck('key')->all()
            : [];

        // Website questions in view: open ones get an answer box; answered
        // ones say who answered.
        $questions = [];
        $questionIds = $messages->filter(fn (AbdullahMessage $m): bool => $m->kind === 'web_question' && isset($m->facts['question_id']))
            ->map(fn (AbdullahMessage $m): int => (int) $m->facts['question_id'])->values()->all();
        if ($questionIds !== [] && \Illuminate\Support\Facades\Schema::hasTable('abdullah_web_questions')) {
            foreach (\Modules\Limousine\Models\AbdullahWebQuestion::query()->whereIn('id', $questionIds)->get() as $q) {
                $questions[$q->id] = $q->answer === null
                    ? null
                    : (string) (\App\Models\User::query()->whereKey($q->answered_by)->value('name') ?? '');
            }
        }

        return view('livewire.abdullah.box', [
            'questions' => $questions,
            'on' => $on,
            'messages' => $messages,
            'openKeys' => $openKeys,
            'unread' => $on ? AbdullahMessage::query()->where('user_id', $user->id)->where('role', 'abdullah')->whereNotNull('body')->whereNull('read_at')->count() : 0,
            'language' => $abdullah->languageFor($user),
            'languages' => Abdullah::LANGUAGES,
        ]);
    }
}
