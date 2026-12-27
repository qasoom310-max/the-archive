<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use App\Erp\Web\WebsiteOrigin;
use App\Erp\Security\Permission;
use App\Erp\Views\ValueFormat;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Livewire\Concerns\ScrollsToFirstError;
use App\Erp\Activity\ActivityLogger;
use App\Models\User;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Modules\Limousine\Services\CouponRedeemer;
use Modules\Limousine\Support\CouponBalance;
use Modules\Rental\Services\RentalAgreementSender;
use Modules\Rental\Services\ReturnCorrection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Rental\Models\Branch;
use Modules\Rental\Models\Driver;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalReceipt;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\RentalDocumentEmails;

/**
 * Bespoke rental-order form: pick a customer + vehicle + dates + rate and the
 * totals compute live; Save persists a draft, then Start / Close / Cancel /
 * Mark-paid drive the state machine (which keeps the vehicle's availability in
 * sync). A generic engine form can't do the live maths or the transitions, so
 * this is hand-built.
 */
#[Layout('components.layouts.app')]
#[Title('Order')]
final class OrderForm extends Component
{
    use GuardsModelAccess;
    use ScrollsToFirstError;

    protected function accessModelKey(): string
    {
        return 'rental.order';
    }

    /** The record being edited — server-set only; the browser must not repoint it. */
    #[Locked]
    public ?int $id = null;

    public string $order_date = '';

    public ?int $customer_id = null;

    public string $phone = '';

    public ?int $vehicle_id = null;

    public string $pickup_mileage = '';

    public ?int $driver_id = null;

    public string $additional_driver = '';

    public string $additional_driver_license = '';

    public ?int $branch_id = null;

    public string $start_date = '';

    public string $end_date = '';

    public string $hired_time = '';

    /** When the customer is to bring the car back (optional). */
    public string $return_time = '';

    /** Where the customer is to hand the car back (optional). */
    public string $return_location = '';

    public string $rate_type = 'daily';

    public string $rate = '0';

    public string $discount = '0';

    public string $vat_rate = '10';

    /** Drop-off — deliver the car (flat RentalOrder::DELIVERY_FEE when on). */
    public bool $delivery = false;

    /** Pick-up — collect the car back (flat RentalOrder::PICKUP_FEE when on). */
    public bool $pickup = false;

    /** Where to deliver the car — shown/required only when Delivery is on. */
    public string $delivery_location = '';

    public string $advance_amount = '0';

    /**
     * The day the money in a changed Advance was received (Y-m-d). Blank means
     * today. It dates the payment line the order writes; it is not a column.
     */
    public string $payment_date = '';

    /** A limousine refund coupon being spent on this rental, if any. */
    public string $couponCode = '';

    /**
     * The customer's whole coupon balance is going towards this order
     * ({@see CouponRedeemer::applyBalance()}): one balance per customer (the
     * owner's decision, 2026-12-24). Locked: switched on by useCouponBalance()
     * or by the address the Coupons page opens, never by a value the browser
     * sends.
     */
    #[Locked]
    public bool $couponBalanceOn = false;

    /**
     * What the customer on this form holds, read once per request: the form
     * asks for it several times while it draws.
     *
     * @var array{0: int, 1: ?CouponBalance}|null
     */
    private ?array $couponHolding = null;

    /** What we pay the outside vendor for this booking (outside cars only). */
    public string $outside_cost = '0';

    public string $deposit = '0';

    public string $payment_type = 'cash';

    public string $notes = '';

    /** Why a closed order is being changed: required from anyone but the owner. */
    public string $closedEditReason = '';

    /**
     * Document uploads. Stored paths come from the direct-upload controller
     * (a single synchronous POST that works on Hostinger shared hosting, unlike
     * Livewire's two-phase async upload). Empty = "no new file".
     */
    public string $cprImagePath = '';

    public string $licenseImagePath = '';

    public ?string $existingCprImage = null;

    public ?string $existingLicenseImage = null;

    // ── Handover (Start) capture modal ───────────────────────────────────
    public bool $showHandover = false;

    public string $handover_km = '';

    public string $handover_fuel = 'full';

    public string $handover_notes = '';

    public string $handover_video_url = '';

    // ── Return (Close) capture modal ─────────────────────────────────────
    public bool $showReturn = false;

    public string $return_km = '';

    public string $return_fuel = 'full';

    /** Fuel level the customer RECEIVED (read-only hint on the return modal). */
    public string $receivedFuel = '';

    /** Refuel amount the employee enters for a fuel shortfall (BHD). */
    public string $fuel_charge = '0';

    /** The correct-the-return box (owner only) and what is typed in it. */
    public bool $showCorrection = false;

    /** @var array{return_km: string, return_fuel: string, fuel_charge: string, extra_charge: string, extra_charge_note: string, reason: string} */
    public array $fix = ['return_km' => '', 'return_fuel' => 'full', 'fuel_charge' => '', 'extra_charge' => '', 'extra_charge_note' => '', 'reason' => ''];

    /** Free-form extra charge added at return (extra day, fee…) and what it's for. */
    public string $extra_charge = '0';

    public string $extra_charge_note = '';

    public bool $has_damage = false;

    public string $damage_notes = '';

    public string $damage_video_url = '';

    /** Mandatory video of the car's condition on return. */
    public string $return_video_url = '';

    /** Traffic-fines check modal (staff record any fine during the deposit hold). */
    public bool $showFines = false;

    public string $fines_amount = '0';

    public string $fines_notes = '';

    /** Deposit settlement modal (accountant / super-admin only). */
    public bool $showDeposit = false;

    /** refund | deduct | forfeit */
    public string $depositOutcome = 'refund';

    public string $deposit_deducted = '0';

    public string $deposit_reason = '';

    /** @var array<int, string> Uploaded evidence-photo paths (direct upload). */
    public array $depositPhotoPaths = [];

    /** "Deposit received" window: the counter records the deposit handed over. */
    public bool $showDepositReceive = false;

    public string $depositReceiveAmount = '';

    public string $depositReceiveMethod = 'cash';

    public string $depositReceiveDate = '';

    /** Inline "New customer" modal (shared transport customer). */
    public bool $addingCustomer = false;

    /** @var array<string, string> */
    public array $newCustomer = ['name' => '', 'phone' => '', 'email' => '', 'cpr' => '', 'license_no' => ''];

    // Read-only state surfaced in the status panel.
    public string $reference = '';

    public string $state = RentalOrder::STATE_DRAFT;

    public string $payment_status = RentalOrder::PAYMENT_UNPAID;

    public bool $payment_confirmed = false;

    public function mount(int|string|null $id = null): void
    {
        // A route segment is always a string, and a non-numeric one
        // ("new") means a new record rather than a bad request.
        $id = is_numeric($id) ? (int) $id : null;

        $this->guardAccess(Permission::Read);
        $this->payment_date = now()->toDateString();
        if ($id !== null) {
            $order = RentalOrder::query()->find($id);
            if ($order !== null) {
                $this->id = $order->id;
                $this->order_date = $order->order_date?->format('Y-m-d') ?? '';
                $this->customer_id = $order->customer_id;
                $this->phone = $order->phone ?? '';
                $this->vehicle_id = $order->vehicle_id;
                $this->pickup_mileage = $order->pickup_mileage !== null ? (string) $order->pickup_mileage : '';
                $this->driver_id = $order->driver_id;
                $this->additional_driver = $order->additional_driver ?? '';
                $this->additional_driver_license = $order->additional_driver_license ?? '';
                $this->branch_id = $order->branch_id;
                $this->start_date = $order->start_date?->format('Y-m-d') ?? '';
                $this->end_date = $order->end_date?->format('Y-m-d') ?? '';
                $this->hired_time = $order->hired_time ?? '';
                $this->return_time = (string) ($order->getAttribute('return_time') ?? '');
                $this->return_location = (string) ($order->getAttribute('return_location') ?? '');
                $this->rate_type = $order->rate_type;
                $this->rate = (string) $order->rate;
                $this->discount = (string) $order->discount;
                $this->vat_rate = (string) $order->vat_rate;
                $this->delivery = $order->delivery;
                $this->pickup = $order->pickup;
                $this->delivery_location = $order->delivery_location ?? '';
                $this->advance_amount = (string) $order->advance_amount;
                $this->outside_cost = (string) $order->outside_cost;
                $this->deposit = (string) $order->deposit;
                $this->payment_type = $order->payment_type ?? 'cash';
                $this->notes = $order->notes ?? '';
                $this->existingCprImage = $order->cpr_image_path;
                $this->existingLicenseImage = $order->license_image_path;
                $this->reference = $order->reference ?? '';
                $this->state = $order->state;
                $this->payment_status = $order->payment_status;
                $this->payment_confirmed = $order->payment_confirmed;

                return;
            }
        }

        // New order: today's date, and a sensible default range (today → tomorrow).
        $this->order_date = now()->format('Y-m-d');
        $this->start_date = now()->format('Y-m-d');
        $this->end_date = now()->addDay()->format('Y-m-d');

        $this->seedCoupon();
    }

    /**
     * Started from a customer's credit — "use this coupon on a rental car".
     *
     * The credit is issued by the limousine side, but it is the CUSTOMER's
     * money and they are entitled to spend it here. Code and customer travel in
     * the URL so neither is retyped and a mistyped code cannot lose them their
     * balance; the credit itself is applied on save, once there is a total for
     * it to come off.
     */
    private function seedCoupon(): void
    {
        $code = trim((string) request()->query('coupon', ''));
        if ($code !== '') {
            $this->couponCode = $code;
        }

        $customer = (int) request()->query('customer', 0);
        if ($customer > 0 && RentalCustomer::query()->whereKey($customer)->exists()) {
            $this->customer_id = $customer;

            // "Use" on a customer's line of the Coupons page: the whole of
            // what they hold, with no code to carry.
            if ($code === '' && (string) request()->query('balance', '') === '1' && $this->maySpendCredit()) {
                $this->useCouponBalance();
            }
        }
    }

    /** Whoever may save this order may put the customer's credit on it. */
    private function maySpendCredit(): bool
    {
        return $this->mayAccess($this->id === null ? Permission::Create : Permission::Write);
    }

    /**
     * Put the customer's whole coupon balance towards this order.
     *
     * Nothing is taken here: the amount shows against the total, and it comes
     * off their coupons when the order is saved. A code carried in is dropped:
     * one or the other, so the same credit is never counted twice.
     */
    public function useCouponBalance(): void
    {
        $this->guardSave($this->id === null);

        if ($this->customerCouponBalance() <= 0.001) {
            $this->couponBalanceOn = false;

            return;
        }

        $this->couponCode = '';
        $this->couponBalanceOn = true;
    }

    public function dropCouponBalance(): void
    {
        $this->couponBalanceOn = false;
    }

    /** A code carried in from the Coupons page, set aside before the order is saved. */
    public function dropCouponCode(): void
    {
        $this->couponCode = '';
    }

    /** What the customer on this form can put towards it today. */
    private function customerCouponBalance(): float
    {
        return $this->customerCoupons()?->balance() ?? 0.0;
    }

    private function customerCoupons(): ?CouponBalance
    {
        if ($this->customer_id === null) {
            return null;
        }

        $id = (int) $this->customer_id;
        if ($this->couponHolding === null || $this->couponHolding[0] !== $id) {
            // Coupons belong to the Limousine app. A database that runs Rent a
            // Car without it has no coupons to read, and nothing to offer.
            $this->couponHolding = [$id, CouponBalance::installed() ? CouponBalance::ofCustomer($id) : null];
        }

        return $this->couponHolding[1];
    }

    /**
     * @return array<string, list<string>>
     */
    protected function rules(): array
    {
        return [
            // The order's own date follows the same rule as the pick-up date.
            'order_date' => $this->mayUsePastDate('order_date', $this->order_date)
                ? ['nullable', 'date']
                : ['nullable', 'date', 'after_or_equal:today'],
            'customer_id' => ['required', 'integer'],
            'phone' => ['nullable', 'string', 'max:50'],
            'vehicle_id' => ['required', 'integer'],
            'pickup_mileage' => ['nullable', 'numeric', 'min:0'],
            'driver_id' => ['nullable', 'integer'],
            'additional_driver' => ['nullable', 'string', 'max:255'],
            'additional_driver_license' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer'],
            // From today on, unless the person is allowed a past date (the
            // owner, or someone he ticked) or the order already carries this
            // date: an order that began last week must still be editable today.
            // The owner's call, 2026-12-19, taking back the 2026-12-17 opening.
            // A past date that is set is still noted in the activity log.
            'start_date' => $this->mayUsePastDate('start_date', $this->start_date)
                ? ['required', 'date']
                : ['required', 'date', 'after_or_equal:today'],
            // Return must be a LATER day than pick-up (no same / earlier day).
            'end_date' => ['required', 'date', 'after:start_date'],
            'hired_time' => ['required', 'string', 'max:10'],
            'return_time' => ['nullable', 'date_format:H:i'],
            'return_location' => ['nullable', 'string', 'max:255'],
            'rate_type' => ['required', 'in:daily,weekly,monthly'],
            'rate' => ['required', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'delivery' => ['boolean'],
            'pickup' => ['boolean'],
            // Either service needs a location; otherwise the box is hidden and ignored.
            'delivery_location' => $this->delivery || $this->pickup ? ['required', 'string', 'max:255'] : ['nullable', 'string', 'max:255'],
            'advance_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_date' => ['nullable', 'date', 'before_or_equal:today'],
            'deposit' => ['nullable', 'numeric', 'min:0'],
            'payment_type' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'start_date.after_or_equal' => __('The pick-up date can’t be in the past. Only a person the owner allowed can use a past date.'),
            'order_date.after_or_equal' => __('The order date can’t be in the past. Only a person the owner allowed can use a past date.'),
            'end_date.after' => __('The return date must be after the pick-up date.'),
            'payment_date.before_or_equal' => __('The payment date can’t be after today.'),
        ];
    }

    /** The owner and the people he ticked (users.can_backdate_rentals). */
    private function canBackdate(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->canBackdateRentals();
    }

    /**
     * Whether this date box may hold a day before today: the person is allowed
     * to backdate, or an existing order is being saved with the date it
     * already has. Keeping a date is not backdating: without this, nobody but
     * a backdater could edit an order once its first day had passed.
     */
    private function mayUsePastDate(string $column, string $value): bool
    {
        if ($this->canBackdate()) {
            return true;
        }
        if ($this->id === null || $value === '') {
            return false;
        }

        $saved = RentalOrder::query()->whereKey($this->id)->value($column);

        try {
            return $saved !== null
                && Carbon::parse((string) $saved)->toDateString() === Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            // Not a date at all: the "date" rule refuses it.
            return false;
        }
    }

    /** Picking a vehicle pre-fills its rate + deposit + branch + current mileage. */
    public function updatedVehicleId(mixed $value): void
    {
        $vehicle = $value !== null && $value !== '' ? Vehicle::query()->find((int) $value) : null;
        if ($vehicle === null) {
            return;
        }

        // An order from a website request keeps the price the customer was
        // quoted: choosing the car must not swap in the car's own rate/deposit.
        if ($this->websiteRequest() === null) {
            $this->applyVehicleRate($vehicle);
            $this->deposit = (string) $vehicle->deposit;
        }
        if ($this->pickup_mileage === '' && $vehicle->odometer !== null) {
            $this->pickup_mileage = (string) $vehicle->odometer;
        }
        if ($this->branch_id === null) {
            $this->branch_id = $vehicle->branch_id;
        }
        // For an outside (rented-in) car, suggest the vendor cost from the car's
        // agreed purchase price; cleared for an owned car.
        $this->outside_cost = $vehicle->is_outside ? (string) $vehicle->purchase_price : '0';
    }

    /** Picking a customer pre-fills their phone (a snapshot on the order). */
    public function updatedCustomerId(mixed $value): void
    {
        // The balance belongs to the customer who was on the form: another
        // customer's is offered afresh, never carried over.
        $this->couponBalanceOn = false;

        $customer = $value !== null && $value !== '' ? RentalCustomer::query()->find((int) $value) : null;
        if ($customer !== null) {
            // Auto-fill the phone from the chosen customer (still editable, and
            // refreshes if a different customer is picked).
            $this->phone = (string) ($customer->phone ?? '');
        }
    }

    /** Switching the rate type re-suggests the matching rate for the vehicle. */
    public function updatedRateType(): void
    {
        $vehicle = $this->vehicle_id !== null ? Vehicle::query()->find($this->vehicle_id) : null;
        if ($vehicle !== null && $this->websiteRequest() === null) {
            $this->applyVehicleRate($vehicle);
        }
    }

    private function applyVehicleRate(Vehicle $vehicle): void
    {
        $this->rate = (string) match ($this->rate_type) {
            'weekly' => $vehicle->weekly_rate,
            'monthly' => $vehicle->monthly_rate,
            default => $vehicle->daily_rate,
        };
    }

    public function save(): void
    {
        $this->guardSave($this->id === null);
        // A closed order is locked: only the owner, and the people he names
        // (users.can_edit_closed_rentals), may edit it after the fact; the
        // named ones must say why. (The UI also disables the fields and hides
        // the Save button, but this is the authoritative server-side guard.)
        $closedEdit = false;
        if ($this->id !== null && ! $this->isSuperAdmin()) {
            $existing = RentalOrder::query()->find($this->id);
            if ($existing !== null && $existing->state === RentalOrder::STATE_CLOSED) {
                abort_unless($this->mayEditClosed(), 403);
                $closedEdit = true;
                $this->validate(
                    ['closedEditReason' => ['required', 'string', 'min:5', 'max:500']],
                    [],
                    ['closedEditReason' => __('reason for the change')],
                );
            }
        }

        // On a validation failure, point the user at the first missing field
        // (the form is long and the Save button sits at the bottom).
        try {
            $this->validateFocusing();
        } catch (ValidationException $e) {
            $this->dispatch('order-scroll-to-error');

            throw $e;
        }

        // Block double-booking: refuse if the car is already held (reserved or
        // rented) by another open order over overlapping dates.
        if ($this->vehicle_id !== null) {
            $conflict = RentalOrder::overlappingOpenOrder(
                $this->vehicle_id,
                Carbon::parse($this->start_date),
                Carbon::parse($this->end_date),
                $this->id,
            );
            if ($conflict !== null) {
                $this->addError('vehicle_id', __('This car is already booked (:ref) for overlapping dates.', ['ref' => $conflict->reference ?? '']));

                return;
            }
        }

        $order = $this->id !== null ? RentalOrder::query()->find($this->id) : new RentalOrder();
        if ($order === null) {
            return;
        }

        $wasNew = ! $order->exists;

        if ($wasNew) {
            $order->created_by_user_id = Auth::id();
        }

        // Remember the previously-held car so we can release it if it changes.
        $previousVehicleId = $order->exists ? $order->vehicle_id : null;

        $order->order_date = $this->order_date !== '' ? Carbon::parse($this->order_date) : null;
        $order->customer_id = $this->customer_id;
        $order->phone = $this->trimOrNull($this->phone);
        $order->vehicle_id = $this->vehicle_id;
        $order->pickup_mileage = $this->pickup_mileage !== '' ? (int) $this->pickup_mileage : null;
        $order->driver_id = $this->driver_id;
        $order->additional_driver = $this->trimOrNull($this->additional_driver);
        $order->additional_driver_license = $this->trimOrNull($this->additional_driver_license);
        $order->branch_id = $this->branch_id;
        $order->start_date = Carbon::parse($this->start_date);
        $order->end_date = Carbon::parse($this->end_date);
        $order->hired_time = $this->trimOrNull($this->hired_time);
        if (\Illuminate\Support\Facades\Schema::hasColumn('rental_orders', 'return_time')) {
            $order->setAttribute('return_time', $this->trimOrNull($this->return_time));
            $order->setAttribute('return_location', $this->trimOrNull($this->return_location));
        }
        $order->rate_type = $this->rate_type;
        $order->rate = (float) $this->rate;
        $order->discount = $this->toFloat($this->discount);
        $order->vat_rate = RentalOrder::DEFAULT_VAT_RATE; // fixed rate, not user-editable
        $order->delivery = $this->delivery;
        $order->pickup = $this->pickup;
        // Keep a location only while a drop-off or pick-up is on; clear it otherwise.
        $order->delivery_location = ($this->delivery || $this->pickup) ? $this->trimOrNull($this->delivery_location) : null;
        $order->advance_amount = $this->toFloat($this->advance_amount);
        // The line the order writes for a changed Advance carries the day chosen.
        $order->paymentDate = $this->payment_date !== '' ? Carbon::parse($this->payment_date)->toDateString() : null;
        $order->outside_cost = $this->toFloat($this->outside_cost);
        $order->deposit = $this->toFloat($this->deposit);
        $order->payment_type = $this->trimOrNull($this->payment_type);
        $order->notes = $this->trimOrNull($this->notes);

        if ($this->cprImagePath !== '') {
            $order->cpr_image_path = $this->cprImagePath;
        }
        if ($this->licenseImagePath !== '') {
            $order->license_image_path = $this->licenseImagePath;
        }

        $order->recalcTotals();

        // A pick-up date set in the past moves the hire into an earlier day's
        // (or month's) figures, so who did it is kept.
        $pastPickup = $order->isDirty('start_date')
            && $order->start_date !== null
            && $order->start_date->lt(now()->startOfDay())
            ? 'Pick-up date set in the past: ' . $order->start_date->toDateString()
            : null;

        $order->save();

        app(ActivityLogger::class)->logFor(
            $order,
            $wasNew ? 'created' : 'updated',
            $closedEdit ? 'Closed order changed. Reason: ' . trim($this->closedEditReason) : $pastPickup,
        );

        // Abdullah: praise and a push on a new order, a question on an odd rate.
        app(\Modules\Rental\Services\AbdullahOrderWatch::class)->saved($order, $wasNew, Auth::user() instanceof User ? Auth::user() : null);

        // Hold the car: a draft reserves it. If the vehicle changed, free the
        // old one (when nothing else holds it).
        if ($previousVehicleId !== null && $previousVehicleId !== $order->vehicle_id) {
            RentalOrder::releaseVehicleIfUnheld($previousVehicleId, $order->id);
        }
        if ($order->state === RentalOrder::STATE_DRAFT) {
            $order->reserveVehicle();
        }

        // Credit carried in from a coupon is spent HERE, once the order has a
        // total for it to come off.
        $credit = $this->spendCarriedCoupon($order);

        // The yellow bar on the orders list (like a limousine booking's): the
        // reference, then the order's details, ready to forward. The credit
        // note on its own line, after the message.
        session()->flash('order_status', \Modules\Rental\Support\OrderConfirmation::message($order, $wasNew) . (trim($credit) !== '' ? "\n" . trim($credit) : ''));
        session()->flash('order_status_id', $order->id);
        $this->redirect('/app/rental/order', navigate: true);
    }

    private function toFloat(string $value): float
    {
        return $value === '' ? 0.0 : (float) $value;
    }

    /** Open the inline new-customer modal (adds to the shared customer list). */
    public function openCustomerModal(): void
    {
        $this->newCustomer = ['name' => '', 'phone' => '', 'email' => '', 'cpr' => '', 'license_no' => ''];
        $this->resetValidation();
        $this->addingCustomer = true;
    }

    public function closeCustomerModal(): void
    {
        $this->addingCustomer = false;
    }

    /** Persist a shared customer and select it on the order. */
    public function saveCustomer(): void
    {
        $this->guardAccess(Permission::Write);
        $this->validateFocusing([
            'newCustomer.name' => ['required', 'string', 'max:255'],
            'newCustomer.phone' => ['nullable', 'string', 'max:50'],
            'newCustomer.email' => ['nullable', 'email', 'max:255'],
            'newCustomer.cpr' => ['nullable', 'string', 'max:50'],
            'newCustomer.license_no' => ['nullable', 'string', 'max:50'],
        ]);

        $customer = RentalCustomer::query()->create([
            'name' => trim($this->newCustomer['name']),
            'phone' => $this->trimOrNull($this->newCustomer['phone']),
            'email' => $this->trimOrNull($this->newCustomer['email']),
            'cpr' => $this->trimOrNull($this->newCustomer['cpr']),
            'license_no' => $this->trimOrNull($this->newCustomer['license_no']),
        ]);

        $this->customer_id = $customer->id;
        // Setting customer_id in PHP doesn't fire updatedCustomerId, so mirror
        // the phone auto-fill here for the inline-created customer.
        $this->phone = (string) ($customer->phone ?? '');
        $this->addingCustomer = false;
    }

    private function trimOrNull(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /** Fuel-gauge values, for the `in:` validation rule. */
    private function fuelValues(): string
    {
        return implode(',', array_column(RentalOrder::fuelLevelOptions(), 'value'));
    }

    /** Start rental → open the handover capture modal (pre-fill the KM). */
    public function startRental(): void
    {
        $this->guardAccess(Permission::Write);
        if ($this->id === null) {
            return;
        }

        $this->handover_km = $this->pickup_mileage;
        if ($this->handover_km === '' && $this->vehicle_id !== null) {
            $odo = Vehicle::query()->where('id', $this->vehicle_id)->value('odometer');
            $this->handover_km = $odo !== null ? (string) $odo : '';
        }
        $this->handover_fuel = 'full';
        $this->handover_notes = '';
        $this->handover_video_url = '';
        $this->resetValidation();
        $this->showHandover = true;
    }

    public function closeHandover(): void
    {
        $this->showHandover = false;
    }

    /** Record the handover details, then hand the car over (draft → active). */
    public function confirmHandover(): void
    {
        $this->guardAccess(Permission::Write);
        if ($this->id === null) {
            return;
        }

        $this->validateFocusing([
            'handover_km' => ['nullable', 'integer', 'min:0'],
            'handover_fuel' => ['required', 'in:' . $this->fuelValues()],
            'handover_notes' => ['nullable', 'string', 'max:1000'],
            'handover_video_url' => ['nullable', 'url', 'max:500'],
        ]);

        $this->withOrder(function (RentalOrder $o): void {
            $o->handover_km = $this->handover_km !== '' ? (int) $this->handover_km : null;
            $o->handover_fuel = $this->handover_fuel;
            $o->handover_notes = $this->trimOrNull($this->handover_notes);
            $o->handover_video_url = $this->trimOrNull($this->handover_video_url);
            $o->startRental();
            app(ActivityLogger::class)->logFor($o, 'started');
        });

        $this->showHandover = false;
        session()->flash('toast', __('Car handed over.'));
    }

    /** Close rental → open the return capture modal (pre-fill the KM). */
    public function closeRental(): void
    {
        if ($this->id === null) {
            return;
        }

        $order = RentalOrder::query()->find($this->id);
        if ($order === null) {
            return;
        }

        $this->return_km = $order->handover_km !== null ? (string) $order->handover_km : $this->pickup_mileage;
        // Default to the level it went out with, and show what was received.
        $this->return_fuel = $order->handover_fuel ?? 'full';
        $this->receivedFuel = RentalOrder::fuelLabel($order->handover_fuel);
        $this->fuel_charge = '0';
        $this->extra_charge = '0';
        $this->extra_charge_note = '';
        $this->has_damage = false;
        $this->damage_notes = '';
        $this->damage_video_url = '';
        $this->return_video_url = $order->return_video_url ?? '';
        $this->resetValidation();
        $this->showReturn = true;
    }

    public function closeReturn(): void
    {
        $this->showReturn = false;
    }

    /** Open the traffic-fines check (any signed-in staff/admin may record it). */
    public function openFines(): void
    {
        if ($this->id === null) {
            return;
        }

        $order = RentalOrder::query()->find($this->id);
        if ($order === null) {
            return;
        }

        $this->fines_amount = (string) $order->fines_amount;
        $this->fines_notes = $order->fines_notes ?? '';
        $this->resetValidation();
        $this->showFines = true;
    }

    public function closeFines(): void
    {
        $this->showFines = false;
    }

    /**
     * Record any traffic fine that came in during the deposit hold (0 = none).
     * Confirming marks the check done so the accountant can settle informed.
     */
    public function recordFines(): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(Auth::check(), 403);

        if ($this->id === null) {
            return;
        }

        $this->validateFocusing([
            'fines_amount' => ['required', 'numeric', 'min:0'],
            'fines_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $order = RentalOrder::query()->find($this->id);
        if ($order === null) {
            return;
        }

        $order->fines_amount = $this->toFloat($this->fines_amount);
        $order->fines_notes = $this->trimOrNull($this->fines_notes);
        $order->fines_checked_at = Carbon::now();
        $order->fines_checked_by_user_id = Auth::id();
        $order->save();

        app(ActivityLogger::class)->logFor($order, 'updated', $order->fines_amount > 0
            ? __('Traffic fine recorded: :amount', ['amount' => \App\Erp\Views\ValueFormat::money($order->fines_amount)])
            : __('Checked — no traffic fines'));

        $this->showFines = false;
        session()->flash('toast', __('Traffic-fines check saved.'));
    }

    /** Record the return details, then receive the car back (active → closed). */
    public function confirmReturn(): void
    {
        $this->guardAccess(Permission::Write);
        if ($this->id === null) {
            return;
        }

        $order = RentalOrder::query()->find($this->id);
        if ($order === null) {
            return;
        }

        // The car can't come back with fewer KM than it went out with.
        $floor = $order->handover_km ?? 0;

        $this->validateFocusing([
            'return_km' => ['required', 'integer', 'min:' . $floor],
            'return_fuel' => ['required', 'in:' . $this->fuelValues()],
            'fuel_charge' => ['nullable', 'numeric', 'min:0', 'max:' . RentalOrder::FUEL_CHARGE_MAX],
            'extra_charge' => ['nullable', 'numeric', 'min:0'],
            'extra_charge_note' => ['nullable', 'string', 'max:255'],
            'has_damage' => ['boolean'],
            'damage_notes' => $this->has_damage ? ['required', 'string', 'max:1000'] : ['nullable', 'string', 'max:1000'],
            'damage_video_url' => ['nullable', 'url', 'max:500'],
            // A return video is required to close — except a super-admin may close
            // without one (e.g. while video upload isn't configured).
            'return_video_url' => $this->isSuperAdmin() ? ['nullable', 'url', 'max:500'] : ['required', 'url', 'max:500'],
        ], [
            'return_km.min' => __('The return KM can’t be less than the handover KM (:km).', ['km' => $floor]),
            'return_video_url.required' => __('A return video is required to close the rental.'),
            'fuel_charge.max' => $this->fuelChargeTooHigh(),
        ]);

        $this->withOrder(function (RentalOrder $o): void {
            $o->return_km = $this->return_km !== '' ? (int) $this->return_km : null;
            $o->return_fuel = $this->return_fuel;
            $o->fuel_charge = $this->toFloat($this->fuel_charge);
            $o->extra_charge = $this->toFloat($this->extra_charge);
            $o->extra_charge_note = $this->trimOrNull($this->extra_charge_note);
            $o->has_damage = $this->has_damage;
            $o->damage_notes = $this->has_damage ? $this->trimOrNull($this->damage_notes) : null;
            $o->damage_video_url = $this->has_damage ? $this->trimOrNull($this->damage_video_url) : null;
            $o->return_video_url = $this->trimOrNull($this->return_video_url);
            $o->recalcTotals(); // fold the fuel + extra charge into the total/balance
            $o->closeRental();
            app(ActivityLogger::class)->logFor($o, 'returned');
        });

        $this->showReturn = false;
        session()->flash('toast', __('Car returned.'));
    }

    private function fuelChargeTooHigh(): string
    {
        return __('A fuel charge cannot be more than :max. Check the KM was not typed in this box.', [
            'max' => \App\Erp\Money\Currencies::format(RentalOrder::FUEL_CHARGE_MAX),
        ]);
    }

    /**
     * Open the box that corrects a closed order's return figures. Owner only:
     * it changes what a customer owes on an order that is already closed.
     */
    public function openReturnCorrection(): void
    {
        abort_unless($this->isSuperAdmin(), 403);

        $order = $this->id !== null ? RentalOrder::query()->find($this->id) : null;
        if ($order === null || $order->state !== RentalOrder::STATE_CLOSED || $order->returned_at === null) {
            return;
        }

        $plain = static fn (float $v): string => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');

        $this->fix = [
            'return_km' => $order->return_km !== null ? (string) $order->return_km : '',
            'return_fuel' => (string) ($order->return_fuel ?? 'full'),
            'fuel_charge' => $plain($order->fuel_charge),
            'extra_charge' => $plain($order->extra_charge),
            'extra_charge_note' => (string) ($order->extra_charge_note ?? ''),
            'reason' => '',
        ];
        $this->resetValidation();
        $this->showCorrection = true;
    }

    public function closeReturnCorrection(): void
    {
        $this->showCorrection = false;
    }

    /** Save the corrected return figures. Re-checked here: mount is not a gate. */
    public function saveReturnCorrection(ReturnCorrection $corrector): void
    {
        abort_unless($this->isSuperAdmin(), 403);

        $order = $this->id !== null ? RentalOrder::query()->find($this->id) : null;
        if ($order === null || $order->state !== RentalOrder::STATE_CLOSED || $order->returned_at === null) {
            $this->showCorrection = false;

            return;
        }

        $floor = $order->handover_km ?? 0;

        $this->validate([
            'fix.return_km' => ['required', 'integer', 'min:' . $floor],
            'fix.return_fuel' => ['required', 'in:' . $this->fuelValues()],
            'fix.fuel_charge' => ['nullable', 'numeric', 'min:0', 'max:' . RentalOrder::FUEL_CHARGE_MAX],
            'fix.extra_charge' => ['nullable', 'numeric', 'min:0'],
            'fix.extra_charge_note' => ['nullable', 'string', 'max:255'],
            'fix.reason' => ['required', 'string', 'min:5', 'max:255'],
        ], [
            'fix.return_km.min' => __('The return KM can’t be less than the handover KM (:km).', ['km' => $floor]),
            'fix.fuel_charge.max' => $this->fuelChargeTooHigh(),
            'fix.reason.required' => __('Say why the figures are being corrected.'),
            'fix.reason.min' => __('Say why the figures are being corrected.'),
        ], [
            'fix.return_km' => __('Return KM'),
            'fix.return_fuel' => __('Return fuel'),
            'fix.fuel_charge' => __('Fuel charge'),
            'fix.extra_charge' => __('Extra charge'),
            'fix.reason' => __('Reason'),
        ]);

        $changes = $corrector->apply($order, [
            'return_km' => (int) $this->fix['return_km'],
            'return_fuel' => (string) $this->fix['return_fuel'],
            'fuel_charge' => $this->toFloat((string) $this->fix['fuel_charge']),
            'extra_charge' => $this->toFloat((string) $this->fix['extra_charge']),
            'extra_charge_note' => $this->trimOrNull((string) $this->fix['extra_charge_note']),
        ], trim((string) $this->fix['reason']));

        $this->showCorrection = false;
        session()->flash('toast', $changes === [] ? __('Nothing was changed.') : __('Return figures corrected.'));
    }

    public function cancelOrder(): void
    {
        $this->guardAccess(Permission::Write);
        $this->withOrder(function (RentalOrder $o): void {
            $wasOpen = in_array($o->state, [RentalOrder::STATE_DRAFT, RentalOrder::STATE_ACTIVE], true);
            $o->cancelOrder();
            app(ActivityLogger::class)->logFor($o, 'cancelled');
            if ($wasOpen) {
                app(RentalDocumentEmails::class)->orderCancelled((int) $o->id);
            }
        });
    }

    /** Raise an invoice from this order and jump to it. */
    public function createInvoice(): void
    {
        $this->guardAccess(Permission::Write);
        if ($this->id === null) {
            return;
        }

        $order = RentalOrder::query()->find($this->id);
        if ($order === null) {
            return;
        }

        $invoice = $order->createInvoice();
        if ($invoice->wasRecentlyCreated) {
            app(RentalDocumentEmails::class)->invoiceIssued((int) $invoice->id);
        }
        app(ActivityLogger::class)->logFor($order, 'invoiced');
        session()->flash('toast', __('Invoice created.'));
        $this->redirect('/app/rental/invoice/' . $invoice->id, navigate: true);
    }

    /** Email the self-contained agreement PDF to the customer on file. */
    public function emailAgreement(): void
    {
        $this->guardAccess(Permission::Write);
        if ($this->id === null) {
            return;
        }

        $order = RentalOrder::query()->with('customer', 'vehicle', 'branch')->find($this->id);
        if ($order === null) {
            return;
        }

        session()->flash('toast', app(RentalAgreementSender::class)->send($order));
    }

    /**
     * Email the customer that this order is cancelled — for an order cancelled
     * before cancellations were emailed, or a first email that went nowhere.
     */
    public function emailCancellation(): void
    {
        $this->guardAccess(Permission::Write);

        $order = $this->id !== null ? RentalOrder::query()->with('customer')->find($this->id) : null;
        if ($order === null || $order->state !== RentalOrder::STATE_CANCELLED) {
            return;
        }

        $address = $order->customer?->email;
        $refusal = app(\App\Erp\Mail\CustomerMailer::class)->refusal($address);
        session()->flash('toast', $refusal ?? __('Cancellation email sent to :email.', ['email' => trim((string) $address)]));
        if ($refusal === null) {
            app(RentalDocumentEmails::class)->orderCancelled((int) $order->id);
        }

        $this->redirect(url('/app/rental/order/' . $order->id), navigate: true);
    }

    /** Only the accountant / super-admin may confirm money was received. */
    private function canConfirmPayments(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->canConfirmPayments();
    }

    /** Accountant / super-admin confirms a fully-paid order's payment. */
    public function confirmPayment(): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless($this->canConfirmPayments(), 403);

        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $this->withOrder(function (RentalOrder $o) use ($user): void {
            $o->confirmPayment($user);
            app(ActivityLogger::class)->logFor($o, 'payment_confirmed');
        });
    }

    /** Revoke a payment confirmation (same gate). */
    public function unconfirmPayment(): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless($this->canConfirmPayments(), 403);

        $this->withOrder(function (RentalOrder $o): void {
            $o->unconfirmPayment();
        });
    }

    /** The owner, or someone he named, may edit a closed order. */
    private function mayEditClosed(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->canEditClosedRentals();
    }

    /** A super-admin may settle a deposit early / use a lapsed-papers car. */
    private function isSuperAdmin(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    /** Open the deposit-settlement modal (accountant / super-admin only). */
    public function settleDeposit(): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless($this->canConfirmPayments(), 403);

        // The deposit is held for 14 days — only a super-admin may settle early.
        $order = $this->id !== null ? RentalOrder::query()->find($this->id) : null;
        if ($order !== null && ! $order->depositHoldElapsed() && ! $this->isSuperAdmin()) {
            session()->flash('toast', __('The deposit is held until :date — only a super-admin can settle it early.', ['date' => $order->depositHoldUntil()?->format('Y-m-d')]));

            return;
        }

        $this->depositOutcome = 'refund';
        $this->deposit_deducted = '0';
        $this->deposit_reason = '';
        $this->depositPhotoPaths = [];
        $this->resetValidation();
        $this->showDeposit = true;
    }

    public function closeDeposit(): void
    {
        $this->showDeposit = false;
    }

    /** Direct-upload callback: append an uploaded evidence-photo path. */
    public function addDepositPhoto(string $path): void
    {
        $this->guardAccess(Permission::Write);
        if ($path !== '' && count($this->depositPhotoPaths) < 10) {
            $this->depositPhotoPaths[] = $path;
        }
    }

    /** Open the "Deposit received" window, filled with what is still to collect. */
    public function openDepositReceive(): void
    {
        $this->guardAccess(Permission::Write);

        $order = $this->id !== null ? RentalOrder::query()->find($this->id) : null;
        if ($order === null || $order->depositOutstanding() <= 0.0005) {
            return;
        }

        $this->resetValidation();
        $this->depositReceiveAmount = number_format($order->depositOutstanding(), 3, '.', '');
        $this->depositReceiveMethod = 'cash';
        $this->depositReceiveDate = Carbon::now()->toDateString();
        $this->showDepositReceive = true;
    }

    public function closeDepositReceive(): void
    {
        $this->showDepositReceive = false;
    }

    /**
     * Record the deposit the customer handed over at the counter. It is kept
     * apart from the advance (not income), so the balance does not move.
     */
    public function confirmDepositReceive(): void
    {
        $this->guardAccess(Permission::Write);

        $order = $this->id !== null ? RentalOrder::query()->find($this->id) : null;
        if ($order === null) {
            return;
        }

        $outstanding = $order->depositOutstanding();
        if ($outstanding <= 0.0005) {
            $this->showDepositReceive = false;

            return;
        }

        $methods = array_column(RentalReceipt::methodOptions(), 'value');
        $this->validateFocusing([
            'depositReceiveAmount' => ['required', 'numeric', 'gt:0', 'max:' . $outstanding],
            'depositReceiveMethod' => ['required', 'in:' . implode(',', $methods)],
            'depositReceiveDate' => ['required', 'date', 'before_or_equal:today'],
        ], [
            'depositReceiveAmount.max' => __('Only :amount of the deposit is still to collect.', ['amount' => ValueFormat::money($outstanding)]),
        ], [
            'depositReceiveAmount' => __('Amount'),
            'depositReceiveMethod' => __('Method'),
            'depositReceiveDate' => __('Date'),
        ]);

        $taken = $order->receiveDeposit(
            $this->toFloat($this->depositReceiveAmount),
            $this->depositReceiveMethod,
            Auth::id() !== null ? (int) Auth::id() : null,
            Carbon::parse($this->depositReceiveDate)->setTimeFrom(Carbon::now()),
        );
        $order->save();
        app(ActivityLogger::class)->logFor($order, 'deposit_received');

        $this->showDepositReceive = false;
        session()->flash('toast', __('Deposit of :amount recorded as received.', ['amount' => ValueFormat::money($taken)]));
    }

    /** Take back a deposit recorded by mistake (accountant / super-admin, while it is held). */
    public function undoDepositReceive(): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless($this->canConfirmPayments(), 403);

        $this->withOrder(function (RentalOrder $o): void {
            if ($o->deposit_status !== RentalOrder::DEPOSIT_HELD || $o->depositReceivedAmount() <= 0.0) {
                return;
            }
            $o->clearDepositReceived();
            $o->save();
            app(ActivityLogger::class)->logFor($o, 'deposit_received_undone');
        });
    }

    /** Record the deposit outcome — refund / deduct part / forfeit — with reason + photos. */
    public function confirmDeposit(): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless($this->canConfirmPayments(), 403);

        $user = Auth::user();
        if (! $user instanceof User || $this->id === null) {
            return;
        }

        $order = RentalOrder::query()->find($this->id);
        if ($order === null) {
            return;
        }

        // Re-check the hold here too (the modal could be opened then submitted).
        if (! $order->depositHoldElapsed() && ! $this->isSuperAdmin()) {
            $this->showDeposit = false;
            session()->flash('toast', __('The deposit is still within its 14-day hold.'));

            return;
        }

        $rules = [
            'depositOutcome' => ['required', 'in:refund,deduct,forfeit'],
            'depositPhotoPaths' => ['array', 'max:10'],
            'depositPhotoPaths.*' => ['string'],
        ];
        if ($this->depositOutcome === 'deduct') {
            $rules['deposit_deducted'] = ['required', 'numeric', 'gt:0', 'max:' . $order->deposit];
            $rules['deposit_reason'] = ['required', 'string', 'max:1000'];
        } elseif ($this->depositOutcome === 'forfeit') {
            $rules['deposit_reason'] = ['required', 'string', 'max:1000'];
        }

        $this->validateFocusing($rules, [
            'deposit_deducted.max' => __('The deduction can’t be more than the deposit (:amount).', ['amount' => $order->deposit]),
        ]);

        // How much of the deposit is kept.
        $deducted = match ($this->depositOutcome) {
            'forfeit' => $order->deposit,
            'deduct' => $this->toFloat($this->deposit_deducted),
            default => 0.0,
        };

        // Evidence photos were already uploaded (direct controller) — use paths.
        $paths = array_values(array_filter($this->depositPhotoPaths, static fn (string $p): bool => $p !== ''));

        $order->resolveDeposit($user, $deducted, $this->depositOutcome === 'refund' ? null : $this->deposit_reason, $paths);
        app(ActivityLogger::class)->logFor($order, 'deposit_settled');

        $this->showDeposit = false;
        $this->depositPhotoPaths = [];
        session()->flash('toast', __('Deposit settled.'));
    }

    /**
     * Run a mutation against the persisted order, then refresh the panel state.
     */
    private function withOrder(Closure $fn): void
    {
        if ($this->id === null) {
            return;
        }

        $order = RentalOrder::query()->find($this->id);
        if ($order === null) {
            return;
        }

        $fn($order);
        $order->refresh();
        $this->state = $order->state;
        $this->payment_status = $order->payment_status;
        $this->payment_confirmed = $order->payment_confirmed;
    }

    /** A transient order used purely to compute the live summary figures. */
    private function previewOrder(): RentalOrder
    {
        $order = new RentalOrder();
        $order->start_date = $this->start_date !== '' ? Carbon::parse($this->start_date) : null;
        $order->end_date = $this->end_date !== '' ? Carbon::parse($this->end_date) : null;
        $order->rate_type = $this->rate_type;
        $order->rate = $this->toFloat($this->rate);
        $order->discount = $this->toFloat($this->discount);
        $order->vat_rate = RentalOrder::DEFAULT_VAT_RATE; // fixed rate, not user-editable
        $order->delivery = $this->delivery;
        $order->pickup = $this->pickup;
        // An existing order keeps the delivery-VAT rule it was priced under.
        if ($this->id !== null) {
            $order->delivery_taxed = (bool) RentalOrder::query()->whereKey($this->id)->value('delivery_taxed');
        }
        $order->advance_amount = $this->toFloat($this->advance_amount);
        $order->recalcTotals();

        return $order;
    }

    // ── Website booking request (Rent Car Fares step 4) ──

    public string $websiteDeclineReason = '';

    /** "Price changed — I told the customer": needed when the order total no longer matches the quote. */
    public bool $websitePriceChanged = false;

    #[Locked]
    public string $websiteLink = '';

    #[Locked]
    public string $websiteError = '';

    /** The website request this order was raised from, if any. */
    private function websiteRequest(): ?\Modules\Rental\Models\FareBookingRequest
    {
        if ($this->id === null || ! \Illuminate\Support\Facades\Schema::hasTable('rental_fare_booking_requests')) {
            return null;
        }

        return \Modules\Rental\Models\FareBookingRequest::query()->where('rental_order_id', $this->id)->first();
    }

    /** Confirm the website request: the order's car must be chosen and saved; the customer gets a Tap link. */
    public function confirmWebsiteRequest(): void
    {
        $this->guardAccess(Permission::Write);
        $this->websiteError = '';
        $request = $this->websiteRequest();
        $user = Auth::user();
        if ($request === null || ! $user instanceof User) {
            return;
        }
        try {
            $this->websiteLink = app(\Modules\Rental\Services\FareBookingRequests::class)->confirmAndSendLink($request, $user, $this->websitePriceChanged);
            $this->websitePriceChanged = false;
            session()->flash('toast', __('Confirmed. The payment link was sent to the customer.'));
        } catch (\RuntimeException $e) {
            $this->websiteError = $e->getMessage();
        }
    }

    /** Decline the website request; the customer is told politely, with the reason. */
    public function declineWebsiteRequest(): void
    {
        $this->guardAccess(Permission::Write);
        $this->websiteError = '';
        $this->validate(['websiteDeclineReason' => ['required', 'string', 'min:3', 'max:500']], [], ['websiteDeclineReason' => __('Reason')]);
        $request = $this->websiteRequest();
        $user = Auth::user();
        if ($request === null || ! $user instanceof User) {
            return;
        }
        try {
            app(\Modules\Rental\Services\FareBookingRequests::class)->decline($request, $user, $this->websiteDeclineReason);
            $this->websiteDeclineReason = '';
            session()->flash('toast', __('Declined. The customer was told.'));
            $this->redirect(url('/app/rental/order/' . $this->id), navigate: true);
        } catch (\RuntimeException $e) {
            $this->websiteError = $e->getMessage();
        }
    }

    public function render(): View
    {
        $preview = $this->previewOrder();

        $selectedVehicle = $this->vehicle_id !== null
            ? Vehicle::query()->find($this->vehicle_id)
            : null;

        // A car with lapsed registration / insurance is held out of the picker
        // until it's renewed — except for anyone who may raise or edit orders
        // (supervisor and up), who sees every active car with a "papers
        // expired" warning. Hiding them left supervisors with an empty picker
        // on a fleet whose paper dates were never filled in. The
        // currently-selected car is always kept so editing never drops it.
        $user = Auth::user();
        $isSuperAdmin = $user instanceof User && $user->isSuperAdmin();
        $seesAllCars = $isSuperAdmin
            || $this->mayAccess(Permission::Write)
            || $this->mayAccess(Permission::Create);
        $cols = ['id', 'name', 'plate_no', 'color', 'status', 'is_outside', 'registration_expiry', 'insurance_expiry'];
        $vehiclesQuery = Vehicle::query()->where('active', true);
        if (! $seesAllCars) {
            $current = $this->vehicle_id;
            $today = Carbon::today();
            $vehiclesQuery->where(function (Builder $q) use ($current, $today): void {
                $q->where(function (Builder $valid) use ($today): void {
                    $valid->whereNotNull('registration_expiry')
                        ->whereNotNull('insurance_expiry')
                        ->whereDate('registration_expiry', '>=', $today)
                        ->whereDate('insurance_expiry', '>=', $today);
                });
                if ($current !== null) {
                    $q->orWhere('id', $current);
                }
            });
        }

        return view('rental::order-form', [
            'fromWebsite' => $this->id !== null && WebsiteOrigin::rentalOrders([$this->id]) !== [],
            // Each already-selected customer/driver/branch must stay visible
            // even if it was deactivated after this order was raised.
            'customers' => RentalCustomer::activeOrSelected($this->customer_id, ['id', 'name', 'phone']),
            'vehicles' => $vehiclesQuery->orderBy('name')->get($cols),
            'isSuperAdmin' => $isSuperAdmin,
            'drivers' => Driver::activeOrSelected($this->driver_id, ['id', 'name']),
            'branches' => Branch::activeOrSelected($this->branch_id, ['id', 'name']),
            'selectedVehicle' => $selectedVehicle,
            'paymentTypes' => RentalOrder::paymentTypeOptions(),
            'fuelLevels' => RentalOrder::fuelLevelOptions(),
            // The persisted order, for the read-only handover / return summary
            // and the payment-confirmation details (who / when).
            'savedOrder' => $this->id !== null ? RentalOrder::query()->with('confirmedBy', 'depositResolvedBy')->find($this->id) : null,
            'websiteRequest' => $websiteRequest = $this->websiteRequest(),
            // The request's current link, so the WhatsApp send link survives a reload.
            'websiteRequestLink' => $websiteRequest !== null && $websiteRequest->payment_link_id !== null
                ? (string) (\Modules\Limousine\Models\LimoPaymentLink::query()->whereKey($websiteRequest->payment_link_id)->value('url') ?? '')
                : '',
            'canConfirmPayment' => $this->canConfirmPayments(),
            'canWriteOrder' => $this->mayAccess(Permission::Write),
            'depositMethods' => RentalReceipt::methodOptions(),
            'canBackdate' => $this->canBackdate(),
            'previewDays' => $preview->days,
            'previewUnits' => $preview->billableUnits(),
            'previewSubtotal' => $preview->subtotal,
            'previewVat' => $preview->vat_amount,
            'previewDelivery' => $preview->delivery_charges,
            'previewDeliveryTaxed' => $preview->delivery_taxed,
            'previewTotal' => $preview->total,
            'previewBalance' => $preview->balance,
            // The customer's coupon balance: offered to whoever may save the
            // order, and what it would take off (no more than is owed).
            'customerCoupons' => $holding = $this->maySpendCredit() ? $this->customerCoupons() : null,
            'customerCouponBalance' => $holdingBalance = $holding?->balance() ?? 0.0,
            'couponCredit' => $this->couponBalanceOn
                ? round(min($holdingBalance, $preview->couponBalanceDue()), 3)
                : 0.0,
            'isEditing' => $this->id !== null,
            // A closed order is read-only for everyone except a super-admin.
            'locked' => $this->id !== null
                && $this->state === RentalOrder::STATE_CLOSED
                && ! $this->mayEditClosed(),
            // Named people editing a closed order must give a reason.
            'closedNeedsReason' => $this->id !== null
                && $this->state === RentalOrder::STATE_CLOSED
                && $this->mayEditClosed()
                && ! $this->isSuperAdmin(),
        ]);
    }
    /**
     * Spend the coupon this order was started from, if there was one.
     *
     * Credit comes off a bill, and there was no bill until the order was
     * priced — so it happens after the save and says so in the same breath.
     * Cleared either way: applied it is spent, refused it should not be
     * silently retried the next time this form is saved.
     */
    private function spendCarriedCoupon(RentalOrder $order): string
    {
        if ($this->couponBalanceOn) {
            return $this->spendCouponBalance($order);
        }

        $code = trim($this->couponCode);
        if ($code === '') {
            return '';
        }

        $redeemer = app(CouponRedeemer::class);
        $result = $redeemer->apply($code, $order);

        $this->couponCode = '';

        if ($result['ok'] !== true) {
            return (string) __('Coupon :code not applied — :why', [
                'code' => $code,
                'why' => $redeemer->errorMessage((string) ($result['error'] ?? '')),
            ]);
        }

        $this->advance_amount = (string) $order->fresh()->advance_amount;

        // One balance per customer: a coupon of theirs spent by its code moves
        // that balance too, so the list offers to send them the new figure.
        $holder = \Modules\Limousine\Models\LimoCoupon::query()->where('code', $code)->value('customer_id');
        if ($holder !== null && (int) $holder === (int) $order->customer_id
            && CouponBalance::ofCustomer((int) $holder) !== null) {
            session()->flash('coupon_balance_customer', (int) $holder);
        }

        return (string) __('Coupon :code applied: :amount off, :left left on it.', [
            'code' => $code,
            'amount' => ValueFormat::money((float) ($result['applied'] ?? 0)),
            'left' => ValueFormat::money((float) ($result['remaining'] ?? 0)),
        ]);
    }

    /**
     * Spend the customer's coupon balance on the saved order: what it owes,
     * from their coupons, the one that runs out first before the others.
     *
     * Switched off either way, like a carried code. The customer's id is
     * flashed for the list's "Email the customer their new balance" button:
     * the paper they hold now shows the old figure.
     */
    private function spendCouponBalance(RentalOrder $order): string
    {
        $this->couponBalanceOn = false;

        $customerId = $order->customer_id !== null ? (int) $order->customer_id : null;
        if ($customerId === null) {
            return '';
        }

        $redeemer = app(CouponRedeemer::class);
        $result = $redeemer->applyBalance($customerId, $order);

        if ($result['ok'] !== true) {
            return (string) __('Coupon balance not used — :why', [
                'why' => $redeemer->errorMessage((string) ($result['error'] ?? '')),
            ]);
        }

        $this->advance_amount = (string) $order->fresh()->advance_amount;
        session()->flash('coupon_balance_customer', $customerId);

        return (string) __('Coupon balance used: :amount off. :left left for the customer.', [
            'amount' => ValueFormat::money((float) ($result['applied'] ?? 0)),
            'left' => ValueFormat::money((float) ($result['remaining'] ?? 0)),
        ]);
    }
}
