<?php

declare(strict_types=1);

namespace App\Models\ItTasks;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person who works as IT in this database: sees every task and may answer,
 * start, finish or reject it. Chosen by the owner on the tasks page.
 *
 * @property int $id
 * @property int $user_id
 * @property-read User|null $user
 */
final class ItTaskHandler extends Model
{
    use KeptOnMain;

    protected $table = 'it_task_handlers';

    protected $fillable = ['user_id'];

    protected function casts(): array
    {
        return ['user_id' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
