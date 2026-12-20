<?php

declare(strict_types=1);

namespace App\Models\ItTasks;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One request the team sent to IT: what is needed, and where it stands.
 *
 * @property int $id
 * @property int $user_id the sender's account on Main (0: no longer known)
 * @property int|null $workspace_id the company database it was sent from
 * @property string|null $workspace_name that company's name when it was sent
 * @property int|null $origin_id its number in that database, for a task copied to Main
 * @property string $description
 * @property string $status
 * @property string|null $reject_reason
 * @property int|null $handled_by_user_id
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $done_at
 * @property \Illuminate\Support\Carbon|null $rejected_at
 * @property \Illuminate\Support\Carbon|null $last_activity_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read User|null $requester
 * @property-read User|null $handler
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ItTaskMessage> $messages
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ItTaskFile> $files
 */
final class ItTask extends Model
{
    use KeptOnMain;

    public const NEW = 'new';
    public const ACTIVE = 'active';
    public const DONE = 'done';
    public const REJECTED = 'rejected';

    /** Still on IT's list. */
    public const OPEN = [self::NEW, self::ACTIVE];

    protected $table = 'it_tasks';

    protected $fillable = [
        'user_id', 'description', 'status', 'reject_reason', 'handled_by_user_id',
        'started_at', 'done_at', 'rejected_at', 'last_activity_at',
        'workspace_id', 'workspace_name',
    ];

    protected $attributes = ['status' => self::NEW];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'handled_by_user_id' => 'integer',
            'workspace_id' => 'integer',
            'origin_id' => 'integer',
            'started_at' => 'datetime',
            'done_at' => 'datetime',
            'rejected_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by_user_id');
    }

    /** @return HasMany<ItTaskMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ItTaskMessage::class, 'it_task_id')->orderBy('id');
    }

    /**
     * The pictures sent with the task itself (a reply keeps its own).
     *
     * @return HasMany<ItTaskFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(ItTaskFile::class, 'it_task_id')->whereNull('it_task_message_id')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** The status in words, as every screen and message shows it. */
    public function statusLabel(): string
    {
        return (string) match ($this->status) {
            self::NEW => __('Not started'),
            self::ACTIVE => __('Active'),
            self::DONE => __('Done'),
            self::REJECTED => __('Rejected'),
            default => $this->status,
        };
    }
}
