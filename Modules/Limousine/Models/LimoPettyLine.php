<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One paper receipt the driver handed back: what he spent it on, and proof.
 *
 * The categories are the things a driver actually pays for on the road. Not a
 * registry model — a line only means anything inside its advance.
 *
 * @property int $id
 * @property int $advance_id
 * @property Carbon|null $date
 * @property string $category
 * @property string|null $description
 * @property float $amount
 * @property string|null $photo_path
 * @property int|null $car_id
 * @property string|null $vehicle  Label snapshot — survives the car being renamed or sold
 * @property int|null $expense_id  The expense this receipt was scanned as; settling does not write it again
 * @property Carbon|null $locked_at  Set when its petty cash was closed; a locked bill no longer follows edits
 * @property int|null $closing_id
 * @property Carbon|null $not_double_at  A person answered "they are two different bills" when it was listed as entered twice
 * @property string|null $not_double_by
 * @property Carbon|null $double_removed_on  On the bill that stayed: the day its deleted second entry had been entered
 * @property-read LimoExpense|null $expense
 * @property-read LimoPettyAdvance|null $advance
 */
final class LimoPettyLine extends Model
{
    protected $table = 'limo_petty_lines';

    /** @var list<string> */
    protected $fillable = ['advance_id', 'date', 'category', 'description', 'amount', 'photo_path', 'car_id', 'vehicle', 'expense_id', 'locked_at', 'closing_id'];

    /** @var array<string, mixed> */
    protected $attributes = ['category' => 'Fuel', 'amount' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'advance_id' => 'integer',
            'car_id' => 'integer',
            'date' => 'date',
            'amount' => 'float',
            'expense_id' => 'integer',
            'closing_id' => 'integer',
            'locked_at' => 'datetime',
            'not_double_at' => 'datetime',
            'double_removed_on' => 'date',
        ];
    }

    /**
     * @return BelongsTo<LimoPettyAdvance, $this>
     */
    public function advance(): BelongsTo
    {
        return $this->belongsTo(LimoPettyAdvance::class, 'advance_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<LimoExpense, $this>
     */
    public function expense(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(LimoExpense::class, 'expense_id');
    }
}
