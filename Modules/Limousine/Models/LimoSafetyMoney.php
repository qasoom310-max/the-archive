<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Safety money: what the owner decided never to count as free to spend. The
 * newest row is the amount in force; the older ones stay, with who set each
 * and when.
 *
 * @property int $id
 * @property float $amount
 * @property int|null $set_by_user_id
 * @property Carbon|null $created_at
 * @property-read User|null $setBy
 */
final class LimoSafetyMoney extends Model
{
    protected $table = 'limo_safety_money';

    /** @var list<string> */
    protected $fillable = ['amount', 'set_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'set_by_user_id' => 'integer',
        ];
    }

    /** The amount in force: the one set last. Null: the owner has never set one. */
    public static function newest(): ?self
    {
        return self::query()->orderByDesc('id')->first();
    }

    /** @return BelongsTo<User, $this> */
    public function setBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by_user_id');
    }
}
