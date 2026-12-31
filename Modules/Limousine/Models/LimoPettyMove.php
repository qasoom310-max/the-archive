<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Money on a driver's petty cash account that is neither cash given nor a
 * bill: cash he handed back to the office, an amount the owner decided not
 * to collect, or his OPENING BALANCE: what stood between him and the office
 * on the day before the account started here. Never deleted: a wrong one is
 * voided, and stays on record.
 *
 * `amount` is always above zero; the kind says which way it counts
 * ({@see effect()}). Only "he held our cash" RAISES what the driver holds.
 * An opening balance is not office cash: nothing was handed over on that day.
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

    /** Opening balance: he held our cash before the account started here. */
    public const KIND_OPENING_HELD = 'opening_held';

    /** Opening balance: we owed him before the account started here. */
    public const KIND_OPENING_OWED = 'opening_owed';

    /** @var list<string> */
    public const OPENING_KINDS = [self::KIND_OPENING_HELD, self::KIND_OPENING_OWED];

    public function isOpening(): bool
    {
        return in_array($this->kind, self::OPENING_KINDS, true);
    }

    /** What this entry does to what the driver holds: above zero raises it, below zero lowers it. */
    public function effect(): float
    {
        return self::effectOf((string) $this->kind, (float) $this->amount);
    }

    public static function effectOf(string $kind, float $amount): float
    {
        return $kind === self::KIND_OPENING_HELD ? $amount : -$amount;
    }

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
