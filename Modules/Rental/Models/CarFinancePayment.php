<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One installment of a car marked paid: the amount, the day it left the bank,
 * the bank's transaction number, and who confirmed it and when.
 *
 * A payment taken back is kept and marked cancelled, never deleted, so the
 * statement of a car always shows what was pressed.
 *
 * @property int $id
 * @property int $car_finance_id
 * @property Carbon $due_on
 * @property float $amount
 * @property Carbon $paid_on
 * @property string $transaction_no
 * @property int|null $confirmed_by_user_id
 * @property Carbon $confirmed_at
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by_user_id
 * @property-read CarFinance|null $finance
 * @property-read User|null $confirmedBy
 * @property-read User|null $cancelledBy
 */
final class CarFinancePayment extends Model
{
    protected $table = 'rental_car_finance_payments';

    /** @var list<string> */
    protected $fillable = [
        'car_finance_id', 'due_on', 'amount', 'paid_on', 'transaction_no',
        'confirmed_by_user_id', 'confirmed_at', 'cancelled_at', 'cancelled_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'car_finance_id' => 'integer',
            'due_on' => 'date',
            'amount' => 'float',
            'paid_on' => 'date',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<CarFinance, $this> */
    public function finance(): BelongsTo
    {
        return $this->belongsTo(CarFinance::class, 'car_finance_id');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }
}
