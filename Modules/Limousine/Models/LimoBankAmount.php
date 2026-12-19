<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What is in the bank, as a person typed it. The system never works this
 * figure out: it does not see the bank. The newest row is the amount in
 * force; the older ones stay, with who typed each and when.
 *
 * @property int $id
 * @property float $amount
 * @property int|null $typed_by_user_id
 * @property Carbon|null $created_at
 * @property-read User|null $typedBy
 */
final class LimoBankAmount extends Model
{
    protected $table = 'limo_bank_amounts';

    /** @var list<string> */
    protected $fillable = ['amount', 'typed_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'typed_by_user_id' => 'integer',
        ];
    }

    /** The amount in force: the one typed last. */
    public static function newest(): ?self
    {
        return self::query()->with('typedBy:id,name')->orderByDesc('id')->first();
    }

    /** Typed today: yesterday's amount is not "in the bank today". */
    public function isFromToday(?Carbon $now = null): bool
    {
        return $this->created_at !== null && $this->created_at->isSameDay($now ?? Carbon::now());
    }

    /** @return BelongsTo<User, $this> */
    public function typedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'typed_by_user_id');
    }
}
