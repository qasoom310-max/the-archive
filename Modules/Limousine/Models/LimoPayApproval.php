<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One yes from the owner on Monday's pay list: when, for which pay day, how
 * many names and how much, and what was in the bank that day. The names and
 * their trips are in {@see LimoPayApprovalName}.
 *
 * @property int $id
 * @property Carbon $pay_day
 * @property float $total
 * @property int $names
 * @property float|null $bank_amount null: nobody had typed the bank amount that day
 * @property int|null $approved_by_user_id
 * @property Carbon|null $created_at
 * @property-read User|null $approvedBy
 * @property-read \Illuminate\Database\Eloquent\Collection<int, LimoPayApprovalName> $payees
 */
final class LimoPayApproval extends Model
{
    protected $table = 'limo_pay_approvals';

    /** @var list<string> */
    protected $fillable = ['pay_day', 'total', 'names', 'bank_amount', 'approved_by_user_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pay_day' => 'date',
            'total' => 'float',
            'names' => 'integer',
            'bank_amount' => 'float',
            'approved_by_user_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /** @return HasMany<LimoPayApprovalName, $this> */
    public function payees(): HasMany
    {
        return $this->hasMany(LimoPayApprovalName::class, 'approval_id');
    }
}
