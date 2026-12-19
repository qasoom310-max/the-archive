<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * "Wait until (day)" for one name on Monday's pay list: the owner's decision
 * not to pay it yet, with the reason. The name is back on the list on that
 * day by itself, or sooner when the owner ends the wait.
 *
 * Changing the day writes a new row and marks the old one ended.
 *
 * @property int $id
 * @property string $payee_kind driver | company | agent
 * @property int|null $driver_id
 * @property int|null $agent_id
 * @property string|null $company_key
 * @property string $payee_name
 * @property Carbon $until the name is back on the list on this day
 * @property string $reason
 * @property float $amount what was waiting for the name when the owner asked to wait
 * @property int|null $held_by_user_id
 * @property Carbon|null $ended_at
 * @property int|null $ended_by_user_id
 * @property Carbon|null $created_at
 * @property-read User|null $heldBy
 */
final class LimoPayWait extends Model
{
    protected $table = 'limo_pay_waits';

    /** @var list<string> */
    protected $fillable = [
        'payee_kind', 'driver_id', 'agent_id', 'company_key', 'payee_name', 'until', 'reason', 'amount', 'held_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'driver_id' => 'integer',
            'agent_id' => 'integer',
            'until' => 'date',
            'amount' => 'float',
            'held_by_user_id' => 'integer',
            'ended_at' => 'datetime',
            'ended_by_user_id' => 'integer',
        ];
    }

    public function payeeKey(): string
    {
        return match ($this->payee_kind) {
            LimoPayout::PAYEE_DRIVER => (string) ($this->driver_id ?? ''),
            LimoPayout::PAYEE_AGENT => (string) ($this->agent_id ?? ''),
            default => (string) ($this->company_key ?? ''),
        };
    }

    /** Still in force: not ended, and its day has not come. */
    public function isActive(?Carbon $now = null): bool
    {
        return $this->ended_at === null && $this->until->copy()->startOfDay()->gt(($now ?? Carbon::now())->copy()->startOfDay());
    }

    /**
     * The waits in force on a day: not ended, their day still ahead.
     *
     * @return Builder<LimoPayWait>
     */
    public static function inForce(?Carbon $now = null): Builder
    {
        return self::query()
            ->whereNull('ended_at')
            ->whereDate('until', '>', ($now ?? Carbon::now())->toDateString());
    }

    /**
     * Every wait written for one name, ended ones included.
     *
     * @return Builder<LimoPayWait>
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
    public function heldBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'held_by_user_id');
    }
}
