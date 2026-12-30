<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use App\Erp\Contracts\DefinesIrModel;
use App\Erp\Contracts\TakesCouponCredit;
use App\Erp\Registry\FieldDefinition;
use App\Erp\Registry\ModelDefinition;
use App\Erp\Registry\ViewDefinition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A limousine trip booking: a customer travels pickup → dropoff at a date-time
 * for a fare. Status moves queue → confirmed → active → completed (or
 * cancelled) and drives the dashboard.
 *
 * @property int $id
 * @property string|null $reference
 * @property int|null $customer_id
 * @property string|null $booking_type
 * @property string|null $contact_person
 * @property string|null $company_reference
 * @property string|null $pax_name
 * @property string|null $pax_contact
 * @property string|null $flight_number
 * @property string|null $email
 * @property int|null $pickup_location_id
 * @property int|null $dropoff_location_id
 * @property string|null $pickup_address
 * @property string|null $dropoff_address
 * @property Carbon|null $pickup_at
 * @property Carbon|null $booking_to
 * @property int|null $passengers
 * @property string|null $car_type
 * @property string|null $driver_name
 * @property int $num_cars
 * @property string|null $car_details
 * @property float $fare
 * @property float $amount
 * @property float $discount
 * @property float $advance
 * @property string|null $rate_type
 * @property string|null $payment_method
 * @property string|null $requested_by
 * @property string|null $prepared_by
 * @property string $status
 * @property string $payment_status
 * @property string|null $notes
 * @property Carbon|null $imported_at
 * @property Carbon|null $balance_reminded_at
 * @property bool $meet_greet
 * @property string|null $meet_greet_name
 * @property float|null $meet_greet_price
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read LimoCustomer|null $customer
 * @property-read LimoLocation|null $pickupLocation
 * @property-read LimoLocation|null $dropoffLocation
 * @property-read \Illuminate\Database\Eloquent\Collection<int, LimoLeg> $legs
 */
final class LimoBooking extends Model implements DefinesIrModel, TakesCouponCredit
{
    use \App\Models\Concerns\HasReference;

    protected $table = 'limo_bookings';

    protected static function booted(): void
    {
        // Only a real change of the booking's customer moves its billing.
        static::updated(static function (self $booking): void {
            if (! $booking->wasChanged('customer_id')) {
                return;
            }
            $old = $booking->getOriginal('customer_id');
            $booking->moveBillingFrom($old === null ? null : (int) $old);
        });
    }

    public const STATUS_QUEUE = 'queue';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_PAID = 'paid';

    /**
     * Shown, never stored: some money taken, some still owed. Read it through
     * {@see paymentState()}; `payment_status` itself stays paid / unpaid.
     */
    public const PAYMENT_PARTIAL = 'partial';

    /** @var list<string> */
    protected $fillable = [
        'reference', 'booking_type', 'customer_id', 'contact_person', 'company_reference',
        'pax_name', 'pax_contact', 'flight_number', 'email',
        'pickup_location_id', 'dropoff_location_id', 'pickup_address', 'dropoff_address',
        'pickup_at', 'booking_to', 'passengers', 'car_type', 'driver_name',
        'num_cars', 'car_details', 'fare', 'amount', 'discount', 'advance',
        'rate_type', 'payment_method', 'requested_by', 'prepared_by',
        'status', 'payment_status', 'notes',
        'meet_greet', 'meet_greet_name', 'meet_greet_price',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'fare' => 0,
        'amount' => 0,
        'discount' => 0,
        'advance' => 0,
        'num_cars' => 1,
        'status' => self::STATUS_QUEUE,
        'payment_status' => self::PAYMENT_UNPAID,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'pickup_location_id' => 'integer',
            'dropoff_location_id' => 'integer',
            'pickup_at' => 'datetime',
            'booking_to' => 'datetime',
            'passengers' => 'integer',
            'num_cars' => 'integer',
            'fare' => 'float',
            'amount' => 'float',
            'discount' => 'float',
            'advance' => 'float',
            'imported_at' => 'datetime',
            'balance_reminded_at' => 'datetime',
            'meet_greet' => 'boolean',
            'meet_greet_price' => 'float',
        ];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\MorphMany<LimoLeg, $this>
     */
    public function legs(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(LimoLeg::class, 'legable')->orderBy('sequence');
    }

    /**
     * Grand total = sum of the leg nets that are still BILLABLE; stored on
     * `fare` (and mirrored to amount).
     *
     * A cancelled trip comes off the bill. The customer is not charged for a
     * car that never came, so a booking of three trips with one called off is
     * billed for two — the old sum charged for all three and left the office
     * chasing money that was never owed.
     *
     * One exception, and it is the reason this is a query rather than a sum: a
     * trip cancelled too late for a refund forfeited its payment, and that
     * money came back to the customer as a coupon instead. It was earned on
     * this booking and stays on it; the coupon carries their side. Taking it
     * off the bill as well would hand the same money over twice.
     *
     * A trip cancelled on a booking paid only in PART stays for the part that
     * was paid and no more ({@see LimoLeg::billedAmount()}): the unpaid rest
     * of a trip that never ran is not owed.
     */
    public function recalcTotal(): void
    {
        $billable = $this->legs()
            ->where(function (Builder $q): void {
                $q->where('status', '!=', LimoLeg::STATUS_CANCELLED)
                    // A leg with no status yet is still to run, and SQL will not
                    // match NULL against '!=' on its own.
                    ->orWhereNull('status')
                    ->orWhereIn('refund_outcome', LimoLeg::BILLABLE_OUTCOMES);
            });

        // Meet & greet is charged once per booking, and only while a trip is
        // charged in full: a booking whose every trip was cancelled is not
        // met, and neither is one whose only trips left on the bill are kept
        // for a part payment ({@see meetGreetBilled()} reads the same rule).
        $inFull = (clone $billable)->where(function (Builder $q): void {
            $q->whereNull('charged_amount')
                ->orWhere('status', '!=', LimoLeg::STATUS_CANCELLED)
                ->orWhereNull('status');
        });
        $total = round((float) (clone $billable)->sum(\Illuminate\Support\Facades\DB::raw(LimoLeg::billedSql((new LimoLeg())->getTable())))
            + ($inFull->exists() ? $this->meetGreetChargeOn($this->legs()->get()) : 0.0), 3);

        $this->fare = $total;
        $this->amount = $total;
    }

    /** What meet & greet costs when ticked, until the office changes it. */
    public const MEET_GREET_PRICE = 5.0;

    /** The meet & greet price on this booking, or 0 when it is not ticked. */
    public function meetGreetCharge(): float
    {
        if (! $this->meet_greet) {
            return 0.0;
        }

        return $this->meetGreetChargeOn($this->relationLoaded('legs') ? $this->legs : $this->legs()->get());
    }

    /**
     * Meet & greet is ticked per trip (2026-12-29): the charge is the price of
     * each trip ticked that is still charged in full, so a ticked trip that is
     * cancelled stops charging it. A booking whose trips carry no tick (older
     * data, or a database not migrated yet) is charged its own price.
     *
     * @param  iterable<LimoLeg>  $legs
     */
    private function meetGreetChargeOn(iterable $legs): float
    {
        if (! $this->meet_greet) {
            return 0.0;
        }

        $perTrip = false;
        $sum = 0.0;
        foreach ($legs as $leg) {
            if (! (bool) $leg->getAttribute('meet_greet')) {
                continue;
            }
            $perTrip = true;
            if ($leg->isBillable() && ! $leg->isPartCharged()) {
                $sum += max(0.0, (float) $leg->meet_greet_price);
            }
        }

        return round($perTrip ? $sum : max(0.0, (float) $this->meet_greet_price), 3);
    }

    /**
     * The meet & greet charge as it stands on the bill: the price while a
     * trip is charged in full, nothing when none is (every trip cancelled, or
     * the only ones still on the bill are cancelled trips kept for a part
     * payment). The reading {@see recalcTotal()} adds to the fare, for the
     * papers and lists that print the charge on its own line.
     */
    public function meetGreetBilled(): float
    {
        $charge = $this->meetGreetCharge();
        if ($charge <= 0.0) {
            return 0.0;
        }

        $legs = $this->relationLoaded('legs') ? $this->legs : $this->legs()->get();
        foreach ($legs as $leg) {
            if ($leg->isBillable() && ! $leg->isPartCharged()) {
                return $charge;
            }
        }

        return 0.0;
    }

    /**
     * The part of the fare its trips add up to, without meet & greet. What
     * {@see \Modules\Limousine\Support\ImportedLegCopies} measures trips against.
     */
    public function legsFare(): float
    {
        return round(max(0.0, (float) $this->fare - $this->meetGreetBilled()), 3);
    }

    /* ── Credit (see TakesCouponCredit) ─────────────────────────────────── */

    public function couponBalanceDue(): float
    {
        return $this->balanceDue();
    }

    /**
     * Credit lands on the advance, the same field a cash payment lands on, so
     * "paid" settles through one path rather than learning a second way to
     * become true.
     */
    public function applyCouponCredit(float $amount): void
    {
        $this->advance = round((float) $this->advance + $amount, 3);
        $this->save();
        $this->syncPaymentFromAdvance();
    }

    public function couponReference(): string
    {
        return (string) ($this->reference ?? '');
    }

    /** Net booking amount = the grand total across all legs. */
    public function netAmount(): float
    {
        return round((float) $this->fare, 3);
    }

    /** Balance still owed after the advance. */
    public function balanceDue(): float
    {
        return round(max(0.0, $this->netAmount() - $this->advance), 3);
    }

    /**
     * Take the payment flag from the money actually taken.
     *
     * The advance used to be a number nobody read: taking the full fare at the
     * counter left the booking reading "unpaid" until somebody also remembered
     * to press Mark paid. Nothing owed means paid.
     *
     * A part-payment is still unpaid — that is what a deposit is. A booking
     * settled through an INVOICE RECEIPT is left alone: that money did not come
     * through the advance field and must not be un-marked by editing it.
     *
     * "Nothing owed" counts every way money arrives ({@see amountOwed()}): the
     * advance, receipts written on its invoices and coupon credit. Before, only
     * the advance counted, so a trip settled partly on the booking and partly
     * from the Receipts screen kept reading unpaid.
     */
    public function syncPaymentFromAdvance(): void
    {
        if ($this->netAmount() <= 0) {
            return; // nothing priced yet — an empty booking isn't "paid"
        }

        if ($this->balanceDue() <= 0 || $this->amountOwed() <= 0.0005) {
            $this->payment_status = self::PAYMENT_PAID;
            $this->save();

            return;
        }

        if (! $this->settledByReceipt() && $this->payment_status === self::PAYMENT_PAID) {
            // The advance was lowered (a correction), and no receipt backs the
            // paid flag, so the booking owes money again.
            $this->payment_status = self::PAYMENT_UNPAID;
            $this->save();
        }
    }

    /**
     * A paid invoice backs this booking's paid flag: money that did not come
     * through the advance field. Such a booking stays paid when the advance
     * says otherwise ({@see syncPaymentFromAdvance()}).
     */
    public function settledByReceipt(): bool
    {
        return LimoInvoice::query()
            ->where('booking_id', $this->id)
            ->where('status', LimoInvoice::STATUS_PAID)
            ->exists();
    }

    /**
     * What the customer has paid towards this booking: the advance (where the
     * counter, the booking form, coupons and online payments put it) or what
     * its invoices record as paid, whichever is more. A receipt taken through
     * the booking lands on both, so the two are not added together; a receipt
     * written against the invoice alone reaches only the invoice.
     *
     * Reads `invoices_paid` when the caller loaded it ({@see scopeWithInvoicesPaid()}),
     * so a list of bookings does not ask once per row.
     */
    public function amountReceived(): float
    {
        $loaded = $this->getAttributes();
        $invoices = array_key_exists('invoices_paid', $loaded)
            ? (float) $this->getAttribute('invoices_paid')
            : ($this->exists ? (float) $this->invoices()->sum('amount_paid') : 0.0);
        $credit = array_key_exists('coupon_credit', $loaded)
            ? (float) $this->getAttribute('coupon_credit')
            : ($this->exists ? (float) $this->couponRedemptions()->sum('amount') : 0.0);
        $refunds = array_key_exists('refunds_total', $loaded)
            ? (float) $this->getAttribute('refunds_total')
            : ($this->exists ? (float) $this->refundedLegs()->sum('refund_amount') : 0.0);

        // Coupon credit reaches the advance only (it has no receipt), and a
        // refund comes off the advance only (its receipts stay). So the invoice
        // side is completed with both before the two are compared: otherwise a
        // booking paid partly on its invoice and partly with a coupon showed
        // the coupon as still owed.
        return round(max((float) $this->advance, $invoices + $credit - $refunds), 3);
    }

    /** @var array<int, array{received: float, owed: float, share: float}>|null */
    private ?array $tripSharesCache = null;

    private string $tripSharesCacheKey = '';

    private function tripSharesKey(): string
    {
        return implode('|', [
            (string) $this->advance, (string) $this->fare, (string) $this->meet_greet_price, (string) $this->meet_greet,
            (string) $this->updated_at, (string) $this->getAttribute('invoices_paid'),
            $this->relationLoaded('legs') ? (string) $this->legs->count() : '-',
        ]);
    }

    /** Forget the per-trip split along with everything else. */
    public function refresh(): static
    {
        $this->tripSharesCache = null;

        return parent::refresh();
    }

    /**
     * Each trip's part of the booking's money, so a list of trips can show
     * what THAT trip has had paid and still owes instead of repeating the
     * booking's whole balance on every row (two 45 BD trips read "90 owed"
     * twice, and a driver copying one was told to collect both).
     *
     * A trip's share is what it is charged (meet & greet goes on the first). Money
     * received pays the trips in order, earliest first, so what is still owed
     * sits on the later trips. The trips' owed always add up to
     * {@see amountOwed()} and their received to {@see amountReceived()}; a
     * cancelled trip that is not charged has neither.
     *
     * @return array<int, array{received: float, owed: float, share: float}> keyed by leg id
     */
    public function tripShares(): array
    {
        // Remembered for the rows of one page, but only while the booking's
        // money is what it was when worked out.
        $key = $this->tripSharesKey();
        if ($this->tripSharesCache !== null && $this->tripSharesCacheKey === $key) {
            return $this->tripSharesCache;
        }
        $this->tripSharesCacheKey = $key;

        $legs = $this->relationLoaded('legs') ? $this->legs : $this->legs()->get();
        $legs = $legs->sortBy([['sequence', 'asc'], ['id', 'asc']])->values();

        $out = [];
        $billable = [];
        // The first trip charged in full carries meet & greet; with none
        // (only trips kept for a part payment are left) it is not charged.
        $meetOn = null;
        foreach ($legs as $leg) {
            /** @var LimoLeg $leg */
            $out[(int) $leg->id] = ['received' => 0.0, 'owed' => 0.0, 'share' => 0.0];
            if ($leg->isBillable()) {
                $billable[] = (int) $leg->id;
                $out[(int) $leg->id]['share'] = $leg->billedAmount();
                if ($meetOn === null && ! $leg->isPartCharged()) {
                    $meetOn = (int) $leg->id;
                }
            }
        }
        if ($billable === []) {
            return $this->tripSharesCache = $out;
        }
        if ($meetOn !== null) {
            $out[$meetOn]['share'] = round($out[$meetOn]['share'] + $this->meetGreetCharge(), 3);
        }

        // Received pays the earliest trips first; anything over the trips'
        // prices (an old booking whose fare differs) stays on the first.
        $left = $this->amountReceived();
        foreach ($billable as $id) {
            $take = min($out[$id]['share'], max(0.0, $left));
            $out[$id]['received'] = round($take, 3);
            $left = round($left - $take, 3);
        }
        if ($left > 0.0005) {
            $out[$billable[0]]['received'] = round($out[$billable[0]]['received'] + $left, 3);
        }

        // What is owed sits on the latest trips; anything over their prices
        // (a fare above the trips) stays on the first.
        $owed = $this->amountOwed();
        foreach (array_reverse($billable) as $id) {
            $take = min($out[$id]['share'], max(0.0, $owed));
            $out[$id]['owed'] = round($take, 3);
            $owed = round($owed - $take, 3);
        }
        if ($owed > 0.0005) {
            $out[$billable[0]]['owed'] = round($out[$billable[0]]['owed'] + $owed, 3);
        }

        return $this->tripSharesCache = $out;
    }

    /**
     * Paid / partial / unpaid for ONE trip, from its share of the money.
     */
    public function tripPaymentState(int $legId): string
    {
        // Only a part-paid booking splits: paid (also "marked paid" with
        // nothing written down) and unpaid hold for every trip alike.
        $state = $this->paymentState();
        $share = $this->tripShares()[$legId] ?? null;
        if ($state !== self::PAYMENT_PARTIAL || $share === null || $share['share'] <= 0.0005) {
            return $state;
        }
        if ($share['owed'] <= 0.0005) {
            return self::PAYMENT_PAID;
        }

        return $share['received'] > 0.0005 ? self::PAYMENT_PARTIAL : self::PAYMENT_UNPAID;
    }

    /**
     * The same reading as {@see amountReceived()}, in SQL, for list sorting and
     * the "owing" filter. `$bookings` is the bookings table (or its alias).
     */
    public static function receivedSql(string $bookings): string
    {
        $invoices = (new LimoInvoice())->getTable();
        $redemptions = (new LimoCouponRedemption())->getTable();
        $legs = (new LimoLeg())->getTable();
        $morph = \Illuminate\Support\Facades\DB::connection()->getPdo()->quote((new self())->getMorphClass());
        $refunded = \Illuminate\Support\Facades\DB::connection()->getPdo()->quote(LimoLeg::REFUND_REFUNDED);

        $side = "((select coalesce(sum(rx_inv.amount_paid), 0) from {$invoices} rx_inv where rx_inv.booking_id = {$bookings}.id)"
            . " + (select coalesce(sum(rx_cr.amount), 0) from {$redemptions} rx_cr where rx_cr.limo_booking_id = {$bookings}.id)"
            . " - (select coalesce(sum(rx_leg.refund_amount), 0) from {$legs} rx_leg where rx_leg.legable_type = {$morph}"
            . " and rx_leg.legable_id = {$bookings}.id and rx_leg.refund_outcome = {$refunded}))";

        return "(case when {$bookings}.advance > {$side} then {$bookings}.advance else {$side} end)";
    }

    /**
     * Coupon credit spent on this booking.
     *
     * @return HasMany<LimoCouponRedemption, $this>
     */
    public function couponRedemptions(): HasMany
    {
        return $this->hasMany(LimoCouponRedemption::class, 'limo_booking_id');
    }

    /**
     * Trips cancelled with the money handed back.
     *
     * @return \Illuminate\Database\Eloquent\Relations\MorphMany<LimoLeg, $this>
     */
    public function refundedLegs(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(LimoLeg::class, 'legable')->where('refund_outcome', LimoLeg::REFUND_REFUNDED);
    }

    /** What is still owed, counting money recorded on its invoices as well as the advance. */
    public function amountOwed(): float
    {
        return round(max(0.0, $this->netAmount() - $this->amountReceived()), 3);
    }

    /**
     * What can still be taken for this booking, read the way the bookings list
     * reads it ({@see paymentState()}): nothing once it reads paid, even when
     * that is the paid mark alone with no money written down (a trip brought
     * over from the old system as paid). {@see amountOwed()} looks at the money
     * only, so it would offer such a trip to be paid a second time.
     */
    public function stillOwed(): float
    {
        return $this->paymentState() === self::PAYMENT_PAID ? 0.0 : $this->amountOwed();
    }

    /**
     * Paid, partial or unpaid, from the money rather than the flag alone.
     *
     * The flag says paid in places that never check the balance (a fully paid
     * invoice whose booking was re-priced since, the import's Payment column,
     * "Mark paid"), so a booking with some money taken and some still owed is
     * PARTIAL whatever the flag says. With no money recorded the flag decides:
     * a booking marked paid by hand, with nothing written down, stays paid.
     */
    public function paymentState(): string
    {
        $flag = $this->payment_status === self::PAYMENT_PAID ? self::PAYMENT_PAID : self::PAYMENT_UNPAID;
        $fare = $this->netAmount();
        if ($fare <= 0) {
            return $flag;
        }

        $received = $this->amountReceived();
        if ($received + 0.0005 >= $fare) {
            return self::PAYMENT_PAID;
        }

        return $received > 0.0005 ? self::PAYMENT_PARTIAL : $flag;
    }

    /** Tailwind classes for the payment badge. */
    public static function paymentBadgeClass(string $state): string
    {
        return match ($state) {
            self::PAYMENT_PAID => 'bg-emerald-100 text-emerald-700',
            self::PAYMENT_PARTIAL => 'bg-sky-100 text-sky-700',
            default => 'bg-amber-100 text-amber-700',
        };
    }

    /** The badge's words. */
    public static function paymentLabel(string $state): string
    {
        return match ($state) {
            self::PAYMENT_PAID => __('Paid'),
            self::PAYMENT_PARTIAL => __('Partial paid'),
            default => __('Unpaid'),
        };
    }

    /**
     * Load what each booking's invoices record as paid, for {@see amountReceived()}.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithInvoicesPaid(Builder $query): Builder
    {
        return self::withInvoicesPaidOn($query);
    }

    /**
     * The same, on a query typed loosely (a morph constraint hands one over).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function withInvoicesPaidOn(Builder $query): Builder
    {
        return $query->withSum('invoices as invoices_paid', 'amount_paid')
            ->withSum('couponRedemptions as coupon_credit', 'amount')
            ->withSum('refundedLegs as refunds_total', 'refund_amount');
    }

    /**
     * Only the bookings with money still owed, paid in part or not at all: the
     * same reading as {@see paymentState()}, in SQL. A booking marked paid with
     * nothing recorded against it reads paid, so it is left out.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOwing(Builder $query): Builder
    {
        return self::owingOn($query);
    }

    /**
     * The same, on a query typed loosely (whereHasMorph hands one over).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function owingOn(Builder $query): Builder
    {
        $bookings = $query->getModel()->getTable();
        $received = self::receivedSql($bookings);

        return $query
            ->where($bookings . '.fare', '>', 0)
            ->whereRaw($received . ' + 0.0005 < ' . $bookings . '.fare')
            ->where(function (Builder $q) use ($bookings, $received): void {
                $q->where($bookings . '.payment_status', self::PAYMENT_UNPAID)
                    ->orWhereRaw($received . ' > 0.0005');
            });
    }

    public function referencePrefix(): string
    {
        return 'BK';
    }

    /**
     * Re-derive this booking's status from its legs.
     *
     * Legs are dispatched one by one, so the booking is a summary of them: it
     * reads as whatever the LEAST-progressed live leg is. A job with one leg
     * finished and one still waiting is not "completed", it is still in the
     * queue. Cancelled legs are ignored unless every leg is cancelled, and a
     * booking with no legs is left alone.
     */
    public function syncStatusFromLegs(): void
    {
        $statuses = $this->legs()->pluck('status')->filter()->all();
        if ($statuses === []) {
            return;
        }

        $live = array_values(array_filter($statuses, static fn (string $s): bool => $s !== LimoLeg::STATUS_CANCELLED));
        if ($live === []) {
            $this->status = self::STATUS_CANCELLED;
            $this->save();

            return;
        }

        // Ordered least → most progressed; the first one present wins.
        foreach ([
            LimoLeg::STATUS_QUEUE => self::STATUS_QUEUE,
            LimoLeg::STATUS_CONFIRMED => self::STATUS_CONFIRMED,
            LimoLeg::STATUS_ACTIVE => self::STATUS_ACTIVE,
        ] as $legStatus => $bookingStatus) {
            if (in_array($legStatus, $live, true)) {
                $this->status = $bookingStatus;
                $this->save();

                return;
            }
        }

        $this->status = self::STATUS_COMPLETED;
        $this->save();
    }

    /**
     * @return BelongsTo<LimoCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(LimoCustomer::class, 'customer_id');
    }

    /**
     * @return HasMany<LimoInvoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(LimoInvoice::class, 'booking_id');
    }

    /**
     * @return BelongsTo<LimoLocation, $this>
     */
    public function pickupLocation(): BelongsTo
    {
        return $this->belongsTo(LimoLocation::class, 'pickup_location_id');
    }

    /**
     * @return BelongsTo<LimoLocation, $this>
     */
    public function dropoffLocation(): BelongsTo
    {
        return $this->belongsTo(LimoLocation::class, 'dropoff_location_id');
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
        $this->save();
    }

    /**
     * Generate an invoice from this booking (idempotent — returns the existing
     * one if already raised).
     */
    /**
     * The trip's invoice, raised if it does not exist and kept in step if it
     * does.
     *
     * Every trip is invoiced — a booking with no invoice is money nobody is
     * accounting for — so this runs when the booking is written and again
     * whenever its price moves, paid or not (see {@see LimoInvoice::followTotal()}).
     * A re-priced invoice can stop being paid in full, so the booking's own
     * paid flag is worked out again.
     */
    public function syncInvoice(): LimoInvoice
    {
        // No customer copying here: this runs on every save, and an invoice
        // whose customer was put right on the invoice itself (a booking left
        // under the agent who rang, billed to the company) must stay so. The
        // invoice follows only a real change of the booking's customer: see
        // booted().
        $invoice = $this->createInvoice();
        if ($invoice->followTotal((float) $this->fare)) {
            $this->syncPaymentFromAdvance();
        }

        return $invoice;
    }

    /**
     * Someone changed the customer on the booking: its invoices (and their
     * receipts) that were still under the OLD customer go with it, so the
     * invoice does not vanish from a search or bulk invoice for the new one.
     * An invoice under anyone else was put there on purpose and is left
     * alone, as is one already in a bulk invoice (that is one customer's).
     */
    public function moveBillingFrom(?int $oldCustomerId): void
    {
        $customerId = $this->customer_id;
        if ($customerId === null || $oldCustomerId === (int) $customerId) {
            return;
        }

        $moved = [];
        $invoices = LimoInvoice::query()
            ->where('booking_id', $this->id)
            ->whereNull('bulk_invoice_id')
            ->where(fn ($q) => $oldCustomerId === null ? $q->whereNull('customer_id') : $q->where('customer_id', $oldCustomerId))
            ->get();
        foreach ($invoices as $invoice) {
            $invoice->customer_id = (int) $customerId;
            $invoice->save(); // its receipts follow it (LimoInvoice::booted)
            $moved[] = (string) $invoice->reference;
        }

        // Money taken on the booking before any invoice existed.
        LimoReceipt::query()
            ->where('booking_id', $this->id)
            ->whereNull('invoice_id')
            ->where(fn ($q) => $oldCustomerId === null ? $q->whereNull('customer_id') : $q->where('customer_id', $oldCustomerId))
            ->update(['customer_id' => (int) $customerId]);

        if ($moved !== []) {
            app(\App\Erp\Activity\ActivityLogger::class)->log(
                'updated',
                'Limousine invoices',
                'Booking ' . $this->reference . ' changed customer; ' . implode(', ', $moved) . ' moved with it',
            );
        }
    }

    /**
     * Used once, by the 2026-12-08 repair: put an invoice under its booking's
     * customer whatever it was under. Not for saves: it overrode invoices put
     * right by hand (trip 26239, Turbo Engineering moved under Fursan).
     */
    public function followCustomer(LimoInvoice $invoice): bool
    {
        $customerId = $this->customer_id;
        if ($customerId === null || (int) $invoice->customer_id === (int) $customerId || $invoice->bulk_invoice_id !== null) {
            return false;
        }

        $old = $invoice->customer_id;
        $invoice->customer_id = (int) $customerId;
        $invoice->save();

        LimoReceipt::query()
            ->where(fn ($q) => $q->where('booking_id', $this->id)->orWhere('invoice_id', $invoice->id))
            ->where(fn ($q) => $old === null ? $q->whereNull('customer_id') : $q->where('customer_id', $old))
            ->update(['customer_id' => (int) $customerId]);

        return true;
    }

    public function createInvoice(): LimoInvoice
    {
        $existing = LimoInvoice::query()->where('booking_id', $this->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $invoice = new LimoInvoice();
        $invoice->customer_id = $this->customer_id;
        $invoice->booking_id = $this->id;
        $invoice->issue_date = Carbon::now();
        $invoice->due_date = Carbon::now()->addWeek();
        $invoice->subtotal = $this->fare;
        $invoice->total = $this->fare;
        $invoice->save();

        return $invoice;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function statusOptions(): array
    {
        return [
            ['value' => self::STATUS_QUEUE, 'label' => 'Queue'],
            ['value' => self::STATUS_CONFIRMED, 'label' => 'Confirmed'],
            ['value' => self::STATUS_ACTIVE, 'label' => 'Active'],
            ['value' => self::STATUS_COMPLETED, 'label' => 'Completed'],
            ['value' => self::STATUS_CANCELLED, 'label' => 'Cancelled'],
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function carTypeOptions(): array
    {
        return [
            ['value' => 'sedan', 'label' => 'Sedan'],
            ['value' => 'suv', 'label' => 'SUV'],
            ['value' => 'van', 'label' => 'Van'],
            ['value' => 'luxury', 'label' => 'Luxury'],
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function bookingTypeOptions(): array
    {
        return [
            ['value' => 'airport', 'label' => 'Airport transfer'],
            ['value' => 'point_to_point', 'label' => 'Point to point'],
            ['value' => 'hourly', 'label' => 'Hourly / disposal'],
            ['value' => 'full_day', 'label' => 'Full day'],
            ['value' => 'multi_day', 'label' => 'Multi-day'],
            ['value' => 'event', 'label' => 'Event'],
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function rateTypeOptions(): array
    {
        return [
            ['value' => 'fixed', 'label' => 'Fixed / per trip'],
            ['value' => 'hourly', 'label' => 'Hourly'],
            ['value' => 'daily', 'label' => 'Daily'],
        ];
    }

    /**
     * Payment methods, in the same order the rest of the app uses.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function paymentMethodOptions(): array
    {
        return [
            ['value' => 'cash', 'label' => 'Cash'],
            ['value' => 'cheque', 'label' => 'Cheque'],
            ['value' => 'credit_card', 'label' => 'Credit Card'],
            ['value' => 'benefitpay', 'label' => 'BenefitPay'],
            ['value' => 'online', 'label' => 'Online'],
        ];
    }

    public static function irModelDefinition(): ModelDefinition
    {
        return new ModelDefinition(
            model: 'limousine.booking',
            name: 'Booking',
            class: self::class,
            table: 'limo_bookings',
            module: 'limousine',
            fields: [
                new FieldDefinition('reference', 'Reference', 'char', sequence: 10),
                new FieldDefinition('customer_id', 'Customer', 'many2one', relation: 'limousine.customer', sequence: 20),
                new FieldDefinition('pickup_at', 'Pick-up time', 'datetime', sequence: 30),
                new FieldDefinition('fare', 'Fare', 'float', sequence: 40),
                new FieldDefinition('status', 'Status', 'selection', selection: self::statusOptions(), sequence: 50),
                new FieldDefinition('payment_status', 'Payment', 'selection', selection: [
                    ['value' => self::PAYMENT_UNPAID, 'label' => 'Unpaid'],
                    ['value' => self::PAYMENT_PAID, 'label' => 'Paid'],
                ], sequence: 60),
            ],
            views: [
                new ViewDefinition('Bookings', 'list', [
                    'columns' => [
                        ['field' => 'reference', 'label' => 'Reference', 'sortable' => true],
                        ['field' => 'pickup_at', 'label' => 'Pick-up', 'format' => 'datetime', 'sortable' => true],
                        ['field' => 'fare', 'label' => 'Fare', 'format' => 'money', 'align' => 'right', 'sortable' => true],
                        ['field' => 'status', 'label' => 'Status', 'format' => 'badge', 'sortable' => true],
                        ['field' => 'payment_status', 'label' => 'Payment', 'format' => 'badge'],
                    ],
                    'default_sort' => [['field' => 'id', 'dir' => 'desc']],
                    'per_page' => 20,
                    'searchable' => ['reference'],
                    'open' => '/app/limousine/booking/{id}',
                ]),
            ],
        );
    }
}
