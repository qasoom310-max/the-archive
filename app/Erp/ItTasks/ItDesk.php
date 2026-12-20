<?php

declare(strict_types=1);

namespace App\Erp\ItTasks;

use App\Erp\Tenancy\WorkspaceManager;
use App\Models\ItTasks\ItTask;
use App\Models\ItTasks\ItTaskFile;
use App\Models\ItTasks\ItTaskHandler;
use App\Models\ItTasks\ItTaskMessage;
use App\Models\User;
use App\Models\Workspace;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The rules of the IT Department tasks page, in one place.
 *
 * ONE list for every company database (the owner, 2026-12-20): the tasks are
 * kept on the Main database and read from there whichever database the request
 * is in. A person is known by their account on MAIN, where every sign-in
 * lives; inside a company database the person signed in is that database's
 * copy of the account, matched by email exactly as the sign-in matches it.
 * Every id kept in an IT table is a Main account id.
 *
 * Who sees what: everybody signed in may send a task and sees only their own,
 * from whichever database they sent them. The people picked as IT (the
 * "handlers") and the owner see every task of every company. A company's own
 * top manager (a super admin of that database only) sees that company's tasks
 * and nobody else's: a picture on a task can show customer data.
 * Who may act: handlers and the owner on any task, a company's top manager on
 * that company's tasks. Anybody who may see a task may reply. Nobody deletes one.
 *
 * "Not opened yet" is kept per person: whenever something happens on a task,
 * everybody else's "I have seen it" mark is taken off, and opening the task
 * puts it back. The bell and the "New" flags are read from that.
 *
 * Times are kept in UTC (see {@see \App\Models\ItTasks\KeptOnMain}): the
 * company databases do not share one clock. A time written here without a
 * model goes through the model's fromDateTime() for that reason.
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

    /** @var array<string, User|null> Main accounts already looked up, by database and number */
    private array $accounts = [];

    /** @var array<string, array{0: int|null, 1: string|null}> the company a database belongs to, once asked */
    private array $here = [];

    /** The database every IT table lives on. */
    public static function connection(): string
    {
        return Workspace::$landlordConnection;
    }

    /** False until the tables (and their "which company" column) are there: every caller stays quiet. */
    public static function ready(): bool
    {
        return Schema::connection(self::connection())->hasColumn('it_tasks', 'workspace_id');
    }

    private function db(): ConnectionInterface
    {
        return DB::connection(self::connection());
    }

    /**
     * Names the database a connection points at right now. Every company
     * database is reached through the one connection called "tenant", so the
     * connection's name alone would mix two companies up.
     */
    private function databaseKey(?string $connection): string
    {
        $name = $connection ?? DB::getDefaultConnection();
        $file = config('database.connections.' . $name . '.database');

        return $name . '|' . (is_string($file) ? $file : '');
    }

    // ---- who ----------------------------------------------------------------

    /**
     * The person's account on Main. On Main that is the person signed in;
     * inside a company database it is found by their email. Null when there
     * is none (a copy of an account whose sign-in is gone).
     */
    public function account(User $user): ?User
    {
        if (($user->getConnectionName() ?? DB::getDefaultConnection()) === self::connection()) {
            return $user;
        }

        $key = $this->databaseKey($user->getConnectionName()) . '|' . $user->getKey();
        if (! array_key_exists($key, $this->accounts)) {
            $email = $user->email;
            $this->accounts[$key] = is_string($email) && $email !== ''
                ? User::on(self::connection())->where('email', $email)->first()
                : null;
        }

        return $this->accounts[$key];
    }

    /** The number IT tasks know this person by: their Main account's. 0 = nobody known. */
    public function idOf(User $user): int
    {
        return (int) ($this->account($user)?->getKey() ?? 0);
    }

    /**
     * The people who work as IT, as their accounts on Main, without anyone
     * who has left or is paused there.
     *
     * @return Collection<int, User>
     */
    public function handlers(): Collection
    {
        $ids = ItTaskHandler::query()->pluck('user_id')->all();
        if ($ids === []) {
            return new Collection();
        }

        return User::on(self::connection())->whereIn('id', $ids)->orderBy('name')->get()
            ->reject(static fn (User $user): bool => $user->isPaused())
            ->values();
    }

    /**
     * Everybody who could be picked as IT: the accounts on Main that are not
     * paused. Every person of every company has one, because they sign in there.
     *
     * @return Collection<int, User>
     */
    public function people(): Collection
    {
        return User::on(self::connection())->orderBy('name')->get()
            ->reject(static fn (User $user): bool => $user->isPaused())
            ->values();
    }

    public function isHandler(User $user): bool
    {
        // Paused on Main, or paused in the database in use: not working as IT.
        $account = $this->account($user);
        if ($account === null || $account->isPaused() || $user->isPaused()) {
            return false;
        }

        return ItTaskHandler::query()->where('user_id', $account->getKey())->exists();
    }

    /**
     * The owner of everything: a super admin on Main who is not tied to one
     * company. Only this person picks who works as IT, because whoever is
     * picked sees the tasks of every company.
     */
    public function isOwner(User $user): bool
    {
        $account = $this->account($user);

        return $account !== null && $account->isSuperAdmin() && ! $account->isLockedToWorkspace();
    }

    /** The top manager of the company database in use, who is not the owner of everything. */
    public function isCompanyOwner(User $user): bool
    {
        if (! $user->isSuperAdmin() || $this->isOwner($user)) {
            return false;
        }

        // Somebody tied to one company is a top manager there and nowhere else.
        $home = $this->account($user)?->homeWorkspaceId();

        return $home === null || $home === $this->companyHere()[0];
    }

    /** Handlers and the owner: every task of every company, and the buttons on it. */
    public function seesAll(User $user): bool
    {
        return $this->isOwner($user) || $this->isHandler($user);
    }

    /**
     * Who is told about a task nobody has started: the handlers. While nobody
     * is picked, the owner is (and a company's top manager about that
     * company's), so a task never waits where no one looks.
     */
    public function receivesNewTasks(User $user): bool
    {
        return $this->getsNewTasks($user, $this->isHandler($user));
    }

    /** The same rule for a caller that already knows whether this person is a handler. */
    private function getsNewTasks(User $user, bool $isHandler): bool
    {
        if ($isHandler) {
            return true;
        }

        return ($this->isOwner($user) || $this->isCompanyOwner($user)) && $this->handlers()->isEmpty();
    }

    /**
     * The company database in use right now: its number in the list of
     * databases, and its name. Both null when that cannot be told.
     *
     * @return array{0: int|null, 1: string|null}
     */
    public function companyHere(): array
    {
        $key = $this->databaseKey(null);
        if (array_key_exists($key, $this->here)) {
            return $this->here[$key];
        }

        $workspace = null;
        try {
            if (DB::getDefaultConnection() === self::connection()) {
                $workspace = app(WorkspaceManager::class)->ensureMain();
            } else {
                $file = config('database.connections.' . DB::getDefaultConnection() . '.database');
                $workspace = is_string($file) && $file !== ''
                    ? Workspace::query()->where('database', basename($file))->first()
                    : null;
            }
        } catch (Throwable) {
            $workspace = null; // no list of databases here: one company, no name to show
        }

        return $this->here[$key] = $workspace !== null
            ? [(int) $workspace->id, (string) $workspace->name]
            : [null, null];
    }

    /** More than one company database exists, so a row is worth labelling with its company. */
    public function severalCompanies(): bool
    {
        try {
            return Workspace::query()->count() > 1;
        } catch (Throwable) {
            return false;
        }
    }

    /** The company whose tasks this person manages without being IT or the owner; null for anybody else. */
    public function companyManagedBy(User $user): ?int
    {
        return $this->isCompanyOwner($user) ? $this->companyHere()[0] : null;
    }

    public function maySee(User $user, ItTask $task): bool
    {
        $id = $this->idOf($user);

        return ($id > 0 && $task->user_id === $id) || $this->mayAct($user, $task);
    }

    /** Who may start, finish, reject or open this task again. */
    public function mayAct(User $user, ItTask $task): bool
    {
        if ($this->seesAll($user)) {
            return true;
        }

        $company = $this->companyManagedBy($user);

        return $company !== null && $task->workspace_id === $company;
    }

    /** @return Builder<ItTask> */
    public function visibleTo(User $user): Builder
    {
        $query = ItTask::query();
        if ($this->seesAll($user)) {
            return $query;
        }

        $id = $this->idOf($user);
        $company = $this->companyManagedBy($user);

        return $query->where(static function (Builder $own) use ($id, $company): void {
            // 0 is "nobody known": it must never match the tasks kept under 0.
            $id > 0 ? $own->where('user_id', $id) : $own->whereRaw('1 = 0');
            if ($company !== null) {
                $own->orWhere('workspace_id', $company);
            }
        });
    }

    /** @param  User  $account  the person's account on Main */
    public function addHandler(User $account): void
    {
        $id = $this->idOf($account);
        if ($id > 0) {
            ItTaskHandler::query()->firstOrCreate(['user_id' => $id]);
        }
    }

    public function removeHandler(int $accountId): void
    {
        ItTaskHandler::query()->where('user_id', $accountId)->delete();
    }

    // ---- sending and answering ----------------------------------------------

    /** @param  list<int>  $pictureIds  pictures this person uploaded and has not sent yet */
    public function create(User $by, string $description, array $pictureIds = []): ItTask
    {
        $byId = $this->idOf($by);
        abort_if($byId === 0, 403);
        [$company, $companyName] = $this->companyHere();

        return $this->db()->transaction(function () use ($byId, $description, $pictureIds, $company, $companyName): ItTask {
            $task = ItTask::query()->create([
                'user_id' => $byId,
                'description' => trim($description),
                'status' => ItTask::NEW,
                'workspace_id' => $company,
                'workspace_name' => $companyName,
            ]);
            $this->attach($byId, $pictureIds, $task, null);
            $this->happened($task, $byId);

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
        $byId = $this->idOf($by);
        abort_if($byId === 0, 403);

        return $this->db()->transaction(function () use ($byId, $task, $body, $pictureIds): ?ItTaskMessage {
            $body = trim($body);
            $message = ItTaskMessage::query()->create([
                'it_task_id' => $task->id,
                'user_id' => $byId,
                'kind' => ItTaskMessage::REPLY,
                'body' => $body !== '' ? $body : null,
            ]);
            $pictures = $this->attach($byId, $pictureIds, $task, $message);
            if ($body === '' && $pictures === 0) {
                $message->delete();

                return null;
            }
            $this->happened($task, $byId);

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
        $byId = $this->idOf($by);
        if ($byId === 0) {
            return false;
        }

        // A mass update does not pass through the model: put its times on the stored clock here.
        $changes = array_map(
            static fn (mixed $value): mixed => $value instanceof DateTimeInterface ? $task->fromDateTime($value) : $value,
            $changes,
        );

        return $this->db()->transaction(function () use ($byId, $task, $to, $event, $changes, $note): bool {
            $changed = ItTask::query()->whereKey($task->id)->where('status', $task->status)
                ->update(array_merge($changes, ['status' => $to, 'handled_by_user_id' => $byId]));
            if ($changed !== 1) {
                return false;
            }

            ItTaskMessage::query()->create([
                'it_task_id' => $task->id,
                'user_id' => $byId,
                'kind' => ItTaskMessage::STATUS,
                'status' => $event,
                'body' => $note,
            ]);
            $task->refresh();
            $this->happened($task, $byId);

            return true;
        });
    }

    // ---- seen / not seen -------------------------------------------------------

    /** Something happened on the task: it is news for everybody but the person who did it. */
    private function happened(ItTask $task, int $byId): void
    {
        $task->forceFill(['last_activity_at' => now()])->save();
        $this->db()->table('it_task_reads')->where('it_task_id', $task->id)->where('user_id', '!=', $byId)->delete();
        $this->seen($byId, $task);
    }

    public function markSeen(User $by, ItTask $task): void
    {
        $this->seen($this->idOf($by), $task);
    }

    private function seen(int $accountId, ItTask $task): void
    {
        if ($accountId === 0) {
            return;
        }

        $this->db()->table('it_task_reads')->insertOrIgnore([
            'it_task_id' => $task->id,
            'user_id' => $accountId,
            'seen_at' => $task->fromDateTime(now()),
        ]);
    }

    /**
     * Narrows a query to the tasks this person (a Main account id) has not
     * opened since the last thing happened on them.
     *
     * @param  Builder<ItTask>  $query
     * @return Builder<ItTask>
     */
    public function whereNotSeenBy(Builder $query, int $accountId): Builder
    {
        return $query->whereNotExists(static function (QueryBuilder $sub) use ($accountId): void {
            $sub->selectRaw('1')->from('it_task_reads')
                ->whereColumn('it_task_reads.it_task_id', 'it_tasks.id')
                ->where('it_task_reads.user_id', $accountId);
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
        $id = $this->idOf($user);
        $query = ItTask::query();
        if (! $this->isHandler($user)) {
            $id > 0 ? $query->where('user_id', $id) : $query->whereRaw('1 = 0');
        }

        return $this->whereNotSeenBy($query, $id);
    }

    /**
     * The three numbers the bell and the dashboard read.
     *
     * @return array{waiting: int, news: int, answered: int}
     */
    public function countsFor(User $user): array
    {
        $id = $this->idOf($user);
        if ($id === 0) {
            return ['waiting' => 0, 'news' => 0, 'answered' => 0];
        }

        // Asked once: the bell reads these numbers on every page, for everybody.
        $isHandler = $this->isHandler($user);

        $waiting = $this->getsNewTasks($user, $isHandler)
            ? $this->visibleTo($user)->where('status', ItTask::NEW)->count()
            : 0;

        // A task nobody started is already counted in "waiting"; do not say it twice.
        $news = $isHandler
            ? $this->whereNotSeenBy(ItTask::query()->where('user_id', '!=', $id)->where('status', '!=', ItTask::NEW), $id)->count()
            : 0;

        $answered = $this->whereNotSeenBy(ItTask::query()->where('user_id', $id), $id)->count();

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
        $byId = $this->idOf($by);
        abort_if($byId === 0, 403);
        $this->forgetUnsent($byId);

        // The type is read from the picture itself, never taken from the
        // browser's word or the file's name: it is what the picture is served as.
        $info = @getimagesize((string) $file->getRealPath());
        $mime = is_array($info) ? (string) $info['mime'] : '';
        abort_unless(in_array($mime, self::PICTURE_TYPES, true), 422);

        $path = $file->store(self::FOLDER, self::DISK);
        abort_if($path === false, 500);

        return ItTaskFile::query()->create([
            'user_id' => $byId,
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
    private function attach(int $byId, array $ids, ItTask $task, ?ItTaskMessage $message): int
    {
        $ids = array_slice($ids, 0, self::MAX_PICTURES);
        if ($ids === []) {
            return 0;
        }

        return ItTaskFile::query()->whereIn('id', $ids)
            ->where('user_id', $byId)
            ->whereNull('it_task_id')
            ->update(['it_task_id' => $task->id, 'it_task_message_id' => $message?->id]);
    }

    /** Pictures this person added to a form and then never sent, a day or more ago. */
    private function forgetUnsent(int $byId): void
    {
        $old = ItTaskFile::query()
            ->where('user_id', $byId)
            ->whereNull('it_task_id')
            ->where('created_at', '<', (new ItTaskFile())->fromDateTime(now()->subHours(self::UNSENT_HOURS)))
            ->get();

        foreach ($old as $file) {
            Storage::disk(self::DISK)->delete($file->path);
            $file->delete();
        }
    }
}
