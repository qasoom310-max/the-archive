<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Contracts\TakesCouponCredit;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * A rental order: a customer takes a vehicle for a date range at a chosen
 * rate. The state machine (draft → active → closed, or cancelled) keeps the
 * vehicle's availability in sync, and the stored totals feed the dashboard.
 *
 * @property int $id
 * @property string|null $reference
 * @property int|null $customer_id
 * @property int|null $vehicle_id
 * @property int|null $driver_id
 * @property int|null $branch_id
 * @property Carbon|null $start_date
 * @property Carbon|null $end_date
 * @property Carbon|null $order_date
 * @property string|null $phone
 * @property string|null $additional_driver
 * @property string|null $additional_driver_license
 * @property int|null $pickup_mileage
 * @property string|null $hired_time
 * @property string $rate_type
 * @property float $rate
 * @property int $days
 * @property float $subtotal
 * @property float $discount
 * @property float $vat_rate
 * @property float $vat_amount
 * @property bool $delivery
 * @property bool $pickup
 * @property string|null $delivery_location
 * @property float $delivery_charges
 * @property bool $delivery_taxed  delivery/pick-up charges carry VAT (orders made from 2026-12-06); older orders keep them untaxed
 * @property float $deposit
 * @property float $deposit_received  how much of the deposit was actually handed over (kept apart from the advance: it is not income)
 * @property Carbon|null $deposit_received_at
 * @property string|null $deposit_received_method
 * @property int|null $deposit_received_by_user_id
 * @property string $deposit_status
 * @property float $deposit_deducted
 * @property string|null $deposit_reason
 * @property array<int, string>|null $deposit_images
 * @property int|null $deposit_resolved_by_user_id
 * @property Carbon|null $deposit_resolved_at
 * @property float $total
 * @property float $outside_cost
 * @property float $advance_amount
 * @property float $balance
 * @property string|null $payment_type
 * @property string $state
 * @property string $payment_status
 * @property bool $payment_confirmed
 * @property int|null $confirmed_by_user_id
 * @property Carbon|null $confirmed_at
 * @property int|null $created_by_user_id
 * @property Carbon|null $agreement_emailed_at
 * @property string|null $notes
 * @property string|null $cpr_image_path
 * @property string|null $license_image_path
 * @property int|null $handover_km
 * @property string|null $handover_fuel
 * @property string|null $handover_notes
 * @property string|null $handover_video_url
 * @property Carbon|null $started_at
 * @property int|null $return_km
 * @property string|null $return_fuel
 * @property float $fuel_charge
 * @property float $extra_charge
 * @property string|null $extra_charge_note
 * @property bool $has_damage
 * @property string|null $damage_notes
 * @property string|null $damage_video_url
 * @property Carbon|null $returned_at
 * @property Carbon|null $fines_checked_at
 * @property float $fines_amount
 * @property string|null $fines_notes
 * @property int|null $fines_checked_by_user_id
 * @property string|null $return_video_url
 * @property-read RentalCustomer|null $customer
 * @property-read Vehicle|null $vehicle
 * @property-read Driver|null $driver
 * @property-read Branch|null $branch
 * @property Carbon|null $updated_at
 */
final class RentalOrder extends Model implements DefinesIrModel, TakesCouponCredit
{
    use \App\Models\Concerns\HasReference;

    protected $table = 'rental_orders';

    public const STATE_DRAFT = 'draft';

    public const STATE_ACTIVE = 'active';

    public const STATE_CLOSED = 'closed';

    public const STATE_CANCELLED = 'cancelled';

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_PARTIAL = 'partial';

    public const PAYMENT_PAID = 'paid';

    /** Flat VAT applied to rental orders (Bahrain), editable per order. */
    public const DEFAULT_VAT_RATE = 10.0;

    /** Flat delivery fee charged when the Delivery option is ticked (BHD). */
    /** Flat fee to deliver the car to the customer (drop-off). */
    public const DELIVERY_FEE = 5.0;

    /** Flat fee to collect the car back from the customer (pick-up). */
    public const PICKUP_FEE = 5.0;

    /** Flat service fee added on top of a fuel-shortfall charge at return (BHD). */
    public const FUEL_SERVICE_FEE = 1.0;

    /**
     * The most a fuel charge can be. A full tank costs a fraction of this, so
     * a larger figure is a typing slip: on 9 Nov 2026 an odometer reading
     * typed into this box billed a customer 121,923 BD for petrol.
     */
    public const FUEL_CHARGE_MAX = 200.0;

    /** Security deposit is held this many days after return before it's settled. */
    public const DEPOSIT_HOLD_DAYS = 14;

    /** Deposit settlement states. */
    public const DEPOSIT_HELD = 'held';

    public const DEPOSIT_REFUNDED = 'refunded';

    public const DEPOSIT_PARTIAL = 'partial';

    public const DEPOSIT_FORFEITED = 'forfeited';

    /** @var list<string> */
    protected $fillable = [
        'reference', 'order_date', 'customer_id', 'phone', 'vehicle_id', 'pickup_mileage',
        'driver_id', 'additional_driver', 'additional_driver_license', 'branch_id',
        'start_date', 'end_date', 'hired_time', 'return_time', 'return_location', 'rate_type', 'rate', 'days', 'subtotal',
        'discount', 'vat_rate', 'vat_amount', 'delivery', 'pickup', 'delivery_location', 'delivery_charges', 'deposit', 'total', 'outside_cost',
        'deposit_status', 'deposit_deducted', 'deposit_reason', 'deposit_images', 'deposit_resolved_by_user_id', 'deposit_resolved_at',
        'advance_amount', 'balance', 'payment_type', 'state', 'payment_status',
        'payment_confirmed', 'confirmed_by_user_id', 'confirmed_at', 'created_by_user_id', 'agreement_emailed_at', 'notes',
        'cpr_image_path', 'license_image_path',
        'handover_km', 'handover_fuel', 'handover_notes', 'handover_video_url', 'started_at',
        'return_km', 'return_fuel', 'fuel_charge', 'extra_charge', 'extra_charge_note', 'has_damage', 'damage_notes', 'damage_video_url', 'returned_at', 'return_video_url',
        'fines_checked_at', 'fines_amount', 'fines_notes', 'fines_checked_by_user_id',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'rate_type' => 'daily',
        'rate' => 0,
        'days' => 0,
        'subtotal' => 0,
        'discount' => 0,
        'vat_rate' => self::DEFAULT_VAT_RATE,
        'vat_amount' => 0,
        'delivery' => false,
        'pickup' => false,
        'delivery_charges' => 0,
        // New orders tax delivery (2026-12-06); rows already in the database default to false.
        'delivery_taxed' => true,
        'deposit' => 0,
        'deposit_status' => self::DEPOSIT_HELD,
        'deposit_deducted' => 0,
        'total' => 0,
        'advance_amount' => 0,
        'balance' => 0,
        'state' => self::STATE_DRAFT,
        'payment_status' => self::PAYMENT_UNPAID,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'vehicle_id' => 'integer',
            'driver_id' => 'integer',
            'branch_id' => 'integer',
            'order_date' => 'date',
            'start_date' => 'date',
            'end_date' => 'date',
            'pickup_mileage' => 'integer',
            'rate' => 'float',
            'days' => 'integer',
            'subtotal' => 'float',
            'discount' => 'float',
            'vat_rate' => 'float',
            'vat_amount' => 'float',
            'delivery' => 'boolean',
            'pickup' => 'boolean',
            'delivery_charges' => 'float',
            'delivery_taxed' => 'boolean',
            'deposit' => 'float',
            'deposit_received' => 'float',
            'deposit_received_at' => 'datetime',
            'deposit_received_by_user_id' => 'integer',
            'deposit_deducted' => 'float',
            'deposit_images' => 'array',
            'deposit_resolved_by_user_id' => 'integer',
            'deposit_resolved_at' => 'datetime',
            'total' => 'float',
            'outside_cost' => 'float',
            'advance_amount' => 'float',
            'balance' => 'float',
            'handover_km' => 'integer',
            'started_at' => 'datetime',
            'return_km' => 'integer',
            'fuel_charge' => 'float',
            'extra_charge' => 'float',
            'has_damage' => 'boolean',
            'returned_at' => 'datetime',
            'fines_checked_at' => 'datetime',
            'fines_amount' => 'float',
            'fines_checked_by_user_id' => 'integer',
            'payment_confirmed' => 'boolean',
            'confirmed_by_user_id' => 'integer',
            'confirmed_at' => 'datetime',
            'created_by_user_id' => 'integer',
            'agreement_emailed_at' => 'datetime',
        ];
    }

    public function referencePrefix(): string
    {
        return 'RO';
    }

    /**
     * @return BelongsTo<RentalCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(RentalCustomer::class, 'customer_id');
    }

    /**
     * The invoice(s) raised for this order (createInvoice() keeps it to one; the
     * VAT return reads the earliest issue date as the order's tax date).
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<RentalInvoice, $this>
     */
    public function invoices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RentalInvoice::class, 'order_id');
    }

    /**
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    /**
     * @return BelongsTo<Driver, $this>
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /** Number of days the vehicle is out (minimum 1). */
    public function durationDays(): int
    {
        if (! $this->start_date instanceof Carbon || ! $this->end_date instanceof Carbon) {
            return 0;
        }

        return max(1, (int) $this->start_date->diffInDays($this->end_date));
    }

    /** Billable units for the chosen rate type (days / weeks / months). */
    public function billableUnits(): int
    {
        $days = $this->durationDays();

        return match ($this->rate_type) {
            'weekly' => (int) ceil($days / 7),
            'monthly' => (int) ceil($days / 30),
            default => $days,
        };
    }

    /**
     * Recompute the whole money column from the current inputs:
     * Amount (subtotal) → less Discount → + VAT (vat_rate %) → + delivery =
     * Net Total; Balance = Net Total − Advance.
     */
    /* ── Credit (see TakesCouponCredit) ─────────────────────────────────── */

    public function couponBalanceDue(): float
    {
        return round(max(0.0, $this->total - $this->advance_amount), 3);
    }

    /**
     * Credit lands on the advance, the same field a cash payment lands on, so
     * the balance and the payment status settle through recalcTotals() exactly
     * as they would for money over the counter.
     */
    public function applyCouponCredit(float $amount): void
    {
        $this->paymentKind = RentalOrderPayment::KIND_CREDIT;
        $this->paymentMethod = 'coupon';
        $this->advance_amount = round($this->advance_amount + $amount, 3);
        $this->recalcTotals();
        $this->save();
    }

    public function couponReference(): string
    {
        return (string) ($this->reference ?? '');
    }

    public function recalcTotals(): void
    {
        $this->days = $this->durationDays();
        $this->subtotal = round($this->rate * $this->billableUnits(), 3);

        // Drop-off and pick-up are two independent flat fees, each when ticked.
        $this->delivery_charges = ($this->delivery ? self::DELIVERY_FEE : 0.0)
            + ($this->pickup ? self::PICKUP_FEE : 0.0);

        // VAT is on the rental net of discount plus any extra charge (an extra
        // day, a fee…), and on the drop-off / pick-up charge for orders made
        // from 2026-12-06: delivering the hired car is part of the rental, one
        // standard-rated supply under the NBR rules. Orders made before keep
        // delivery untaxed as they were invoiced (2026-11-03 → 2026-12-06 rule).
        $taxable = max(0.0, $this->subtotal - $this->discount) + max(0.0, $this->extra_charge);
        $untaxedDelivery = $this->delivery_charges;
        if ($this->delivery_taxed) {
            $taxable += $this->delivery_charges;
            $untaxedDelivery = 0.0;
        }
        $this->vat_amount = round($taxable * ($this->vat_rate / 100), 3);
        // Fuel-shortfall charge (amount + flat service fee) is billed at return.
        $this->total = round($taxable + $this->vat_amount + $untaxedDelivery + $this->fuelChargeTotal(), 3);
        $this->balance = round(max(0.0, $this->total - $this->advance_amount), 3);

        // Payment status follows the money: a full advance pays it, part of it is
        // partial, none is unpaid. A confirmation can't survive losing full payment.
        $this->payment_status = match (true) {
            $this->total <= 0.0 || $this->advance_amount >= $this->total => self::PAYMENT_PAID,
            $this->advance_amount > 0.0 => self::PAYMENT_PARTIAL,
            default => self::PAYMENT_UNPAID,
        };
        if ($this->payment_status !== self::PAYMENT_PAID) {
            $this->payment_confirmed = false;
            $this->confirmed_by_user_id = null;
            $this->confirmed_at = null;
        }
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    /**
     * The staff member who first created the order.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Revenue this booking earned us: the customer total minus what we paid the
     * outside vendor for it (0 for owned cars). This is the figure used in the
     * Sales/revenue reports — the markup, not the gross.
     */
    public function netRevenue(): float
    {
        return (float) $this->total - (float) $this->outside_cost;
    }

    /**
     * Accountant / super-admin confirms the money was actually received. Only
     * meaningful once the order is fully paid (authorisation is enforced by the
     * caller / form).
     */
    public function confirmPayment(User $by): void
    {
        if ($this->payment_status !== self::PAYMENT_PAID) {
            return;
        }

        $this->payment_confirmed = true;
        $this->confirmed_by_user_id = (int) $by->getKey();
        $this->confirmed_at = Carbon::now();
        $this->save();
    }

    /** Revoke a confirmation (e.g. the money didn't actually clear). */
    public function unconfirmPayment(): void
    {
        $this->payment_confirmed = false;
        $this->confirmed_by_user_id = null;
        $this->confirmed_at = null;
        $this->save();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function depositResolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deposit_resolved_by_user_id');
    }

    /**
     * How much of the deposit the customer has handed over (online or at the
     * counter). Never counted as income: it sits apart from advance_amount.
     */
    public function depositReceivedAmount(): float
    {
        return round(max(0.0, (float) ($this->deposit_received ?? 0.0)), 3);
    }

    /** The part of the deposit still to be collected (0 when none is set or all of it is in). */
    public function depositOutstanding(): float
    {
        if ($this->deposit_status !== self::DEPOSIT_HELD) {
            return 0.0;
        }

        return round(max(0.0, (float) $this->deposit - $this->depositReceivedAmount()), 3);
    }

    /** The whole deposit is in. */
    public function depositIsReceived(): bool
    {
        return $this->deposit > 0 && $this->depositReceivedAmount() + 0.0005 >= (float) $this->deposit;
    }

    /**
     * Record deposit money handed over. Capped at what is still outstanding,
     * so a deposit is never taken twice. Does not save: the caller saves, so
     * a link payment can land rental money and deposit in one write.
     * Returns the amount actually recorded.
     */
    public function receiveDeposit(float $amount, string $method, ?int $byUserId = null, ?Carbon $at = null): float
    {
        $amount = round(min(max(0.0, $amount), $this->depositOutstanding()), 3);
        if ($amount <= 0.0) {
            return 0.0;
        }

        $this->deposit_received = round($this->depositReceivedAmount() + $amount, 3);
        $this->deposit_received_at = $at ?? Carbon::now();
        $this->deposit_received_method = mb_substr($method, 0, 32);
        $this->deposit_received_by_user_id = $byUserId;

        return $amount;
    }

    /** Take back a deposit recorded by mistake (only while it is still held). */
    public function clearDepositReceived(): void
    {
        if ($this->deposit_status !== self::DEPOSIT_HELD) {
            return;
        }

        $this->deposit_received = 0.0;
        $this->deposit_received_at = null;
        $this->deposit_received_method = null;
        $this->deposit_received_by_user_id = null;
    }

    /** The deposit is still held (not yet settled). */
    public function depositPending(): bool
    {
        return $this->deposit > 0 && $this->deposit_status === self::DEPOSIT_HELD;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function finesCheckedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fines_checked_by_user_id');
    }

    /**
     * The car is back with a held deposit, but nobody has confirmed yet whether a
     * traffic fine came in — staff must record a fine (or "none") during the hold.
     */
    public function finesCheckPending(): bool
    {
        return $this->returned_at !== null
            && $this->deposit > 0
            && $this->deposit_status === self::DEPOSIT_HELD
            && $this->fines_checked_at === null;
    }

    /** Last day the security deposit is held before it's returned. */
    public function depositHoldUntil(): ?Carbon
    {
        return $this->returned_at?->copy()->addDays(self::DEPOSIT_HOLD_DAYS);
    }

    /** The 14-day security hold has passed — the deposit may now be settled. */
    public function depositHoldElapsed(): bool
    {
        $until = $this->depositHoldUntil();

        return $until !== null && Carbon::now()->gte($until);
    }

    /** Still held AND the hold has elapsed — it's now due to be refunded. */
    public function depositDueForRefund(): bool
    {
        return $this->depositPending() && $this->depositHoldElapsed();
    }

    /** Amount of the deposit due back to the customer (held total less deductions). */
    public function depositRefundAmount(): float
    {
        return round(max(0.0, $this->deposit - $this->deposit_deducted), 3);
    }

    /**
     * Settle the security deposit: refund it, cut part of it, or keep it all.
     * A deduction needs a reason (and ideally photos). Authorisation (accountant
     * / super-admin) is enforced by the caller. Returns nothing.
     *
     * @param  array<int, string>  $images
     */
    public function resolveDeposit(User $by, float $deducted, ?string $reason, array $images = []): void
    {
        $deducted = round(max(0.0, min($this->deposit, $deducted)), 3);

        $this->deposit_deducted = $deducted;
        $this->deposit_reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
        $this->deposit_images = $images === [] ? null : array_values($images);
        $this->deposit_status = match (true) {
            $deducted <= 0.0 => self::DEPOSIT_REFUNDED,
            $deducted >= $this->deposit => self::DEPOSIT_FORFEITED,
            default => self::DEPOSIT_PARTIAL,
        };
        $this->deposit_resolved_by_user_id = (int) $by->getKey();
        $this->deposit_resolved_at = Carbon::now();
        $this->save();
    }

    /** Total fuel charge billed: the entered amount plus a flat service fee. */
    public function fuelChargeTotal(): float
    {
        return $this->fuel_charge > 0 ? round($this->fuel_charge + self::FUEL_SERVICE_FEE, 3) : 0.0;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function paymentTypeOptions(): array
    {
        return [
            ['value' => 'online', 'label' => 'Online'],
            ['value' => 'credit_card', 'label' => 'Credit Card'],
            ['value' => 'benefitpay', 'label' => 'BenefitPay'],
            ['value' => 'cash', 'label' => 'Cash'],
            ['value' => 'cheque', 'label' => 'Cheque'],
        ];
    }

    /**
     * Fuel-gauge levels recorded at handover / return.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function fuelLevelOptions(): array
    {
        return [
            ['value' => 'empty', 'label' => 'Empty'],
            ['value' => 'quarter', 'label' => '¼'],
            ['value' => 'half', 'label' => '½'],
            ['value' => 'three_quarter', 'label' => '¾'],
            ['value' => 'full', 'label' => 'Full'],
        ];
    }

    /** Human fuel-gauge label for a stored value (— when unset). */
    public static function fuelLabel(?string $value): string
    {
        foreach (self::fuelLevelOptions() as $option) {
            if ($option['value'] === $value) {
                return $option['label'];
            }
        }

        return '—';
    }

    /** Hand the vehicle over: draft → active, vehicle becomes rented. */
    public function startRental(): void
    {
        if ($this->state !== self::STATE_DRAFT) {
            return;
        }

        $this->started_at = Carbon::now();
        $this->state = self::STATE_ACTIVE;
        $this->save();

        // Vehicle is now out; push the handover KM onto its odometer so the
        // fleet's reading stays current.
        $attrs = ['status' => Vehicle::STATUS_RENTED];
        if ($this->handover_km !== null) {
            $attrs['odometer'] = $this->handover_km;
        }
        $this->vehicle?->update($attrs);
    }

    /** Receive the vehicle back: active → closed, vehicle becomes available. */
    public function closeRental(): void
    {
        if ($this->state !== self::STATE_ACTIVE) {
            return;
        }

        $this->returned_at = Carbon::now();
        $this->state = self::STATE_CLOSED;
        $this->save();

        // Update the odometer from the return reading — keeps maintenance
        // scheduling (next-service KM) accurate.
        $attrs = ['status' => Vehicle::STATUS_AVAILABLE];
        if ($this->return_km !== null) {
            $attrs['odometer'] = $this->return_km;
        }
        $this->vehicle?->update($attrs);
    }

    /** States that hold a vehicle (block another booking for the same dates). */
    private const HOLDING_STATES = [self::STATE_DRAFT, self::STATE_ACTIVE];

    /**
     * Another open (draft or active) order for the same vehicle whose dates
     * overlap [$start, $end] — i.e. a double-booking. Null when the slot is
     * free. `$exceptId` excludes the order being edited.
     */
    public static function overlappingOpenOrder(int $vehicleId, ?Carbon $start, ?Carbon $end, ?int $exceptId = null): ?self
    {
        if ($start === null || $end === null) {
            return null;
        }

        return self::query()
            ->where('vehicle_id', $vehicleId)
            ->whereIn('state', self::HOLDING_STATES)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))
            // Ranges overlap when each starts on/before the other ends.
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->first();
    }

    /** Mark this draft's vehicle as Reserved (only if it's otherwise free). */
    public function reserveVehicle(): void
    {
        if ($this->state !== self::STATE_DRAFT || $this->vehicle_id === null) {
            return;
        }

        // Only flip an Available car — never downgrade a Rented / Maintenance one.
        Vehicle::query()
            ->where('id', $this->vehicle_id)
            ->where('status', Vehicle::STATUS_AVAILABLE)
            ->update(['status' => Vehicle::STATUS_RESERVED]);
    }

    /**
     * Release a reserved vehicle back to Available — but only when no other
     * open order still holds it, and only if it's merely Reserved (never touch
     * a Rented / Maintenance car).
     */
    public static function releaseVehicleIfUnheld(int $vehicleId, ?int $exceptId = null): void
    {
        $stillHeld = self::query()
            ->where('vehicle_id', $vehicleId)
            ->whereIn('state', self::HOLDING_STATES)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();

        if (! $stillHeld) {
            Vehicle::query()
                ->where('id', $vehicleId)
                ->where('status', Vehicle::STATUS_RESERVED)
                ->update(['status' => Vehicle::STATUS_AVAILABLE]);
        }
    }

    /**
     * Generate an invoice from this order (idempotent — returns the existing
     * invoice if one was already raised for it).
     */
    public function createInvoice(): RentalInvoice
    {
        $existing = RentalInvoice::query()->where('order_id', $this->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $invoice = new RentalInvoice();
        $invoice->customer_id = $this->customer_id;
        $invoice->order_id = $this->id;
        $invoice->issue_date = Carbon::now();
        $invoice->due_date = Carbon::now()->addWeek();
        $invoice->subtotal = $this->subtotal;
        $invoice->discount = $this->discount;
        $invoice->total = $this->total;
        // So the receipt can mention the fuel/service charge when asked.
        $lines = $this->invoiceChargeLines();
        if ($lines !== []) {
            $invoice->notes = trim(implode("\n", $lines));
        }
        $invoice->save();

        return $invoice;
    }

    /**
     * The lines an invoice's note carries about this order's return charges.
     * One place, so a later correction of the charges can find and replace
     * exactly what was written.
     *
     * @return list<string>
     */
    public function invoiceChargeLines(): array
    {
        $lines = [];
        if ($this->fuelChargeTotal() > 0) {
            $lines[] = __('Includes fuel / service charge: :amount', [
                'amount' => \App\Erp\Money\Currencies::format($this->fuelChargeTotal()),
            ]);
        }
        if ($this->extra_charge > 0) {
            $note = trim((string) $this->extra_charge_note);
            $lines[] = __('Extra charge: :amount:reason', [
                'amount' => \App\Erp\Money\Currencies::format($this->extra_charge),
                'reason' => $note !== '' ? ' — ' . $note : '',
            ]);
        }

        return $lines;
    }

    /** Cancel an order; free the vehicle it was holding (rented or reserved). */
    public function cancelOrder(): void
    {
        if (in_array($this->state, [self::STATE_CLOSED, self::STATE_CANCELLED], true)) {
            return;
        }

        $wasActive = $this->state === self::STATE_ACTIVE;
        $vehicleId = $this->vehicle_id;
        $this->state = self::STATE_CANCELLED;
        $this->save();

        // A website booking request behind it is cancelled too, and its unpaid
        // Tap link voided on our side (every cancel path comes through here).
        app(\Modules\Rental\Services\FareBookingRequests::class)->orderCancelled($this);

        if ($wasActive) {
            // The car was physically out → it's back and available.
            $this->vehicle?->update(['status' => Vehicle::STATUS_AVAILABLE]);
        } elseif ($vehicleId !== null) {
            // A draft only held a reservation → release it if nothing else does.
            self::releaseVehicleIfUnheld($vehicleId);
        }
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function stateOptions(): array
    {
        return [
            ['value' => self::STATE_DRAFT, 'label' => 'Draft'],
            ['value' => self::STATE_ACTIVE, 'label' => 'Active'],
            ['value' => self::STATE_CLOSED, 'label' => 'Closed'],
            ['value' => self::STATE_CANCELLED, 'label' => 'Cancelled'],
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function rateTypeOptions(): array
    {
        return [
            ['value' => 'daily', 'label' => 'Daily'],
            ['value' => 'weekly', 'label' => 'Weekly'],
            ['value' => 'monthly', 'label' => 'Monthly'],
        ];
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'rental.order',
            name: 'Order',
            class: self::class,
            table: 'rental_orders',
            module: 'rental',
            fields: [
                new FieldDefinition('reference', 'Reference', 'char', sequence: 10),
                new FieldDefinition('customer_id', 'Customer', 'many2one', relation: 'rental.customer', sequence: 20),
                new FieldDefinition('vehicle_id', 'Vehicle', 'many2one', relation: 'rental.vehicle', sequence: 30),
                new FieldDefinition('start_date', 'Pick-up', 'date', sequence: 40),
                new FieldDefinition('end_date', 'Return', 'date', sequence: 50),
                new FieldDefinition('total', 'Total', 'float', sequence: 60),
                new FieldDefinition('state', 'Status', 'selection', selection: self::stateOptions(), sequence: 70),
                new FieldDefinition('payment_status', 'Payment', 'selection', selection: [
                    ['value' => self::PAYMENT_UNPAID, 'label' => 'Unpaid'],
                    ['value' => self::PAYMENT_PAID, 'label' => 'Paid'],
                ], sequence: 80),
            ],
            views: [
                // Bespoke list/form pages own the routes; this list view exists
                // so the model registers (menu entry + ACL) and any engine
                // consumer has a sane default.
                new ViewDefinition('Orders', 'list', [
                    'columns' => [
                        ['field' => 'reference', 'label' => 'Reference', 'sortable' => true],
                        ['field' => 'start_date', 'label' => 'Pick-up', 'format' => 'date', 'sortable' => true],
                        ['field' => 'end_date', 'label' => 'Return', 'format' => 'date'],
                        ['field' => 'total', 'label' => 'Total', 'format' => 'money', 'align' => 'right', 'sortable' => true],
                        ['field' => 'state', 'label' => 'Status', 'format' => 'badge', 'sortable' => true],
                        ['field' => 'payment_status', 'label' => 'Payment', 'format' => 'badge'],
                    ],
                    'default_sort' => [['field' => 'id', 'dir' => 'desc']],
                    'per_page' => 20,
                    'searchable' => ['reference'],
                    'open' => '/app/rental/order/{id}',
                ]),
            ],
        );
    }

    /* ── Dated payments (see RentalOrderPayment) ─────────────────────────── */

    /** What the next Advance change is, when not a plain payment (credit, online…). Not a column. */
    public ?string $paymentKind = null;

    /** How the next Advance change was paid, when not the order's payment type. Not a column. */
    public ?string $paymentMethod = null;

    /** A note for the next Advance change. Not a column. */
    public ?string $paymentNote = null;

    /** The day the next Advance change was paid (Y-m-d), when not today: a receipt's own date. Not a column. */
    public ?string $paymentDate = null;

    private static bool $logPayments = true;

    /**
     * Run without writing dated payments: imports and corrections of old
     * figures, whose money did not come in today.
     *
     * @template T
     *
     * @param  \Closure(): T  $fn
     * @return T
     */
    public static function withoutPaymentLog(\Closure $fn): mixed
    {
        $was = self::$logPayments;
        self::$logPayments = false;
        try {
            return $fn();
        } finally {
            self::$logPayments = $was;
        }
    }

    protected static function booted(): void
    {
        // created / updated, not saved: a second save in the same request (a
        // reference stamped after insert) must not count the advance twice.
        static::created(static function (RentalOrder $order): void {
            $order->logAdvanceChange(0.0);
        });
        static::updated(static function (RentalOrder $order): void {
            if ($order->wasChanged('advance_amount')) {
                $order->logAdvanceChange((float) $order->getOriginal('advance_amount'));
            }
            // An unpaid payment link shows the order as it is now.
            \Modules\Rental\Services\OrderPaymentLinks::orderChanged($order);
        });
    }

    /**
     * Write one dated line for whatever the Advance just moved by. Done here,
     * on the order, so the counter, the payment link, the website and coupons
     * all leave the same trail without any of them having to remember.
     */
    private function logAdvanceChange(float $old): void
    {
        $kind = $this->paymentKind;
        $method = $this->paymentMethod;
        $note = $this->paymentNote;
        $date = $this->paymentDate;
        $this->paymentKind = $this->paymentMethod = $this->paymentNote = $this->paymentDate = null;

        if (! self::$logPayments || ! Schema::hasTable('rental_order_payments')) {
            return;
        }

        $delta = round((float) $this->advance_amount - $old, 3);
        if (abs($delta) < 0.0005) {
            return;
        }

        $user = Auth::user();
        RentalOrderPayment::query()->create([
            'order_id' => $this->id,
            'date' => $date ?? Carbon::today()->toDateString(),
            'amount' => $delta,
            'kind' => $kind ?? ($delta < 0 ? RentalOrderPayment::KIND_CORRECTION : RentalOrderPayment::KIND_PAYMENT),
            'method' => $method ?? $this->payment_type,
            'taken_by' => $user instanceof User ? $user->name : null,
            'notes' => $note,
        ]);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<RentalOrderPayment, $this>
     */
    public function payments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RentalOrderPayment::class, 'order_id')->orderBy('date')->orderBy('id');
    }
}
