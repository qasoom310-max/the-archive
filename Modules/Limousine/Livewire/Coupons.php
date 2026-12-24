<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Erp\Views\ValueFormat;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\AbdullahBookingWatch;
use Modules\Limousine\Services\CouponGiver;
use Modules\Limousine\Services\CouponSender;
use Modules\Limousine\Services\TripCancellation;
use Modules\Limousine\Support\CouponStory;
use Throwable;

/**
 * Refund coupons: credit held for customers whose paid trips were cancelled too
 * late to refund, and how much of each is left.
 *
 * A coupon is spent in pieces, so what matters on this screen is the BALANCE,
 * not the face value — the office needs to answer "how much can this customer
 * still put towards a trip?" at a glance.
 *
 * The owner (and nobody else) can also GIVE a coupon to any customer, and take
 * a given one back ({@see CouponGiver}). He may name the cancelled trip it is
 * about; a trip with a refund on record can get the coupon INSTEAD of the
 * refund ({@see TripCancellation::refundToCoupon()}).
 *
 * Every coupon tells where it came from ({@see CouponStory}), in the box that
 * spends it and under "Coupon details", so the person a customer hands it to
 * months later does not have to ask.
 */
#[Layout('components.layouts.app')]
#[Title('Coupons')]
final class Coupons extends Component
{
    use GuardsModelAccess;
    use WithPagination;

    /** A coupon with a trip named: the company's gift, the trip's money untouched. */
    public const MODE_GIFT = 'gift';

    /** A coupon in place of the refund the trip has on record. */
    public const MODE_INSTEAD = 'instead';

    /** How many cancelled trips the picker lists; a customer chosen first narrows it to theirs. */
    public const TRIP_LIST_LIMIT = 200;

    /** all | active | used | expired */
    #[Url]
    public string $tab = 'active';

    /** Code, customer or the cancelled trip's reference. */
    #[Url(except: '')]
    public string $search = '';

    /** The coupon being spent, while the office picks what on. */
    #[Locked]
    public ?int $usingId = null;

    /** The coupon being emailed to its customer. */
    #[Locked]
    public ?int $sendingId = null;

    /**
     * Where it goes.
     *
     * Pre-filled from the customer and then EDITABLE, because the address on
     * file is often not the one that should get this: a booking is placed by
     * whoever happened to call, and the credit belongs to whoever paid.
     * Offering it filled in and correctable beats typing it out every time.
     */
    public string $sendEmail = '';

    /**
     * The "Give a coupon" box is open. Locked: it opens through openGive(),
     * which asks for the owner, never by a value sent from the browser.
     */
    #[Locked]
    public bool $giving = false;

    /** Who gets it: a customer's id, as the picker hands it over. */
    public string $giftCustomer = '';

    public string $giftAmount = '';

    /** The last day it can be used (Y-m-d). Offered as one year from today. */
    public string $giftUntil = '';

    /** Why it is given. Staff see it on this page; it is not printed for the customer. */
    public string $giftReason = '';

    /**
     * The cancelled trip the coupon is about: its id, as the picker hands it
     * over. Empty = no trip. Checked again when the coupon is given: a value
     * from the browser is only ever a wish.
     */
    public string $giftTrip = '';

    /**
     * Only asked when the chosen trip has a refund on record: the coupon
     * replaces that refund (MODE_INSTEAD), or is a gift on top of it.
     */
    public string $giftMode = self::MODE_GIFT;

    /**
     * The amount the box itself put in for the chosen trip (what was kept
     * from the customer), so a change of trip can take it back: an amount
     * offered for one trip must not ride along to the next. One the owner
     * typed is never touched.
     */
    #[Locked]
    public string $giftAmountOffered = '';

    /** The coupon whose story is open ("Coupon details"). */
    #[Locked]
    public ?int $detailsId = null;

    /** The "New customer" box, opened from the "Give a coupon" box (openCustomerModal()). */
    #[Locked]
    public bool $addingCustomer = false;

    /** @var array{name: string, phone: string, email: string, type: string} */
    public array $newCustomer = ['name' => '', 'phone' => '', 'email' => '', 'type' => 'individual'];

    /**
     * The same key the tab and the search look at, so they can never offer
     * the page to someone it would turn away.
     */
    protected function accessModelKey(): string
    {
        return AccessControl::COUPON_OPENED_WITH;
    }

    public function mount(): void
    {
        $this->guardAccess(Permission::Read);
    }

    /**
     * Switch the cancellation coupon rule on or off for this database. The
     * owner and the Supervisor accountant only — the same people trusted to
     * confirm money was received. Re-checked here, not just hidden in the view.
     */
    public function toggleCouponRule(): void
    {
        abort_unless($this->viewerManagesCouponRule(), 403);

        $rule = app(TripCancellation::class);
        $on = ! $rule->couponRuleOn();
        $rule->setCouponRule($on);

        app(ActivityLogger::class)->log(
            'settings_updated',
            __('Coupon rule'),
            $on ? __('Switched on') : __('Switched off'),
        );
    }

    private function viewerManagesCouponRule(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->canConfirmPayments();
    }

    /** The owner: the only one who gives a coupon or takes one back. */
    private function viewerIsOwner(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    public function openGive(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $this->resetErrorBag();
        $this->giftCustomer = '';
        $this->giftAmount = '';
        $this->giftAmountOffered = '';
        $this->giftReason = '';
        $this->giftTrip = '';
        $this->giftMode = self::MODE_GIFT;
        // The same year a coupon from a cancelled trip gets; the owner may change it.
        $this->giftUntil = Carbon::now()->addMonths(LimoCoupon::VALID_MONTHS)->toDateString();
        $this->addingCustomer = false;
        $this->giving = true;
    }

    public function closeGive(): void
    {
        $this->giving = false;
        $this->addingCustomer = false;
        $this->resetErrorBag();
    }

    /**
     * A cancelled trip was chosen (or cleared) in the box.
     *
     * The trip decides the customer: the coupon is about THEIR trip, and the
     * box locks the field so the two cannot part. A trip with a refund on
     * record starts on "instead of the refund", the choice that hands the
     * customer the value once and not twice; the owner can still pick "extra".
     */
    public function updatedGiftTrip(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $this->resetErrorBag(['giftTrip', 'giftCustomer', 'giftAmount']);
        $this->giftMode = self::MODE_GIFT;

        // An amount the box offered for the trip chosen before belongs to
        // that trip. Left in the field it would be given about this one.
        if ($this->giftAmountOffered !== '' && trim($this->giftAmount) === $this->giftAmountOffered) {
            $this->giftAmount = '';
        }
        $this->giftAmountOffered = '';

        $trip = $this->chosenTrip();
        if ($trip === null) {
            // The trip was cleared, and the customer in the box was that
            // trip's. Left behind, it would be the wrong customer for the
            // next trip, and would cut the list down to their trips alone.
            $this->giftTrip = '';
            $this->giftCustomer = '';

            return;
        }

        $facts = CouponStory::trip($trip);
        // The customer is the trip's. A trip whose booking has no customer
        // (their record was removed since) leaves the field empty for him to
        // choose: a name left over from the trip chosen before would get
        // this trip's coupon.
        $this->giftCustomer = $facts['customer_id'] !== null ? (string) $facts['customer_id'] : '';

        if ($this->refundOnRecord($facts) && app(TripCancellation::class)->refundCouponRefusal($trip) === null) {
            $this->giftMode = self::MODE_INSTEAD;
        } elseif ($facts['outcome'] === LimoLeg::REFUND_FORFEITED && $facts['amount'] > 0.001 && trim($this->giftAmount) === '') {
            // Paid and kept: the amount most likely meant is what was kept.
            // Offered, and his to change.
            $this->giftAmount = $this->giftAmountOffered = rtrim(rtrim(number_format($facts['amount'], 3, '.', ''), '0'), '.');
        }
    }

    /**
     * The trip chosen in the box, when it is one a coupon can be about: a
     * booking's trip, cancelled. Anything else (a number typed into the
     * request, a trip put back since the list was drawn) is no trip.
     */
    private function chosenTrip(): ?LimoLeg
    {
        if ($this->giftTrip === '' || ! ctype_digit($this->giftTrip)) {
            return null;
        }

        $trip = LimoLeg::query()
            ->with('legable')
            ->where('legable_type', (new LimoBooking())->getMorphClass())
            ->where('status', LimoLeg::STATUS_CANCELLED)
            ->find((int) $this->giftTrip);

        return $trip instanceof LimoLeg && $trip->legable instanceof LimoBooking ? $trip : null;
    }

    /**
     * @param  array{outcome: string, amount: float}  $facts
     */
    private function refundOnRecord(array $facts): bool
    {
        return $facts['outcome'] === LimoLeg::REFUND_REFUNDED && $facts['amount'] > 0.001;
    }

    /**
     * The cancelled trips the picker offers, newest cancellation first.
     *
     * A customer chosen first narrows it to their trips. Once a trip is
     * chosen the list is everyone's again: the customer in the box is then
     * the trip's, and a list cut down to that one customer left no way to
     * change to another trip without clearing the field first (seen in the
     * browser on the first try).
     *
     * @return array{options: list<array{value: int, label: string}>, capped: bool}
     */
    private function cancelledTrips(): array
    {
        $chosen = $this->chosenTrip();
        $customerId = $chosen === null && ctype_digit($this->giftCustomer) ? (int) $this->giftCustomer : null;

        $trips = LimoLeg::query()
            ->with('legable')
            ->where('legable_type', (new LimoBooking())->getMorphClass())
            ->where('status', LimoLeg::STATUS_CANCELLED)
            // Only a trip whose booking is still on file: chosenTrip() takes
            // no other, and a line that cannot be chosen is a dead end. A
            // customer chosen first narrows it to their bookings.
            ->whereIn('legable_id', LimoBooking::query()
                ->when($customerId !== null, static fn ($bookings) => $bookings->where('customer_id', $customerId))
                ->select('id'))
            ->orderByDesc('cancelled_at')
            ->orderByDesc('id')
            ->limit(self::TRIP_LIST_LIMIT + 1)
            ->get();

        $capped = $trips->count() > self::TRIP_LIST_LIMIT;
        $trips = $trips->take(self::TRIP_LIST_LIMIT);

        // The chosen trip stays on the list whatever the cut: a field holding
        // a value its list does not offer shows as empty.
        if ($chosen !== null && ! $trips->contains('id', $chosen->id)) {
            $trips->prepend($chosen);
        }

        CouponStory::loadCustomers($trips);

        $options = [];
        foreach ($trips as $trip) {
            $facts = CouponStory::trip($trip);
            $options[] = [
                'value' => (int) $trip->id,
                'label' => implode(' · ', array_filter([
                    $facts['reference'],
                    $facts['when']?->isoFormat('DD-MMM-YYYY'),
                    $facts['customer'],
                    CouponStory::route($facts),
                ], static fn (?string $part): bool => $part !== null && $part !== '')),
            ];
        }

        return ['options' => $options, 'capped' => $capped];
    }

    /**
     * Give a customer a coupon. The owner's decision alone, so it is
     * re-checked here and not only hidden in the view.
     *
     * With no trip named, or a trip and "extra": a coupon nobody paid for.
     * With a trip and "instead of the refund": the refund on record becomes
     * the coupon, for the refund's own amount.
     */
    public function giveCoupon(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $trip = $this->chosenTrip();
        if ($this->giftTrip !== '' && $trip === null) {
            $this->addError('giftTrip', __('This trip is no longer on the cancelled list. Choose another one, or none.'));

            return;
        }

        if ($trip !== null && $this->giftMode === self::MODE_INSTEAD) {
            $this->giveInsteadOfRefund($trip);

            return;
        }

        // The trip's customer is the coupon's customer. The box locks the
        // field; this holds it for a request that did not come from the box.
        $tripCustomer = $trip?->legable instanceof LimoBooking ? $trip->legable->customer_id : null;
        if ($tripCustomer !== null) {
            $this->giftCustomer = (string) $tripCustomer;
        }

        $onFile = Rule::exists((new LimoCustomer())->getTable(), 'id');

        $this->validate(
            [
                // One the picker offers: on file, and not switched off. The
                // customer of a named trip is taken as they are: the trip was
                // theirs whether or not their record is still in use.
                'giftCustomer' => ['required', 'integer', $tripCustomer !== null ? $onFile : $onFile->where('active', true)],
                // A ceiling well above any real coupon: it catches a slipped
                // decimal point (4500 for 45) before it becomes credit.
                'giftAmount' => ['required', 'numeric', 'gt:0', 'max:10000'],
                'giftUntil' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                'giftReason' => ['required', 'string', 'max:500'],
            ],
            [],
            [
                'giftCustomer' => __('Customer'),
                'giftAmount' => __('Amount'),
                'giftUntil' => __('Valid until'),
                'giftReason' => __('Reason'),
            ],
        );

        $customer = LimoCustomer::query()->findOrFail((int) $this->giftCustomer);
        $coupon = app(CouponGiver::class)->give(
            $customer,
            (float) $this->giftAmount,
            Carbon::parse($this->giftUntil),
            $this->giftReason,
            Auth::id() !== null ? (int) Auth::id() : null,
            $trip,
        );

        app(ActivityLogger::class)->log(
            'created',
            __('Coupon :code', ['code' => $coupon->code]),
            __('Given by the owner: :amount to :customer, valid until :date. Reason: :reason', [
                'amount' => ValueFormat::money((float) $coupon->amount),
                'customer' => (string) $customer->name,
                'date' => $coupon->expires_at?->isoFormat('DD-MMM-YYYY') ?? '',
                'reason' => (string) $coupon->note,
            ]) . ($trip !== null ? ' ' . __('About cancelled trip :trip.', ['trip' => (string) $trip->reference]) : ''),
        );

        $this->closeGive();
        // Show it: the newest coupon is the first row of the Active list.
        $this->tab = 'active';
        $this->search = '';
        $this->resetPage();

        session()->flash('coupon_status', __(':customer now has coupon :code for :amount.', [
            'code' => $coupon->code,
            'amount' => ValueFormat::money((float) $coupon->amount),
            'customer' => (string) $customer->name,
        ]));
    }

    /**
     * The coupon in place of the refund the chosen trip has on record. The
     * amount and the last day are the refund's and the booking's, not the
     * box's: nothing typed there is read. The service refuses what cannot be
     * done (no refund on record any more, the coupon rule off, a second
     * press) and says why; it writes its own line in the activity log.
     */
    private function giveInsteadOfRefund(LimoLeg $trip): void
    {
        // The refund's coupon carries the trip's customer. A booking with
        // nobody on it (the customer's record was removed since) has no name
        // to give: the box then leaves the customer field open, and the one
        // he chooses there is named on the coupon. Unread, his choice would
        // be dropped without a word and the coupon would carry no name.
        $holder = null;
        if ($trip->legable instanceof LimoBooking && $trip->legable->customer_id === null) {
            $this->validate(
                ['giftCustomer' => ['required', 'integer', Rule::exists((new LimoCustomer())->getTable(), 'id')->where('active', true)]],
                [],
                ['giftCustomer' => __('Customer')],
            );
            $holder = (int) $this->giftCustomer;
        }

        $result = app(TripCancellation::class)->refundToCoupon($trip, $holder);
        if (is_string($result)) {
            $this->addError('giftTrip', $result);

            return;
        }

        $this->closeGive();
        $this->tab = 'active';
        $this->search = '';
        $this->resetPage();

        // He is on the Coupons page already, so the message says where on it.
        session()->flash('coupon_status', __('Trip :trip: the refund of :amount is now coupon :code. To send it to the customer, press the three dots on the coupon.', [
            'trip' => (string) $trip->reference,
            'amount' => ValueFormat::money((float) $result->amount),
            'code' => (string) $result->code,
        ]));
    }

    /**
     * Take a GIVEN coupon back: what is left on it can no longer be spent.
     * It stays on the list. A coupon from a cancelled trip is not taken back
     * here: restoring the trip does that, and puts the trip back on the bill.
     */
    public function takeBack(int $couponId): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $coupon = LimoCoupon::query()->with(['customer', 'redemptions'])->find($couponId);
        if ($coupon === null || ! $coupon->isGift() || $coupon->isVoided()) {
            return;
        }

        $left = $coupon->remaining();
        if (! app(CouponGiver::class)->takeBack($coupon, Auth::id() !== null ? (int) Auth::id() : null)) {
            return;
        }

        app(ActivityLogger::class)->log(
            'updated',
            __('Coupon :code', ['code' => $coupon->code]),
            __('Taken back by the owner: :amount was left on it (:customer).', [
                'amount' => ValueFormat::money($left),
                'customer' => (string) ($coupon->customer->name ?? ''),
            ]),
        );

        session()->flash('coupon_status', __('Coupon :code taken back. It can no longer be used. It stays on the list under "All".', ['code' => $coupon->code]));
    }

    public function openCustomerModal(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $this->newCustomer = ['name' => '', 'phone' => '', 'email' => '', 'type' => 'individual'];
        $this->resetValidation();
        $this->addingCustomer = true;
    }

    public function closeCustomerModal(): void
    {
        $this->addingCustomer = false;
    }

    /**
     * A person who is not a customer yet, added without leaving the box: the
     * same few fields the booking form asks for, saved to the same list.
     */
    public function saveCustomer(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $this->validate(
            [
                'newCustomer.name' => ['required', 'string', 'max:255'],
                'newCustomer.phone' => ['required', 'string', 'max:50'],
                'newCustomer.email' => ['nullable', 'email', 'max:255'],
                'newCustomer.type' => ['required', 'in:individual,company'],
            ],
            [],
            [
                'newCustomer.name' => __('Name'),
                'newCustomer.phone' => __('Phone'),
                'newCustomer.email' => __('Email'),
                'newCustomer.type' => __('Customer type'),
            ],
        );

        $email = trim((string) $this->newCustomer['email']);
        $customer = LimoCustomer::query()->create([
            'name' => trim((string) $this->newCustomer['name']),
            'type' => $this->newCustomer['type'],
            'phone' => trim((string) $this->newCustomer['phone']),
            'email' => $email === '' ? null : $email,
        ]);

        // Abdullah: a new customer who looks like one already saved.
        $viewer = Auth::user();
        app(AbdullahBookingWatch::class)->customerAdded($customer, $viewer instanceof User ? $viewer : null);

        $this->giftCustomer = (string) $customer->id;
        $this->addingCustomer = false;
    }

    /**
     * Start a booking that this credit pays for.
     *
     * Two businesses share these customers, and the credit is the customer's
     * money — somebody owed for a limousine trip may well want a rental car
     * with it. So the office is asked WHICH rather than the coupon deciding on
     * their behalf, and the code travels to the form so nobody copies it across
     * by hand and mistypes it.
     */
    public function openUse(int $couponId): void
    {
        $this->guardAccess(Permission::Write);

        $coupon = LimoCoupon::query()->with('redemptions')->find($couponId);
        if ($coupon === null || ! $coupon->isUsable()) {
            return;
        }

        $this->usingId = (int) $coupon->id;
        // Reached from "Coupon details" too: one box at a time.
        $this->detailsId = null;
    }

    public function closeUse(): void
    {
        $this->usingId = null;
    }

    /** Off to the right new-booking form, carrying the code. */
    public function useFor(string $what): void
    {
        $this->guardAccess(Permission::Write);

        if ($this->usingId === null) {
            return;
        }

        $coupon = LimoCoupon::query()->with('redemptions')->find($this->usingId);
        if ($coupon === null || ! $coupon->isUsable()) {
            $this->closeUse();

            return;
        }

        $path = match ($what) {
            'rental' => '/app/rental/order/new',
            default => '/app/limousine/booking/new',
        };

        $this->closeUse();

        // The customer rides along too: the credit is theirs, and a booking for
        // somebody else could not spend it anyway.
        $this->redirect(
            $path . '?' . http_build_query([
                'coupon' => $coupon->code,
                'customer' => $coupon->customer_id,
            ]),
            navigate: true,
        );
    }

    /**
     * Coupons that already stand for this trip: the one its cancellation
     * made, and any the owner gave about it.
     *
     * @return \Illuminate\Support\Collection<int, LimoCoupon>
     */
    private function couponsAbout(LimoLeg $trip): \Illuminate\Support\Collection
    {
        return LimoCoupon::query()
            ->with('redemptions')
            ->whereNull('voided_at')
            ->where(static function ($query) use ($trip): void {
                $query->where('limo_leg_id', $trip->id)
                    ->orWhere(static function ($given) use ($trip): void {
                        $given->where('kind', LimoCoupon::KIND_GIFT)
                            ->where('leg_reference', (string) $trip->reference);
                    });
            })
            ->orderBy('id')
            ->get();
    }

    /** Where a coupon came from. Reading only, so whoever may open the page may look. */
    public function openDetails(int $couponId): void
    {
        $this->guardAccess(Permission::Read);

        $this->detailsId = LimoCoupon::query()->whereKey($couponId)->exists() ? $couponId : null;
    }

    public function closeDetails(): void
    {
        $this->detailsId = null;
    }

    public function openSend(int $couponId): void
    {
        $this->guardAccess(Permission::Write);

        $coupon = LimoCoupon::query()->with('customer')->find($couponId);
        if ($coupon === null) {
            return;
        }

        $this->resetErrorBag();
        $this->sendingId = (int) $coupon->id;
        $this->sendEmail = app(CouponSender::class)->suggestedEmail($coupon);
    }

    public function closeSend(): void
    {
        $this->sendingId = null;
        $this->sendEmail = '';
        $this->resetErrorBag();
    }

    /** Email the customer their coupon, with the voucher attached. */
    public function sendCoupon(): void
    {
        $this->guardAccess(Permission::Write);

        if ($this->sendingId === null) {
            return;
        }

        $coupon = LimoCoupon::query()->with(['customer', 'redemptions'])->find($this->sendingId);
        if ($coupon === null) {
            $this->closeSend();

            return;
        }

        $this->validate(
            ['sendEmail' => ['required', 'email', 'max:255']],
            [],
            ['sendEmail' => __('Email')],
        );

        try {
            $result = app(CouponSender::class)->send($coupon, $this->sendEmail);
        } catch (Throwable $e) {
            // Mail is the one part of this that leans on something outside the
            // app, so a failure is reported where the office is looking instead
            // of arriving as a 500.
            $this->addError('sendEmail', __('Could not send: :reason', ['reason' => $e->getMessage()]));

            return;
        }

        $this->closeSend();
        session()->flash('coupon_status', $result['resent']
            ? __('Coupon sent again to :email.', ['email' => $result['email']])
            : __('Coupon sent to :email.', ['email' => $result['email']]));
    }

    public function updatedTab(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $coupons = LimoCoupon::query()
            ->with(['customer:id,name', 'redemptions'])
            ->when($this->search !== '', function ($q): void {
                $like = '%' . $this->search . '%';
                $q->where(function ($w) use ($like): void {
                    $w->where('code', 'like', $like)
                        ->orWhere('leg_reference', 'like', $like)
                        ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like));
                });
            })
            ->latest('id')
            ->paginate(20);

        // State is derived from the redemptions and the date, so filtering has
        // to happen on the loaded page rather than in SQL. Fine at this volume,
        // and it keeps one definition of "used" instead of two that can drift.
        $rows = collect($coupons->items())
            ->filter(fn (LimoCoupon $c): bool => $this->tab === 'all' || $c->state() === $this->tab)
            ->values();

        $all = LimoCoupon::query()->with('redemptions')->get();

        $using = $this->usingId !== null
            ? LimoCoupon::query()->with('redemptions')->find($this->usingId)
            : null;
        $details = $this->detailsId !== null
            ? LimoCoupon::query()->with(['customer:id,name', 'redemptions'])->find($this->detailsId)
            : null;

        // One read for the page's rows and the open box together.
        $stories = CouponStory::forMany($rows->concat(array_filter([$using, $details]))->unique('id'));

        $givingNow = $this->giving && $this->viewerIsOwner();
        $giftTrip = $givingNow ? $this->chosenTrip() : null;
        $giftTripFacts = $giftTrip !== null ? CouponStory::trip($giftTrip) : null;
        $giftTrips = $givingNow ? $this->cancelledTrips() : ['options' => [], 'capped' => false];
        $cancellation = app(TripCancellation::class);

        // A refund on record for the chosen trip: whether it can become the
        // coupon (and why not, when it cannot), and the day that coupon ends.
        $giftRefund = false;
        $giftInsteadRefusal = null;
        $giftInsteadUntil = null;
        if ($giftTrip !== null && $giftTripFacts !== null && $this->refundOnRecord($giftTripFacts)) {
            $giftRefund = true;
            $giftInsteadRefusal = $cancellation->refundCouponRefusal($giftTrip);
            $giftInsteadUntil = $giftTrip->legable instanceof LimoBooking
                ? $cancellation->couponValidUntil($giftTrip->legable)
                : null;
        }

        return view('limousine::coupons', [
            'coupons' => $coupons,
            'stories' => $stories,
            'canWrite' => $this->mayAccess(Permission::Write),
            'canManageCouponRule' => $this->viewerManagesCouponRule(),
            'isOwner' => $this->viewerIsOwner(),
            // Every customer is a long list: loaded only while the box is open.
            'giftCustomers' => $givingNow
                ? LimoCustomer::activeOrSelected($this->giftCustomer !== '' ? (int) $this->giftCustomer : null, ['id', 'name', 'phone'])
                : collect(),
            // The cancelled trips too, and the chosen one's facts.
            'giftTrips' => $giftTrips['options'],
            'giftTripsCapped' => $giftTrips['capped'],
            'giftTripFacts' => $giftTripFacts,
            'giftCustomerLocked' => $giftTripFacts !== null && $giftTripFacts['customer_id'] !== null,
            // Coupons already made or given for that trip: said before a second one is.
            'giftTripCoupons' => $giftTrip !== null ? $this->couponsAbout($giftTrip) : collect(),
            'giftRefund' => $giftRefund,
            'giftInsteadRefusal' => $giftInsteadRefusal,
            'giftInsteadUntil' => $giftInsteadUntil,
            'couponRuleOn' => $cancellation->couponRuleOn(),
            'using' => $using,
            'details' => $details,
            'sending' => $this->sendingId !== null
                ? LimoCoupon::query()->with(['customer', 'redemptions'])->find($this->sendingId)
                : null,
            'rows' => $rows,
            'counts' => [
                'all' => $all->count(),
                'active' => $all->filter(fn (LimoCoupon $c): bool => $c->state() === 'active')->count(),
                'used' => $all->filter(fn (LimoCoupon $c): bool => $c->state() === 'used')->count(),
                'expired' => $all->filter(fn (LimoCoupon $c): bool => $c->state() === 'expired')->count(),
            ],
            // What the business still owes in credit — the number worth knowing.
            'outstanding' => round($all->sum(fn (LimoCoupon $c): float => $c->isExpired() ? 0.0 : $c->remaining()), 3),
        ]);
    }
}
