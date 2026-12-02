<?php

declare(strict_types=1);

namespace App\Models\Team;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A piece of work the checks found undone, and who was told when.
 *
 * @property int $id
 * @property int $user_id
 * @property string $duty_key
 * @property string $item_key
 * @property string|null $ref
 * @property string $url
 * @property Carbon $first_seen_at
 * @property Carbon $due_at
 * @property Carbon|null $resolved_at
 * @property bool $dropped
 * @property Carbon|null $reminded_at
 * @property Carbon|null $lead_told_at
 * @property Carbon|null $owner_told_at
 */
final class TeamDutyItem extends Model
{
    protected $table = 'team_duty_items';

    protected $fillable = ['user_id', 'duty_key', 'item_key', 'ref', 'url', 'first_seen_at', 'due_at', 'resolved_at', 'dropped', 'reminded_at', 'lead_told_at', 'owner_told_at'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer', 'dropped' => 'boolean',
            'first_seen_at' => 'datetime', 'due_at' => 'datetime', 'resolved_at' => 'datetime',
            'reminded_at' => 'datetime', 'lead_told_at' => 'datetime', 'owner_told_at' => 'datetime',
        ];
    }
}
