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
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Services\AbdullahBookingWatch;
use Modules\Limousine\Services\CouponGiver;
use Modules\Limousine\Services\CouponSender;
use Modules\Limousine\Services\TripCancellation;
use Throwable;

/**
 * Refund coupons: credit held for customers whose paid trips were cancelled too
 * late to refund, and how much of each is left.
 *
 * A coupon is spent in pieces, so what matters on this screen is the BALANCE,
 * not the face value — the office needs to answer "how much can this customer
 * still put towards a trip?" at a glance.
 *
 * The owner (and nobody else) can also GIVE a coupon to any customer, with no
 * trip behind it, and take a given one back ({@see CouponGiver}).
 */
#[Layout('components.layouts.app')]
#[Title('Coupons')]
final class Coupons extends Component
{
    use GuardsModelAccess;
    use WithPagination;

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
        $this->giftReason = '';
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
     * Give a customer a coupon that no trip paid for. The owner's decision
     * alone, so it is re-checked here and not only hidden in the view.
     */
    public function giveCoupon(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $this->validate(
            [
                // One the picker offers: on file, and not switched off.
                'giftCustomer' => ['required', 'integer', Rule::exists((new LimoCustomer())->getTable(), 'id')->where('active', true)],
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
        );

        app(ActivityLogger::class)->log(
            'created',
            __('Coupon :code', ['code' => $coupon->code]),
            __('Given by the owner: :amount to :customer, valid until :date. Reason: :reason', [
                'amount' => ValueFormat::money((float) $coupon->amount),
                'customer' => (string) $customer->name,
                'date' => $coupon->expires_at?->isoFormat('DD-MMM-YYYY') ?? '',
                'reason' => (string) $coupon->note,
            ]),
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

        return view('limousine::coupons', [
            'coupons' => $coupons,
            'canWrite' => $this->mayAccess(Permission::Write),
            'canManageCouponRule' => $this->viewerManagesCouponRule(),
            'isOwner' => $this->viewerIsOwner(),
            // Every customer is a long list: loaded only while the box is open.
            'giftCustomers' => $this->giving && $this->viewerIsOwner()
                ? LimoCustomer::activeOrSelected($this->giftCustomer !== '' ? (int) $this->giftCustomer : null, ['id', 'name', 'phone'])
                : collect(),
            'couponRuleOn' => app(TripCancellation::class)->couponRuleOn(),
            'using' => $this->usingId !== null
                ? LimoCoupon::query()->with('redemptions')->find($this->usingId)
                : null,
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
