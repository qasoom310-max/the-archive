<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Mail\CustomerMailer;
use App\Erp\Web\WebsiteOrigin;
use App\Erp\Security\Permission;
use App\Erp\Views\ValueFormat;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Livewire\Concerns\ScrollsToFirstError;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Livewire\Concerns\HandlesTripLegs;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Services\CouponRedeemer;
use Modules\Limousine\Services\CustomerDocumentEmails;
use Modules\Limousine\Support\TripLock;
use Modules\Limousine\Services\TripCancellation;
use Modules\Limousine\Support\BookingMoney;
use Modules\Limousine\Support\CouponBalance;
use Modules\Limousine\Support\CouponStory;
use Modules\Limousine\Support\TripDetailsLock;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Models\LimoTripRun;

/**
 * Bespoke limousine booking: a customer/PAX header plus unlimited trip legs
 * (transfer / chauffeur), with status actions (confirm → start → complete,
 * cancel, mark paid) and invoicing.
 */
#[Layout('components.layouts.app')]
#[Title('Booking')]
final class BookingForm extends Component
{
    use GuardsModelAccess;
    use ScrollsToFirstError;

    protected function accessModelKey(): string
    {
        return 'limousine.booking';
    }

    use HandlesTripLegs;

    /** The record being edited — server-set only; the browser must not repoint it. */
    #[Locked]
    public ?int $id = null;

    /**
     * This booking's details are held back from the signed-in user until every
     * trip on it has a car and a driver ({@see TripDetailsLock}). Nothing of it
     * is loaded then — every public property ships to the browser inside the
     * page — and the page shows only {@see $lockedTrips}; any action on it is
     * refused (see hydrate()).
     */
    #[Locked]
    public bool $crewLocked = false;

    /**
     * What a held-back booking still shows: each trip's number, time, car type
     * and what it is waiting for.
     *
     * @var list<array{reference: string, when: string, car_type: string, missing: string}>
     */
    #[Locked]
    public array $lockedTrips = [];

    public string $reference = '';

    public string $booking_type = '';

    public ?int $customer_id = null;

    public string $company_reference = '';

    public string $pax_name = '';

    public string $pax_contact = '';

    public string $flight_number = '';

    public string $email = '';

    /** Meet & greet: someone waits for the passenger holding a name. */
    public bool $meet_greet = false;

    public string $meet_greet_name = '';

    /** Starts at LimoBooking::MEET_GREET_PRICE when ticked; the office may change it. */
    public string $meet_greet_price = '';

    public string $requested_by = '';

    /**
     * Who raised this booking — stamped from the signed-in user, never typed.
     *
     * `#[Locked]` because the browser can set any unlocked public property in
     * Livewire 3: without it, a read-only input would still be trivially
     * rewritten from the client, which defeats the point of a sign-off field.
     * `save()` re-stamps it on create as well, so the value never depends on
     * what arrived from the browser.
     */
    #[Locked]
    public string $prepared_by = '';

    /**
     * How many of the trip are sold — two cars for the same journey is 2, and
     * every leg's price is multiplied by it. Kept on the booking's `num_cars`
     * and on each leg's `units`.
     */
    public string $units = '1';

    /** Blank, not '0': a typed amount must not land after a zero ("059"). */
    public string $advance = '';

    /** The advance as this page loaded it — see save(). */
    #[Locked]
    public string $advanceAtLoad = '';

    /** Refund-coupon code being applied against this booking. */
    public string $couponCode = '';

    /**
     * The code once it has been CHECKED — real, unexpired, with a balance.
     *
     * Separate from what is typed so a half-typed code does not read as credit,
     * and #[Locked] because it decides whose money comes off the bill.
     */
    #[Locked]
    public ?string $couponAccepted = null;

    /**
     * "Use this customer's coupon balance": everything the customer on this
     * booking holds, as one amount, taken from their coupons when the booking
     * is saved ({@see CouponRedeemer::applyBalance()}).
     *
     * #[Locked]: it decides whose credit is spent, so it is switched by
     * useCouponBalance() and never by a value sent from the browser. It is the
     * balance of the customer on the form, and goes off when that changes.
     */
    #[Locked]
    public bool $couponBalanceOn = false;

    /**
     * The customer's coupons as read for this request, with whose they are.
     * Not kept between requests.
     *
     * @var array{int, ?CouponBalance}|null
     */
    private ?array $couponHolding = null;

    public string $payment_method = 'cash';

    public string $notes = '';

    public string $status = LimoBooking::STATUS_QUEUE;

    /**
     * Why the owner or the Accountant changed a locked trip; required when
     * they do, and written to the activity log ({@see TripLock}).
     */
    public string $correctionReason = '';

    /**
     * "Change date & time" on an active trip the driver has not started yet
     * (a trip goes active the moment it is given a driver, often a day early).
     */
    #[Locked]
    public ?int $retimeLegId = null;

    public string $retimeStartAt = '';

    /** Also take the car and driver off, so the trip waits in the queue with neither. */
    public bool $retimeReleaseDriver = false;

    public string $payment_status = LimoBooking::PAYMENT_UNPAID;

    /**
     * The "Cancel this booking?" box is open. It is drawn by the server, not
     * kept hidden in the page, because it says what each trip gets back and
     * that is read from the booking at the moment it is opened.
     */
    public bool $cancelAsking = false;

    /** In that box: money due back is given as a coupon instead of refunded. */
    public bool $cancelRefundsAsCoupon = false;

    /** In that box, the owner's tick: the coupons get no last day. */
    public bool $cancelNoLimit = false;

    /** Inline "New customer" modal (shared transport customer). */
    public bool $addingCustomer = false;

    /** @var array<string, string> */
    public array $newCustomer = ['name' => '', 'phone' => '', 'email' => '', 'type' => 'individual'];

    public function mount(int|string|null $id = null): void
    {
        // A route segment is always a string, and a non-numeric one
        // ("new") means a new record rather than a bad request.
        $id = is_numeric($id) ? (int) $id : null;

        $this->guardAccess(Permission::Read);
        if ($id !== null) {
            $booking = LimoBooking::query()->with('legs')->find($id);
            if ($booking !== null && TripDetailsLock::hidesBooking($booking)) {
                $this->id = $booking->id;
                $this->reference = $booking->reference ?? '';
                $this->status = $booking->status;
                $this->crewLocked = true;
                $this->lockedTrips = $this->lockedTripSummaries($booking);

                return;
            }
            if ($booking !== null) {
                $this->id = $booking->id;
                $this->reference = $booking->reference ?? '';
                $this->booking_type = $booking->booking_type ?? '';
                $this->customer_id = $booking->customer_id;
                $this->company_reference = $booking->company_reference ?? '';
                $this->pax_name = $booking->pax_name ?? '';
                $this->pax_contact = $booking->pax_contact ?? '';
                $this->flight_number = $booking->flight_number ?? '';
                $this->email = $booking->email ?? '';
                $this->meet_greet = (bool) $booking->meet_greet;
                $this->meet_greet_name = (string) ($booking->meet_greet_name ?? '');
                $this->meet_greet_price = $booking->meet_greet_price !== null ? (string) $booking->meet_greet_price : '';
                $this->requested_by = $booking->requested_by ?? '';
                // Keep whoever actually raised this booking. Re-stamping it with
                // the current viewer would quietly rewrite the sign-off every
                // time somebody else opened the record — the opposite of an
                // audit trail. Only a brand-new booking gets stamped (below).
                $this->prepared_by = $booking->prepared_by ?? '';
                $this->units = (string) max(1, (int) $booking->num_cars);
                $this->advance = (float) $booking->advance > 0 ? (string) $booking->advance : '';
                $this->advanceAtLoad = $this->advance;
                $this->payment_method = $booking->payment_method ?? 'cash';
                $this->notes = $booking->notes ?? '';
                $this->status = $booking->status;
                $this->payment_status = $booking->payment_status;
                $this->loadLegs($booking);

                return;
            }
        }

        $this->prepared_by = $this->currentUserName();
        $this->seedCoupon();
        $this->seedLegs();
    }

    /**
     * Arrived here from a coupon — "use this credit".
     *
     * The code and the customer travel in the URL so neither is retyped, and a
     * mistyped code cannot lose the customer their credit. New bookings only:
     * opening an EXISTING one with ?coupon= in the address must not quietly
     * rewrite who it is for.
     */
    private function seedCoupon(): void
    {
        if ($this->id !== null) {
            return;
        }

        $code = trim((string) request()->query('coupon', ''));
        if ($code !== '') {
            $this->couponCode = $code;
            // Checked on arrival, so the credit is already showing against the
            // total rather than waiting for a press of Apply.
            $this->applyCoupon();
        }

        $customer = (int) request()->query('customer', 0);
        if ($customer > 0 && LimoCustomer::query()->whereKey($customer)->exists()) {
            $this->customer_id = $customer;
            $this->updatedCustomerId();

            // "Use" on a customer's balance, from the Coupons page: the whole
            // of what they hold, with no code to carry.
            if ($code === '' && (string) request()->query('balance', '') === '1') {
                $this->useCouponBalance();
            }
        }
    }

    /**
     * Display name for the signed-in user, for the "Prepared by" stamp.
     *
     * Falls back to the email because POS-style staff accounts can be
     * username-only, and an empty string would trip the `required` rule and
     * block a save on a field nobody can type into.
     */
    private function currentUserName(): string
    {
        $user = Auth::user();
        if ($user === null) {
            return '';
        }

        $name = trim((string) ($user->name ?? ''));

        return $name !== '' ? $name : trim((string) ($user->email ?? ''));
    }

    /**
     * Picking a customer fills the passenger block from their record — for a
     * person. A company's passenger is a guest, so its PAX fields stay empty.
     * "Requested by" takes the customer's name either way.
     *
     * The three fields here are the ones that genuinely belong to the customer
     * — who travels, the number the driver rings, and where the confirmation
     * goes — so re-typing them on every booking was pure duplication. They stay
     * EDITABLE on purpose: a company books a car for a visiting guest often
     * enough that locking the PAX name would make those bookings impossible.
     *
     * Switching customer overwrites what's there rather than filling only the
     * blanks, so the sheet always agrees with the customer that is selected.
     * The company reference does not auto-fill (a per-job PO number), and
     * prepared-by is our own staff member, stamped from the account.
     */
    /**
     * Ticking meet & greet fills the price (5 BHD) and the name (the
     * passenger) when they are empty; both can be changed after.
     */
    public function updatedMeetGreet(): void
    {
        if (! $this->meet_greet) {
            return;
        }
        if (trim($this->meet_greet_price) === '') {
            $this->meet_greet_price = (string) LimoBooking::MEET_GREET_PRICE;
        }
        if (trim($this->meet_greet_name) === '') {
            $this->meet_greet_name = trim($this->pax_name);
        }
    }

    public function updatedCustomerId(): void
    {
        // The balance in use was the customer's who was on the form. Another
        // customer's booking must not be paid with it.
        $this->couponBalanceOn = false;

        if ($this->customer_id === null) {
            return;
        }

        $customer = LimoCustomer::query()->find($this->customer_id);
        if ($customer === null) {
            return;
        }

        // A company is not who rides: its own name and office number in the
        // PAX fields read as the passenger's and reached the driver instead of
        // the real guest. For a company they are left empty to be filled in.
        if ($customer->isCompany()) {
            $this->pax_name = '';
            $this->pax_contact = '';
        } else {
            $this->pax_name = (string) ($customer->name ?? '');
            $this->pax_contact = (string) ($customer->phone ?? '');
        }
        $this->email = (string) ($customer->email ?? '');
        // The customer is who asked for the trip — the company for a company,
        // the person themself otherwise. Prepared by is our own staff member.
        $this->requested_by = (string) ($customer->name ?? '');
    }

    /**
     * A booking says which car the customer asked for: the car itself is
     * assigned later at dispatch, so without this line the queue has nothing
     * to send out. A quotation prices a service, so it stays optional there.
     */
    protected function carDetailsRequired(): bool
    {
        return true;
    }

    /** Every leg is priced for this many units (see HandlesTripLegs::legUnits()). */
    /** Meet & greet, charged once on the booking. */
    public function jobCharges(): float
    {
        return $this->meet_greet && is_numeric($this->meet_greet_price)
            ? round(max(0.0, (float) $this->meet_greet_price), 3)
            : 0.0;
    }

    public function legUnits(?int $i = null): int
    {
        return max(1, min(100, (int) $this->units));
    }

    /**
     * @return array<string, list<string>>
     */
    protected function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer'],
            'booking_type' => ['nullable', 'string'],
            'company_reference' => ['nullable', 'string', 'max:255'],
            'pax_name' => ['required', 'string', 'max:255'],
            'pax_contact' => ['nullable', 'string', 'max:100'],
            'flight_number' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'meet_greet' => ['boolean'],
            'meet_greet_name' => ['nullable', 'required_if:meet_greet,true', 'string', 'max:255'],
            'meet_greet_price' => ['nullable', 'required_if:meet_greet,true', 'numeric', 'min:0', 'max:10000'],
            'requested_by' => ['required', 'string', 'max:255'],
            'prepared_by' => ['required', 'string', 'max:255'],
            'units' => ['required', 'integer', 'min:1', 'max:100'],
            'advance' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['required', 'string'],
            'notes' => ['nullable', 'string'],
            ...$this->legRules(),
        ];
    }

    public function save(): void
    {
        $this->guardSave($this->id === null);

        // Stamp the preparer from the session before validating, so a new
        // booking can never fail the `required` rule on a field the user is
        // not allowed to type in. An existing booking keeps its original
        // preparer — editing someone else's booking must not reassign it.
        if ($this->id === null) {
            $this->prepared_by = $this->currentUserName();
        }

        $this->validateFocusing();

        // Active / completed / cancelled trips are locked (the owner's rule,
        // 2026-11-24): staff may still change comments and take money, never the
        // job's terms. The owner and the Accountant may, with a logged reason.
        $lockChanges = [];
        if ($this->id !== null) {
            $stored = LimoBooking::query()->with('legs')->find($this->id);
            // Something was added to a trip after it ended while this page sat
            // open: saving this copy would take it off the bill again.
            foreach ($stored->legs ?? [] as $storedLeg) {
                $seen = $this->legExtrasAtLoad[(string) $storedLeg->id] ?? null;
                if ($seen !== null && $seen !== self::extrasFingerprint($storedLeg)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'correctionReason' => __('Trip :ref was changed on another page after you opened this one. Reload the page, then make your change again.', ['ref' => (string) $storedLeg->reference]),
                    ]);
                }
            }
            $lockChanges = $stored !== null ? $this->lockedChanges($stored) : [];
            if ($lockChanges !== []) {
                // What is still out of reach for THIS person: everything for
                // staff, nothing for the owner and the Accountant, a cancelled
                // trip for someone named to edit closed trips.
                $refused = $stored !== null ? $this->lockedChanges($stored, Auth::user()) : [];
                if ($refused !== []) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'correctionReason' => __('These trips are locked and cannot be changed: :what. Only the owner or the accountant can change them.', ['what' => implode('; ', $refused)]),
                    ]);
                }
                if (trim($this->correctionReason) === '') {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'correctionReason' => __('You are changing a locked trip. Write the reason for the correction.'),
                    ]);
                }
            }
        }

        $wasNew = $this->id === null;

        $booking = $this->id !== null ? LimoBooking::query()->find($this->id) : new LimoBooking();
        if ($booking === null) {
            return;
        }

        $first = $this->legs[0] ?? $this->emptyLeg();

        $booking->booking_type = $this->trimOrNull($this->booking_type);
        $booking->customer_id = $this->customer_id;
        $booking->company_reference = $this->trimOrNull($this->company_reference);
        $booking->pax_name = $this->trimOrNull($this->pax_name);
        $booking->pax_contact = $this->trimOrNull($this->pax_contact);
        $booking->flight_number = $this->trimOrNull($this->flight_number);
        $booking->email = $this->trimOrNull($this->email);
        // Set before the legs price the job: recalcTotal adds it to the fare.
        $booking->meet_greet = $this->meet_greet;
        $booking->meet_greet_name = $this->meet_greet ? $this->trimOrNull($this->meet_greet_name) : null;
        $booking->meet_greet_price = $this->meet_greet ? round((float) $this->meet_greet_price, 3) : null;
        $booking->requested_by = $this->trimOrNull($this->requested_by);
        $booking->prepared_by = $this->trimOrNull($this->prepared_by);
        $booking->num_cars = $this->legUnits();
        // Money taken while the booking is being written gets its own receipt
        // below, so remember what was already on the record: on an edit only the
        // INCREASE is new money, and receipting the rest again would hand the
        // customer a second receipt for a payment they already have one for.
        $advanceBefore = round((float) ($booking->advance ?? 0), 3);
        // What the office typed is a CHANGE to the money held since this page
        // was opened, applied to what is held NOW: writing the typed figure
        // back used to wipe money recorded meanwhile — an online payment, a
        // receipt from the list, a coupon spent on an earlier save.
        $typed = (float) ($this->advance === '' ? '0' : $this->advance);
        $loaded = (float) ($this->advanceAtLoad === '' ? '0' : $this->advanceAtLoad);
        $booking->advance = round(max(0.0, $advanceBefore + ($typed - $loaded)), 3);
        $this->advanceAtLoad = $this->advance;
        $booking->payment_method = $this->trimOrNull($this->payment_method);
        $booking->notes = $this->trimOrNull($this->notes);
        // Header trip basics from the first leg (used by invoicing / the lists).
        $booking->pickup_at = ($first['start_at'] ?? '') !== '' ? Carbon::parse($first['start_at']) : Carbon::now();
        $booking->car_type = null; // the car now lives on each leg
        $booking->save();

        // From here this form IS that booking: a second save from the same
        // page (a double press, or going back to it and changing something)
        // must change it, never make a second booking with its own trip and
        // invoice beside the first.
        $this->id = (int) $booking->id;
        $this->reference = (string) ($booking->reference ?? '');

        $this->persistLegs($booking); // updates legs + sets fare/amount = grand total

        if ($lockChanges !== []) {
            app(\App\Erp\Activity\ActivityLogger::class)->log(
                'booking_corrected',
                'Booking ' . (string) $booking->reference,
                'Locked trip corrected by ' . (string) (Auth::user()->name ?? '') . ': ' . implode('; ', $lockChanges) . '. Reason: ' . trim($this->correctionReason),
            );
            $this->correctionReason = '';
        }

        // After the legs have priced the job, decide the payment flag from the
        // money taken. This has to run AFTER persistLegs, which is what sets the
        // fare the advance is compared against.
        $booking->syncPaymentFromAdvance();
        $this->payment_status = $booking->payment_status;

        // Every trip is invoiced, and the invoice is raised WITH the booking
        // rather than by remembering to press a button — a trip with no invoice
        // is money nobody is accounting for. On an edit this keeps the document
        // in step with the fare, until a payment freezes it.
        $invoice = $booking->syncInvoice();

        // Abdullah: praise and a push on a new booking, and any slip the ERP can prove.
        app(\Modules\Limousine\Services\AbdullahBookingWatch::class)->saved($booking, $wasNew, Auth::user() instanceof \App\Models\User ? Auth::user() : null);

        // A coupon carried in from the Refund coupons page is spent HERE, once
        // there is a priced booking for it to come off. Applying it any earlier
        // would be crediting a fare that did not exist yet.
        [$creditNote, $credited] = $this->spendCarriedCoupon($booking);

        // The receipt for money taken here — full fare, half of it, whatever
        // was handed over. Issued AFTER the legs priced the job, so the balance
        // printed on it is the real one. The coupon's credit also lands on the
        // advance, but it is not money handed over: it used to be receipted —
        // and emailed — as a cash payment.
        $receipt = $this->receiptForNewMoney($booking, $advanceBefore + $credited);
        // The amount is left off on purpose: the banner is read over shoulders
        // and copied into chats; the receipt itself carries the figure.
        $receiptNote = $receipt === null ? '' : (string) __('Receipt :reference issued.', [
            'reference' => (string) $receipt->reference,
        ]);

        // The customer gets their paperwork by email: a new booking sends its
        // invoice (with the receipt when something was paid); money added on an
        // edit sends that receipt and the invoice as it now stands.
        if ($wasNew) {
            app(CustomerDocumentEmails::class)->invoiceIssued((int) $invoice->id);
        } elseif ($receipt !== null) {
            app(CustomerDocumentEmails::class)->paymentReceived((int) $receipt->id);
        }

        // Confirm with the REFERENCES rather than just "saved": they are what
        // the office quotes to the customer, and a multi-leg booking produces
        // one per trip — so name them all, not only the booking's own number.
        $refs = $booking->legs()->orderBy('sequence')->pluck('reference')
            ->filter()->map(static fn ($r): string => (string) $r)->all();

        // Flashed to the LIST's banner rather than the corner toast, because
        // this line carries the reference the office forwards to the customer:
        // it has to stay put and be copyable, not fade out of the corner. Same
        // banner the queue's own edit uses, so create and update read alike.
        // The notes on their own line, so the banner can put each trip's line
        // above its own details and keep the notes for the end.
        $notes = trim($creditNote . ' ' . $receiptNote);
        session()->flash('booking_status', $this->savedMessage($wasNew, $refs) . ($notes !== '' ? "\n" . $notes : ''));
        // Lets the banner's "View" button open this booking's preview directly
        // — checking what was just booked shouldn't mean hunting for its row.
        session()->flash('booking_status_id', $booking->id);
        $this->redirect('/app/limousine/booking', navigate: true);
    }

    /**
     * Issue a receipt for money taken on this save, if any was.
     *
     * The office types an advance as part of writing the booking; that is a
     * payment, and a payment gets a receipt without anybody going to another
     * screen for it. Only the INCREASE counts — editing a booking that was
     * already part paid must not receipt the old money again.
     */
    private function receiptForNewMoney(LimoBooking $booking, float $advanceBefore): ?LimoReceipt
    {
        $taken = round((float) $booking->fresh()->advance - $advanceBefore, 3);

        $receipt = app(BookingPayments::class)->issueFor(
            $booking->fresh(),
            $taken,
            $this->payment_method !== '' ? $this->payment_method : 'cash',
        );

        return $receipt;
    }

    /**
     * Spend the coupon this booking was started from, if there was one.
     *
     * Runs once the fare exists, because credit comes off a bill and there was
     * no bill until now. Says what happened in the same breath as "saved" —
     * silently applying somebody's credit, or silently failing to, are both
     * worse than a sentence about it.
     */
    /**
     * @return array{string, float} what to say, and how much credit went on
     */
    private function spendCarriedCoupon(LimoBooking $booking): array
    {
        if ($this->couponBalanceOn) {
            return $this->spendCouponBalance($booking);
        }

        // The CHECKED code, not whatever is sitting in the box: a half-typed
        // one that was never applied must not be spent by pressing Save.
        $code = trim((string) ($this->couponAccepted ?? ''));
        if ($code === '') {
            return ['', 0.0];
        }

        $redeemer = app(CouponRedeemer::class);
        $result = $redeemer->apply($code, $booking);

        // Cleared either way: applied, it is spent; refused, it should not be
        // silently retried the next time this form is saved.
        $this->couponCode = '';
        $this->couponAccepted = null;

        if ($result['ok'] !== true) {
            return [(string) __('Coupon :code not applied — :why', [
                'code' => $code,
                'why' => $redeemer->errorMessage((string) ($result['error'] ?? '')),
            ]), 0.0];
        }

        $this->payment_status = (string) $booking->fresh()->payment_status;
        $applied = round((float) ($result['applied'] ?? 0), 3);

        // One balance per customer: a coupon of theirs spent by its code moves
        // that balance too, so the list offers to send them the new figure.
        $holder = LimoCoupon::query()->where('code', $code)->value('customer_id');
        if ($holder !== null && (int) $holder === (int) $booking->customer_id
            && CouponBalance::ofCustomer((int) $holder) !== null) {
            session()->flash('coupon_balance_customer', (int) $holder);
        }

        return [(string) __('Coupon :code applied: :amount off, :left left on it.', [
            'code' => $code,
            'amount' => ValueFormat::money($applied),
            'left' => ValueFormat::money((float) ($result['remaining'] ?? 0)),
        ]), $applied];
    }

    /**
     * Spend the customer's coupon balance on the saved booking: what is owed,
     * from their coupons, the one that runs out first before the others.
     *
     * Switched off either way, like a carried code: used, it is spent; refused,
     * it must not be tried again without a word the next time this form saves.
     * The customer's id is flashed for the list's "Email the customer their
     * new balance" button: the paper they hold now shows the old figure.
     *
     * @return array{string, float} what to say, and how much credit went on
     */
    private function spendCouponBalance(LimoBooking $booking): array
    {
        $this->couponBalanceOn = false;

        $customerId = $booking->customer_id !== null ? (int) $booking->customer_id : null;
        if ($customerId === null) {
            return ['', 0.0];
        }

        $redeemer = app(CouponRedeemer::class);
        $result = $redeemer->applyBalance($customerId, $booking);

        if ($result['ok'] !== true) {
            return [(string) __('Coupon balance not used — :why', [
                'why' => $redeemer->errorMessage((string) ($result['error'] ?? '')),
            ]), 0.0];
        }

        $this->payment_status = (string) $booking->fresh()->payment_status;
        $applied = round((float) ($result['applied'] ?? 0), 3);

        session()->flash('coupon_balance_customer', $customerId);

        return [(string) __('Coupon balance used: :amount off. :left left for the customer.', [
            'amount' => ValueFormat::money($applied),
            'left' => ValueFormat::money((float) ($result['remaining'] ?? 0)),
        ]), $applied];
    }

    /**
     * Put the customer's whole coupon balance towards this booking.
     *
     * Like a checked code, nothing is taken here: the amount shows against the
     * total, and it comes off their coupons when the booking is saved. A code
     * typed before is dropped: one or the other, so the same credit is never
     * counted twice on one form.
     */
    public function useCouponBalance(): void
    {
        $this->guardSave(false);

        if ($this->customerCouponBalance() <= 0.001) {
            $this->couponBalanceOn = false;

            return;
        }

        $this->couponCode = '';
        $this->couponAccepted = null;
        $this->resetErrorBag('couponCode');
        $this->couponBalanceOn = true;
    }

    public function dropCouponBalance(): void
    {
        $this->couponBalanceOn = false;
    }

    /** What the customer on this form can put towards it today. */
    private function customerCouponBalance(): float
    {
        return $this->customerCoupons()?->balance() ?? 0.0;
    }

    /**
     * Read once per request: the form asks for it several times while it
     * draws (the offer, the amount that comes off, the total).
     */
    private function customerCoupons(): ?CouponBalance
    {
        if ($this->customer_id === null) {
            return null;
        }

        $id = (int) $this->customer_id;
        if ($this->couponHolding === null || $this->couponHolding[0] !== $id) {
            $this->couponHolding = [$id, CouponBalance::ofCustomer($id)];
        }

        return $this->couponHolding[1];
    }

    /**
     * Spend a refund coupon against this booking.
     *
     * Only on a saved booking: credit is applied to the money already taken, so
     * there has to be a priced job to apply it to. Applies the smaller of what
     * is left on the coupon and what is still owed, so a big coupon keeps its
     * balance for the next trip and a small one just reduces the bill.
     */
    /**
     * Check a coupon and show what it takes off — before the booking is saved.
     *
     * It used to refuse on a new booking ("save it first"), which is backwards:
     * the office is on the phone working out what the customer owes, and the
     * answer depends on the credit. The code is CHECKED here — real, unexpired,
     * has a balance — and the amount it would cover is shown against the total.
     *
     * It is not SPENT here, because there is nothing yet to spend it on: a
     * coupon is money against a bill, and the bill does not exist until the
     * booking is saved. Redeeming on save also means an abandoned form cannot
     * quietly consume somebody's credit.
     */
    public function applyCoupon(): void
    {
        $this->guardSave(false);

        $code = trim($this->couponCode);
        if ($code === '') {
            $this->couponAccepted = null;

            return;
        }

        $coupon = LimoCoupon::query()->with('redemptions')->where('code', $code)->first();

        $error = match (true) {
            $coupon === null => CouponRedeemer::ERROR_NOT_FOUND,
            $coupon->isVoided() => CouponRedeemer::ERROR_VOID,
            $coupon->isExpired() => CouponRedeemer::ERROR_EXPIRED,
            $coupon->remaining() <= 0.001 => CouponRedeemer::ERROR_EMPTY,
            default => null,
        };

        if ($error !== null) {
            $this->couponAccepted = null;
            $this->addError('couponCode', app(CouponRedeemer::class)->errorMessage($error));

            return;
        }

        $this->resetErrorBag('couponCode');
        $this->couponAccepted = $code;
        // One or the other: a code, or the customer's whole balance.
        $this->couponBalanceOn = false;
    }

    /**
     * What the accepted coupon would take off this booking, right now.
     *
     * Computed at render rather than stored, so it follows the legs: add a trip
     * and a coupon that only half covered the fare covers more of the new one,
     * without anybody pressing Apply again.
     */
    public function couponCredit(): float
    {
        if ($this->couponBalanceOn) {
            $owed = max(0.0, $this->grandTotal() - (float) ($this->advance === '' ? '0' : $this->advance));

            return round(min($this->customerCouponBalance(), $owed), 3);
        }

        if ($this->couponAccepted === null) {
            return 0.0;
        }

        $coupon = LimoCoupon::query()->with('redemptions')->where('code', $this->couponAccepted)->first();
        if ($coupon === null || ! $coupon->isUsable()) {
            return 0.0;
        }

        $owed = max(0.0, $this->grandTotal() - (float) ($this->advance === '' ? '0' : $this->advance));

        // Never more than is owed, never more than is left — the same rule the
        // redeemer applies when it actually spends it.
        return round(min($coupon->remaining(), $owed), 3);
    }

    /**
     * Where the accepted coupon came from, in one line: the trip it was made
     * or given for and the reason written then. Whoever types a code here
     * never passed the Coupons page, which tells the same story.
     */
    private function couponStory(): string
    {
        if ($this->couponAccepted === null) {
            return '';
        }

        // Only a coupon that can still be spent: this line is also the sign
        // that the code is in, and one taken back or used up since is not.
        $coupon = LimoCoupon::query()->with('redemptions')->where('code', $this->couponAccepted)->first();

        return $coupon === null || ! $coupon->isUsable() ? '' : CouponStory::summary(CouponStory::for($coupon));
    }

    /**
     * The confirmation the office reads out to the customer.
     *
     * One line per trip reference, because a booking with three legs hands the
     * customer three numbers — quoting only the booking's own would leave them
     * unable to ask about a single trip.
     *
     * @param  list<string>  $refs
     */
    private function savedMessage(bool $isNew, array $refs): string
    {
        if ($refs === []) {
            return $isNew ? (string) __('Booking done successfully.') : (string) __('Booking has been updated successfully.');
        }

        $lines = array_map(
            fn (string $ref): string => $isNew
                ? (string) __('Booking done successfully. Ref. # :ref', ['ref' => $ref])
                : (string) __('Booking has been updated successfully. Ref. # :ref', ['ref' => $ref]),
            $refs,
        );

        return implode("\n", $lines);
    }

    private function trimOrNull(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    public function openCustomerModal(): void
    {
        $this->newCustomer = ['name' => '', 'phone' => '', 'email' => '', 'type' => 'individual'];
        $this->resetValidation();
        $this->addingCustomer = true;
    }

    public function closeCustomerModal(): void
    {
        $this->addingCustomer = false;
    }

    public function saveCustomer(): void
    {
        $this->guardAccess(Permission::Write);
        $this->validateFocusing([
            'newCustomer.name' => ['required', 'string', 'max:255'],
            'newCustomer.phone' => ['required', 'string', 'max:50'],
            'newCustomer.email' => ['nullable', 'email', 'max:255'],
            'newCustomer.type' => ['required', 'in:individual,company'],
        ]);

        $customer = LimoCustomer::query()->create([
            'name' => trim($this->newCustomer['name']),
            'type' => $this->newCustomer['type'],
            'phone' => trim($this->newCustomer['phone']),
            'email' => $this->trimOrNull($this->newCustomer['email']),
        ]);

        // Abdullah: a new customer who looks like one already saved.
        app(\Modules\Limousine\Services\AbdullahBookingWatch::class)->customerAdded($customer, Auth::user() instanceof \App\Models\User ? Auth::user() : null);

        $this->customer_id = $customer->id;
        // Assigning the property server-side does not fire Livewire's `updated`
        // hook, so the fill has to be invoked by hand — otherwise a customer
        // created here would leave the passenger block empty while one picked
        // from the dropdown filled it.
        $this->updatedCustomerId();
        $this->addingCustomer = false;
    }

    public function confirm(): void
    {
        $this->guardAccess(Permission::Write);
        $this->transition(LimoBooking::STATUS_CONFIRMED, [LimoLeg::STATUS_QUEUE]);
    }

    /**
     * Start the NEXT trip of the booking, not every trip at once. A booking of
     * several trips runs them one after the other (today's airport run,
     * Thursday's return), so pressing Start for the first one must leave the
     * later ones waiting. This is the point a car has to exist: bookings are
     * taken before anyone knows which vehicle will run them, so `car_id` is
     * optional at save time and only becomes mandatory here — for the trip
     * that starts, read from the database (a car put on from the list since
     * this page was opened counts).
     */
    public function start(): void
    {
        $this->guardAccess(Permission::Write);

        $booking = $this->id !== null ? LimoBooking::query()->find($this->id) : null;
        if ($booking === null) {
            return;
        }

        $leg = self::nextLeg($booking, [LimoLeg::STATUS_QUEUE, LimoLeg::STATUS_CONFIRMED]);
        if ($leg === null) {
            return;
        }

        if (! $leg->hasCar()) {
            foreach ($this->legs as $i => $row) {
                if ((int) ($row['id'] ?? 0) === (int) $leg->id) {
                    $this->addError("legs.$i.car_id", __('Assign a car before starting the trip.'));
                }
            }
            $this->addError('start', __('Trip :trip has no car yet — pick it below, save, then start.', ['trip' => (string) $leg->reference]));

            return;
        }

        $this->moveLeg($leg, LimoLeg::STATUS_ACTIVE);
    }

    /**
     * Complete the trip that is running — the earliest active one — and only
     * that one. It used to complete every open trip of the booking, so ending
     * the first trip of a booking closed the ones still to run as well.
     */
    public function complete(): void
    {
        $this->guardAccess(Permission::Write);

        $booking = $this->id !== null ? LimoBooking::query()->find($this->id) : null;
        if ($booking === null) {
            return;
        }

        $leg = self::nextLeg($booking, [LimoLeg::STATUS_ACTIVE]);
        if ($leg === null) {
            return;
        }

        $this->moveLeg($leg, LimoLeg::STATUS_COMPLETED);
    }

    /**
     * The booking's earliest trip in one of these statuses: by pick-up time,
     * then by its place on the booking. A trip with no time goes last.
     *
     * @param  list<string>  $statuses
     */
    public static function nextLeg(LimoBooking $booking, array $statuses): ?LimoLeg
    {
        return $booking->legs()->whereIn('status', $statuses)->get()
            ->sortBy([
                static fn (LimoLeg $a, LimoLeg $b): int => [$a->start_at === null, $a->start_at?->getTimestamp() ?? 0]
                    <=> [$b->start_at === null, $b->start_at?->getTimestamp() ?? 0],
                ['sequence', 'asc'],
                ['id', 'asc'],
            ])
            ->first();
    }

    /** Move one trip on (the model's hooks stamp `completed_at`), then the booking follows its trips. */
    private function moveLeg(LimoLeg $leg, string $status): void
    {
        $this->withBooking(function (LimoBooking $b) use ($leg, $status): void {
            $leg->status = $status;
            $leg->save();
            $b->syncStatusFromLegs();
        });

        // The trip cards below show statuses from the form's own copy.
        foreach ($this->legs as $i => $row) {
            if ((int) ($row['id'] ?? 0) === (int) $leg->id && array_key_exists('status', $row)) {
                $this->legs[$i]['status'] = $status;
            }
        }

        session()->flash('toast', $status === LimoLeg::STATUS_COMPLETED
            ? __('Trip :trip completed. The other trips of this booking are left as they were.', ['trip' => (string) $leg->reference])
            : __('Trip :trip started.', ['trip' => (string) $leg->reference]));
    }

    /**
     * Open the "Cancel this booking?" box. Said here, before the box, when
     * the booking is not this person's to cancel: a Yes that then refuses is
     * a wasted press.
     */
    public function openCancelBox(): void
    {
        $this->guardAccess(Permission::Write);

        $booking = $this->id !== null ? LimoBooking::query()->find($this->id) : null;
        // A booking already finished or cancelled has nothing to ask about.
        if ($booking === null || in_array($booking->status, [LimoBooking::STATUS_COMPLETED, LimoBooking::STATUS_CANCELLED], true)) {
            return;
        }

        $this->resetErrorBag('cancel');
        if (TripLock::bookingHasActive($booking) && ! TripLock::mayCorrect(Auth::user())) {
            // On the page, under the buttons. A toast set here was never seen:
            // this page only shows one after it reloads.
            $this->addError('cancel', __('A driver has started a trip of this booking, so it cannot be cancelled here. Only the owner or the accountant can do it.'));

            return;
        }

        $this->cancelAsking = true;
        // Money back is the answer until someone chooses the coupon.
        $this->cancelRefundsAsCoupon = false;
        // A booking too old for a coupon with a last day: the owner's coupons
        // have none, and the box shows that as decided.
        $this->cancelNoLimit = $this->viewerIsOwner() && app(TripCancellation::class)->couponValidUntil($booking)->isPast();
    }

    public function closeCancelBox(): void
    {
        $this->cancelAsking = false;
        $this->cancelRefundsAsCoupon = false;
        $this->cancelNoLimit = false;
    }

    /**
     * "No limit" was ticked or cleared in the box. The owner's alone (the
     * tick is not drawn for anyone else), and not theirs to clear on a
     * booking too old for a coupon with a last day.
     */
    public function updatedCancelNoLimit(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $booking = $this->id !== null ? LimoBooking::query()->find($this->id) : null;
        if ($booking !== null && app(TripCancellation::class)->couponValidUntil($booking)->isPast()) {
            $this->cancelNoLimit = true;
        }
    }

    /** The owner: the only one who may give a coupon with no last day. */
    private function viewerIsOwner(): bool
    {
        $user = Auth::user();

        return $user instanceof \App\Models\User && $user->isSuperAdmin();
    }

    /**
     * What the "Cancel this booking?" box shows, or null while it is shut.
     *
     * `rows` are the trips that will be cancelled and what each gets, with
     * the choices in the box already applied (money due back that is given
     * as a coupon reads as a coupon). `refund` and `coupon` are the totals
     * the same way. A row's `amount` is null on a booking paid in part,
     * where it cannot be known beforehand
     * ({@see TripCancellation::bookingForecast()}); `known` says which.
     *
     * `offered` says the "coupon instead of refunding" tick is drawn: the
     * coupon rule is on, a trip has money due back, and the coupon would not
     * be out of date at once. `outOfDate` warns someone who is not the owner
     * that a coupon from this booking would be.
     *
     * @return array{
     *     reference: string,
     *     customer: string,
     *     state: 'paid'|'part'|'none',
     *     known: bool,
     *     received: float,
     *     rows: list<array{reference: string, when: ?Carbon, amount: ?float, outcome: string, within: bool}>,
     *     dueBack: float,
     *     refund: float,
     *     refundTrips: int,
     *     coupon: float,
     *     couponTrips: int,
     *     offered: bool,
     *     asCoupon: bool,
     *     owner: bool,
     *     mustNoLimit: bool,
     *     noLimit: bool,
     *     until: Carbon,
     *     outOfDate: bool,
     *     balance: float
     * }|null
     */
    private function cancelBox(): ?array
    {
        if (! $this->cancelAsking || $this->id === null) {
            return null;
        }

        $booking = LimoBooking::query()->with('customer')->find($this->id);
        if ($booking === null) {
            return null;
        }

        $rule = app(TripCancellation::class);
        $forecast = $rule->bookingForecast($booking);
        $owner = $this->viewerIsOwner();
        $until = $rule->couponValidUntil($booking);
        $tooOld = $until->isPast();
        $noLimit = $owner && ($tooOld || $this->cancelNoLimit);

        $offered = $forecast['coupons'] && $forecast['refund_trips'] > 0 && ($owner || ! $tooOld);
        $asCoupon = $offered && $this->cancelRefundsAsCoupon;

        $rows = [];
        foreach ($forecast['trips'] as $trip) {
            $rows[] = [
                'reference' => (string) $trip['leg']->reference,
                'when' => $trip['leg']->start_at,
                'amount' => $trip['amount'],
                'outcome' => $asCoupon && $trip['outcome'] === TripCancellation::OUTCOME_REFUNDED
                    ? TripCancellation::OUTCOME_COUPON
                    : $trip['outcome'],
                'within' => $trip['within_window'],
            ];
        }

        $couponTrips = $forecast['coupon_trips'] + ($asCoupon ? $forecast['refund_trips'] : 0);
        $holder = $booking->customer_id !== null ? CouponBalance::ofCustomer((int) $booking->customer_id) : null;

        return [
            'reference' => (string) $booking->reference,
            'customer' => (string) ($booking->customer->name ?? ''),
            'state' => $forecast['state'],
            'known' => $forecast['state'] !== 'part',
            'received' => $forecast['received'],
            'rows' => $rows,
            // Money due back, whichever way it is then given.
            'dueBack' => $forecast['refund'],
            'refund' => $asCoupon ? 0.0 : $forecast['refund'],
            'refundTrips' => $asCoupon ? 0 : $forecast['refund_trips'],
            'coupon' => round($forecast['coupon'] + ($asCoupon ? $forecast['refund'] : 0.0), 3),
            'couponTrips' => $couponTrips,
            'offered' => $offered,
            'asCoupon' => $asCoupon,
            'owner' => $owner,
            'mustNoLimit' => $tooOld,
            'noLimit' => $noLimit,
            'until' => $until,
            // A coupon will be made, dated, and dead on arrival: said before the press.
            'outOfDate' => ! $owner && $tooOld && $forecast['coupons'] && $forecast['state'] !== 'none',
            // What the customer holds already: the coupons join it.
            'balance' => $holder?->balance() ?? 0.0,
        ];
    }

    /**
     * Cancel every trip still to run, each the way the Bookings list cancels
     * one (TripCancellation): the refund or coupon rule applied, the trip off
     * the bill, the invoice following. A trip already driven stays completed.
     * Setting the statuses directly used to leave the fare, the invoice and
     * any refund exactly as they were.
     *
     * The two choices of the box are read here: money due back given as a
     * coupon instead (anyone who may cancel), and no last day on the coupons
     * (the owner alone). Pressed with neither, it does what it always did.
     */
    public function cancelBooking(): void
    {
        $this->guardAccess(Permission::Write);

        $booking = $this->id !== null ? LimoBooking::query()->find($this->id) : null;
        if ($booking === null) {
            return;
        }

        // Completed trips are never cancelled (TripCancellation skips them); a
        // trip its driver has started is the owner's or the Accountant's to cancel.
        if (TripLock::bookingHasActive($booking) && ! TripLock::mayCorrect(Auth::user())) {
            // The driver set off while the box was open. Said on the page: a
            // toast set here was never seen (it shows only after a reload).
            $this->closeCancelBox();
            $this->addError('cancel', __('A driver has started a trip of this booking, so it cannot be cancelled here. Only the owner or the accountant can do it.'));

            return;
        }

        $cancellation = app(TripCancellation::class);
        // A coupon with a last day would be out of date on a booking more
        // than a year old. The owner's then has none; nobody else's choice of
        // a coupon is taken, so the money stays due back.
        $tooOld = $cancellation->couponValidUntil($booking)->isPast();
        $noLimit = $this->viewerIsOwner() && ($this->cancelNoLimit || $tooOld);
        $asCoupon = $this->cancelRefundsAsCoupon && ($noLimit || ! $tooOld);
        $this->closeCancelBox();

        $said = [];
        $made = [];
        $legs = $cancellation->openTrips($booking);
        foreach ($legs as $leg) {
            // Each trip reads the booking afresh: the one before may have
            // changed what is paid and owed.
            $leg->unsetRelation('legable');
            $result = $cancellation->cancel($leg, null, $asCoupon, $noLimit);
            if ($result['coupon'] !== null) {
                $made[] = $result['coupon'];
            }
            $said[] = match ($result['outcome']) {
                TripCancellation::OUTCOME_COUPON => __('Trip :trip: coupon :code issued for :amount BD.', [
                    'trip' => (string) $leg->reference,
                    'code' => $result['coupon'] !== null ? $result['coupon']->code : '',
                    'amount' => number_format($result['amount'], 3),
                ]),
                TripCancellation::OUTCOME_REFUNDED => __('Trip :trip: a refund of :amount BD is due.', [
                    'trip' => (string) $leg->reference,
                    'amount' => number_format($result['amount'], 3),
                ]),
                TripCancellation::OUTCOME_FORFEITED => __('Trip :trip: no refund — the payment is kept.', ['trip' => (string) $leg->reference]),
                default => null,
            };
        }

        // One email for the whole booking, naming every trip that was cancelled.
        app(CustomerDocumentEmails::class)->tripsCancelled($legs
            ->filter(static fn (LimoLeg $leg): bool => $leg->wasChanged('status'))
            ->map(static fn (LimoLeg $leg): int => (int) $leg->id)
            ->values()
            ->all());

        // One balance per customer: after coupons, what they hold now.
        if ($made !== [] && $made[0]->customer_id !== null) {
            $holding = CouponBalance::ofCustomer((int) $made[0]->customer_id);
            if ($holding !== null) {
                $said[] = __('The customer\'s coupon balance is now :amount.', ['amount' => ValueFormat::money($holding->balance())]);
            }
        }

        // This page follows at once, then reloads so the trips below show their
        // new status and price.
        $this->withBooking(static function (): void {});
        session()->flash('toast', trim(__('Booking cancelled.') . ' ' . implode(' ', array_filter($said))));
        $this->redirect(url('/app/limousine/booking/' . $booking->id), navigate: true);
    }

    /**
     * Email the customer about the trips of this booking that are cancelled —
     * for a booking cancelled before cancellations were emailed, or when the
     * first email went to a wrong or missing address. Can be sent again.
     */
    public function emailCancellation(): void
    {
        $this->guardAccess(Permission::Write);

        $booking = $this->id !== null ? LimoBooking::query()->with('customer')->find($this->id) : null;
        $legIds = $this->cancelledLegIds();
        if ($booking === null || $legIds === []) {
            return;
        }

        $emails = app(CustomerDocumentEmails::class);
        $address = $emails->addressOf($booking->customer, $booking);
        $refusal = app(CustomerMailer::class)->refusal($address);
        if ($refusal !== null) {
            $this->addError('restore', $refusal);

            return;
        }

        $emails->tripsCancelled($legIds);
        session()->flash('toast', __('Cancellation email sent to :email.', ['email' => trim((string) $address)]));
        $this->redirect(url('/app/limousine/booking/' . $booking->id), navigate: true);
    }

    /** @return list<int> */
    private function cancelledLegIds(): array
    {
        if ($this->id === null) {
            return [];
        }

        return LimoLeg::query()
            ->where('legable_type', (new LimoBooking())->getMorphClass())
            ->where('legable_id', $this->id)
            ->where('status', LimoLeg::STATUS_CANCELLED)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Undo a cancellation: every cancelled trip goes back to the queue. Refused
     * when a coupon issued for one of them has already been spent.
     */
    public function restoreBooking(): void
    {
        $this->guardAccess(Permission::Write);

        $booking = $this->id !== null ? LimoBooking::query()->find($this->id) : null;
        if ($booking === null || $booking->status !== LimoBooking::STATUS_CANCELLED) {
            return;
        }

        if (! TripLock::mayCorrect(Auth::user())) {
            session()->flash('toast', __('A cancelled booking is locked. Only the owner or the accountant can restore it.'));

            return;
        }

        $refusal = app(TripCancellation::class)->restoreBooking($booking);
        if ($refusal !== null) {
            $this->addError('restore', $refusal);

            return;
        }

        // Reload so the trips below show their new status and price.
        session()->flash('toast', __('Booking restored to the queue.'));
        $this->redirect(url('/app/limousine/booking/' . $booking->id), navigate: true);
    }

    /**
     * Move the whole booking, legs and all.
     *
     * Legs are dispatched individually from the queue, but the buttons on this
     * sheet act on the job as a whole — so the status is pushed DOWN to the
     * legs rather than set on the parent alone, and the booking then
     * summarises them. Only legs still behind the new status move: a trip
     * already driven or cancelled is a record of what happened, and pressing
     * Confirm or Start on the booking used to drag a completed trip back.
     *
     * @param  list<string>  $from  the leg statuses that move
     */
    private function transition(string $status, array $from): void
    {
        $this->withBooking(function (LimoBooking $b) use ($status, $from): void {
            // A bulk update skips the model hook, so a completion is timed here.
            $b->legs()->whereIn('status', $from)->update($status === LimoLeg::STATUS_COMPLETED
                ? ['status' => $status, 'completed_at' => now()]
                : ['status' => $status]);

            if ($b->legs()->exists()) {
                $b->syncStatusFromLegs();
            } else {
                $b->setStatus($status);
            }
        });
    }

    public function createInvoice(): void
    {
        $this->guardAccess(Permission::Write);
        if ($this->id === null) {
            return;
        }

        $booking = LimoBooking::query()->find($this->id);
        if ($booking === null) {
            return;
        }

        $invoice = $booking->createInvoice();
        session()->flash('toast', __('Invoice created.'));
        $this->redirect('/app/limousine/invoice', navigate: true);
    }

    public function markPaid(): void
    {
        $this->guardAccess(Permission::Write);
        $this->withBooking(function (LimoBooking $b): void {
            $b->payment_status = LimoBooking::PAYMENT_PAID;
            $b->save();
        });
    }

    public function markUnpaid(): void
    {
        $this->guardAccess(Permission::Write);
        $this->withBooking(function (LimoBooking $b): void {
            $b->payment_status = LimoBooking::PAYMENT_UNPAID;
            $b->save();
        });
    }

    private function withBooking(Closure $fn): void
    {
        if ($this->id === null) {
            return;
        }

        $booking = LimoBooking::query()->find($this->id);
        if ($booking === null) {
            return;
        }

        $fn($booking);
        $booking->refresh();
        $this->status = $booking->status;
        $this->payment_status = $booking->payment_status;
    }

    /**
     * A trip was assigned, started or completed in the Car & driver box
     * (TripCrewPanel): the status badge and the buttons above follow it.
     */
    #[On('trip-crew-changed')]
    public function refreshFromTrips(): void
    {
        $this->withBooking(static function (LimoBooking $booking): void {
        });
    }

    /**
     * A held-back booking has nothing in this component to act on (it was never
     * loaded), so every request back to it is refused — saving it would write
     * blanks over the real booking.
     */
    public function hydrate(): void
    {
        if ($this->crewLocked) {
            abort(403, __('Assign a car and a driver to its trips first — then the details show.'));
        }
    }

    /**
     * @return list<array{reference: string, when: string, car_type: string, missing: string}>
     */
    private function lockedTripSummaries(LimoBooking $booking): array
    {
        $trips = [];
        foreach ($booking->legs->sortBy('sequence') as $leg) {
            if ($leg->status === LimoLeg::STATUS_CANCELLED) {
                continue;
            }

            $missing = match (true) {
                ! $leg->hasCar() && $leg->driver_id === null => __('Car and driver'),
                ! $leg->hasCar() => __('Car'),
                $leg->driver_id === null => __('Driver'),
                default => '',
            };

            $trips[] = [
                'reference' => (string) ($leg->reference ?? ''),
                'when' => $leg->start_at?->isoFormat('ddd D MMM, HH:mm') ?? '',
                'car_type' => trim((string) ($leg->vehicle_details ?? '')) !== '' ? (string) $leg->vehicle_details : (string) ($booking->car_type ?? ''),
                'missing' => $missing,
            ];
        }

        return $trips;
    }

    /**
     * The trip of THIS booking whose time may be changed on its own: active
     * (so locked) but not yet started by its driver. Null for anything else.
     */
    private function retimeableLeg(int $legId): ?LimoLeg
    {
        if ($this->id === null) {
            return null;
        }

        $leg = LimoLeg::query()
            ->whereMorphedTo('legable', LimoBooking::class)
            ->where('legable_id', $this->id)
            ->whereKey($legId)
            ->first();

        return $leg !== null && self::mayRetime($leg) ? $leg : null;
    }

    /** Active, and the driver has not pressed Start trip on his link. */
    private static function mayRetime(LimoLeg $leg): bool
    {
        return $leg->status === LimoLeg::STATUS_ACTIVE
            && ! LimoTripRun::query()->where('leg_id', $leg->id)->whereNotNull('started_at')->exists();
    }

    public function openRetime(int $legId): void
    {
        $this->guardAccess(Permission::Write);
        $leg = $this->retimeableLeg($legId);
        if ($leg === null) {
            // The page is out of date (the driver started meanwhile): reload it.
            session()->flash('toast', __('The driver has started this trip, so its time can no longer be changed here.'));
            $this->redirect(url('/app/limousine/booking/' . $this->id), navigate: true);

            return;
        }

        $this->resetErrorBag('retimeStartAt');
        $this->retimeLegId = (int) $leg->id;
        $this->retimeStartAt = $leg->start_at?->format('Y-m-d\TH:i') ?? '';
    }

    public function closeRetime(): void
    {
        $this->retimeLegId = null;
        $this->retimeStartAt = '';
        $this->retimeReleaseDriver = false;
        $this->resetErrorBag('retimeStartAt');
    }

    public function saveRetime(): void
    {
        $this->guardAccess(Permission::Write);
        $leg = $this->retimeLegId !== null ? $this->retimeableLeg($this->retimeLegId) : null;
        if ($leg === null) {
            $this->addError('retimeStartAt', __('The driver has started this trip, so its time can no longer be changed here.'));

            return;
        }

        $this->validate(
            ['retimeStartAt' => ['required', 'date']],
            [],
            ['retimeStartAt' => __('Date & time')],
        );

        $was = $leg->start_at;
        $new = Carbon::parse($this->retimeStartAt);
        $release = $this->retimeReleaseDriver && $leg->driver_id !== null;
        if ($was !== null && $was->format('Y-m-d H:i') === $new->format('Y-m-d H:i')) {
            $this->closeRetime();
            if ($release) {
                $this->releaseRetimedDriver($leg);
            }

            return;
        }

        $leg->start_at = $new;
        // The customer's "your driver" message belongs to the time it was sent
        // for: clear it so the 12-hour notice goes out again for the new time.
        $leg->crew_notified_at = null;
        $leg->crew_notified_for = null;
        $leg->save();

        // Keep the page's copy in step, or the next Save of this booking would
        // read the old time as a change to a locked trip.
        foreach ($this->legs as $i => $row) {
            if ((string) ($row['id'] ?? '') === (string) $leg->id) {
                $this->legs[$i]['start_at'] = $new->format('Y-m-d\TH:i');
            }
        }

        app(\App\Erp\Activity\ActivityLogger::class)->log(
            'updated',
            'Booking ' . $this->reference,
            'Trip ' . (string) $leg->reference . ' time changed from '
                . ($was?->format('d/m/Y H:i') ?? '-') . ' to ' . $new->format('d/m/Y H:i'),
        );

        $this->closeRetime();
        if ($release) {
            $this->releaseRetimedDriver($leg);

            return;
        }
        $this->dispatch('record-saved');
    }

    /**
     * Take the driver off a retimed trip: it goes back to the queue with no
     * driver, so it is no longer locked. The page is reloaded so the trip card
     * opens for editing again.
     */
    private function releaseRetimedDriver(LimoLeg $leg): void
    {
        $result = app(\Modules\Limousine\Services\TripCrew::class)->releaseDriver($leg->refresh());
        session()->flash('toast', match (true) {
            $result['errors'] !== [] => (string) reset($result['errors']),
            $result['released'] ?? false => __('Car and driver taken off. The trip is back in the queue until they are named.'),
            default => __('Car and driver taken off.'),
        });
        $this->redirect(url('/app/limousine/booking/' . $this->id), navigate: true);
    }

    /**
     * What this save would change on a locked trip, in plain words; empty when
     * nothing locked is touched. Compared with the trip as stored, so a stale
     * page can't slip a change through. Given an editor, leaves out what that
     * person may change ({@see TripLock::mayEdit()}).
     *
     * @return list<string>
     */
    private function lockedChanges(LimoBooking $booking, ?\Illuminate\Contracts\Auth\Authenticatable $editor = null): array
    {
        $locked = $booking->legs->filter(static fn (LimoLeg $l): bool => TripLock::of($l) !== null
            && ! ($editor !== null && TripLock::mayEdit($l, $editor)));
        if ($locked->isEmpty()) {
            return [];
        }

        $changes = [];
        $same = static function (mixed $a, mixed $b): bool {
            $a = trim((string) $a);
            $b = trim((string) $b);
            if (is_numeric($a) && is_numeric($b)) {
                return abs((float) $a - (float) $b) < 0.0005;
            }

            return $a === $b;
        };

        // The customer and passenger: the whole booking's, so fixed once any
        // trip has run or is running (a cancelled trip alone does not fix them).
        $ran = $locked->contains(static fn (LimoLeg $l): bool => in_array($l->status, [LimoLeg::STATUS_ACTIVE, LimoLeg::STATUS_COMPLETED], true))
            && ! ($editor !== null && TripLock::mayEditBooking($editor));
        foreach ($ran ? [
            'customer' => [$booking->customer_id, $this->customer_id],
            'passenger' => [$booking->pax_name, $this->pax_name],
            'passenger phone' => [$booking->pax_contact, $this->pax_contact],
            'company reference' => [$booking->company_reference, $this->company_reference],
            'flight' => [$booking->flight_number, $this->flight_number],
            'email' => [$booking->email, $this->email],
            'booking type' => [$booking->booking_type, $this->booking_type],
            'requested by' => [$booking->requested_by, $this->requested_by],
            'units' => [max(1, (int) $booking->num_cars), max(1, (int) $this->units)],
            'meet & greet' => [(int) (bool) $booking->meet_greet . '|' . (string) $booking->meet_greet_name . '|' . (string) $booking->meet_greet_price,
                (int) $this->meet_greet . '|' . ($this->meet_greet ? $this->meet_greet_name : '') . '|' . ($this->meet_greet ? $this->meet_greet_price : '')],
        ] : [] as $what => [$was, $now]) {
            if (! $same($was, $now)) {
                $changes[] = $what;
            }
        }

        $places = $this->placeCountries();
        $byId = [];
        foreach ($this->legs as $index => $leg) {
            if (($leg['id'] ?? '') !== '') {
                $byId[(string) $leg['id']] = $index;
            }
        }

        foreach ($locked as $leg) {
            $ref = (string) $leg->reference;
            if (! isset($byId[(string) $leg->id])) {
                $changes[] = "trip {$ref} removed";

                continue;
            }
            $index = $byId[(string) $leg->id];
            $given = $this->legs[$index];
            $expected = $this->legRow($leg, $places);
            // An active trip may still change car (a breakdown); a finished one may not.
            $skip = TripLock::of($leg) === 'partial' ? ['id', 'car_id', 'car_details'] : ['id'];
            foreach ($expected as $key => $value) {
                if (! in_array($key, $skip, true) && ! $same($value, $given[$key] ?? '')) {
                    $changes[] = "trip {$ref} " . (['agent_id' => 'brought by', 'agent_commission' => 'commission'][$key] ?? str_replace('_', ' ', $key));
                }
            }
            $norm = static fn (array $rows): string => json_encode(array_map(static fn (array $e): array => [(string) ($e['extra'] ?? ''), (int) ($e['qty'] ?? 1), (string) ($e['name'] ?? ''), round((float) ($e['price'] ?? 0), 3)], array_values($rows))) ?: '';
            if ($norm($this->legExtrasRow($leg)) !== $norm($this->legExtras[$index] ?? [])) {
                $changes[] = "trip {$ref} extras";
            }
        }

        return array_values(array_unique($changes));
    }

    /**
     * For the page: which of this booking's trips are locked for the person
     * looking, and whether they may correct them.
     *
     * `mayCorrect` opens the customer fields and the reason box; `editable`
     * lists the locked trips this person may still change.
     *
     * @return array{locked: list<string>, partial: list<string>, retime: list<string>, closing: list<array{ref: string, until: string}>, mayCorrect: bool, owner: bool, editable: list<string>}
     */
    private function lockState(): array
    {
        $user = Auth::user();
        $state = ['locked' => [], 'partial' => [], 'retime' => [], 'closing' => [], 'mayCorrect' => TripLock::mayEditBooking($user), 'owner' => TripLock::mayCorrect($user), 'editable' => []];
        if ($this->id === null) {
            return $state;
        }
        foreach (LimoLeg::query()->whereMorphedTo('legable', LimoBooking::class)->where('legable_id', $this->id)->get() as $leg) {
            $kind = TripLock::of($leg);
            // Completed, still inside its day: say until when it can change.
            if (TripLock::inGrace($leg)) {
                $state['closing'][] = ['ref' => (string) $leg->reference, 'until' => (string) TripLock::closesAt($leg)?->format('d-M-y H:i')];
            }
            if ($kind === 'full') {
                $state['locked'][] = (string) $leg->id;
                if (TripLock::mayEdit($leg, $user)) {
                    $state['editable'][] = (string) $leg->id;
                }
            } elseif ($kind === 'partial') {
                $state['partial'][] = (string) $leg->id;
            }
            // An active trip is open; until its driver starts it keeps the
            // shortcut to move its time or take the car and driver off.
            if (self::mayRetime($leg)) {
                $state['retime'][] = (string) $leg->id;
            }
        }

        return $state;
    }

    /**
     * What the button at the top does next, for the earliest trip still open:
     * complete it if it is running, otherwise start it. Null when nothing is left to move.
     *
     * @return array{action: string, trip: string}|null
     */
    private function nextStep(): ?array
    {
        $booking = $this->id !== null ? LimoBooking::query()->find($this->id) : null;
        $leg = $booking !== null ? self::nextLeg($booking, LimoLeg::OPEN_STATUSES) : null;
        if ($leg === null) {
            return null;
        }

        return [
            'action' => match ($leg->status) {
                LimoLeg::STATUS_ACTIVE => 'complete',
                // No Confirm step any more: a waiting trip is started in one press.
                default => 'start',
            },
            'trip' => (string) $leg->reference,
        ];
    }

    public function render(): View
    {
        if ($this->crewLocked) {
            return view('limousine::booking-locked', [
                'trips' => $this->lockedTrips,
                'bookingId' => (int) $this->id,
                'bookingsUrl' => url('/app/limousine/booking') . '?' . http_build_query(['tab' => 'all', 'search' => $this->reference]),
            ]);
        }

        $grand = $this->grandTotal();

        return view('limousine::booking-form', [
            'lock' => $this->lockState(),
            // The open "Cancel this booking?" box: the trips and what each gets back.
            'cancelBox' => $this->cancelBox(),
            'canEmailCancellation' => $this->id !== null
                && app(CustomerMailer::class)->enabled()
                && $this->mayAccess(Permission::Write)
                && $this->cancelledLegIds() !== [],
            'fromWebsite' => $this->id !== null && WebsiteOrigin::limoBookings([$this->id]) !== [],
            'nextStep' => $this->nextStep(),
            // Active customers, plus whoever is already on this booking even
            // if since deactivated — otherwise editing an old booking whose
            // customer was later archived renders the Customer field blank.
            'customers' => LimoCustomer::activeOrSelected($this->customer_id, ['id', 'name', 'phone']),
            'bookingTypes' => LimoBooking::bookingTypeOptions(),
            'paymentMethods' => LimoBooking::paymentMethodOptions(),
            // Balance is what the customer actually hands over, so the credit
            // comes off it here — the point of checking a coupon before saving
            // is to be able to say that number down the phone.
            'couponCredit' => $credit = $this->couponCredit(),
            // Said as soon as the code is accepted, price or no price yet: it is
            // also the only sign on a new form that "Apply" took the code.
            'couponStory' => $this->couponStory(),
            // What the customer on the form holds in coupons, as one amount:
            // offered here so nobody has to know it is there, or type a code.
            'customerCoupons' => $holding = $this->mayAccess(Permission::Write) ? $this->customerCoupons() : null,
            'customerCouponBalance' => $holding?->balance() ?? 0.0,
            'balance' => round(max(0.0, $grand - (float) ($this->advance === '' ? '0' : $this->advance) - $credit), 3),
            'isEditing' => $this->id !== null,
            // The total and every payment, laid out, so a balance nobody
            // expects can be traced to what made it.
            'money' => $this->id !== null && ($saved = LimoBooking::query()->find($this->id)) !== null
                ? BookingMoney::of($saved)
                : null,
            // Paid / partial / unpaid from the money on file, not the flag alone.
            'paymentState' => $this->id !== null
                ? (LimoBooking::query()->find($this->id)?->paymentState() ?? $this->payment_status)
                : $this->payment_status,
            ...$this->legViewData(),
        ]);
    }
}
