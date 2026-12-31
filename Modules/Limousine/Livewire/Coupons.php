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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\AbdullahBookingWatch;
use Modules\Limousine\Services\CouponEditor;
use Modules\Limousine\Services\CouponGiver;
use Modules\Limousine\Services\CouponSender;
use Modules\Limousine\Services\TripCancellation;
use Modules\Limousine\Support\CouponBalance;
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
 * The list is by CUSTOMER (the owner's decision, 2026-12-24): one line and one
 * balance for everything a customer holds ({@see CouponBalance}), with the
 * coupons it is made of inside "Customer's coupons". A coupon with nobody on
 * it keeps a line of its own. The balance is used, emailed and printed as one;
 * the owner alone can change its last day, or give it none.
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

    /** The owner sets a new last day for what a customer holds. */
    public const LAST_DAY_DATE = 'date';

    /** The owner takes the last day away: the balance never runs out. */
    public const LAST_DAY_NONE = 'none';

    /** Customers on one page of the list. */
    public const PER_PAGE = 20;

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

    /**
     * The list row whose coupons are open ("Customer's coupons"): a key from
     * {@see CouponBalance}. Locked like the others: a box opens through its
     * own method, which checks who is asking.
     */
    #[Locked]
    public ?string $holderKey = null;

    /** The customer whose whole balance is being spent, while the office picks what on. */
    #[Locked]
    public ?string $usingKey = null;

    /** The customer whose last day the owner is changing. */
    #[Locked]
    public ?string $lastDayKey = null;

    /** date | none: a new last day, or no last day at all. */
    public string $lastDayMode = self::LAST_DAY_DATE;

    /** The new last day (Y-m-d), when the mode is a date. */
    public string $lastDayDate = '';

    /** "Give a coupon": this one has no last day. */
    public bool $giftNoLimit = false;

    /**
     * "Instead of the refund", for a trip whose booking has other cancelled
     * trips with a refund on record: all of them in this one go (the owner's
     * request, 2026-12-24). On from the start; cleared, only the chosen trip.
     */
    public bool $giftAllTrips = true;

    /** The coupon being edited ("Edit coupon"). Opens through openEdit(), which asks who is asking. */
    #[Locked]
    public ?int $editingId = null;

    public string $editCode = '';

    public string $editAmount = '';

    /** The last day (Y-m-d), unless "No limit" is ticked. */
    public string $editUntil = '';

    public bool $editNoLimit = false;

    public string $editNote = '';

    /** Why it is changed: kept in the activity log, required. */
    public string $editReason = '';

    /**
     * The coupon's trip numbers that can be changed, in order. A coupon a
     * cancellation made keeps its own trip first, outside this list
     * ({@see CouponEditor::tripEntries()}). Each new one is checked on Save.
     *
     * @var list<string>
     */
    public array $editTrips = [];

    /** The coupon getting a trip number ("Add trip number"). */
    #[Locked]
    public ?int $tripNumberId = null;

    public string $tripNumber = '';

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

    /** Via and whoever else the owner ticked, and the owner: the people who edit a coupon. */
    private function viewerEditsCoupons(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->canEditCoupons();
    }

    /**
     * A coupon that can be edited right now: on file and not taken back.
     */
    private function editableCoupon(int $couponId): ?LimoCoupon
    {
        $coupon = LimoCoupon::query()->with(['customer', 'redemptions'])->find($couponId);

        return $coupon !== null && ! $coupon->isVoided() ? $coupon : null;
    }

    /**
     * From a customer's line: their one coupon straight away, or the box with
     * all of them, where each has its own Edit and Add trip number.
     */
    public function openEditFor(string $key, string $what): void
    {
        abort_unless($this->viewerEditsCoupons(), 403);

        $holder = CouponBalance::find($key);
        if ($holder === null) {
            return;
        }

        $open = $holder->coupons()
            ->reject(static fn (LimoCoupon $c): bool => $c->isVoided())
            ->values();
        if ($open->isEmpty()) {
            return;
        }
        if ($open->count() === 1) {
            $what === 'trip' ? $this->openTripNumber((int) $open->first()->id) : $this->openEdit((int) $open->first()->id);

            return;
        }

        $this->openHolder($key);
    }

    public function openEdit(int $couponId): void
    {
        abort_unless($this->viewerEditsCoupons(), 403);
        $this->guardAccess(Permission::Read);

        $coupon = $this->editableCoupon($couponId);
        if ($coupon === null) {
            return;
        }

        $this->resetErrorBag();
        $this->editingId = (int) $coupon->id;
        $this->editCode = (string) $coupon->code;
        $this->editAmount = rtrim(rtrim(number_format((float) $coupon->amount, 3, '.', ''), '0'), '.');
        $this->editNoLimit = $coupon->expires_at === null;
        $this->editUntil = ($coupon->expires_at ?? Carbon::now()->addMonths(LimoCoupon::VALID_MONTHS))->toDateString();
        $this->editNote = (string) ($coupon->note ?? '');
        $this->editReason = '';
        $this->editTrips = app(CouponEditor::class)->tripEntries($coupon);
        // One box at a time.
        $this->holderKey = null;
        $this->detailsId = null;
        $this->tripNumberId = null;
    }

    public function closeEdit(): void
    {
        $this->editingId = null;
        $this->editTrips = [];
        $this->resetErrorBag();
    }

    /** "Add another trip number" in the Edit box: one more empty line. */
    public function addEditTrip(): void
    {
        abort_unless($this->viewerEditsCoupons(), 403);

        $this->editTrips = array_values(array_map('strval', $this->editTrips));
        if (count($this->editTrips) < CouponEditor::MAX_TRIPS) {
            $this->editTrips[] = '';
        }
    }

    /** Take a trip number off the list in the Edit box. Nothing is saved until Save. */
    public function removeEditTrip(int $index): void
    {
        abort_unless($this->viewerEditsCoupons(), 403);

        $trips = array_values(array_map('strval', $this->editTrips));
        unset($trips[$index]);
        $this->editTrips = array_values($trips);
        $this->resetErrorBag();
    }

    public function saveEdit(): void
    {
        abort_unless($this->viewerEditsCoupons(), 403);
        $this->guardAccess(Permission::Read);

        $coupon = $this->editingId !== null ? $this->editableCoupon($this->editingId) : null;
        if ($coupon === null) {
            $this->closeEdit();

            return;
        }

        // A last day that is not changed may be in the past (an expired coupon
        // whose note is corrected); a new one may not.
        $untilUnchanged = ! $this->editNoLimit && $coupon->expires_at?->toDateString() === $this->editUntil;

        $this->validate(
            [
                'editCode' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9\/_.-]*$/'],
                // The same ceiling as a given coupon: it catches a slipped decimal point.
                'editAmount' => ['required', 'numeric', 'gt:0', 'max:10000'],
                'editUntil' => $this->editNoLimit ? ['nullable'] : ($untilUnchanged ? ['required', 'date_format:Y-m-d'] : ['required', 'date_format:Y-m-d', 'after_or_equal:today']),
                'editNote' => ['nullable', 'string', 'max:500'],
                'editReason' => ['required', 'string', 'min:5', 'max:500'],
                'editTrips' => ['array', 'max:' . CouponEditor::MAX_TRIPS],
                'editTrips.*' => ['nullable', 'string', 'max:40'],
            ],
            ['editCode.regex' => __('Use letters, numbers and - only.')],
            [
                'editCode' => __('Code'),
                'editAmount' => __('Amount'),
                'editUntil' => __('Valid until'),
                'editNote' => __('Note'),
                'editReason' => __('Reason'),
                'editTrips.*' => __('Trip number'),
            ],
        );

        $result = app(CouponEditor::class)->edit(
            $coupon,
            $this->editCode,
            (float) $this->editAmount,
            $this->editNoLimit ? null : Carbon::parse($this->editUntil),
            $this->editNote,
            array_values(array_map(static fn ($trip): string => (string) $trip, $this->editTrips)),
        );
        if ($result['error'] !== null) {
            $field = (string) $result['field'];
            $this->addError(match (true) {
                $field === 'code' => 'editCode',
                $field === 'amount' => 'editAmount',
                str_starts_with($field, 'trips.') => 'editTrips.' . substr($field, 6),
                default => 'editReason',
            }, $result['error']);

            return;
        }

        $this->closeEdit();
        $result = $result['changes'];
        if ($result === []) {
            session()->flash('coupon_status', __('Nothing was changed on coupon :code.', ['code' => $coupon->code]));

            return;
        }

        $code = trim($this->editCode);
        app(ActivityLogger::class)->log(
            'updated',
            __('Coupon :code', ['code' => $code]),
            __('Coupon edited (:customer). :changes. Reason: :reason', [
                'customer' => (string) ($coupon->customer->name ?? __('No customer')),
                'changes' => implode('; ', $result),
                'reason' => trim($this->editReason),
            ]),
        );

        session()->flash('coupon_status', __('Coupon :code saved.', ['code' => $code])
            . ($code !== $coupon->code && $coupon->sent_at !== null ? ' ' . __('The customer was sent the old code: send it again.') : ''));
    }

    public function openTripNumber(int $couponId): void
    {
        abort_unless($this->viewerEditsCoupons(), 403);
        $this->guardAccess(Permission::Read);

        $coupon = $this->editableCoupon($couponId);
        if ($coupon === null) {
            return;
        }

        // Always a NEW number: the ones it has are changed in the Edit box.
        $this->resetErrorBag();
        $this->tripNumberId = (int) $coupon->id;
        $this->tripNumber = '';
        $this->holderKey = null;
        $this->detailsId = null;
        $this->editingId = null;
    }

    public function closeTripNumber(): void
    {
        $this->tripNumberId = null;
        $this->tripNumber = '';
        $this->resetErrorBag();
    }

    public function saveTripNumber(): void
    {
        abort_unless($this->viewerEditsCoupons(), 403);
        $this->guardAccess(Permission::Read);

        $coupon = $this->tripNumberId !== null ? $this->editableCoupon($this->tripNumberId) : null;
        if ($coupon === null) {
            $this->closeTripNumber();

            return;
        }

        $this->validate(
            ['tripNumber' => ['required', 'string', 'max:40']],
            [],
            ['tripNumber' => __('Trip number')],
        );

        $result = app(CouponEditor::class)->assignTrip($coupon, $this->tripNumber);
        if (is_string($result)) {
            $this->addError('tripNumber', $result);

            return;
        }

        $this->closeTripNumber();
        if ($result['already']) {
            session()->flash('coupon_status', __('Coupon :code already carries trip :trip.', ['code' => $coupon->code, 'trip' => $result['added']]));

            return;
        }

        $saved = LimoCoupon::query()->find($coupon->id);
        $customer = LimoCustomer::query()->whereKey($saved?->customer_id)->value('name');
        app(ActivityLogger::class)->log(
            'updated',
            __('Coupon :code', ['code' => $coupon->code]),
            __('Trip number :trip added (:customer).', ['trip' => $result['added'], 'customer' => (string) ($customer ?? __('No customer'))]),
        );

        session()->flash('coupon_status', __('Trip :trip added to coupon :code. Its trip numbers: :trips.', [
            'code' => $coupon->code,
            'trip' => $result['added'],
            'trips' => implode(', ', $saved?->tripNumbers() ?? [$result['added']]),
        ]) . ($result['customer_set'] ? ' ' . __('It now belongs to :customer, the trip\'s customer.', ['customer' => (string) $customer]) : ''));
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
        $this->giftNoLimit = false;
        $this->giftAllTrips = true;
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
        // Another trip, another booking: "all of them" starts on again.
        $this->giftAllTrips = true;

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

        if ($this->refundOnRecord($facts) && app(TripCancellation::class)->refundCouponRefusal($trip, $this->giftNoLimit) === null) {
            $this->giftMode = self::MODE_INSTEAD;
        } elseif ($facts['outcome'] === LimoLeg::REFUND_FORFEITED && $facts['amount'] > 0.001 && trim($this->giftAmount) === '') {
            // Paid and kept: the amount most likely meant is what was kept.
            // Offered, and his to change.
            $this->giftAmount = $this->giftAmountOffered = rtrim(rtrim(number_format($facts['amount'], 3, '.', ''), '0'), '.');
        }
    }

    /**
     * "No limit" was ticked or cleared.
     *
     * The tick decides whether an old booking's refund can become the coupon
     * at all: a dated one would already be out of date. Cleared while
     * "instead of the refund" is chosen for such a trip, the choice goes back
     * to "extra": the box must not show one choice and hold another.
     */
    public function updatedGiftNoLimit(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $trip = $this->chosenTrip();
        if ($trip !== null && $this->giftMode === self::MODE_INSTEAD
            && app(TripCancellation::class)->refundCouponRefusal($trip, $this->giftNoLimit) !== null) {
            $this->giftMode = self::MODE_GIFT;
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
     * The OTHER cancelled trips of the chosen trip's booking whose refund can
     * become a coupon as well, in the booking's order. Asked of the booking
     * each time: what the box listed a minute ago is not what is read here.
     *
     * @return EloquentCollection<int, LimoLeg>
     */
    private function otherRefunds(LimoLeg $trip): EloquentCollection
    {
        $booking = $trip->legable;
        if (! $booking instanceof LimoBooking) {
            return new EloquentCollection();
        }

        return app(TripCancellation::class)->refundsOnRecord($booking, $this->giftNoLimit)
            ->reject(static fn (LimoLeg $leg): bool => (int) $leg->id === (int) $trip->id)
            ->values();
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
                // "No limit" ticked: there is no last day to ask for.
                'giftUntil' => $this->giftNoLimit ? ['nullable'] : ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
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
            $this->giftNoLimit ? null : Carbon::parse($this->giftUntil),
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
                'date' => $coupon->expires_at?->isoFormat('DD-MMM-YYYY') ?? __('No limit'),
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
        ]) . $this->balanceNote((int) $customer->id, (float) $coupon->amount));
    }

    /**
     * " Their coupon balance is now X." when the customer holds more than the
     * coupon just made: the list shows one line per customer, so the figure
     * on it is the balance and not this coupon's amount.
     */
    private function balanceNote(?int $customerId, float $justAdded): string
    {
        $balance = $customerId !== null ? (CouponBalance::ofCustomer($customerId)?->balance() ?? 0.0) : 0.0;

        return $balance > $justAdded + 0.001
            ? ' ' . __('Their coupon balance is now :amount.', ['amount' => ValueFormat::money($balance)])
            : '';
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

        // The booking's other refunds too, while that tick is on: one press
        // for "all the rest" instead of one coupon per visit to this box.
        $others = $this->giftAllTrips ? $this->otherRefunds($trip) : new EloquentCollection();
        if ($others->isNotEmpty() && $trip->legable instanceof LimoBooking) {
            $this->giveInsteadOfRefunds($trip->legable, [(int) $trip->id, ...array_map('intval', $others->modelKeys())], $holder);

            return;
        }

        $result = app(TripCancellation::class)->refundToCoupon($trip, $holder, $this->giftNoLimit);
        if (is_string($result)) {
            $this->addError('giftTrip', $result);

            return;
        }

        $this->closeGive();
        $this->tab = 'active';
        $this->search = '';
        $this->resetPage();

        // He is on the Coupons page already, so the message says where on it.
        session()->flash('coupon_status', __('Trip :trip: the refund of :amount is now coupon :code. To send it to the customer, press the three dots on their line.', [
            'trip' => (string) $trip->reference,
            'amount' => ValueFormat::money((float) $result->amount),
            'code' => (string) $result->code,
        ]) . $this->balanceNote($result->customer_id, (float) $result->amount));
    }

    /**
     * The same for several trips of one booking: a coupon in place of each
     * trip's recorded refund, one per trip underneath, all on the customer's
     * one balance. A trip that cannot be done any more (someone gave its
     * coupon meanwhile) says why and the others still go through.
     *
     * @param  list<int>  $tripIds
     */
    private function giveInsteadOfRefunds(LimoBooking $booking, array $tripIds, ?int $holder): void
    {
        $result = app(TripCancellation::class)->refundsToCoupons($booking, $tripIds, $holder, $this->giftNoLimit);
        $made = $result['coupons'];
        if ($made === []) {
            $this->addError('giftTrip', implode(' ', $result['refused']));

            return;
        }

        $this->closeGive();
        $this->tab = 'active';
        $this->search = '';
        $this->resetPage();

        $total = (float) array_sum(array_map(static fn (LimoCoupon $coupon): float => (float) $coupon->amount, $made));
        $said = count($made) === 1
            ? __('Trip :trip: the refund of :amount is now coupon :code. To send it to the customer, press the three dots on their line.', [
                'trip' => (string) $made[0]->leg_reference,
                'amount' => ValueFormat::money($total),
                'code' => (string) $made[0]->code,
            ])
            : __('The refunds of :count trips (:trips), :amount in all, are now coupons. To send them to the customer, press the three dots on their line.', [
                'count' => count($made),
                'trips' => implode(', ', array_map(static fn (LimoCoupon $coupon): string => (string) $coupon->leg_reference, $made)),
                'amount' => ValueFormat::money($total),
            ]);

        session()->flash('coupon_status', implode("\n", [
            $said . $this->balanceNote($made[0]->customer_id, $total),
            ...$result['refused'],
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

        session()->flash('coupon_status', __('Coupon :code taken back. It can no longer be used. It stays on file with the customer, marked "Taken back".', ['code' => $coupon->code]));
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
        $this->holderKey = null;
        $this->usingKey = null;
    }

    public function closeUse(): void
    {
        $this->usingId = null;
        $this->usingKey = null;
    }

    /**
     * Spend a CUSTOMER's balance: everything they hold, as one amount.
     *
     * Nothing to carry but who they are: the new booking opens with their
     * balance in use and takes what it owes from their coupons when it is
     * saved ({@see \Modules\Limousine\Services\CouponRedeemer::applyBalance()}).
     */
    public function openUseBalance(string $key): void
    {
        $this->guardAccess(Permission::Write);

        $holder = CouponBalance::find($key);
        if ($holder === null || $holder->customerId() === null || $holder->balance() <= 0.001) {
            return;
        }

        $this->usingKey = $holder->key;
        $this->usingId = null;
        $this->detailsId = null;
        $this->holderKey = null;
    }

    /** Off to the right new-booking form, carrying whose balance it is. */
    public function useBalanceFor(string $what): void
    {
        $this->guardAccess(Permission::Write);

        $holder = $this->usingKey !== null ? CouponBalance::find($this->usingKey) : null;
        $this->closeUse();
        if ($holder === null || $holder->customerId() === null || $holder->balance() <= 0.001) {
            return;
        }

        $path = match ($what) {
            'rental' => '/app/rental/order/new',
            default => '/app/limousine/booking/new',
        };

        $this->redirect(
            $path . '?' . http_build_query(['customer' => $holder->customerId(), 'balance' => 1]),
            navigate: true,
        );
    }

    /** Everything one customer holds: the coupons the balance is made of, and where it was used. */
    public function openHolder(string $key): void
    {
        $this->guardAccess(Permission::Read);

        // A customer's line only: a coupon with nobody on it has its own
        // "Coupon details" and no balance to gather.
        $holder = CouponBalance::find($key);
        $this->holderKey = $holder !== null && $holder->customerId() !== null ? $holder->key : null;
        $this->detailsId = null;
        $this->usingId = null;
        $this->usingKey = null;
    }

    public function closeHolder(): void
    {
        $this->holderKey = null;
    }

    /**
     * The owner changes the last day of what a customer holds, or takes it
     * away ("no limit"). His decision alone, like giving a coupon.
     */
    public function openLastDay(string $key): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $holder = CouponBalance::find($key);
        if ($holder === null || $holder->customerId() === null || $holder->balance() <= 0.001) {
            return;
        }

        $this->resetErrorBag();
        $this->lastDayKey = $holder->key;
        $this->holderKey = null;
        $this->detailsId = null;
        // Opens on what it is today, so pressing Save by mistake changes nothing.
        $this->lastDayMode = $holder->hasNoLimit() ? self::LAST_DAY_NONE : self::LAST_DAY_DATE;
        $this->lastDayDate = ($holder->firstLastDay() ?? Carbon::now()->addMonths(LimoCoupon::VALID_MONTHS))->toDateString();
    }

    public function closeLastDay(): void
    {
        $this->lastDayKey = null;
        $this->resetErrorBag();
    }

    public function saveLastDay(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $holder = $this->lastDayKey !== null ? CouponBalance::find($this->lastDayKey) : null;
        $customerId = $holder?->customerId();
        if ($holder === null || $customerId === null) {
            $this->closeLastDay();

            return;
        }

        $none = $this->lastDayMode === self::LAST_DAY_NONE;
        $this->validate(
            [
                'lastDayMode' => ['required', Rule::in([self::LAST_DAY_DATE, self::LAST_DAY_NONE])],
                'lastDayDate' => $none ? ['nullable'] : ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            ],
            [],
            ['lastDayDate' => __('Last day')],
        );

        $before = $holder->lastDayText() . ($holder->lastDaysDiffer() ? ' …' : '');
        $until = $none ? null : Carbon::parse($this->lastDayDate);
        $changed = app(CouponGiver::class)->changeLastDay($customerId, $until);
        $after = $until === null ? (string) __('No limit') : $until->isoFormat('DD-MMM-YYYY');

        if ($changed > 0) {
            app(ActivityLogger::class)->log(
                'updated',
                __('Coupon balance of :customer', ['customer' => $holder->name()]),
                __('Last day changed by the owner from :before to :after, for :amount still to use (:count coupons).', [
                    'before' => $before,
                    'after' => $after,
                    'amount' => ValueFormat::money($holder->balance()),
                    'count' => $changed,
                ]),
            );
        }

        $this->closeLastDay();
        session()->flash('coupon_status', $until === null
            ? __(':customer: the coupon balance of :amount now has no last day.', ['customer' => $holder->name(), 'amount' => ValueFormat::money($holder->balance())])
            : __(':customer: the coupon balance of :amount is now valid until :date.', ['customer' => $holder->name(), 'amount' => ValueFormat::money($holder->balance()), 'date' => $after]));
    }

    /** The Send box sent a customer their paper: the list redraws its "sent" mark. */
    #[On('coupon-balance-sent')]
    public function balanceSent(): void
    {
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
        // One box at a time: the coupon's own box says how to get back.
        $this->holderKey = null;
        $this->usingId = null;
        $this->usingKey = null;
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

    /**
     * The list's lines: everyone who holds a coupon, searched and cut to the
     * tab. The search looks at the name, the phone, and the code and trip
     * number of every coupon the customer holds, so a code read off an old
     * paper still finds its customer.
     *
     * @param  Collection<int, CouponBalance>  $holders
     * @return Collection<int, CouponBalance>
     */
    private function shownHolders(Collection $holders): Collection
    {
        $needle = mb_strtolower(trim($this->search));

        return $holders
            ->filter(function (CouponBalance $holder) use ($needle): bool {
                if ($this->tab !== 'all' && $holder->state() !== $this->tab) {
                    return false;
                }
                if ($needle === '') {
                    return true;
                }

                $text = $holder->name() . ' ' . (string) ($holder->customer->phone ?? '');
                foreach ($holder->coupons() as $coupon) {
                    $text .= ' ' . $coupon->code . ' ' . implode(' ', $coupon->tripNumbers());
                }

                return str_contains(mb_strtolower($text), $needle);
            })
            ->values();
    }

    /**
     * Each trip number a coupon carries, with the booking it belongs to, so
     * "Coupon details" can open it. A number with no booking on file (an old
     * label) is shown without a link.
     *
     * @return list<array{number: string, booking_id: ?int}>
     */
    private function tripLinks(LimoCoupon $coupon): array
    {
        $numbers = $coupon->tripNumbers();
        if ($numbers === []) {
            return [];
        }

        $bookings = LimoLeg::query()
            ->where('legable_type', (new LimoBooking())->getMorphClass())
            ->whereIn('reference', $numbers)
            ->whereIn('legable_id', LimoBooking::query()->select('id'))
            ->orderBy('id')
            ->pluck('legable_id', 'reference');

        return array_map(static fn (string $number): array => [
            'number' => $number,
            'booking_id' => isset($bookings[$number]) ? (int) $bookings[$number] : null,
        ], $numbers);
    }

    public function render(): View
    {
        // Everyone who holds a coupon, read in three questions to the database
        // however many coupons there are. State is worked out from what was
        // used and the date, so the tabs are cut here and not in SQL: one
        // definition of "used", not two that can drift.
        $holders = CouponBalance::holders();
        $shown = $this->shownHolders($holders);

        $page = Paginator::resolveCurrentPage();
        $rows = new LengthAwarePaginator(
            $shown->forPage($page, self::PER_PAGE)->values(),
            $shown->count(),
            self::PER_PAGE,
            $page,
            ['path' => Paginator::resolveCurrentPath()],
        );

        $using = $this->usingId !== null
            ? LimoCoupon::query()->with('redemptions')->find($this->usingId)
            : null;
        $details = $this->detailsId !== null
            ? LimoCoupon::query()->with(['customer:id,name', 'redemptions'])->find($this->detailsId)
            : null;
        $holderOpen = $this->holderKey !== null ? CouponBalance::find($this->holderKey) : null;
        $usingHolder = $this->usingKey !== null ? CouponBalance::find($this->usingKey) : null;
        $lastDayHolder = $this->lastDayKey !== null && $this->viewerIsOwner() ? CouponBalance::find($this->lastDayKey) : null;

        // One read for every coupon whose story a line or an open box tells.
        $storied = collect(array_filter([$using, $details]));
        foreach ($rows->items() as $holder) {
            $storied = $storied->concat($holder->coupons());
        }
        foreach (array_filter([$holderOpen, $usingHolder]) as $holder) {
            $storied = $storied->concat($holder->coupons());
        }
        $stories = CouponStory::forMany($storied->unique('id'));

        $givingNow = $this->giving && $this->viewerIsOwner();
        $giftTrip = $givingNow ? $this->chosenTrip() : null;
        $giftTripFacts = $giftTrip !== null ? CouponStory::trip($giftTrip) : null;
        $giftTrips = $givingNow ? $this->cancelledTrips() : ['options' => [], 'capped' => false];
        $cancellation = app(TripCancellation::class);

        // A refund on record for the chosen trip: whether it can become the
        // coupon (and why not, when it cannot), and the day that coupon ends.
        $giftRefund = false;
        $giftInsteadRefusal = null;
        $giftInsteadNeedsNoLimit = false;
        $giftInsteadUntil = null;
        if ($giftTrip !== null && $giftTripFacts !== null && $this->refundOnRecord($giftTripFacts)) {
            $giftRefund = true;
            $giftInsteadRefusal = $cancellation->refundCouponRefusal($giftTrip, $this->giftNoLimit);
            // Refused only because a dated coupon would already be out of
            // date: the box then says the tick that makes it possible.
            $giftInsteadNeedsNoLimit = $giftInsteadRefusal !== null
                && ! $this->giftNoLimit
                && $cancellation->refundCouponRefusal($giftTrip, true) === null;
            $giftInsteadUntil = $giftTrip->legable instanceof LimoBooking
                ? $cancellation->couponValidUntil($giftTrip->legable)
                : null;
        }

        // The booking's other cancelled trips with a refund on record, offered
        // as "all of them" while "instead of the refund" is the choice.
        $giftOtherTrips = [];
        if ($giftTrip !== null && $giftRefund && $giftInsteadRefusal === null && $this->giftMode === self::MODE_INSTEAD) {
            foreach ($this->otherRefunds($giftTrip) as $other) {
                $otherFacts = CouponStory::trip($other);
                $giftOtherTrips[] = [
                    'reference' => $otherFacts['reference'],
                    'when' => $otherFacts['when'],
                    'amount' => $otherFacts['amount'],
                    'part' => $otherFacts['amount'] + 0.0005 < $otherFacts['price'],
                ];
            }
        }
        $giftAllOn = $giftOtherTrips !== [] && $this->giftAllTrips;

        // What the customer in the "Give a coupon" box already holds: the new
        // coupon joins it, and the box says what the balance becomes.
        $giftHolding = $givingNow && ctype_digit($this->giftCustomer)
            ? CouponBalance::ofCustomer((int) $this->giftCustomer)
            : null;

        return view('limousine::coupons', [
            'rows' => $rows,
            'stories' => $stories,
            'canWrite' => $this->mayAccess(Permission::Write),
            'canManageCouponRule' => $this->viewerManagesCouponRule(),
            'isOwner' => $this->viewerIsOwner(),
            'canEditCoupons' => $this->viewerEditsCoupons(),
            'editing' => $this->editingId !== null && $this->viewerEditsCoupons() ? $this->editableCoupon($this->editingId) : null,
            'tripNumbering' => $this->tripNumberId !== null && $this->viewerEditsCoupons() ? $this->editableCoupon($this->tripNumberId) : null,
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
            'giftInsteadNeedsNoLimit' => $giftInsteadNeedsNoLimit,
            'giftInsteadUntil' => $giftInsteadUntil,
            'giftOtherTrips' => $giftOtherTrips,
            // Every trip's refund is given, not the chosen trip's alone.
            'giftAllOn' => $giftAllOn,
            'giftInsteadTotal' => $giftTripFacts !== null
                ? round($giftTripFacts['amount'] + ($giftAllOn ? (float) array_sum(array_column($giftOtherTrips, 'amount')) : 0.0), 3)
                : 0.0,
            'giftHoldingBalance' => $giftHolding?->balance() ?? 0.0,
            'couponRuleOn' => $cancellation->couponRuleOn(),
            'using' => $using,
            'usingHolder' => $usingHolder,
            'details' => $details,
            'detailsTrips' => $details !== null ? $this->tripLinks($details) : [],
            'holderOpen' => $holderOpen,
            'lastDayHolder' => $lastDayHolder,
            'sending' => $this->sendingId !== null
                ? LimoCoupon::query()->with(['customer', 'redemptions'])->find($this->sendingId)
                : null,
            'counts' => [
                'all' => $holders->count(),
                'active' => $holders->filter(static fn (CouponBalance $h): bool => $h->state() === CouponBalance::STATE_ACTIVE)->count(),
                'used' => $holders->filter(static fn (CouponBalance $h): bool => $h->state() === CouponBalance::STATE_USED)->count(),
                'expired' => $holders->filter(static fn (CouponBalance $h): bool => $h->state() === CouponBalance::STATE_EXPIRED)->count(),
            ],
            // What the business still owes in credit — the number worth knowing.
            'outstanding' => round((float) $holders->sum(static fn (CouponBalance $h): float => $h->balance()), 3),
        ]);
    }
}
