<?php

declare(strict_types=1);

namespace App\Livewire\ItTasks;

use App\Erp\ItTasks\ItDesk;
use App\Models\ItTasks\ItTask;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

/**
 * The buttons IT presses on a task (Start, Done, Reject, Open again), shared
 * by the list and the task page so the two can never disagree. Every action
 * re-checks who is pressing: the people picked as IT and the owner on any
 * task, a company's own top manager on that company's tasks only.
 */
trait ActsOnItTasks
{
    /** The task whose "Reject" dialog is open. Set on the server only. */
    #[Locked]
    public ?int $rejectingId = null;

    public string $rejectReason = '';

    public string $notice = '';

    private function me(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** The task this person is about to change; refused unless they may act on THIS task. */
    private function taskToChange(int $taskId): ItTask
    {
        $task = ItTask::query()->findOrFail($taskId);
        abort_unless(app(ItDesk::class)->mayAct($this->me(), $task), 403);

        return $task;
    }

    public function start(int $taskId): void
    {
        $task = $this->taskToChange($taskId);
        $this->report(
            app(ItDesk::class)->start($this->me(), $task),
            (string) __('Task :number is Active now.', ['number' => '#' . $task->id]),
            $task,
        );
    }

    public function finish(int $taskId): void
    {
        $task = $this->taskToChange($taskId);
        $this->report(
            app(ItDesk::class)->finish($this->me(), $task),
            (string) __('Task :number is Done.', ['number' => '#' . $task->id]),
            $task,
        );
    }

    public function reopen(int $taskId): void
    {
        $task = $this->taskToChange($taskId);
        $this->report(
            app(ItDesk::class)->reopen($this->me(), $task),
            (string) __('Task :number is open again.', ['number' => '#' . $task->id]),
            $task,
        );
    }

    public function askReject(int $taskId): void
    {
        $task = $this->taskToChange($taskId);
        $this->resetErrorBag('rejectReason');
        $this->rejectReason = '';
        $this->notice = '';
        if (! $task->isOpen()) {
            $this->report(false, '', $task);

            return;
        }
        $this->rejectingId = $task->id;
    }

    public function cancelReject(): void
    {
        $this->rejectingId = null;
        $this->rejectReason = '';
        $this->resetErrorBag('rejectReason');
    }

    public function reject(): void
    {
        if ($this->rejectingId === null) {
            return;
        }
        $task = $this->taskToChange($this->rejectingId);

        $why = (string) __('Write why, so the person who asked understands.');
        $this->validate(
            ['rejectReason' => ['required', 'string', 'min:3', 'max:1000']],
            ['rejectReason.required' => $why, 'rejectReason.min' => $why, 'rejectReason.max' => (string) __('That is too long. Keep the reason short.')],
        );

        $done = app(ItDesk::class)->reject($this->me(), $task, $this->rejectReason);
        $this->cancelReject();
        $this->report($done, (string) __('Task :number is rejected. The person who asked sees your reason.', ['number' => '#' . $task->id]), $task);
    }

    /**
     * What to say after a press. One that changed nothing (pressed twice, or
     * somebody else got there first) says how the task stands now.
     */
    private function report(bool $done, string $notice, ItTask $task): void
    {
        if ($done) {
            $this->notice = $notice;

            return;
        }

        $task->refresh();
        $this->notice = (string) __('Task :number was already changed: it is ":status" now.', [
            'number' => '#' . $task->id,
            'status' => $task->statusLabel(),
        ]);
    }
}
