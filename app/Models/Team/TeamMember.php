<?php

declare(strict_types=1);

namespace App\Models\Team;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A person on the owner's team page: their lead and when their day closes.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $lead_user_id
 * @property int|null $driver_id
 * @property string $closing_time
 * @property bool $active
 * @property array<string, mixed>|null $meta
 * @property-read User|null $user
 * @property-read User|null $lead
 */
final class TeamMember extends Model
{
    protected $table = 'team_members';

    protected $fillable = ['user_id', 'lead_user_id', 'driver_id', 'closing_time', 'active', 'meta'];

    protected $attributes = ['closing_time' => '18:00', 'active' => true];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'meta' => 'array', 'user_id' => 'integer', 'lead_user_id' => 'integer', 'driver_id' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_user_id');
    }

    /** @return HasMany<TeamDuty, $this> */
    public function duties(): HasMany
    {
        return $this->hasMany(TeamDuty::class, 'user_id', 'user_id');
    }
}
