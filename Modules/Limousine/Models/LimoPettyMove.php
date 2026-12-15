<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Money on a driver's petty cash account that is neither cash given nor a
 * bill: cash he handed back to the office, or an amount the owner decided not
 * to collect. Never deleted: a wrong one is voided, and stays on record.
 *
 * @property int $id
 * @property int $driver_id
 * @property string $kind
 * @property Carbon|null $date
 * @property float $amount
 * @property string|null $by
 * @property string|null $notes
 * @property int|null $closing_id
 * @property Carbon|null $voided_at
 * @property string|null $voided_by
 */
final class LimoPettyMove extends Model
{
    protected $table = 'limo_petty_moves';

    public const KIND_RETURNED = 'returned';

    public const KIND_WRITTEN_OFF = 'written_off';

    /** @var list<string> */
    protected $fillable = ['driver_id', 'kind', 'date', 'amount', 'by', 'notes', 'closing_id', 'voided_at', 'voided_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'driver_id' => 'integer',
            'closing_id' => 'integer',
            'date' => 'date',
            'amount' => 'float',
            'voided_at' => 'datetime',
        ];
    }
}
