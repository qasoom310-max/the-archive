<?php

declare(strict_types=1);

namespace App\Models\ItTasks;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A picture on a task or on a reply. It is uploaded first (no task yet) and
 * joined to the task or reply when that is sent.
 *
 * @property int $id
 * @property int|null $it_task_id
 * @property int|null $it_task_message_id
 * @property int $user_id
 * @property string $path
 * @property string $mime
 * @property int $size
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read ItTask|null $task
 */
final class ItTaskFile extends Model
{
    use KeptOnMain;

    protected $table = 'it_task_files';

    protected $fillable = ['it_task_id', 'it_task_message_id', 'user_id', 'path', 'mime', 'size'];

    protected function casts(): array
    {
        return ['it_task_id' => 'integer', 'it_task_message_id' => 'integer', 'user_id' => 'integer', 'size' => 'integer'];
    }

    /** @return BelongsTo<ItTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(ItTask::class, 'it_task_id');
    }
}
