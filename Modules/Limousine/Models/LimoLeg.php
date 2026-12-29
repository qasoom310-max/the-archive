<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One leg of a limousine trip, shared by bookings and quotations. A leg is a
 * transfer (one-way From → To at a time) or a chauffeur/disposal (a car for
 * `hours` per day across `days` consecutive days). Priced by rate × basis, less
 * discount, plus VAT.
 *
 * @property int $id
 * @property string $legable_type
 * @property int $legable_id
 * @property int $sequence
 * @property string|null $reference  Plain running number, e.g. "10000"
 * @property string|null $previous_reference  The number it had before 2026_10_05_950039 closed the old numbers up
 * @property string|null $status     queue|confirmed|active|completed|cancelled; null on quotation legs
 * @property string $service_type
 * @property int|null $car_id  Our fleet car; null when the trip runs in another company's car
 * @property string|null $outside_company  The company (or person) whose car runs the trip, as text: what every older reader uses
 * @property int|null $outside_company_id  The same company on the one list ({@see LimoOutsideCompany}); null on a trip saved before the list existed
 * @property float|null $outside_cost  What we pay that company for the trip (BD)
 * @property string|null $outside_cost_answer  The answer given for it: amount|not_agreed|nothing ({@see self::PAY_ANSWERS}); null = never asked (saved before 2026-12-19, or not another company's car)
 * @property bool|null $their_driver  In another company's car: their driver drives (true), one of ours (false), not said (null)
 * @property int|null $driver_id  Logical ref to the shared rental_drivers table
 * @property string|null $driver  Driver name at assignment time
 * @property string|null $from_location
 * @property string|null $from_country  ISO-2 country of the pick-up
 * @property string|null $to_country  ISO-2 country of the drop-off
 * @property string|null $from_location_url  Map pin for the pick-up (a link gets the driver to the door)
 * @property string|null $to_location
 * @property string|null $to_location_url    Map pin for the drop-off
 * @property Carbon|null $start_at
 * @property float|null $hours
 * @property float|null $driver_payment  What the driver is paid for this trip (BD)
 * @property string|null $driver_pay_answer  The answer given for it: amount|not_agreed|nothing; null = never asked (saved before 2026-12-19, by the staff app, or no driver)
 * @property int|null $estimated_hours  Roughly how long the journey takes (1-12); informational, never priced
 * @property int $days
 * @property string|null $vehicle
 * @property string|null $vehicle_details
 * @property float $rate            Always BHD — every money calculation reads this
 * @property string $currency       What the office typed the rate in; 'BHD' means no conversion happened
 * @property float|null $quote_rate The rate as typed, in `currency` — equals `rate` when currency is BHD
 * @property float|null $exchange_rate  BHD value of 1 unit of `currency`, looked up live (not typed); `rate` = quote_rate × exchange_rate
 * @property string $rate_basis
 * @property int $units           How many of the trip are sold (two cars = 2); multiplies the price
 * @property float $discount
 * @property float $vat
 * @property float $line_total
 * @property array<int, mixed>|null $extras  Extras sold with the trip ({extra_id, name, price, qty} each), at the name and price they were sold at
 * @property float $extras_total  Sum of `extras`; already inside net_amount
 * @property float $net_amount
 * @property float|null $final_amount  The price agreed with the customer ("final deal"), VAT and extras included; null = worked out from the rate
 * @property bool $meet_greet  Someone meets the passenger at this trip's pick-up, holding a name (booking trips only)
 * @property string|null $meet_greet_name
 * @property float|null $meet_greet_price  Added to the booking's total, once per trip ticked
 * @property int|null $agent_id  Who brought this job ({@see LimoAgent}); a logical reference
 * @property float|null $agent_commission  What we pay them for it (BD): our cost, never part of the customer's price
 * @property \Illuminate\Support\Carbon|null $agent_paid_at  When that commission was handed over
 * @property string|null $agent_paid_by  Who recorded it as paid
 * @property int|null $agent_expense_id  The Commission expense it was paid through (null: entered by hand, or older)
 * @property string|null $notes
 * @property string|null $signature_path   Customer's drawn signature (public disk)
 * @property Carbon|null $signed_at        When they signed — the proof's timestamp
 * @property string|null $signed_name      Name typed alongside the signature
 * @property string|null $signed_ip        Where it was signed from (audit)
 * @property Carbon|null $service_order_sent_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $completed_at
 * @property string|null $cancellation_reason
 * @property string|null $refund_outcome   none|refunded|coupon|forfeited — what the customer got back
 * @property float $refund_amount
 * @property float|null $charged_amount  What a cancelled trip is still charged when that is less than its price (cancelled on a part-paid booking); null = its price, or nothing when it is off the bill
 * @property Carbon|null $crew_notified_at   When the customer was sent the driver and car (automatic WhatsApp)
 * @property string|null $crew_notified_for  Which "car_id:driver_id" that message named
 * @property Carbon|null $crew_reminded_at   Last reminder to operations to put a car and driver on it
 * @property Carbon|null $crew_escalated_at  When the owner was told the 12-hour promise was missed
 * @property Carbon|null $push_reminded_at   Last staff-app notification to operations about it
 * @property Carbon|null $push_escalated_at  When the owner's phone was told the promise was missed
 */
final class LimoLeg extends Model
{
    protected $table = 'limo_legs';

    public const TYPE_TRANSFER = 'transfer';

    public const TYPE_CHAUFFEUR = 'chauffeur';

    public const BASIS_TRIP = 'trip';

    public const BASIS_HOUR = 'hour';

    public const BASIS_DAY = 'day';

    /**
     * Each leg is dispatched on its own, so it carries its own status —
     * mirroring the booking's, which now only summarises its legs.
     */
    public const STATUS_QUEUE = 'queue';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * The three answers to "what do we pay for this trip?", kept beside each
     * amount (`outside_cost_answer`, `driver_pay_answer`) so an empty amount
     * is never left to be guessed at:
     *
     *   amount      the amount column holds it, above zero
     *   not_agreed  somebody is owed an amount that is not known yet
     *   nothing     the amount is zero and nobody is owed
     *
     * Null (no answer) is a trip nobody was asked about: saved before the
     * question existed, or through a door that does not ask it.
     */
    public const PAY_AMOUNT = 'amount';

    public const PAY_NOT_AGREED = 'not_agreed';

    public const PAY_NOTHING = 'nothing';

    /** @var list<string> */
    public const PAY_ANSWERS = [self::PAY_AMOUNT, self::PAY_NOT_AGREED, self::PAY_NOTHING];

    /** The trip stages still to happen — what can still need a car and a driver. */
    public const OPEN_STATUSES = [self::STATUS_QUEUE, self::STATUS_CONFIRMED, self::STATUS_ACTIVE];

    /**
     * Hours before pick-up the customer is promised the driver and car — the
     * deadline operations works to.
     */
    public const CREW_PROMISE_HOURS = 12;

    /**
     * What became of the money when a trip was called off — the values stored
     * in `refund_outcome`. They live here, on the row whose column holds them,
     * because the bill reads them too: whether a cancelled trip is still
     * charged for depends on which of these it ended as.
     */
    public const REFUND_NONE = 'none';

    public const REFUND_REFUNDED = 'refunded';

    public const REFUND_COUPON = 'coupon';

    /**
     * Cancelled too late for a refund while the coupon rule was switched off:
     * the payment is kept and nothing is handed back.
     */
    public const REFUND_FORFEITED = 'forfeited';

    /**
     * Outcomes whose money stays earned on the booking, so the trip stays on
     * the bill even though it was cancelled.
     *
     * @var list<string>
     */
    public const BILLABLE_OUTCOMES = [self::REFUND_COUPON, self::REFUND_FORFEITED];

    /** First reference handed out. Kept in step with the backfill migration. */
    public const REFERENCE_START = 10000;

    /** No conversion needed — `rate` is typed directly. */
    public const DEFAULT_CURRENCY = 'BHD';

    /**
     * The longest journey the estimate offers, matching the website's own
     * "time on the road" box. Longer than that is a day's hire, not a transfer.
     */
    public const MAX_ESTIMATED_HOURS = 12;

    /** @var list<string> */
    protected $fillable = [
        'legable_type', 'legable_id', 'sequence', 'reference', 'status', 'service_type',
        'car_id', 'outside_company', 'outside_company_id', 'outside_cost', 'outside_cost_answer', 'their_driver', 'driver_id', 'driver', 'driver_payment', 'driver_pay_answer', 'from_location', 'from_country', 'from_location_url', 'to_location', 'to_country', 'to_location_url', 'start_at', 'hours', 'estimated_hours', 'days', 'units', 'vehicle',
        'vehicle_details', 'rate', 'currency', 'quote_rate', 'exchange_rate', 'rate_basis', 'discount', 'vat', 'line_total', 'extras', 'extras_total', 'net_amount', 'final_amount', 'meet_greet', 'meet_greet_name', 'meet_greet_price', 'agent_id', 'agent_commission', 'notes',
        'signature_path', 'signed_at', 'signed_name', 'signed_ip', 'service_order_sent_at',
        'cancelled_at', 'cancellation_reason', 'refund_outcome', 'refund_amount',
    ];

    protected static function booted(): void
    {
        // When a trip becomes completed, note when: it stays open to changes
        // for two days after that (TripLock). A trip created already completed
        // (an import) gets no time and is locked at once. Leaving completed
        // clears it.
        static::saving(static function (self $leg): void {
            if (! $leg->isDirty('status')) {
                return;
            }
            if ($leg->status !== self::STATUS_COMPLETED) {
                $leg->completed_at = null;
            } elseif ($leg->exists && $leg->completed_at === null) {
                $leg->completed_at = Carbon::now();
            }
        });

        // An invoice is read by when its trips ran; keep that date in step.
        $serviceDates = static function (self $leg): void {
            if ($leg->wasRecentlyCreated || ! $leg->exists || $leg->wasChanged(['start_at', 'status', 'legable_id', 'legable_type'])) {
                \Modules\Limousine\Support\InvoiceServiceDates::syncForParent((string) $leg->legable_type, (int) $leg->legable_id);
            }
        };
        static::saved($serviceDates);
        static::deleted($serviceDates);

        // The next trip number follows on from the highest one on file. It used
        // to be derived from the row id (REFERENCE_START - 1 + id), but imports
        // and re-imports ran the id counter far ahead of the trip numbers, so
        // new trips came out as 41,7xx while the real sequence was at 26,2xx.
        // The unique index still guards the number: two trips saved at the same
        // moment that pick the same one simply take the next.
        static::created(static function (self $leg): void {
            if ($leg->reference !== null && $leg->reference !== '') {
                return;
            }

            // A quote's trip is never dispatched and nobody sees its number (a
            // converted quote gets fresh trips); numbering it only left gaps
            // between the booking trips.
            if ($leg->legable_type === (new LimoQuotation())->getMorphClass()) {
                return;
            }

            for ($attempt = 0; $attempt < 5; $attempt++) {
                $leg->reference = self::nextReference();
                try {
                    $leg->saveQuietly();

                    return;
                } catch (QueryException $e) {
                    if ($attempt === 4) {
                        throw $e;
                    }
                }
            }
        });
    }

    /**
     * One more than the highest trip number on file (numerically — "100000"
     * outranks "99999"), never below REFERENCE_START, skipping any number
     * already taken.
     */
    public static function nextReference(): string
    {
        // Longest first, then highest: for digit strings that is numeric order.
        // A handful are read so a stray non-numeric reference can't hide the
        // real top number.
        $top = self::query()
            ->whereNotNull('reference')
            ->where('reference', '!=', '')
            ->orderByRaw('LENGTH(reference) DESC')
            ->orderByDesc('reference')
            ->limit(50)
            ->pluck('reference')
            ->first(static fn (mixed $ref): bool => is_string($ref) && ctype_digit($ref));

        $next = is_string($top)
            ? max(self::REFERENCE_START, (int) $top + 1)
            : self::REFERENCE_START;

        while (self::query()->where('reference', (string) $next)->exists()) {
            $next++;
        }

        return (string) $next;
    }

    /** @var array<string, mixed> */
    protected $attributes = [
        'service_type' => self::TYPE_TRANSFER,
        'days' => 1,
        'units' => 1,
        'rate' => 0,
        'currency' => self::DEFAULT_CURRENCY,
        'rate_basis' => self::BASIS_TRIP,
        'discount' => 0,
        'vat' => 0,
        'line_total' => 0,
        'extras_total' => 0,
        'net_amount' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'legable_id' => 'integer',
            'sequence' => 'integer',
            'car_id' => 'integer',
            'outside_company_id' => 'integer',
            'outside_cost' => 'float',
            'their_driver' => 'boolean',
            'driver_id' => 'integer',
            'start_at' => 'datetime',
            'crew_notified_at' => 'datetime',
            'crew_reminded_at' => 'datetime',
            'crew_escalated_at' => 'datetime',
            'push_reminded_at' => 'datetime',
            'push_escalated_at' => 'datetime',
            'hours' => 'float',
            'estimated_hours' => 'integer',
            'driver_payment' => 'float',
            'days' => 'integer',
            'units' => 'integer',
            'rate' => 'float',
            'quote_rate' => 'float',
            'exchange_rate' => 'float',
            'discount' => 'float',
            'vat' => 'float',
            'line_total' => 'float',
            'extras' => 'array',
            'extras_total' => 'float',
            'net_amount' => 'float',
            'final_amount' => 'float',
            'meet_greet' => 'boolean',
            'meet_greet_price' => 'float',
            'agent_id' => 'integer',
            'agent_commission' => 'float',
            'agent_paid_at' => 'datetime',
            'signed_at' => 'datetime',
            'service_order_sent_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
            'refund_amount' => 'float',
            'charged_amount' => 'float',
        ];
    }

    /**
     * Does this trip still belong on the bill?
     *
     * A cancelled trip is not charged for — nobody pays for a car that never
     * came. The exception is one cancelled too late to be refunded: that money
     * was forfeited and handed back as credit instead, so it stays earned on
     * the booking it was paid to, and the coupon carries the customer's half of
     * it. Taking it off the bill as well would give the same money away twice.
     */
    /**
     * When the car is expected to arrive, or null when nobody has said.
     *
     * A transfer arrives its estimated time after it leaves; with no estimate
     * there is no ETA (a guess shown as fact is worse than a blank). A
     * chauffeur job is "arrived" when its last day's hours run out, which is
     * when the car is free again.
     */
    public function eta(): ?Carbon
    {
        if ($this->start_at === null) {
            return null;
        }

        if ($this->service_type === self::TYPE_CHAUFFEUR) {
            $hours = (float) ($this->hours ?? 0);

            return $hours > 0
                ? $this->start_at->copy()->addDays(max(0, $this->days - 1))->addMinutes((int) round($hours * 60))
                : null;
        }

        $estimate = (int) ($this->estimated_hours ?? 0);

        return $estimate > 0 ? $this->start_at->copy()->addHours($estimate) : null;
    }

    public function isBillable(): bool
    {
        return $this->status !== self::STATUS_CANCELLED
            || in_array($this->refund_outcome, self::BILLABLE_OUTCOMES, true);
    }

    /**
     * Cancelled on a booking paid only in part: it stays on the bill for the
     * part that was paid (handed back as a coupon, or kept), not for its
     * price. Set by {@see \Modules\Limousine\Services\TripCancellation}
     * alone and cleared when the trip is restored.
     */
    public function isPartCharged(): bool
    {
        return $this->status === self::STATUS_CANCELLED
            && $this->charged_amount !== null
            && in_array($this->refund_outcome, self::BILLABLE_OUTCOMES, true);
    }

    /**
     * What this trip adds to the bill: its price, nothing once it is
     * cancelled and not charged, or the part kept when it was cancelled on a
     * part-paid booking. Every paper and total that prints a trip's charge
     * reads this, so they cannot disagree with the booking's fare
     * ({@see LimoBooking::recalcTotal()}, {@see billedSql()}).
     */
    public function billedAmount(): float
    {
        if (! $this->isBillable()) {
            return 0.0;
        }

        return round($this->isPartCharged() ? (float) $this->charged_amount : (float) $this->net_amount, 3);
    }

    /**
     * The VAT inside {@see billedAmount()}: the trip's own, or the same share
     * of it when only part of the price is charged.
     */
    public function billedVat(): float
    {
        if (! $this->isBillable()) {
            return 0.0;
        }

        $vat = round((float) $this->vat, 3);
        if (! $this->isPartCharged()) {
            return $vat;
        }

        $price = (float) $this->net_amount;

        return $price > 0.0005 ? round($vat * min(1.0, (float) $this->charged_amount / $price), 3) : 0.0;
    }

    /**
     * {@see billedAmount()} in SQL, for a query already narrowed to the trips
     * on the bill. `$legs` is the trips table or its alias.
     */
    public static function billedSql(string $legs = 'limo_legs'): string
    {
        $cancelled = \Illuminate\Support\Facades\DB::connection()->getPdo()->quote(self::STATUS_CANCELLED);

        return "(case when {$legs}.status = {$cancelled} and {$legs}.charged_amount is not null"
            . " then {$legs}.charged_amount else {$legs}.net_amount end)";
    }

    /** Whether a car is on this trip: one of ours, or another company's. */
    public function hasCar(): bool
    {
        return $this->car_id !== null || $this->hasOutsideCar();
    }

    /** Whether the trip runs in another company's car (driven by their driver or one of ours). */
    public function hasOutsideCar(): bool
    {
        return $this->car_id === null && trim((string) $this->outside_company) !== '';
    }

    /** Whether a car AND a driver are both on this trip. */
    public function hasCarAndDriver(): bool
    {
        return $this->hasCar() && $this->driver_id !== null;
    }

    /**
     * A driver's NAME is on the trip but no driver from the register: it was
     * typed in, or brought over by an import. The trip reads as having a
     * driver, yet there is nobody to send a trip link or a bills link to, so
     * its trip number copies the full message (see LimoQueueRows::copyKind()).
     */
    public function driverIsNameOnly(): bool
    {
        return $this->driver_id === null && trim((string) $this->driver) !== '';
    }

    /**
     * A trip still to be done whose driver is a name only: the one the screens
     * mark "not linked", so somebody picks the driver from the register.
     */
    public function driverNotLinked(): bool
    {
        return $this->driverIsNameOnly() && in_array($this->status, self::OPEN_STATUSES, true);
    }

    /**
     * The car as the customer is told it: model (colour) and plate. Another
     * company's car is what was typed for it, with no plate on file. Null when
     * the trip has no car, or its fleet car was deleted.
     *
     * @return array{car: string, plate: string}|null
     */
    public function carForCustomer(): ?array
    {
        if ($this->hasOutsideCar()) {
            return ['car' => trim((string) $this->vehicle), 'plate' => ''];
        }

        $car = $this->car_id !== null ? \Modules\Rental\Models\Vehicle::query()->find($this->car_id) : null;
        if ($car === null) {
            return null;
        }

        $name = trim((string) $car->name);
        $color = trim((string) $car->color);

        return ['car' => $color !== '' ? $name . ' (' . $color . ')' : $name, 'plate' => trim((string) $car->plate_no)];
    }

    /**
     * Which car and driver are on the trip, as one string, so "the same two
     * as before" can be told apart from a change. Another company's car is
     * named by company and car, since it has no id.
     */
    public function crewKey(): string
    {
        $car = $this->hasOutsideCar()
            ? 'outside:' . mb_strtolower(trim((string) $this->outside_company) . '/' . trim((string) $this->vehicle))
            : (string) $this->car_id;

        return $car . ':' . $this->driver_id;
    }

    /**
     * Narrow a query to trips still missing a car or a driver. $prefix is the
     * table name when the legs are joined ("limo_legs.").
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>|\Illuminate\Database\Query\Builder  $query
     */
    public static function whereMissingCrew(\Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query, string $prefix = ''): void
    {
        $query->where(static function ($q) use ($prefix): void {
            $q->where(static function ($car) use ($prefix): void {
                $car->whereNull($prefix . 'car_id')
                    ->where(static fn ($c) => $c->whereNull($prefix . 'outside_company')->orWhere($prefix . 'outside_company', ''));
            })->orWhereNull($prefix . 'driver_id');
        });
    }

    /**
     * How pressing it is that this trip has no car or no driver:
     *
     * - `due`  — inside the 12 hours the customer was promised the details
     *            (or already past pick-up): the promise is being broken now;
     * - `soon` — the 12 hours before that: still time, but not much;
     * - null   — crewed, closed, or more than a day away.
     */
    public function crewUrgency(\DateTimeInterface $now): ?string
    {
        if (! in_array($this->status, self::OPEN_STATUSES, true)
            || $this->start_at === null
            || $this->hasCarAndDriver()) {
            return null;
        }

        $hoursLeft = ($this->start_at->getTimestamp() - $now->getTimestamp()) / 3600;

        if ($hoursLeft <= self::CREW_PROMISE_HOURS) {
            return 'due';
        }

        return $hoursLeft <= self::CREW_PROMISE_HOURS * 2 ? 'soon' : null;
    }

    /**
     * The car as an invoice names it: the type agreed at booking ("Car
     * details"), else the booking's own car type (where the old system kept
     * it), else the model of the car picked from the fleet — model only, never
     * the plate, since the customer is billed for a kind of car, not a plate.
     */
    /**
     * The name held up at this trip's pick-up when someone meets the passenger
     * there, or null when nobody does. Read from the trip; a database not yet
     * migrated (no column) falls back to the booking's old single tick.
     */
    public function meetGreetName(?LimoBooking $booking = null): ?string
    {
        $own = $this->getAttribute('meet_greet');
        if ($own !== null) {
            return (bool) $own ? trim((string) ($this->meet_greet_name ?? '')) : null;
        }

        $booking ??= $this->legable instanceof LimoBooking ? $this->legable : null;

        return $booking !== null && (bool) $booking->meet_greet ? trim((string) ($booking->meet_greet_name ?? '')) : null;
    }

    public function billedVehicle(?Model $parent = null): string
    {
        $details = trim((string) ($this->vehicle_details ?? ''));
        if ($details !== '') {
            return $details;
        }

        $type = trim((string) ($parent?->getAttribute('car_type') ?? ''));
        if ($type !== '') {
            return ucfirst($type);
        }

        return trim(explode('·', (string) ($this->vehicle ?? ''))[0]);
    }

    /** Whether the customer has signed this leg's Service Order. */
    public function isSigned(): bool
    {
        return $this->signed_at !== null && $this->signature_path !== null;
    }

    /**
     * Public URL of the drawn signature, or null when unsigned — or when the
     * stored file has since gone missing, so a stale path renders nothing
     * rather than a broken image on the printed proof.
     */
    public function signatureUrl(): ?string
    {
        if (! $this->isSigned()) {
            return null;
        }

        $disk = Storage::disk('public');

        return $disk->exists((string) $this->signature_path)
            ? $disk->url((string) $this->signature_path)
            : null;
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function legable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Who brought this job and is paid a commission for it.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<LimoAgent, $this>
     */
    public function agent(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(LimoAgent::class, 'agent_id');
    }

    /**
     * The extras sold with this trip, cleaned up for printing: each with its
     * name, price, count and amount (price × count).
     *
     * @return list<array{name: string, price: float, qty: int, amount: float}>
     */
    public function extraLines(): array
    {
        $lines = [];
        foreach ((array) ($this->extras ?? []) as $extra) {
            if (! is_array($extra)) {
                continue;
            }
            $qty = max(1, (int) ($extra['qty'] ?? 1));
            $price = round((float) ($extra['price'] ?? 0), 3);
            $lines[] = [
                'name' => trim((string) ($extra['name'] ?? '')),
                'price' => $price,
                'qty' => $qty,
                'amount' => round($price * $qty, 3),
            ];
        }

        return $lines;
    }

    /**
     * What a list of extras comes to: price × count, summed.
     *
     * @param  iterable<mixed>  $extras
     */
    public static function extrasTotalFor(iterable $extras): float
    {
        $sum = 0.0;
        foreach ($extras as $extra) {
            if (is_array($extra)) {
                $sum += (float) ($extra['price'] ?? 0) * max(1, (int) ($extra['qty'] ?? 1));
            }
        }

        return round($sum, 3);
    }

    /**
     * Gross leg amount before discount/VAT:
     *   - per hour → rate × hours × days
     *   - per day  → rate × days
     *   - per trip → rate (flat)
     * …times the units: two cars for the same trip cost twice the rate.
     */
    public static function grossFor(string $basis, float $rate, ?float $hours, int $days, int $units = 1): float
    {
        $days = max(1, $days);
        $units = max(1, $units);
        $gross = match ($basis) {
            self::BASIS_HOUR => $rate * (float) ($hours ?? 0) * $days,
            self::BASIS_DAY => $rate * $days,
            default => $rate,
        };

        return round($gross * $units, 3);
    }

    /** Net leg = gross − discount + VAT (never below zero before VAT). */
    public static function netFor(string $basis, float $rate, ?float $hours, int $days, float $discount, float $vat, int $units = 1): float
    {
        return round(max(0.0, self::grossFor($basis, $rate, $hours, $days, $units) - $discount) + $vat, 3);
    }

    /**
     * The discount a "final deal" stands for: the gap between the price
     * worked out from the rate (VAT and extras included) and the price agreed.
     *
     * The deal is kept as a discount, not as a second total, so every place
     * that adds a trip up (the invoice, the quotation, the bill) still lands on
     * the agreed price without knowing a deal exists. Never below zero: a deal
     * above the worked-out price is refused on the form, never turned into a
     * negative discount on a customer's paper.
     */
    public static function discountForFinal(float $gross, float $vat, float $extrasTotal, float $final): float
    {
        return round(max(0.0, $gross + $vat + $extrasTotal - $final), 3);
    }

    /**
     * The BHD rate every calculation uses: the rate the office typed in
     * `currency`, times that currency's BHD value (looked up live, not
     * typed — see `HandlesTripLegs::fetchExchangeRateFor()`). BHD itself
     * needs no conversion — the exchange rate is meaningless there and is
     * never looked up — so it passes straight through.
     */
    public static function bhdRate(string $currency, float $quoteRate, ?float $exchangeRate): float
    {
        if ($currency === self::DEFAULT_CURRENCY) {
            return round($quoteRate, 3);
        }

        return round($quoteRate * (float) ($exchangeRate ?? 0), 3);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function serviceTypeOptions(): array
    {
        return [
            ['value' => self::TYPE_TRANSFER, 'label' => 'Pick & drop (transfer)'],
            ['value' => self::TYPE_CHAUFFEUR, 'label' => 'Chauffeur (hours)'],
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function rateBasisOptions(): array
    {
        return [
            ['value' => self::BASIS_TRIP, 'label' => 'Per trip'],
            ['value' => self::BASIS_HOUR, 'label' => 'Per hour'],
            ['value' => self::BASIS_DAY, 'label' => 'Per day'],
        ];
    }
}
