<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of a website chat. `role` is customer, abdullah or team (a message
 * the ERP posts for the team, e.g. the payment link after approval).
 *
 * @property int $id
 * @property int $chat_id
 * @property string $role
 * @property string $body
 * @property string|null $link
 * @property Carbon|null $created_at
 */
final class AbdullahWebMessage extends Model
{
    public const ROLE_CUSTOMER = 'customer';

    public const ROLE_ABDULLAH = 'abdullah';

    public const ROLE_TEAM = 'team';

    public $timestamps = false;

    protected $table = 'abdullah_web_messages';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['chat_id' => 'integer', 'created_at' => 'datetime'];
    }
}
