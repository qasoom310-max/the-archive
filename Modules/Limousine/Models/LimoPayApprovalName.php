<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One name inside one yes ({@see LimoPayApproval}): the lines the owner saw
 * for it, what was left to pay on each and what the whole trip was worth.
 * A line that is not here, or the part of a line above what was seen, came
 * after the yes and waits for the next one.
 *
 * Taken back for this name when the owner asks to wait: the row stays, marked.
 *
 * @property int $id
 * @property int $approval_id
 * @property string $payee_kind driver | company | agent
 * @property int|null $driver_id
 * @property int|null $agent_id
 * @property string|null $company_key
 * @property string $payee_name the name as it read at the yes
 * @property float $amount what this yes added for the name
 * @property int $trips
 * @property float $owed everything owed to the name at the yes, what an earlier yes covered included
 * @property float $paid_before all that had been paid to the name by then
 * @property array<string, array{left: int, full: int}> $lines line id ("t12", "rest") => thousandths of a dinar: left to pay on it then, and the whole trip's worth then
 * @property Carbon|null $withdrawn_at
 * @property int|null $withdrawn_by_user_id
 * @property Carbon|null $created_at
 * @property-read LimoPayApproval|null $approval
 */
final class LimoPayApprovalName extends Model
{
    protected $table = 'limo_pay_approval_names';

    /** @var list<string> */
    protected $fillable = [
        'approval_id', 'payee_kind', 'driver_id', 'agent_id', 'company_key', 'payee_name', 'amount', 'trips', 'owed', 'paid_before', 'lines',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'approval_id' => 'integer',
            'driver_id' => 'integer',
            'agent_id' => 'integer',
            'amount' => 'float',
            'trips' => 'integer',
            'owed' => 'float',
            'paid_before' => 'float',
            'lines' => 'array',
            'withdrawn_at' => 'datetime',
            'withdrawn_by_user_id' => 'integer',
        ];
    }

    /** The name's key within its kind: a driver or agent id, or a company key. */
    public function payeeKey(): string
    {
        return match ($this->payee_kind) {
            LimoPayout::PAYEE_DRIVER => (string) ($this->driver_id ?? ''),
            LimoPayout::PAYEE_AGENT => (string) ($this->agent_id ?? ''),
            default => (string) ($this->company_key ?? ''),
        };
    }

    /**
     * Every yes given for one name, the ones taken back included.
     *
     * @return Builder<LimoPayApprovalName>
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

    /** @return BelongsTo<LimoPayApproval, $this> */
    public function approval(): BelongsTo
    {
        return $this->belongsTo(LimoPayApproval::class, 'approval_id');
    }
}
