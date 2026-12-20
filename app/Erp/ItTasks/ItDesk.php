<?php

declare(strict_types=1);

namespace App\Erp\ItTasks;

use App\Models\ItTasks\ItTask;
use App\Models\ItTasks\ItTaskFile;
use App\Models\ItTasks\ItTaskHandler;
use App\Models\ItTasks\ItTaskMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * The rules of the IT Department tasks page, in one place.
 *
 * Who sees what: everybody signed in may send a task and sees only their own.
 * The people chosen as IT (the "handlers") and the owner see every task.
 * Who may act: only the handlers and the owner start, finish, reject or open a
 * task again. Anybody who may see a task may reply on it. Nobody deletes one.
 *
 * "Not opened yet" is kept per person: whenever something happens on a task,
 * everybody else's "I have seen it" mark is taken off, and opening the task
 * puts it back. The bell and the "New" flags are read from that.
 */
final class ItDesk
{
    public const MAX_PICTURES = 6;

    /** Pictures are private: kept off the public disk and served only after a rights check. */
    public const DISK = 'local';

    public const FOLDER = 'it-tasks';

    /** A picture that was uploaded but never sent is removed after this long. */
    public const UNSENT_HOURS = 24;

    public const MAX_TEXT = 5000;

    /** What a picture may be. No SVG: it can carry script. */
    public const PICTURE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** False on a database the tables have not reached yet: every caller stays quiet. */
    public static function ready(): bool
    {
        return Schema::hasTable('it_tasks');
    }

    // ---- who ----------------------------------------------------------------

    /**
     * The people who work as IT here, without anyone who has left or is paused.
     *
     * @return Collection<int, User>
     */
    public function handlers(): Collection
    {
        $ids = ItTaskHandler::query()->pluck('user_id')->all();
        if ($ids === []) {
            return new Collection();
        }

        return User::query()->whereIn('id', $ids)->orderBy('name')->get()
            ->reject(static fn (User $user): bool => $user->isPaused())
            ->values();
    }

    public function isHandler(User $user): bool
    {
        return ! $user->isPaused() && ItTaskHandler::query()->where('user_id', $user->id)->exists();
    }

    /** Handlers and the owner: every task, and the buttons on it. */
    public function seesAll(User $user): bool
    {
        return $user->isSuperAdmin() || $this->isHandler($user);
    }

    /**
     * Who is told about a task nobody has started: the handlers. While nobody
     * is chosen the owner is, so a task never waits where no one looks.
     */
    public function receivesNewTasks(User $user): bool
    {
        return $this->getsNewTasks($user, $this->isHandler($user));
    }

    /** The same rule for a caller that already knows whether this person is a handler. */
    private function getsNewTasks(User $user, bool $isHandler): bool
    {
        return $isHandler || ($user->isSuperAdmin() && $this->handlers()->isEmpty());
    }

    public function maySee(User $user, ItTask $task): bool
    {
        return $task->user_id === $user->id || $this->seesAll($user);
    }

    /** @return Builder<ItTask> */
    public function visibleTo(User $user): Builder
    {
        $query = ItTask::query();

        return $this->seesAll($user) ? $query : $query->where('user_id', $user->id);
    }

    public function addHandler(User $user): void
    {
        ItTaskHandler::query()->firstOrCreate(['user_id' => $user->id]);
    }

    public function removeHandler(int $userId): void
    {
        ItTaskHandler::query()->where('user_id', $userId)->delete();
    }

    // ---- sending and answering ----------------------------------------------

    /** @param  list<int>  $pictureIds  pictures this person uploaded and has not sent yet */
    public function create(User $by, string $description, array $pictureIds = []): ItTask
    {
        return DB::transaction(function () use ($by, $description, $pictureIds): ItTask {
            $task = ItTask::query()->create([
                'user_id' => $by->id,
                'description' => trim($description),
                'status' => ItTask::NEW,
            ]);
            $this->attach($by, $pictureIds, $task, null);
            $this->happened($task, $by);

            return $task;
        });
    }

    /**
     * A reply: words, pictures, or both. Null (and nothing saved) when it
     * would be empty.
     *
     * @param  list<int>  $pictureIds
     */
    public function reply(User $by, ItTask $task, string $body, array $pictureIds = []): ?ItTaskMessage
    {
        return DB::transaction(function () use ($by, $task, $body, $pictureIds): ?ItTaskMessage {
            $body = trim($body);
            $message = ItTaskMessage::query()->create([
                'it_task_id' => $task->id,
                'user_id' => $by->id,
                'kind' => ItTaskMessage::REPLY,
                'body' => $body !== '' ? $body : null,
            ]);
            $pictures = $this->attach($by, $pictureIds, $task, $message);
            if ($body === '' && $pictures === 0) {
                $message->delete();

                return null;
            }
            $this->happened($task, $by);

            return $message;
        });
    }

    // ---- where a task stands --------------------------------------------------

    /** New → Active: IT has taken it. */
    public function start(User $by, ItTask $task): bool
    {
        if ($task->status !== ItTask::NEW) {
            return false;
        }

        return $this->move($by, $task, ItTask::ACTIVE, ItTask::ACTIVE, ['started_at' => now()]);
    }

    /** New or Active → Done. */
    public function finish(User $by, ItTask $task): bool
    {
        if (! $task->isOpen()) {
            return false;
        }

        return $this->move($by, $task, ItTask::DONE, ItTask::DONE, [
            'started_at' => $task->started_at ?? now(),
            'done_at' => now(),
        ]);
    }

    /** New or Active → Rejected. The reason is shown to the person who asked. */
    public function reject(User $by, ItTask $task, string $reason): bool
    {
        $reason = trim($reason);
        if (! $task->isOpen() || $reason === '') {
            return false;
        }

        return $this->move($by, $task, ItTask::REJECTED, ItTask::REJECTED, [
            'rejected_at' => now(),
            'reject_reason' => $reason,
        ], $reason);
    }

    /** Done or Rejected → Active again (pressed by mistake, or it is not fixed after all). */
    public function reopen(User $by, ItTask $task): bool
    {
        if ($task->isOpen()) {
            return false;
        }

        return $this->move($by, $task, ItTask::ACTIVE, 'reopened', [
            'started_at' => $task->started_at ?? now(),
            'done_at' => null,
            'rejected_at' => null,
            'reject_reason' => null,
        ]);
    }

    /**
     * One change of status, written with its line of history. The update only
     * lands while the task still stands where this person saw it, so two people
     * pressing at once cannot both win.
     *
     * @param  array<string, mixed>  $changes
     */
    private function move(User $by, ItTask $task, string $to, string $event, array $changes, ?string $note = null): bool
    {
        return DB::transaction(function () use ($by, $task, $to, $event, $changes, $note): bool {
            $changed = ItTask::query()->whereKey($task->id)->where('status', $task->status)
                ->update(array_merge($changes, ['status' => $to, 'handled_by_user_id' => $by->id]));
            if ($changed !== 1) {
                return false;
            }

            ItTaskMessage::query()->create([
                'it_task_id' => $task->id,
                'user_id' => $by->id,
                'kind' => ItTaskMessage::STATUS,
                'status' => $event,
                'body' => $note,
            ]);
            $task->refresh();
            $this->happened($task, $by);

            return true;
        });
    }

    // ---- seen / not seen -------------------------------------------------------

    /** Something happened on the task: it is news for everybody but the person who did it. */
    private function happened(ItTask $task, User $by): void
    {
        $task->forceFill(['last_activity_at' => now()])->save();
        DB::table('it_task_reads')->where('it_task_id', $task->id)->where('user_id', '!=', $by->id)->delete();
        $this->markSeen($by, $task);
    }

    public function markSeen(User $by, ItTask $task): void
    {
        DB::table('it_task_reads')->insertOrIgnore([
            'it_task_id' => $task->id,
            'user_id' => $by->id,
            'seen_at' => now(),
        ]);
    }

    /**
     * Narrows a query to the tasks this person has not opened since the last
     * thing happened on them.
     *
     * @param  Builder<ItTask>  $query
     * @return Builder<ItTask>
     */
    public function whereNotSeenBy(Builder $query, User $user): Builder
    {
        return $query->whereNotExists(static function (QueryBuilder $sub) use ($user): void {
            $sub->selectRaw('1')->from('it_task_reads')
                ->whereColumn('it_task_reads.it_task_id', 'it_tasks.id')
                ->where('it_task_reads.user_id', $user->id);
        });
    }

    /**
     * The tasks that are news for this person: their own that got an answer,
     * and, for a handler, every other task something happened on. The owner
     * looking over the whole list is not nagged about tasks that are not theirs.
     *
     * @return Builder<ItTask>
     */
    public function newsFor(User $user): Builder
    {
        $query = $this->isHandler($user) ? ItTask::query() : ItTask::query()->where('user_id', $user->id);

        return $this->whereNotSeenBy($query, $user);
    }

    /**
     * The three numbers the bell and the dashboard read.
     *
     * @return array{waiting: int, news: int, answered: int}
     */
    public function countsFor(User $user): array
    {
        // Asked once: the bell reads these numbers on every page, for everybody.
        $isHandler = $this->isHandler($user);

        $waiting = $this->getsNewTasks($user, $isHandler)
            ? ItTask::query()->where('status', ItTask::NEW)->count()
            : 0;

        // A task nobody started is already counted in "waiting"; do not say it twice.
        $news = $isHandler
            ? $this->whereNotSeenBy(ItTask::query()->where('user_id', '!=', $user->id)->where('status', '!=', ItTask::NEW), $user)->count()
            : 0;

        $answered = $this->whereNotSeenBy(ItTask::query()->where('user_id', $user->id), $user)->count();

        return ['waiting' => $waiting, 'news' => $news, 'answered' => $answered];
    }

    // ---- pictures ---------------------------------------------------------------

    /**
     * Picture numbers as they come from the browser: whole numbers only, no
     * repeats, never more than a task may carry.
     *
     * @param  array<mixed>  $raw
     * @return list<int>
     */
    public static function pictureIds(array $raw): array
    {
        $ids = [];
        foreach ($raw as $id) {
            if (is_string($id) && ctype_digit($id)) {
                $id = (int) $id;
            }
            if (is_int($id) && $id > 0) {
                $ids[] = $id;
            }
        }

        return array_slice(array_values(array_unique($ids)), 0, self::MAX_PICTURES);
    }

    /** Keeps an uploaded picture on the private disk. It belongs to no task until one is sent. */
    public function storeUpload(User $by, UploadedFile $file): ItTaskFile
    {
        $this->forgetUnsent($by);

        // The type is read from the picture itself, never taken from the
        // browser's word or the file's name: it is what the picture is served as.
        $info = @getimagesize((string) $file->getRealPath());
        $mime = is_array($info) ? (string) $info['mime'] : '';
        abort_unless(in_array($mime, self::PICTURE_TYPES, true), 422);

        $path = $file->store(self::FOLDER, self::DISK);
        abort_if($path === false, 500);

        return ItTaskFile::query()->create([
            'user_id' => $by->id,
            'path' => $path,
            'mime' => $mime,
            'size' => (int) $file->getSize(),
        ]);
    }

    /**
     * Joins this person's own not-yet-sent pictures to the task (or reply).
     * A number that is somebody else's, or already sent, is simply not joined.
     *
     * @param  list<int>  $ids
     */
    private function attach(User $by, array $ids, ItTask $task, ?ItTaskMessage $message): int
    {
        $ids = array_slice($ids, 0, self::MAX_PICTURES);
        if ($ids === []) {
            return 0;
        }

        return ItTaskFile::query()->whereIn('id', $ids)
            ->where('user_id', $by->id)
            ->whereNull('it_task_id')
            ->update(['it_task_id' => $task->id, 'it_task_message_id' => $message?->id]);
    }

    /** Pictures this person added to a form and then never sent, a day or more ago. */
    private function forgetUnsent(User $by): void
    {
        $old = ItTaskFile::query()
            ->where('user_id', $by->id)
            ->whereNull('it_task_id')
            ->where('created_at', '<', now()->subHours(self::UNSENT_HOURS))
            ->get();

        foreach ($old as $file) {
            Storage::disk(self::DISK)->delete($file->path);
            $file->delete();
        }
    }
}
