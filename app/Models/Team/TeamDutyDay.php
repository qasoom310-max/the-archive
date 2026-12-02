<?php

declare(strict_types=1);

namespace App\Models\Team;

use Illuminate\Database\Eloquent\Model;

/**
 * One person's day: what they finished on time, late, or left open.
 *
 * @property int $id
 * @property string $date Y-m-d, the company's day
 * @property int $user_id
 * @property int $done_on_time
 * @property int $done_late
 * @property int $open_at_close
 * @property int $escalated
 */
final class TeamDutyDay extends Model
{
    protected $table = 'team_duty_days';

    protected $fillable = ['date', 'user_id', 'done_on_time', 'done_late', 'open_at_close', 'escalated'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'done_on_time' => 'integer', 'done_late' => 'integer', 'open_at_close' => 'integer', 'escalated' => 'integer'];
    }
}
