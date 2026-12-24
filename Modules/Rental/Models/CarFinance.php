<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use App\Erp\Security\AccessControl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * How one car the company owns was bought: in cash, or by installments.
 *
 * For installments the owner types four things (who is paid, the monthly
 * payment, the next payment and the last payment) and, when it differs, the
 * amount of the last payment. Everything else is counted from them here: the
 * list of installments, which are paid, how many are left and the balance.
 * Nothing counted is stored, so a corrected date or amount can never leave an
 * old figure behind.
 *
 * An installment is found by its MONTH: a car has one payment a month, and the
 * last one may fall on another day than the others.
 *
 * @property int $id
 * @property int $vehicle_id
 * @property string $kind
 * @property string|null $payee
 * @property float $monthly_amount
 * @property float|null $last_amount
 * @property Carbon|null $first_due_on
 * @property Carbon|null $last_due_on
 * @property Carbon|null $last_reminded_on
 * @property int|null $created_by_user_id
 * @property int|null $updated_by_user_id
 * @property-read Vehicle|null $vehicle
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CarFinancePayment> $payments
 */
final class CarFinance extends Model implements DefinesIrModel
{
    public const MODEL_KEY = AccessControl::CAR_INSTALLMENTS_MODEL;

    public const KIND_CASH = 'cash';

    public const KIND_INSTALLMENTS = 'installments';

    /** Twenty years of monthly payments: no car is financed longer. */
    public const MAX_INSTALLMENTS = 240;

    protected $table = 'rental_car_finances';

    /** @var list<string> */
    protected $fillable = [
        'vehicle_id', 'kind', 'payee', 'monthly_amount', 'last_amount',
        'first_due_on', 'last_due_on', 'last_reminded_on',
        'created_by_user_id', 'updated_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'vehicle_id' => 'integer',
            'monthly_amount' => 'float',
            'last_amount' => 'float',
            'first_due_on' => 'date',
            'last_due_on' => 'date',
            'last_reminded_on' => 'date',
        ];
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    /** @return HasMany<CarFinancePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(CarFinancePayment::class, 'car_finance_id');
    }

    public function isCash(): bool
    {
        return $this->kind === self::KIND_CASH;
    }

    public function isInstallments(): bool
    {
        return $this->kind === self::KIND_INSTALLMENTS;
    }

    /**
     * The dates of the installments between two payments: the same day each
     * month from the first one (the 31st falls on the last day of a shorter
     * month), and the last one on the day typed for it.
     *
     * @return list<Carbon>
     */
    public static function dueDates(Carbon $first, Carbon $last): array
    {
        $first = $first->copy()->startOfDay();
        $last = $last->copy()->startOfDay();
        if ($last->lt($first)) {
            return [];
        }

        $dates = [];
        for ($i = 0; $i < self::MAX_INSTALLMENTS - 1; $i++) {
            $date = $first->copy()->addMonthsNoOverflow($i);
            if ($date->format('Y-m') >= $last->format('Y-m')) {
                break;
            }
            $dates[] = $date;
        }
        $dates[] = $last;

        return $dates;
    }

    /**
     * Every installment the page follows, oldest first, each with the payment
     * that closed it (null while it is not paid).
     *
     * @return list<array{due_on: Carbon, amount: float, payment: CarFinancePayment|null}>
     */
    public function installments(): array
    {
        if (! $this->isInstallments() || $this->first_due_on === null || $this->last_due_on === null) {
            return [];
        }

        $paid = [];
        foreach ($this->payments as $payment) {
            if ($payment->cancelled_at === null) {
                $paid[$payment->due_on->format('Y-m')] = $payment;
            }
        }

        $dates = self::dueDates($this->first_due_on, $this->last_due_on);
        $lastIndex = count($dates) - 1;
        $rows = [];
        foreach ($dates as $i => $date) {
            $rows[] = [
                'due_on' => $date,
                'amount' => $i === $lastIndex && $this->last_amount !== null ? $this->last_amount : $this->monthly_amount,
                'payment' => $paid[$date->format('Y-m')] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * The installments not paid yet, oldest first.
     *
     * @return list<array{due_on: Carbon, amount: float, payment: CarFinancePayment|null}>
     */
    public function unpaid(): array
    {
        return array_values(array_filter($this->installments(), static fn (array $row): bool => $row['payment'] === null));
    }

    /**
     * The installment the Paid button closes: always the oldest one not paid.
     *
     * @return array{due_on: Carbon, amount: float, payment: CarFinancePayment|null}|null
     */
    public function nextDue(): ?array
    {
        return $this->unpaid()[0] ?? null;
    }

    public function paymentsLeft(): int
    {
        return count($this->unpaid());
    }

    /** What is still to pay on this car, in thousandths so nothing is lost to rounding. */
    public function balanceFils(): int
    {
        $fils = 0;
        foreach ($this->unpaid() as $row) {
            $fils += (int) round($row['amount'] * 1000);
        }

        return $fils;
    }

    public function balance(): float
    {
        return $this->balanceFils() / 1000;
    }

    /** Installments whose day has passed and are still not paid. */
    public function lateCount(Carbon $today): int
    {
        $day = $today->toDateString();

        return count(array_filter($this->unpaid(), static fn (array $row): bool => $row['due_on']->toDateString() < $day));
    }

    /** On installments, and the last one is paid. */
    public function isFinished(): bool
    {
        return $this->isInstallments() && $this->installments() !== [] && $this->unpaid() === [];
    }

    /**
     * Registered so the page gets its own tab in Rent A Car. Who may open it is
     * decided in {@see AccessControl}: the owner and the accountant, nobody
     * else. The page itself is hand-written; this list is only what a plain
     * download of the answers carries.
     */
    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: self::MODEL_KEY,
            name: 'Car installments',
            class: self::class,
            table: 'rental_car_finances',
            module: 'rental',
            fields: [
                new FieldDefinition('kind', 'Bought by', 'char', readonly: true, sequence: 10),
                new FieldDefinition('payee', 'Paid to', 'char', readonly: true, sequence: 20),
                new FieldDefinition('monthly_amount', 'Monthly payment', 'float', readonly: true, sequence: 30),
                new FieldDefinition('first_due_on', 'First payment followed', 'date', readonly: true, sequence: 40),
                new FieldDefinition('last_due_on', 'Last payment', 'date', readonly: true, sequence: 50),
            ],
            views: [
                new ViewDefinition('Car installments', 'list', [
                    'columns' => [
                        ['field' => 'kind', 'label' => 'Bought by', 'sortable' => true],
                        ['field' => 'payee', 'label' => 'Paid to', 'sortable' => true],
                        ['field' => 'monthly_amount', 'label' => 'Monthly payment', 'format' => 'money', 'align' => 'right'],
                        ['field' => 'first_due_on', 'label' => 'First payment followed', 'format' => 'date', 'sortable' => true],
                        ['field' => 'last_due_on', 'label' => 'Last payment', 'format' => 'date', 'sortable' => true],
                    ],
                    'default_sort' => [['field' => 'id', 'dir' => 'desc']],
                    'per_page' => 20,
                ]),
            ],
        );
    }
}
