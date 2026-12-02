<?php

declare(strict_types=1);

namespace App\Models\Team;

use Illuminate\Database\Eloquent\Model;

/**
 * One checkable duty given to one person.
 *
 * @property int $id
 * @property int $user_id
 * @property string $duty_key
 * @property array<string, mixed>|null $options
 */
final class TeamDuty extends Model
{
    protected $table = 'team_duties';

    protected $fillable = ['user_id', 'duty_key', 'options'];

    protected function casts(): array
    {
        return ['options' => 'array', 'user_id' => 'integer'];
    }
}
