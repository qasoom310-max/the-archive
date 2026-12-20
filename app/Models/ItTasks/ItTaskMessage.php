<?php

declare(strict_types=1);

namespace App\Models\ItTasks;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One line of a task's history: a reply somebody wrote, or a change of status.
 *
 * @property int $id
 * @property int $it_task_id
 * @property int $user_id
 * @property string $kind
 * @property string|null $status
 * @property string|null $body
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read User|null $author
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ItTaskFile> $files
 */
final class ItTaskMessage extends Model
{
    use KeptOnMain;

    public const REPLY = 'reply';
    public const STATUS = 'status';

    protected $table = 'it_task_messages';

    protected $fillable = ['it_task_id', 'user_id', 'kind', 'status', 'body'];

    protected function casts(): array
    {
        return ['it_task_id' => 'integer', 'user_id' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<ItTaskFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(ItTaskFile::class, 'it_task_message_id')->orderBy('id');
    }
}
