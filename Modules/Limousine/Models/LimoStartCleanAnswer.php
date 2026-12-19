<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One "Start clean" answer for one name: all paid, still waiting an amount,
 * or not sure yet. Kept with who answered and when. Answering again does not
 * change the old row: it is marked as replaced and a new one is written.
 *
 * @property int $id
 * @property string $payee_kind
 * @property int|null $driver_id
 * @property int|null $agent_id
 * @property string|null $company_key
 * @property string $payee_name
 * @property string $answer all_paid | still_waiting | not_sure
 * @property float $system_amount what the system showed when the answer was given
 * @property int $system_trips
 * @property float|null $still_waiting
 * @property int|null $payout_id the "paid before the list started" row this answer wrote
 * @property int|null $answered_by_user_id
 * @property Carbon|null $withdrawn_at
 * @property int|null $withdrawn_by_user_id
 * @property Carbon|null $created_at
 * @property-read User|null $answeredBy
 * @property-read LimoPayout|null $payout
 */
final class LimoStartCleanAnswer extends Model
{
    protected $table = 'limo_start_clean_answers';

    public const ALL_PAID = 'all_paid';

    public const STILL_WAITING = 'still_waiting';

    public const NOT_SURE = 'not_sure';

    /** @var list<string> */
    protected $fillable = [
        'payee_kind', 'driver_id', 'agent_id', 'company_key', 'payee_name', 'answer',
        'system_amount', 'system_trips', 'still_waiting', 'payout_id', 'answered_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'driver_id' => 'integer',
            'agent_id' => 'integer',
            'system_amount' => 'float',
            'system_trips' => 'integer',
            'still_waiting' => 'float',
            'payout_id' => 'integer',
            'answered_by_user_id' => 'integer',
            'withdrawn_at' => 'datetime',
            'withdrawn_by_user_id' => 'integer',
        ];
    }

    /** A settled answer; "not sure" is asked again. */
    public function isFinal(): bool
    {
        return in_array($this->answer, [self::ALL_PAID, self::STILL_WAITING], true);
    }

    public function payeeKey(): string
    {
        return match ($this->payee_kind) {
            LimoPayout::PAYEE_DRIVER => (string) ($this->driver_id ?? ''),
            LimoPayout::PAYEE_AGENT => (string) ($this->agent_id ?? ''),
            default => (string) ($this->company_key ?? ''),
        };
    }

    /**
     * Every answer given for one name, replaced ones included.
     *
     * @return Builder<LimoStartCleanAnswer>
     */
    public static function forPayee(string $kind, string $key): Builder
    {
        $query = self::query()->where('payee_kind', $kind);

        return match ($kind) {
            LimoPayout::PAYEE_DRIVER => $query->where('driver_id', (int) $key),
            LimoPayout::PAYEE_AGENT => $query->where('agent_id', (int) $key),
            default => $query->where('company_key', $key),
        };
    }

    /** @return BelongsTo<User, $this> */
    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by_user_id');
    }

    /** @return BelongsTo<LimoPayout, $this> */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(LimoPayout::class, 'payout_id');
    }
}
