<?php

declare(strict_types=1);

use App\Models\Workspace;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * IT Department tasks: ONE list for every company database (the owner,
 * 2026-12-20).
 *
 * The page went live that morning with its tables in every database, so the
 * person who works as IT had to look in each database in turn. From here the
 * tables of the MAIN database are the only ones read: a task remembers which
 * company it came from, and people are known by their account on Main, where
 * every sign-in lives.
 *
 * On Main this adds three columns. In any other database it COPIES the tasks
 * already sent there to Main. Nothing is removed from that database; its own
 * tables are simply no longer read. Safe to run twice: a task is copied once.
 *
 * Times: every company database runs on its own clock (its company timezone)
 * and a stored time carries no clock, so from here IT times are kept in UTC
 * (App\Models\ItTasks\KeptOnMain). The tasks already written, on Main and in
 * each company database, were written on that database's own clock: they are
 * moved to UTC here, once, as each task is taken into the one list.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->onMain()) {
            $this->widenMain();

            return;
        }

        $this->copyToMain();
    }

    public function down(): void
    {
        if (! $this->onMain() || ! Schema::hasTable('it_tasks')) {
            return;
        }

        if (Schema::hasIndex('it_tasks', 'it_tasks_origin_unique')) {
            Schema::table('it_tasks', static function (Blueprint $table): void {
                $table->dropUnique('it_tasks_origin_unique');
            });
        }
        foreach (['origin_id', 'workspace_name', 'workspace_id'] as $column) {
            if (Schema::hasColumn('it_tasks', $column)) {
                Schema::table('it_tasks', static function (Blueprint $table) use ($column): void {
                    if ($column === 'workspace_id') {
                        $table->dropIndex('it_tasks_workspace_id_index');
                    }
                    $table->dropColumn($column);
                });
            }
        }
    }

    private function main(): string
    {
        return Workspace::$landlordConnection;
    }

    private function onMain(): bool
    {
        return DB::getDefaultConnection() === $this->main();
    }

    private function widenMain(): void
    {
        if (! Schema::hasTable('it_tasks')) {
            return;
        }

        Schema::table('it_tasks', static function (Blueprint $table): void {
            // Which company database the task was sent from, and that
            // company's name at the time (so the row can say it at once).
            if (! Schema::hasColumn('it_tasks', 'workspace_id')) {
                $table->unsignedBigInteger('workspace_id')->nullable()->index();
            }
            if (! Schema::hasColumn('it_tasks', 'workspace_name')) {
                $table->string('workspace_name', 190)->nullable();
            }
            // The number the task had in its own database before it was
            // copied here. Empty for a task sent after this change.
            if (! Schema::hasColumn('it_tasks', 'origin_id')) {
                $table->unsignedBigInteger('origin_id')->nullable();
            }
        });

        if (! Schema::hasIndex('it_tasks', 'it_tasks_origin_unique')) {
            Schema::table('it_tasks', static function (Blueprint $table): void {
                $table->unique(['workspace_id', 'origin_id'], 'it_tasks_origin_unique');
            });
        }

        // The tasks already on Main were sent from Main, on Main's own clock.
        // Each one is named and moved to UTC in one step, so a second run
        // (after a failure half way) never moves a time twice: a task that
        // has its company is done. 0 = no list of databases to name it from.
        $mainRow = Schema::hasTable('workspaces') ? DB::table('workspaces')->where('is_main', true)->first() : null;
        $company = $mainRow !== null ? (int) $mainRow->id : 0;
        $name = $mainRow !== null ? (string) $mainRow->name : null;

        foreach (DB::table('it_tasks')->whereNull('workspace_id')->orderBy('id')->get() as $task) {
            DB::transaction(function () use ($task, $company, $name): void {
                DB::table('it_tasks')->where('id', $task->id)->update([
                    'workspace_id' => $company,
                    'workspace_name' => $name,
                    'started_at' => $this->utc($task->started_at),
                    'done_at' => $this->utc($task->done_at),
                    'rejected_at' => $this->utc($task->rejected_at),
                    'last_activity_at' => $this->utc($task->last_activity_at),
                    'created_at' => $this->utc($task->created_at),
                    'updated_at' => $this->utc($task->updated_at),
                ]);

                foreach (['it_task_messages', 'it_task_files'] as $table) {
                    foreach (DB::table($table)->where('it_task_id', $task->id)->get(['id', 'created_at', 'updated_at']) as $row) {
                        DB::table($table)->where('id', $row->id)->update([
                            'created_at' => $this->utc($row->created_at),
                            'updated_at' => $this->utc($row->updated_at),
                        ]);
                    }
                }
                foreach (DB::table('it_task_reads')->where('it_task_id', $task->id)->get(['id', 'seen_at']) as $row) {
                    DB::table('it_task_reads')->where('id', $row->id)->update(['seen_at' => $this->utc($row->seen_at)]);
                }
            });
        }
    }

    /**
     * A stored time, moved from the clock of the database in use (its company
     * timezone, already in force when a migration runs here) to UTC.
     */
    private function utc(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return Carbon::parse($value, date_default_timezone_get())->utc()->format('Y-m-d H:i:s');
    }

    /**
     * Copies this (company) database's tasks to Main, with their replies,
     * pictures and "seen" marks. People are matched by email, the way the
     * sign-in matches them; someone with no account on Main is kept as
     * "nobody known" (0), and the screens show "Removed account". Times go
     * from this database's clock to UTC.
     *
     * @return int how many tasks were copied by this run
     */
    public function copyToMain(): int
    {
        if (! Schema::hasTable('it_tasks') || DB::table('it_tasks')->count() === 0) {
            return 0; // nothing was sent here (also every brand-new database)
        }

        $main = DB::connection($this->main());
        $mainSchema = Schema::connection($this->main());
        if (! $mainSchema->hasColumn('it_tasks', 'origin_id')) {
            // Never finish quietly with tasks left behind: fail, so the next
            // run tries again once Main has its columns.
            throw new RuntimeException('IT tasks: Main has not been updated yet, so this database\'s tasks cannot be copied.');
        }

        $file = (string) config('database.connections.' . DB::getDefaultConnection() . '.database');
        $workspace = $main->table('workspaces')->where('database', basename($file))->first();
        if ($workspace === null) {
            throw new RuntimeException('IT tasks: cannot tell which company database this is, so its tasks were not copied.');
        }
        $workspaceId = (int) $workspace->id;

        // This database's people → their accounts on Main, by email. Compared
        // in lower case: Main's database does not tell "A@x" from "a@x".
        $emails = DB::table('users')->whereNotNull('email')->pluck('email', 'id')
            ->map(static fn (mixed $email): string => mb_strtolower((string) $email));
        $mainIds = $emails->isEmpty()
            ? collect()
            : $main->table('users')->whereIn('email', $emails->values()->unique()->all())->pluck('id', 'email')
                ->mapWithKeys(static fn (mixed $id, mixed $email): array => [mb_strtolower((string) $email) => (int) $id]);
        $person = static function (mixed $localId) use ($emails, $mainIds): int {
            $email = $localId !== null ? $emails->get((int) $localId) : null;

            return $email !== null ? (int) ($mainIds->get($email) ?? 0) : 0;
        };

        $copied = 0;
        foreach (DB::table('it_tasks')->orderBy('id')->get() as $task) {
            $already = $main->table('it_tasks')->where('workspace_id', $workspaceId)->where('origin_id', (int) $task->id)->exists();
            if ($already) {
                continue;
            }

            $main->transaction(function () use ($main, $task, $workspace, $workspaceId, $person): void {
                $newTaskId = (int) $main->table('it_tasks')->insertGetId([
                    'user_id' => $person($task->user_id),
                    'description' => $task->description,
                    'status' => $task->status,
                    'reject_reason' => $task->reject_reason,
                    'handled_by_user_id' => $task->handled_by_user_id !== null ? $person($task->handled_by_user_id) : null,
                    'started_at' => $this->utc($task->started_at),
                    'done_at' => $this->utc($task->done_at),
                    'rejected_at' => $this->utc($task->rejected_at),
                    'last_activity_at' => $this->utc($task->last_activity_at),
                    'created_at' => $this->utc($task->created_at),
                    'updated_at' => $this->utc($task->updated_at),
                    'workspace_id' => $workspaceId,
                    'workspace_name' => (string) $workspace->name,
                    'origin_id' => (int) $task->id,
                ]);

                $messageIds = [];
                foreach (DB::table('it_task_messages')->where('it_task_id', $task->id)->orderBy('id')->get() as $message) {
                    $messageIds[(int) $message->id] = (int) $main->table('it_task_messages')->insertGetId([
                        'it_task_id' => $newTaskId,
                        'user_id' => $person($message->user_id),
                        'kind' => $message->kind,
                        'status' => $message->status,
                        'body' => $message->body,
                        'created_at' => $this->utc($message->created_at),
                        'updated_at' => $this->utc($message->updated_at),
                    ]);
                }

                // The picture files themselves stay where they are: the
                // private disk is shared by every database.
                foreach (DB::table('it_task_files')->where('it_task_id', $task->id)->orderBy('id')->get() as $picture) {
                    $main->table('it_task_files')->insert([
                        'it_task_id' => $newTaskId,
                        'it_task_message_id' => $picture->it_task_message_id !== null
                            ? ($messageIds[(int) $picture->it_task_message_id] ?? null)
                            : null,
                        'user_id' => $person($picture->user_id),
                        'path' => $picture->path,
                        'mime' => $picture->mime,
                        'size' => $picture->size,
                        'created_at' => $this->utc($picture->created_at),
                        'updated_at' => $this->utc($picture->updated_at),
                    ]);
                }

                foreach (DB::table('it_task_reads')->where('it_task_id', $task->id)->get() as $seen) {
                    $who = $person($seen->user_id);
                    if ($who > 0) {
                        $main->table('it_task_reads')->insertOrIgnore([
                            'it_task_id' => $newTaskId,
                            'user_id' => $who,
                            'seen_at' => $this->utc($seen->seen_at),
                        ]);
                    }
                }
            });
            $copied++;
        }

        return $copied;
    }
};
