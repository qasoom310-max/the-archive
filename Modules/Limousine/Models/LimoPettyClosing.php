<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A driver's petty cash closed on a day: the figures as they stood, and what
 * he carries forward (above zero he holds our cash, below zero we owe him).
 * Everything before it is locked.
 *
 * @property int $id
 * @property int $driver_id
 * @property Carbon|null $closed_at
 * @property string|null $closed_by
 * @property float $opening
 * @property float $given
 * @property float $bills
 * @property float $returned
 * @property float $written_off
 * @property float $carried
 * @property string|null $notes
 * @property Carbon|null $reversed_at
 * @property string|null $reversed_by
 */
final class LimoPettyClosing extends Model
{
    protected $table = 'limo_petty_closings';

    /** @var list<string> */
    protected $fillable = [
        'driver_id', 'closed_at', 'closed_by', 'opening', 'given', 'bills', 'returned',
        'written_off', 'carried', 'notes', 'reversed_at', 'reversed_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'driver_id' => 'integer',
            'closed_at' => 'datetime',
            'reversed_at' => 'datetime',
            'opening' => 'float', 'given' => 'float', 'bills' => 'float',
            'returned' => 'float', 'written_off' => 'float', 'carried' => 'float',
        ];
    }

    public function number(): string
    {
        return 'CL-' . str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }
}
