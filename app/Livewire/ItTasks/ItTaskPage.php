<?php

declare(strict_types=1);

namespace App\Livewire\ItTasks;

use App\Erp\ItTasks\ItDesk;
use App\Livewire\Concerns\ScrollsToFirstError;
use App\Models\ItTasks\ItTask;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One IT task: what was asked, its pictures, every reply and change of status
 * in order, a reply box, and (for IT and the owner) all the buttons. Opening
 * it is what clears "you have an answer" from the bell.
 */
#[Layout('components.layouts.app')]
#[Title('IT task')]
final class ItTaskPage extends Component
{
    use ActsOnItTasks;
    use ScrollsToFirstError;

    #[Locked]
    public int $taskId = 0;

    public string $reply = '';

    public function mount(int $task): void
    {
        abort_unless(ItDesk::ready(), 404);
        $this->taskId = $task;
        $this->task();
    }

    /** The task, only for somebody who may see it: its sender, IT, the owner, its company's top manager. */
    private function task(): ItTask
    {
        $task = ItTask::query()->findOrFail($this->taskId);
        abort_unless(app(ItDesk::class)->maySee($this->me(), $task), 403);

        return $task;
    }

    /** @param  array<mixed>  $pictureIds  numbers of the pictures the reply box uploaded */
    public function sendReply(array $pictureIds = []): void
    {
        $task = $this->task();
        $ids = ItDesk::pictureIds($pictureIds);
        $this->reply = trim($this->reply);
        $this->resetErrorBag('reply');

        if ($this->reply === '' && $ids === []) {
            $this->addError('reply', (string) __('Write your reply, or add a picture.'));

            return;
        }
        $this->validateFocusing(
            ['reply' => ['nullable', 'string', 'max:' . ItDesk::MAX_TEXT]],
            ['reply.max' => (string) __('That is too long. Send it in two replies.')],
        );

        if (app(ItDesk::class)->reply($this->me(), $task, $this->reply, $ids) === null) {
            $this->addError('reply', (string) __('Write your reply, or add a picture.'));

            return;
        }

        $this->reply = '';
        $this->dispatch('it-pictures-reset');
        $this->notice = $task->user_id === app(ItDesk::class)->idOf($this->me())
            ? (string) __('Reply sent. IT gets an alert.')
            : (string) __('Reply sent. The person who asked gets an alert.');
    }

    /**
     * What the picture uploader in the browser needs: where to post, how many
     * pictures, and its messages in the reader's language.
     *
     * @return array{url: string, max: int, texts: array<string, string>}
     */
    public static function uploaderConfig(): array
    {
        return [
            'url' => route('it_tasks.picture.store'),
            'max' => ItDesk::MAX_PICTURES,
            'texts' => [
                'max' => (string) __('No more than :count pictures on one message.', ['count' => ItDesk::MAX_PICTURES]),
                'failed' => (string) __('This picture did not go up. Remove it and add it again.'),
                'unreadable' => (string) __('This file cannot be opened as a picture. Send a screenshot of it instead.'),
                'tooBig' => (string) __('That picture is too big. Send a screenshot of it instead.'),
            ],
        ];
    }

    public function render(ItDesk $desk): View
    {
        $task = $this->task();
        $me = $this->me();

        // Looking at it is what makes it "seen".
        $desk->markSeen($me, $task);

        $task->load(['requester', 'handler', 'files', 'messages.author', 'messages.files']);

        return view('livewire.it-tasks.task', [
            'task' => $task,
            'myId' => $desk->idOf($me),
            'mayAct' => $desk->mayAct($me, $task),
            'showCompany' => $desk->seesAll($me) && $desk->severalCompanies(),
            'uploader' => self::uploaderConfig(),
        ]);
    }
}
