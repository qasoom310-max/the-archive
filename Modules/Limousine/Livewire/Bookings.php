<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use Modules\Limousine\Livewire\Concerns\DeletesRecords;
use App\Erp\Web\WebsiteOrigin;
use App\Erp\Money\Currencies;
use App\Erp\Security\Permission;
use App\Erp\Views\ValueFormat;
use App\Livewire\Concerns\GuardsModelAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use App\Erp\Security\AccessControl;
use Modules\Limousine\Livewire\Concerns\AssignsTripCrew;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Services\LimoQueueRows;
use Modules\Limousine\Services\ServiceOrderPortalClient;
use Modules\Limousine\Services\ServiceOrderSender;
use Modules\Limousine\Services\TripCancellation;
use Modules\Limousine\Support\CouponBalance;
use Modules\Limousine\Support\CouponStory;
use Modules\Limousine\Support\QuotedCurrency;
use Modules\Limousine\Support\TripDetailsLock;
use Modules\Rental\Models\Vehicle;
use Throwable;
use Modules\Limousine\Services\CustomerDocumentEmails;

/**
 * Limousine bookings list — status tabs + a pick-up date range filter.
 */
#[Layout('components.layouts.app')]
#[Title('Bookings')]
final class Bookings extends Component
{
    use DeletesRecords;
    use GuardsModelAccess;
    use WithPagination;
    use AssignsTripCrew;

    /**
     * queue | confirmed | active | completed | unpaid | cancelled
     *
     * Opens on the QUEUE — trips nobody has picked up yet are the ones that
     * need a person. There is deliberately no "all": see the tab row in the
     * view. An old link carrying one is normalised in mount() rather than
     * quietly rendering an unfiltered list with no tab lit up.
     */
    #[Url]
    public string $tab = self::DEFAULT_TAB;

    /** Where the screen opens, and where an unknown tab falls back to. */
    private const DEFAULT_TAB = 'queue';

    /**
     * Accepted in the URL. `all` is also the first tab: every trip that is
     * happening or happened (cancelled ones keep their own tab). The schedule
     * cards on the app home open it for one day, and their promise is that
     * the number on the card equals the rows on the page.
     *
     * @var list<string>
     */
    private const VALID_TABS = ['all', 'needs_crew', 'queue', 'confirmed', 'active', 'completed', 'unpaid', 'cancelled'];

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** Free-text search across reference, customer, passenger and route. */
    #[Url(except: '')]
    public string $search = '';

    /**
     * One driver's trips on a day page (the pull-down driver tabs on a phone):
     * `none` = no driver yet, `d12` = driver 12, `n:Name` = a name typed on an
     * old trip. Ignored on any page that is not a single day.
     */
    #[Url(except: '')]
    public string $driver = '';

    /**
     * The Companies / Individuals box pressed on the Unpaid tab: `company`,
     * `individual`, or '' for everyone. Ignored on every other tab.
     */
    #[Url(as: 'kind', except: '')]
    public string $customerKind = '';

    /** One customer picked from the names under a box (0 = all of that kind). */
    #[Url(as: 'customer', except: 0)]
    public int $customerId = 0;

    /**
     * Which column the list is ordered by, and which way.
     *
     * In the URL beside the filters, because a sorted queue is a view of the
     * work — "biggest balance first", "oldest first" — and a view is worth
     * keeping when the page is reloaded, bookmarked or sent to someone else.
     */
    #[Url(except: 'from_date')]
    public string $sort = 'from_date';

    #[Url(except: 'asc')]
    public string $dir = 'asc';

    /**
     * How many trips on a page.
     *
     * Twenty-five is enough to glance at, which is what the queue is for most
     * of the day. Three hundred is for the times somebody is going through the
     * month properly — and being told they can only have twenty-five is its
     * own annoyance.
     */
    #[Url(except: self::PER_PAGE_DEFAULT)]
    public int $perPage = self::PER_PAGE_DEFAULT;

    public const PER_PAGE_DEFAULT = 25;

    /** @var list<int> */
    public const PER_PAGE_OPTIONS = [25, 50, 100, 300];

    protected function accessModelKey(): string
    {
        return 'limousine.booking';
    }

    /** BOOKING being quick-edited, or null when that dialog is shut. */
    #[Locked]
    public ?int $editingId = null;

    /**
     * The leg whose row opened the dialog. The car and driver are assigned PER
     * LEG from the queue, so the dialog shows that trip's crew read-only rather
     * than pretending a booking has one car.
     */
    #[Locked]
    public ?int $editingLegId = null;

    /**
     * BOOKING shown in the quick-preview dialog, or null when it is shut.
     *
     * A glance at the whole job — customer, every leg, money — without
     * leaving the list or committing to the full booking page. Read-only:
     * opened on Read alone, so anyone who may see the queue may peek at a
     * row's details.
     */
    #[Locked]
    public ?int $previewingId = null;

    /** Trip whose cancel dialog is open, or null when it is shut. */
    #[Locked]
    public ?int $cancellingId = null;

    public string $cancelReason = '';

    /** Give a due refund as credit instead of money back. */
    public bool $cancelAsCoupon = false;

    /** The owner's tick in the cancel box: the coupon gets no last day. */
    public bool $cancelNoLimit = false;

    /**
     * Cancelled trip whose recorded refund is being given as a coupon
     * instead, or null when that box is shut ({@see openRefundCoupon()}).
     */
    #[Locked]
    public ?int $refundCouponId = null;

    /**
     * The trips ticked in that box. Every cancelled trip of the booking that
     * still has its refund on record starts ticked: "all the rest" in one
     * press (the owner's request, 2026-12-24). Only a wish from the browser:
     * read again against the booking when the button is pressed.
     *
     * @var array<int, mixed>
     */
    public array $refundCouponPicked = [];

    /** The owner's tick in that box: the coupons get no last day. */
    public bool $refundCouponNoLimit = false;

    /**
     * Quick-edit field values, keyed by column. A flat array keeps the dialog
     * declarative — adding a field is one entry here plus one input.
     *
     * @var array<string, string>
     */
    public array $edit = [];

    /**
     * The booking a payment is being taken against.
     *
     * A booking, not a leg: the customer settles the JOB. Three trips on one
     * booking are one bill, one amount received and one balance — which is why
     * the queue prints the same Received and Balance on each of their rows
     * rather than a third of it on each.
     */
    #[Locked]
    public ?int $collectingId = null;

    public string $collectAmount = '';

    public string $collectMethod = 'cash';

    public string $collectNote = '';

    /**
     * The day the money changed hands — not always the day it is typed in.
     * An office writing up Saturday's cash on Monday would otherwise date
     * every receipt Monday, and the customer's own record would disagree
     * with ours. Opens on today, which is the usual answer.
     */
    public string $collectDate = '';

    /**
     * The clicked trip's own values — route, time, pricing.
     *
     * Separate from `$edit` because they are a different scope: `$edit` is the
     * booking, shared by every leg, while this is the one trip whose row was
     * clicked. Keeping them apart is what lets the dialog say which is which.
     *
     * @var array<string, string>
     */
    public array $editLeg = [];

    public function mount(): void
    {
        $this->guardAccess(Permission::Read);

        // A bookmark or old link may still carry ?tab=all (or anything else).
        // Without this it would render every trip with no tab highlighted,
        // which reads as a broken page rather than a deliberate view.
        if (! in_array($this->tab, self::VALID_TABS, true)) {
            $this->tab = self::DEFAULT_TAB;
        }
    }

    /**
     * Open the quick-preview dialog for the booking behind a trip row.
     *
     * Read-only, so it needs nothing more than the Read the list itself is
     * already gated on — the office glances at a job's full shape (route,
     * crew, money) without the weight of the edit dialog or a page change.
     */
    public function openPreview(int $bookingId): void
    {
        $this->guardAccess(Permission::Read);

        if ($this->heldBack($bookingId)) {
            return;
        }

        $this->previewingId = $bookingId;
    }

    /**
     * Whether this booking's details are held back from the user until its
     * trips have a car and a driver ({@see TripDetailsLock}) — the preview and
     * quick-edit dialogs show them all, so they stay shut, with the reason.
     */
    private function heldBack(int $bookingId): bool
    {
        $booking = LimoBooking::query()->find($bookingId);
        if ($booking === null || ! TripDetailsLock::hidesBooking($booking)) {
            return false;
        }

        session()->flash('toast', __('Assign a car and a driver to its trips first — then the details show.'));

        return true;
    }

    public function closePreview(): void
    {
        $this->previewingId = null;
    }

    /**
     * Open the quick-edit dialog for the BOOKING a leg belongs to.
     *
     * The assign modal above is per leg (each leg is dispatched separately);
     * these are booking-level details — passenger, contact, flight, rate — that
     * are shared by every leg of the job, so editing them is per booking.
     *
     * Deliberately excludes money: the fare is the sum of the legs
     * ({@see LimoBooking::recalcTotal()}), so a figure typed here would be
     * silently overwritten the next time a leg changes. It is shown read-only
     * with a link to the full booking.
     */
    public function openEdit(int $bookingId, ?int $legId = null): void
    {
        $this->guardAccess(Permission::Write);

        $booking = LimoBooking::query()->find($bookingId);
        if ($booking === null) {
            return;
        }

        if ($this->heldBack($bookingId)) {
            return;
        }

        // Opened from a finished trip's row → refuse. The details are shared by
        // the booking, but a closed trip is not a place to edit them from.
        $leg = $legId !== null ? LimoLeg::query()->find($legId) : null;

        if ($leg !== null && $this->isLocked($leg)) {
            session()->flash('toast', __('That trip is closed — open the booking to review it.'));

            return;
        }

        $this->editingId = $bookingId;
        // Which leg's row was clicked, so the dialog can show the car and driver
        // actually dispatched for THAT trip.
        $this->editingLegId = $legId;
        $this->resetErrorBag();

        // The clicked trip's OWN details. A booking can hold several legs and
        // the office edits the one whose row they clicked — opening the full
        // booking to change one leg's pick-up means scrolling past the other
        // trips and risking an edit to the wrong one.
        $this->editLeg = $leg !== null ? [
            'service_type' => (string) ($leg->service_type ?? LimoLeg::TYPE_TRANSFER),
            'from_location' => (string) ($leg->from_location ?? ''),
            'from_location_url' => (string) ($leg->from_location_url ?? ''),
            'to_location' => (string) ($leg->to_location ?? ''),
            'to_location_url' => (string) ($leg->to_location_url ?? ''),
            'start_at' => $leg->start_at?->format('Y-m-d\TH:i') ?? '',
            'hours' => $leg->hours !== null ? (string) $leg->hours : '',
            'days' => (string) ($leg->days ?? 1),
            'rate' => (string) ($leg->rate ?? 0),
            'rate_basis' => (string) ($leg->rate_basis ?? LimoLeg::BASIS_TRIP),
            'discount' => (string) ($leg->discount ?? 0),
            'vat' => (string) ($leg->vat ?? 0),
        ] : [];

        $this->edit = [
            'booking_type' => (string) ($booking->booking_type ?? ''),
            // <input type="datetime-local"> only accepts exactly "Y-m-d\TH:i".
            'pickup_at' => $booking->pickup_at?->format('Y-m-d\TH:i') ?? '',
            'booking_to' => $booking->booking_to?->format('Y-m-d\TH:i') ?? '',
            'flight_number' => (string) ($booking->flight_number ?? ''),
            'email' => (string) ($booking->email ?? ''),
            'pax_name' => (string) ($booking->pax_name ?? ''),
            'pax_contact' => (string) ($booking->pax_contact ?? ''),
            'contact_person' => (string) ($booking->contact_person ?? ''),
            'company_reference' => (string) ($booking->company_reference ?? ''),
            'rate_type' => (string) ($booking->rate_type ?? ''),
            'notes' => (string) ($booking->notes ?? ''),
        ];
    }

    public function cancelEdit(): void
    {
        $this->editingId = null;
        $this->editingLegId = null;
        $this->edit = [];
        $this->editLeg = [];
        $this->resetErrorBag();
    }

    /** Save the quick-edit dialog back onto the booking. */
    public function saveEdit(): void
    {
        $this->guardAccess(Permission::Write);

        if ($this->editingId === null) {
            return;
        }

        $booking = LimoBooking::query()->find($this->editingId);
        if ($booking === null) {
            $this->cancelEdit();

            return;
        }

        // The quick edit works on the trip that was clicked: refused when THAT
        // trip is locked (closed or cancelled), for staff.
        $clicked = $this->editingLegId !== null ? LimoLeg::query()->find($this->editingLegId) : null;
        if ($clicked !== null && \Modules\Limousine\Support\TripLock::blocks($clicked, Auth::user())) {
            $this->addError('editLock', \Modules\Limousine\Support\TripLock::message($clicked));

            return;
        }

        $this->validate([
            'edit.pickup_at' => ['nullable', 'date'],
            'edit.booking_to' => ['nullable', 'date', 'after_or_equal:edit.pickup_at'],
            'edit.email' => ['nullable', 'email', 'max:255'],
            'edit.pax_name' => ['nullable', 'string', 'max:255'],
            'edit.pax_contact' => ['nullable', 'string', 'max:50'],
            'edit.flight_number' => ['nullable', 'string', 'max:100'],
            'edit.contact_person' => ['nullable', 'string', 'max:255'],
            'edit.company_reference' => ['nullable', 'string', 'max:255'],
            'edit.notes' => ['nullable', 'string'],
        ], [], [
            'edit.pickup_at' => __('Booking from'),
            'edit.booking_to' => __('Booking to'),
        ]);

        $text = fn (string $key): ?string => trim((string) ($this->edit[$key] ?? '')) !== ''
            ? trim((string) $this->edit[$key])
            : null;

        foreach ([
            'booking_type', 'flight_number', 'email',
            'pax_name', 'pax_contact', 'contact_person', 'company_reference', 'rate_type', 'notes',
        ] as $field) {
            $booking->{$field} = $text($field);
        }

        $pickupAt = $text('pickup_at');
        $bookingTo = $text('booking_to');
        $pickupMoved = ($pickupAt ?? '') !== ($booking->pickup_at?->format('Y-m-d\TH:i') ?? '');
        $booking->pickup_at = $pickupAt !== null ? Carbon::parse($pickupAt) : null;
        $booking->booking_to = $bookingTo !== null ? Carbon::parse($bookingTo) : null;

        $booking->save();

        // "Booking from" is the FIRST trip's pick-up — the list, the queue and
        // the driver all read the trip's own time. Saving only the booking's
        // copy made a changed time look like it never saved, and changing the
        // trip left the booking's copy (which the reports read) behind.
        $firstLeg = $booking->legs()->orderBy('sequence')->orderBy('id')->first();
        $firstBefore = $firstLeg?->start_at?->format('Y-m-d\TH:i');

        $this->saveEditedLeg($booking);

        if ($firstLeg !== null) {
            $firstLeg->refresh();
            $tripMoved = $firstLeg->start_at?->format('Y-m-d\TH:i') !== $firstBefore;

            // The trip's own Date & time wins when both were changed; a changed
            // "Booking from" alone moves the first trip with it.
            if ($pickupMoved && ! $tripMoved && $pickupAt !== null && ! $this->isLocked($firstLeg)) {
                $firstLeg->start_at = Carbon::parse($pickupAt);
                $firstLeg->save();
            }

            if ($firstLeg->start_at !== null) {
                $booking->pickup_at = $firstLeg->start_at;
                $booking->save();
            }
        }

        // Confirm with the REFERENCE, worded exactly as the booking form words
        // it: this is the line the office sends the customer, and it must not
        // depend on which screen the change was made from.
        $message = $this->updatedMessage($booking);

        $this->cancelEdit();
        session()->flash('booking_status', $message);
        session()->flash('booking_status_id', $booking->id);
    }

    /**
     * What to tell the office — and through them the customer — after an edit.
     *
     * Names the trip that was edited, since that is the number the customer
     * quotes. A booking-wide edit with no single trip behind it names them all,
     * one per line, rather than picking one arbitrarily.
     */
    private function updatedMessage(LimoBooking $booking): string
    {
        $edited = $this->editingLegId !== null
            ? LimoLeg::query()->find($this->editingLegId)
            : null;

        $refs = $edited !== null
            ? [(string) ($edited->reference ?? '')]
            : $booking->legs()->orderBy('sequence')->pluck('reference')
                ->filter()->map(static fn ($r): string => (string) $r)->all();

        $refs = array_values(array_filter($refs, static fn (string $r): bool => $r !== ''));

        if ($refs === []) {
            return (string) __('Booking has been updated successfully.');
        }

        return implode("
", array_map(
            static fn (string $ref): string => (string) __('Booking has been updated successfully. Ref. # :ref', ['ref' => $ref]),
            $refs,
        ));
    }

    /**
     * Open the payment dialog for the booking behind a trip row.
     *
     * Reached from any leg of the booking, because there is only one bill: the
     * dialog opens on the whole job and lists its trips, so it is plain that
     * paying here settles all of them and not just the row that was clicked.
     */
    public function openCollect(int $legId): void
    {
        $this->guardAccess(Permission::Write);

        $leg = LimoLeg::query()->find($legId);
        if ($leg === null) {
            return;
        }

        $booking = LimoBooking::query()->find($leg->legable_id);
        if ($booking === null) {
            return;
        }

        $this->resetErrorBag();
        $this->collectingId = (int) $booking->id;
        // Offered as the whole balance, since settling up is the usual case —
        // typed over when the customer pays part of it.
        $this->collectAmount = (string) $booking->amountOwed();
        $this->collectMethod = (string) ($booking->payment_method ?? 'cash');
        $this->collectDate = Carbon::today()->toDateString();
        $this->collectNote = '';
    }

    public function closeCollect(): void
    {
        $this->collectingId = null;
        $this->collectAmount = '';
        $this->collectDate = '';
        $this->collectNote = '';
        $this->resetErrorBag();
    }

    /**
     * Take a payment against the booking.
     *
     * Adds to what has already been received rather than replacing it, so the
     * 50 taken when the booking was made and the 98 taken later read as one
     * running total instead of the second overwriting the first. "Paid" is then
     * settled the same way every other payment settles it — from the money
     * against the fare — so there is no second route to becoming paid that can
     * disagree with the first.
     */
    public function saveCollect(): void
    {
        $this->guardAccess(Permission::Write);

        if ($this->collectingId === null) {
            return;
        }

        $booking = LimoBooking::query()->find($this->collectingId);
        if ($booking === null) {
            $this->closeCollect();

            return;
        }

        $this->collectAmount = $this->snapToBalance($this->collectAmount, $booking->amountOwed());

        $this->validate([
            'collectAmount' => ['required', 'numeric', 'min:0.001', 'max:' . max(0.001, $booking->amountOwed())],
            'collectMethod' => ['required', 'string'],
            // Money cannot have arrived tomorrow. Back-dating is the whole
            // point of the field, so only the future is refused.
            'collectDate' => ['required', 'date', 'before_or_equal:' . Carbon::today()->toDateString()],
            'collectNote' => ['nullable', 'string', 'max:255'],
        ], [
            'collectAmount.max' => __('That is more than the :amount still owed on this booking.', [
                'amount' => ValueFormat::money($booking->amountOwed()),
            ]),
            'collectDate.before_or_equal' => __('A payment cannot be dated in the future.'),
        ], [
            'collectAmount' => __('Amount'),
            'collectDate' => __('Date received'),
        ]);

        $taken = round((float) $this->collectAmount, 3);

        // Taking the money and issuing its receipt are one act, not two. A
        // receipt that depends on somebody remembering is one the customer
        // sometimes never gets.
        try {
            $receipt = app(BookingPayments::class)->receive(
                $booking,
                $taken,
                $this->collectMethod,
                trim($this->collectNote) !== '' ? trim($this->collectNote) : null,
                null,
                Carbon::parse($this->collectDate),
                checked: true,
            );
        } catch (\Modules\Limousine\Services\PaymentRefused $refused) {
            $this->addError('collectAmount', $refused->getMessage());

            return;
        }
        if ($receipt !== null) {
            app(CustomerDocumentEmails::class)->paymentReceived((int) $receipt->id);
        }

        $fresh = $booking->fresh();
        $remaining = $fresh?->amountOwed() ?? 0.0;

        // Name the receipt — it exists now, and the customer will ask for it.
        $issued = $receipt !== null && (string) $receipt->reference !== ''
            ? ' ' . __('Receipt :reference issued.', ['reference' => $receipt->reference])
            : '';

        $this->closeCollect();
        session()->flash('booking_status', ($remaining > 0
            ? __(':amount received. :balance still owed on this booking.', [
                'amount' => ValueFormat::money($taken),
                'balance' => ValueFormat::money($remaining),
            ])
            : __(':amount received. This booking is settled in full.', [
                'amount' => ValueFormat::money($taken),
            ])) . $issued);
    }

    /**
     * An amount that equals the balance AS THE SCREEN SHOWS IT is the balance.
     *
     * A balance is kept to 3 decimals (a fare converted from another currency
     * lands on e.g. 159.998) but shown at the currency's display precision
     * ("160.00"), so typing the figure on screen used to be refused as "more
     * than the 160.00 still owed". Snapping it to the exact balance settles the
     * booking without leaving invisible fils owing or overpaid.
     */
    private function snapToBalance(string $typed, float $balance): string
    {
        $typed = trim(str_replace(',', '', $typed));
        if (! is_numeric($typed) || $balance <= 0) {
            return $typed;
        }

        $decimals = Currencies::active()->decimals;
        if (round((float) $typed, $decimals) === round($balance, $decimals)) {
            return number_format($balance, 3, '.', '');
        }

        return $typed;
    }

    /**
     * What the trip being edited comes to, priced from the live inputs so the
     * dialog answers "what does this change cost?" before it is saved.
     */
    public function editLegTotal(): float
    {
        if ($this->editLeg === []) {
            return 0.0;
        }

        $number = fn (string $key): float => (float) (($this->editLeg[$key] ?? '') === '' ? '0' : $this->editLeg[$key]);
        [$wantsHours, $wantsDays] = $this->editLegMultipliers();

        return LimoLeg::netFor(
            (string) ($this->editLeg['rate_basis'] ?? LimoLeg::BASIS_TRIP),
            $number('rate'),
            $wantsHours && ($this->editLeg['hours'] ?? '') !== '' ? $number('hours') : null,
            $wantsDays ? max(1, (int) (($this->editLeg['days'] ?? '') === '' ? '1' : $this->editLeg['days'])) : 1,
            $number('discount'),
            $number('vat'),
            (int) (LimoLeg::query()->whereKey($this->editingLegId)->value('units') ?? 1),
        ) + (float) (LimoLeg::query()->whereKey($this->editingLegId)->value('extras_total') ?? 0);
    }

    /**
     * Write the clicked trip's own details back — just that leg.
     *
     * The other legs of the booking are left exactly as they were: the office
     * clicked one row, and one row is what changes. Re-prices the leg from its
     * rate and basis the same way the full form does, then re-totals the
     * booking, since the fare is the sum of its legs and would otherwise still
     * quote the old price.
     */
    private function saveEditedLeg(LimoBooking $booking): void
    {
        if ($this->editingLegId === null || $this->editLeg === []) {
            return;
        }

        $leg = LimoLeg::query()->find($this->editingLegId);

        // Re-checked rather than trusted from openEdit: a trip can be completed
        // by someone else while this dialog sits open.
        if ($leg === null || $this->isLocked($leg) || (int) $leg->legable_id !== (int) $booking->id) {
            return;
        }

        $chauffeur = ($this->editLeg['service_type'] ?? '') === LimoLeg::TYPE_CHAUFFEUR;
        [$wantsHours, $wantsDays] = $this->editLegMultipliers();

        $this->validate([
            'editLeg.service_type' => ['required', 'in:transfer,chauffeur'],
            'editLeg.from_location' => ['required', 'string', 'max:255'],
            'editLeg.from_location_url' => ['nullable', 'url', 'max:500'],
            'editLeg.to_location' => [$chauffeur ? 'nullable' : 'required', 'string', 'max:255'],
            'editLeg.to_location_url' => ['nullable', 'url', 'max:500'],
            'editLeg.start_at' => ['required', 'date'],
            'editLeg.hours' => [$wantsHours ? 'required' : 'nullable', 'numeric', 'min:0.5'],
            'editLeg.days' => [$wantsDays ? 'required' : 'nullable', 'integer', 'min:1'],
            'editLeg.rate' => ['required', 'numeric', 'min:0'],
            'editLeg.rate_basis' => ['required', 'in:trip,hour,day'],
            'editLeg.discount' => ['nullable', 'numeric', 'min:0'],
            'editLeg.vat' => ['nullable', 'numeric', 'min:0'],
        ], [], [
            'editLeg.from_location' => __('Pickup'),
            'editLeg.to_location' => __('Drop off'),
            'editLeg.start_at' => __('Date & time'),
            'editLeg.hours' => __('Hours per day'),
            'editLeg.days' => __('Number of days'),
            'editLeg.rate' => __('Rate'),
        ]);

        $number = fn (string $key): float => (float) (($this->editLeg[$key] ?? '') === '' ? '0' : $this->editLeg[$key]);
        $blank = fn (string $key): ?string => trim((string) ($this->editLeg[$key] ?? '')) !== ''
            ? trim((string) $this->editLeg[$key])
            : null;

        $basis = (string) $this->editLeg['rate_basis'];
        $rate = $number('rate');
        $discount = $number('discount');
        $vat = $number('vat');
        $hours = $wantsHours && ($this->editLeg['hours'] ?? '') !== '' ? $number('hours') : null;
        $days = $wantsDays ? max(1, (int) (($this->editLeg['days'] ?? '') === '' ? '1' : $this->editLeg['days'])) : 1;

        $leg->fill([
            'service_type' => (string) $this->editLeg['service_type'],
            'from_location' => $blank('from_location'),
            'from_location_url' => $blank('from_location_url'),
            // A chauffeur job is a car at disposal, not a route — it has no
            // drop-off, so switching to one clears any the leg used to carry.
            'to_location' => $chauffeur ? null : $blank('to_location'),
            'to_location_url' => $chauffeur ? null : $blank('to_location_url'),
            'start_at' => Carbon::parse((string) $this->editLeg['start_at']),
            'hours' => $hours,
            // The estimate is not edited here, but the rule it follows still
            // holds: a chauffeur job is measured in hours a day, so switching
            // a trip to one leaves no journey estimate behind.
            'estimated_hours' => $chauffeur ? null : $leg->estimated_hours,
            'days' => $days,
            'rate' => $rate,
            'rate_basis' => $basis,
            'discount' => $discount,
            'vat' => $vat,
            // The units stay what the booking set; this dialog does not change them.
            'line_total' => LimoLeg::grossFor($basis, $rate, $hours, $days, $leg->units),
            // The extras sold with the trip are not edited here and stay on it.
            'net_amount' => round(LimoLeg::netFor($basis, $rate, $hours, $days, $discount, $vat, $leg->units) + (float) $leg->extras_total, 3),
            // This dialog has no final-deal box: the discount typed here rules.
            'final_amount' => null,
        ]);
        $leg->save();

        // The fare is the sum of the legs, so re-pricing one re-prices the job —
        // and a job that just got dearer than what was taken is not paid any
        // more, whatever its flag said a moment ago.
        $booking->recalcTotal();
        $booking->save();
        $booking->syncPaymentFromAdvance();

        // The invoice follows the price, as on every other path that re-prices
        // a booking (the booking page, cancelling a trip) — but only one the
        // booking already has: a quick edit does not raise a bill.
        $invoice = LimoInvoice::query()->where('booking_id', $booking->id)->first();
        if ($invoice !== null && $invoice->followTotal((float) $booking->fare)) {
            $booking->syncPaymentFromAdvance();
        }
    }

    /**
     * Which multipliers the trip being edited takes — the full booking form's
     * rule (HandlesTripLegs): a chauffeur job always has hours and days; any
     * other trip has hours when priced per hour and days when priced per day.
     * Reading them off the service type alone priced an hourly transfer at 0
     * and a daily one at a single day.
     *
     * @return array{bool, bool} [hours, days]
     */
    private function editLegMultipliers(): array
    {
        $chauffeur = ($this->editLeg['service_type'] ?? '') === LimoLeg::TYPE_CHAUFFEUR;
        $basis = (string) ($this->editLeg['rate_basis'] ?? LimoLeg::BASIS_TRIP);

        return [$chauffeur || $basis === LimoLeg::BASIS_HOUR, $chauffeur || $basis === LimoLeg::BASIS_DAY];
    }

    /**
     * Email the customer the link to sign this leg's Service Order — the proof
     * the driver arrived and the trip was used.
     */
    public function sendServiceOrder(int $legId): void
    {
        $this->guardAccess(Permission::Write);

        $leg = LimoLeg::query()->find($legId);
        if ($leg === null) {
            return;
        }

        try {
            $result = app(ServiceOrderSender::class)->send($leg);
        } catch (Throwable $e) {
            // Mail can fail for reasons the office can act on (bad address, SMTP
            // down). Say so plainly instead of a silent no-op or a 500.
            session()->flash('booking_status', __('Could not send the service order: :error', ['error' => $e->getMessage()]));

            return;
        }

        if ($result === null) {
            session()->flash('booking_status', __('That customer has no email address on file — add one first.'));

            return;
        }

        // Say which kind went out: a company gets told, an individual gets asked
        // to sign, and the office should know which happened.
        session()->flash('booking_status', $result['kind'] === ServiceOrderSender::KIND_NOTICE
            ? __('Service completed notice sent to :email.', ['email' => $result['email']])
            : __('Signing link sent to :email.', ['email' => $result['email']]));
    }

    /* ── Online payment link (Wanaan WordPress portal → Tap) ─────────────── */

    /** The leg a payment link is being raised for, or null when shut. */
    #[Locked]
    public ?int $paymentLegId = null;

    /** The partition the agent chooses to charge on this link. */
    public string $paymentAmount = '';

    /** The generated public link, shown to the agent to send to the customer. */
    public string $paymentLinkUrl = '';

    /** Whether the portal is switched on — drives the button's visibility. */
    public function portalEnabled(): bool
    {
        return LimoPortalConfiguration::current()->isConfigured();
    }

    /**
     * Open the "create payment link" dialog for a trip, pre-filled with the
     * booking's remaining balance. The agent can lower it to take a deposit or
     * one partition — the customer pays that amount, and the booking only reads
     * "paid" once the whole balance is cleared.
     */
    public function openPaymentLink(int $legId): void
    {
        $this->guardAccess(Permission::Read);

        $leg = LimoLeg::query()->with('legable')->find($legId);
        $booking = $leg?->legable instanceof LimoBooking ? $leg->legable : null;
        if ($booking === null) {
            return;
        }

        $this->resetValidation();
        $this->paymentLegId = $legId;
        $this->paymentLinkUrl = '';
        $this->paymentAmount = number_format(max(0.0, $booking->amountOwed()), 3, '.', '');
    }

    /** The quick shares offered on the payment link, as a percent of the booking total. */
    public const PAYMENT_SHARES = [25, 50, 100];

    /**
     * The quick amounts for the open payment link: 25% / 50% of the BOOKING
     * TOTAL (so a second 25% instalment is the same figure as the first), and
     * "Full" = everything still owed. Each is capped at the balance, so a
     * share can never ask for more than is owed.
     *
     * @return list<array{percent: int, amount: float}>
     */
    public function paymentShares(): array
    {
        if ($this->paymentLegId === null) {
            return [];
        }

        $leg = LimoLeg::query()->with('legable')->find($this->paymentLegId);
        $booking = $leg?->legable instanceof LimoBooking ? $leg->legable : null;
        if ($booking === null) {
            return [];
        }

        $total = $booking->netAmount();
        $balance = $booking->amountOwed();

        return array_values(array_map(static fn (int $percent): array => [
            'percent' => $percent,
            'amount' => $percent === 100 ? $balance : round(min($balance, $total * $percent / 100), 3),
        ], self::PAYMENT_SHARES));
    }

    /**
     * What the open payment link pays for: the booking and every trip in it.
     * The link always takes money for the whole booking, whichever trip's row
     * it was opened from.
     *
     * @return array{booking: string, trips: string, count: int}|null
     */
    public function paymentLinkCovers(): ?array
    {
        if ($this->paymentLegId === null) {
            return null;
        }

        $leg = LimoLeg::query()->with('legable')->find($this->paymentLegId);
        $booking = $leg?->legable instanceof LimoBooking ? $leg->legable : null;
        if ($leg === null || $booking === null) {
            return null;
        }

        $trips = ServiceOrderPortalClient::tripsOf($booking, $leg);

        return [
            'booking' => (string) $booking->reference,
            'trips' => ServiceOrderPortalClient::tripNumbers($trips),
            'count' => $trips->count(),
        ];
    }

    /**
     * The amount in the dialog in the currency the trips were priced in
     * ("1,197.00 SAR"), or null when the booking was priced in BHD.
     */
    public function paymentQuoted(): ?string
    {
        if ($this->paymentLegId === null || ! is_numeric($this->paymentAmount) || (float) $this->paymentAmount <= 0) {
            return null;
        }

        $leg = LimoLeg::query()->with('legable')->find($this->paymentLegId);
        $quoted = QuotedCurrency::ofBooking($leg?->legable instanceof LimoBooking ? $leg->legable : null);

        return $quoted !== null ? QuotedCurrency::format((float) $this->paymentAmount, $quoted) : null;
    }

    /** Fill the amount from one of the quick shares. */
    public function usePaymentShare(int $percent): void
    {
        foreach ($this->paymentShares() as $share) {
            if ($share['percent'] === $percent) {
                $this->paymentAmount = number_format($share['amount'], 3, '.', '');
                $this->resetValidation('paymentAmount');

                return;
            }
        }
    }

    public function closePaymentLink(): void
    {
        $this->paymentLegId = null;
        $this->paymentAmount = '';
        $this->paymentLinkUrl = '';
    }

    /**
     * Raise the link and push it to the portal. Writing money into the world is
     * a Write; the portal call is wrapped so a WordPress outage surfaces as a
     * message, never a 500, and the half-made link is dropped so a broken URL is
     * never handed to a customer.
     */
    public function createPaymentLink(): void
    {
        $this->guardAccess(Permission::Write);

        if ($this->paymentLegId === null) {
            return;
        }

        $leg = LimoLeg::query()->with('legable')->find($this->paymentLegId);
        $booking = $leg?->legable instanceof LimoBooking ? $leg->legable : null;
        if ($leg === null || $booking === null) {
            $this->closePaymentLink();

            return;
        }

        $this->paymentAmount = $this->snapToBalance($this->paymentAmount, $booking->amountOwed());
        $balance = max(0.001, $booking->amountOwed());
        $this->validate([
            'paymentAmount' => ['required', 'numeric', 'min:0.001', 'max:' . $balance],
        ], [
            'paymentAmount.max' => __('That is more than the :amount still owed on this booking.', [
                'amount' => ValueFormat::money($booking->amountOwed()),
            ]),
        ], [
            'paymentAmount' => __('Amount'),
        ]);

        $link = LimoPaymentLink::query()->create([
            'leg_id' => $leg->id,
            'booking_id' => $booking->id,
            'amount' => round((float) $this->paymentAmount, 3),
            'currency' => 'BHD',
            'created_by_user_id' => Auth::id(),
        ]);

        if (! app(ServiceOrderPortalClient::class)->push($link)) {
            $link->delete();
            session()->flash('booking_status', __('Could not create the payment link. Check the portal settings and try again.'));
            $this->closePaymentLink();

            return;
        }

        $this->paymentLinkUrl = (string) $link->refresh()->url;
    }

    /** Open the cancel dialog for one trip, with what it would cost shown. */
    public function openCancel(int $legId): void
    {
        $this->guardAccess(Permission::Write);

        $leg = LimoLeg::query()->with('legable')->find($legId);
        if ($leg === null || $leg->status === LimoLeg::STATUS_CANCELLED) {
            return;
        }

        $this->cancellingId = $legId;
        $this->cancelReason = '';
        // Default to money back; the office can switch to credit when a full
        // refund is due.
        $this->cancelAsCoupon = false;
        // A booking too old for a coupon with a last day: the owner's coupon
        // has none, and the box shows that as decided.
        $this->cancelNoLimit = $this->viewerIsOwner() && $this->couponWouldBeOutOfDate($leg);
        $this->resetErrorBag();
    }

    public function closeCancel(): void
    {
        $this->cancellingId = null;
        $this->cancelReason = '';
        $this->cancelAsCoupon = false;
        $this->cancelNoLimit = false;
    }

    /**
     * "No limit" was ticked or cleared in the cancel box. The owner's alone
     * (the tick is not drawn for anyone else), and not theirs to clear on a
     * booking too old for a coupon with a last day.
     */
    public function updatedCancelNoLimit(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $leg = $this->cancellingId !== null ? LimoLeg::query()->with('legable')->find($this->cancellingId) : null;
        if ($leg !== null && $this->couponWouldBeOutOfDate($leg)) {
            $this->cancelNoLimit = true;
        }
    }

    /**
     * A coupon for this trip with a last day would already be out of date:
     * its year runs from the booking, and the booking is more than a year old.
     */
    private function couponWouldBeOutOfDate(LimoLeg $leg): bool
    {
        return $leg->legable instanceof LimoBooking
            && app(TripCancellation::class)->couponValidUntil($leg->legable)->isPast();
    }

    /** Cancel the trip and settle what the customer gets back. */
    public function confirmCancel(): void
    {
        $this->guardAccess(Permission::Write);

        if ($this->cancellingId === null) {
            return;
        }

        $leg = LimoLeg::query()->with('legable')->find($this->cancellingId);
        if ($leg === null) {
            $this->closeCancel();

            return;
        }

        // A closed trip, or one the driver is on right now, is the owner's or the Accountant's to cancel.
        $onTheRoad = \Modules\Limousine\Support\TripLock::running($leg) && ! \Modules\Limousine\Support\TripLock::mayCorrect(Auth::user());
        if ($onTheRoad || \Modules\Limousine\Support\TripLock::blocks($leg, Auth::user())) {
            session()->flash('toast', $onTheRoad
                ? __('The driver has started trip :ref, so only the owner or the accountant can cancel it.', ['ref' => (string) $leg->reference])
                : \Modules\Limousine\Support\TripLock::message($leg));
            $this->closeCancel();

            return;
        }

        // Cancelled once, and never a trip that ran: a dialog left open while
        // someone else cancelled or completed the trip must not hand out a
        // second coupon, or take a refund off the advance twice.
        if (! in_array($leg->status, LimoLeg::OPEN_STATUSES, true)) {
            $this->closeCancel();
            session()->flash('booking_status', __('Trip :trip is no longer open — nothing was changed.', ['trip' => (string) $leg->reference]));

            return;
        }

        // A coupon with a last day would be out of date on a booking more
        // than a year old. The owner's then has none; nobody else's choice of
        // a coupon is taken, so the money stays due back.
        $tooOld = $this->couponWouldBeOutOfDate($leg);
        $noLimit = $this->viewerIsOwner() && ($this->cancelNoLimit || $tooOld);
        $asCoupon = $this->cancelAsCoupon && ($noLimit || ! $tooOld);

        $result = app(TripCancellation::class)->cancel($leg, $this->cancelReason, $asCoupon, $noLimit);

        $this->closeCancel();

        // Only when THIS call cancelled it: a trip someone else cancelled meanwhile was already emailed.
        if ($leg->wasChanged('status')) {
            app(CustomerDocumentEmails::class)->tripsCancelled([(int) $leg->id]);
        }

        // Say what the customer actually gets, not just "cancelled" — the whole
        // point of the rule is that the three outcomes differ.
        $coupon = $result['coupon'];

        // One balance per customer: after a coupon, what they hold now.
        $holding = $coupon !== null && $coupon->customer_id !== null ? CouponBalance::ofCustomer((int) $coupon->customer_id) : null;

        session()->flash('booking_status', match ($result['outcome']) {
            TripCancellation::OUTCOME_COUPON => __('Trip cancelled. Coupon :code issued for :amount BD.', [
                'code' => $coupon !== null ? $coupon->code : '',
                'amount' => number_format($result['amount'], 3),
            ]) . ($holding !== null ? ' ' . __('The customer\'s coupon balance is now :amount.', ['amount' => ValueFormat::money($holding->balance())]) : ''),
            // Part paid: the refund is for what was paid towards the trip, not its price.
            TripCancellation::OUTCOME_REFUNDED => $result['part']
                ? __('Trip cancelled. A refund of :amount BD is due for the part that was paid.', [
                    'amount' => number_format($result['amount'], 3),
                ])
                : __('Trip cancelled. Full refund of :amount BD is due.', [
                    'amount' => number_format($result['amount'], 3),
                ]),
            TripCancellation::OUTCOME_FORFEITED => __('Trip cancelled. No refund — the payment is kept.'),
            default => __('Trip cancelled.'),
        });
    }

    /**
     * Email the customer that this cancelled trip is cancelled — for a trip
     * cancelled before cancellations were emailed, or a first email that
     * went nowhere. Can be sent again.
     */
    public function emailCancellation(int $legId): void
    {
        $this->guardAccess(Permission::Write);

        $leg = LimoLeg::query()->with('legable.customer')->find($legId);
        $booking = $leg?->legable;
        if ($leg === null || $leg->status !== LimoLeg::STATUS_CANCELLED || ! $booking instanceof LimoBooking) {
            return;
        }

        $emails = app(CustomerDocumentEmails::class);
        $address = $emails->addressOf($booking->customer, $booking);
        $refusal = app(\App\Erp\Mail\CustomerMailer::class)->refusal($address);
        if ($refusal !== null) {
            session()->flash('booking_status', $refusal);

            return;
        }

        $emails->tripsCancelled([(int) $leg->id]);
        session()->flash('booking_status', __('Cancellation email for trip :trip sent to :email.', [
            'trip' => (string) $leg->reference,
            'email' => trim((string) $address),
        ]));
    }

    /** Undo a trip's cancellation: back to the queue and back on the bill. */
    public function restoreLeg(int $legId): void
    {
        $this->guardAccess(Permission::Write);

        $leg = LimoLeg::query()->with('legable')->find($legId);
        if ($leg === null || $leg->status !== LimoLeg::STATUS_CANCELLED) {
            return;
        }

        if (! \Modules\Limousine\Support\TripLock::mayCorrect(Auth::user())) {
            session()->flash('toast', \Modules\Limousine\Support\TripLock::message($leg));

            return;
        }

        $refusal = app(TripCancellation::class)->restore($leg);

        session()->flash('booking_status', $refusal ?? __('Trip :trip is back in the queue.', ['trip' => (string) $leg->reference]));
    }

    /**
     * A refund already recorded, given as a coupon instead: open the box that
     * says what it means. A correction to a closed trip, so it is the owner's
     * or the Accountant's, like putting a trip back. Asked again on every
     * step: the menu item being hidden stops nobody.
     *
     * The box is about the trip's BOOKING: every other cancelled trip of it
     * with a refund still on record is listed and ticked too, so a booking
     * that lost four days is done in one press and not four.
     */
    public function openRefundCoupon(int $legId): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(\Modules\Limousine\Support\TripLock::mayCorrect(Auth::user()), 403);

        $leg = LimoLeg::query()->with('legable')->find($legId);
        if ($leg === null) {
            return;
        }

        $rule = app(TripCancellation::class);
        // Said now, not after the button: a stale row may offer what is gone.
        $refusal = $rule->refundCouponRefusal($leg);
        // A booking too old for a coupon with a last day: the owner can still
        // give one with none, so the owner's box opens with that decided.
        $noLimit = $refusal !== null && $this->viewerIsOwner() && $rule->refundCouponRefusal($leg, true) === null;
        if ($refusal !== null && ! $noLimit) {
            session()->flash('booking_status', $refusal);

            return;
        }

        $this->resetErrorBag('refundCouponPicked');
        $this->refundCouponId = $legId;
        $this->refundCouponNoLimit = $noLimit;
        $this->refundCouponPicked = $leg->legable instanceof LimoBooking
            ? $this->tripIds($rule->refundsOnRecord($leg->legable, $noLimit)->modelKeys())
            : [$legId];
    }

    public function closeRefundCoupon(): void
    {
        $this->refundCouponId = null;
        $this->refundCouponPicked = [];
        $this->refundCouponNoLimit = false;
        $this->resetErrorBag('refundCouponPicked');
    }

    /**
     * "No limit" was ticked or cleared in the box. The owner's alone (the
     * tick is not drawn for anyone else), and not theirs to clear on a
     * booking too old for a coupon with a last day: there the box shows it
     * ticked and fixed, and a request that clears it is put right here.
     */
    public function updatedRefundCouponNoLimit(): void
    {
        abort_unless($this->viewerIsOwner(), 403);

        $box = $this->refundCouponBox();
        if ($box !== null && $box['mustNoLimit']) {
            $this->refundCouponNoLimit = true;
        }
    }

    /** Give the coupons and take the refunds off the record. */
    public function confirmRefundCoupon(): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(\Modules\Limousine\Support\TripLock::mayCorrect(Auth::user()), 403);

        if ($this->refundCouponId === null) {
            return;
        }

        $leg = LimoLeg::query()->with('legable.customer')->find($this->refundCouponId);
        $booking = $leg?->legable;
        if ($leg === null || ! $booking instanceof LimoBooking) {
            $this->closeRefundCoupon();

            return;
        }

        $rule = app(TripCancellation::class);
        // "No limit" is the owner's: anyone else's tick is not read.
        $noLimit = $this->viewerIsOwner() && ($this->refundCouponNoLimit || $rule->couponValidUntil($booking)->isPast());
        // The ticks come from the browser. Only this booking's own trips that
        // still have their refund on record count, whatever was sent.
        $open = $this->tripIds($rule->refundsOnRecord($booking, $noLimit)->modelKeys());
        $picked = array_values(array_intersect($open, $this->tripIds($this->refundCouponPicked)));

        if ($picked === [] && $open !== []) {
            // Nothing ticked: the box stays, and says so.
            $this->addError('refundCouponPicked', __('Tick at least one trip.'));

            return;
        }

        $this->closeRefundCoupon();
        if ($picked === []) {
            // Nothing is left to give: someone else got there first.
            session()->flash('booking_status', $rule->refundCouponRefusal($leg, $noLimit)
                ?? __('Trip :trip has no refund on record.', ['trip' => (string) $leg->reference]));

            return;
        }

        $result = $rule->refundsToCoupons($booking, $picked, null, $noLimit);
        $made = $result['coupons'];
        $lines = [];

        if (count($made) === 1) {
            $lines[] = __('Trip :trip: the refund of :amount is now coupon :code.', [
                'trip' => (string) $made[0]->leg_reference,
                'amount' => ValueFormat::money((float) $made[0]->amount),
                'code' => (string) $made[0]->code,
            ]);
        } elseif ($made !== []) {
            $lines[] = __('The refunds of :count trips (:trips), :amount in all, are now coupons.', [
                'count' => count($made),
                'trips' => implode(', ', array_map(static fn (LimoCoupon $coupon): string => (string) $coupon->leg_reference, $made)),
                'amount' => ValueFormat::money(array_sum(array_map(static fn (LimoCoupon $coupon): float => (float) $coupon->amount, $made))),
            ]);
        }

        if ($made !== []) {
            $holder = $made[0]->customer_id !== null ? CouponBalance::ofCustomer((int) $made[0]->customer_id) : null;
            if ($holder !== null) {
                // One balance per customer: the figure that matters to them
                // is what they hold now. The bar then offers to email it.
                $lines[0] .= ' ' . __('The customer\'s coupon balance is now :amount.', [
                    'amount' => ValueFormat::money($holder->balance()),
                ]);
                session()->flash('coupon_balance_customer', (int) $made[0]->customer_id);
            } else {
                // A booking with nobody on it: there is no balance to send.
                $lines[0] .= ' ' . __('Nothing was sent to the customer: do that from the Coupons page.');
            }
        }

        session()->flash('booking_status', implode("\n", [...$lines, ...$result['refused']]));
    }

    /**
     * Whole trip numbers out of whatever a list holds (ticks from the
     * browser, keys from the database), with anything else dropped.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<int>
     */
    private function tripIds(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }

    /** The owner: the only one who may give a coupon with no last day. */
    private function viewerIsOwner(): bool
    {
        $user = Auth::user();

        return $user instanceof \App\Models\User && $user->isSuperAdmin();
    }

    /**
     * What the cancel box says about the coupon it may make, or null while
     * the box is shut. `tooOld` says a coupon with a last day would be out of
     * date at once; `noLimit` is how the coupon would be given as the box
     * stands; `until` is the last day it would otherwise have.
     *
     * @return array{owner: bool, tooOld: bool, noLimit: bool, until: Carbon}|null
     */
    private function cancelCouponFacts(): ?array
    {
        $leg = $this->cancellingId !== null ? LimoLeg::query()->with('legable')->find($this->cancellingId) : null;
        if ($leg === null || ! $leg->legable instanceof LimoBooking) {
            return null;
        }

        $owner = $this->viewerIsOwner();
        $until = app(TripCancellation::class)->couponValidUntil($leg->legable);
        $tooOld = $until->isPast();

        return [
            'owner' => $owner,
            'tooOld' => $tooOld,
            'noLimit' => $owner && ($tooOld || $this->cancelNoLimit),
            'until' => $until,
        ];
    }

    /**
     * What the "coupon instead of the refund" box shows, or null while it is
     * shut or its trip is gone.
     *
     * `trips` are the booking's cancelled trips whose refund can become a
     * coupon right now, in the booking's order; `total` and `count` are of
     * the ticked ones. `mustNoLimit` says the booking is too old for a
     * coupon with a last day, so the owner's coupons have none.
     *
     * @return array{
     *     leg: LimoLeg,
     *     booking: LimoBooking,
     *     trips: list<array{id: int, reference: string, when: ?Carbon, route: string, amount: float, price: float, part: bool, ticked: bool}>,
     *     count: int,
     *     total: float,
     *     owner: bool,
     *     mustNoLimit: bool,
     *     noLimit: bool,
     *     until: Carbon,
     *     customer: string,
     *     balance: float
     * }|null
     */
    private function refundCouponBox(): ?array
    {
        if ($this->refundCouponId === null) {
            return null;
        }

        $leg = LimoLeg::query()->with('legable.customer')->find($this->refundCouponId);
        $booking = $leg?->legable;
        if ($leg === null || ! $booking instanceof LimoBooking) {
            return null;
        }

        $rule = app(TripCancellation::class);
        $owner = $this->viewerIsOwner();
        $until = $rule->couponValidUntil($booking);
        $mustNoLimit = $until->isPast();
        $noLimit = $owner && ($mustNoLimit || $this->refundCouponNoLimit);
        $picked = $this->tripIds($this->refundCouponPicked);

        $trips = [];
        $total = 0.0;
        $count = 0;
        foreach ($rule->refundsOnRecord($booking, $noLimit) as $trip) {
            $facts = CouponStory::trip($trip, Auth::user());
            $ticked = in_array((int) $trip->id, $picked, true);
            if ($ticked) {
                $total += $facts['amount'];
                $count++;
            }
            $trips[] = [
                'id' => (int) $trip->id,
                'reference' => $facts['reference'],
                'when' => $facts['when'],
                'route' => CouponStory::route($facts),
                'amount' => $facts['amount'],
                'price' => $facts['price'],
                // Less than the trip's price: only part was paid towards it.
                'part' => $facts['amount'] + 0.0005 < $facts['price'],
                'ticked' => $ticked,
            ];
        }

        $holder = $booking->customer_id !== null ? CouponBalance::ofCustomer((int) $booking->customer_id) : null;

        return [
            'leg' => $leg,
            'booking' => $booking,
            'trips' => $trips,
            'count' => $count,
            'total' => round($total, 3),
            'owner' => $owner,
            'mustNoLimit' => $mustNoLimit,
            'noLimit' => $noLimit,
            'until' => $until,
            'customer' => (string) ($booking->customer->name ?? ''),
            // What the customer holds already: the coupons join it.
            'balance' => $holder?->balance() ?? 0.0,
        ];
    }

    /** Mark a running trip finished. */
    public function completeLeg(int $legId): void
    {
        $this->advanceLeg($legId, LimoLeg::STATUS_COMPLETED);
    }

    public function setPerPage(int $size): void
    {
        if (! in_array($size, self::PER_PAGE_OPTIONS, true)) {
            return;
        }

        $this->perPage = $size;
        // The row that was on page 3 of ten is on page 1 of five hundred.
        $this->resetPage();
    }

    public function updatedTab(): void
    {
        $this->resetPage();
    }

    public function updatedFrom(): void
    {
        $this->resetPage();
    }

    public function updatedTo(): void
    {
        $this->resetPage();
    }

    /**
     * The one day the list is showing, when From and To are the same date —
     * which is how the dashboard's Yesterday / Today / Tomorrow cards open it.
     */
    private function singleDay(): ?Carbon
    {
        if ($this->from === '' || $this->from !== $this->to) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $this->from)?->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The month the list is about: a single day's month (the dashboard's
     * Yesterday / Today / Tomorrow pages), or a From–To that is exactly one
     * whole month. The tab counts then cover that month, not every trip since
     * the first booking. Null for any other range or none.
     */
    private function listMonth(): ?Carbon
    {
        $day = $this->singleDay();
        if ($day !== null) {
            return $day->copy()->startOfMonth();
        }

        try {
            $from = $this->from !== '' ? Carbon::createFromFormat('Y-m-d', $this->from) : null;
            $to = $this->to !== '' ? Carbon::createFromFormat('Y-m-d', $this->to) : null;
        } catch (Throwable) {
            return null;
        }

        if ($from === null || $to === null) {
            return null;
        }

        $month = $from->copy()->startOfMonth();

        return $from->isSameDay($month) && $to->isSameDay($month->copy()->endOfMonth()) ? $month : null;
    }

    /** Whether the From–To is one whole month (not a single day). */
    private function showingMonth(): bool
    {
        return $this->singleDay() === null && $this->listMonth() !== null;
    }

    /**
     * A tab. On a single-day page the tabs are the month's (their counts say
     * so), so opening one shows that tab for the whole month of the day.
     */
    public function openTab(string $tab): void
    {
        if (! in_array($tab, self::VALID_TABS, true)) {
            return;
        }

        $day = $this->singleDay();
        if ($tab === LimoQueueRows::TAB_NEEDS_CREW) {
            // Counted from now, not over a date range — a range left over from
            // another tab would hide trips its badge just counted.
            $this->from = '';
            $this->to = '';
        } elseif ($day !== null) {
            $this->from = $day->copy()->startOfMonth()->toDateString();
            $this->to = $day->copy()->endOfMonth()->toDateString();
        }

        $this->tab = $tab;
        // A tab leaves the day page, and its driver tabs with it.
        $this->driver = '';
        // …and the Unpaid tab's customer boxes.
        $this->customerKind = '';
        $this->customerId = 0;
        $this->resetPage();
    }

    /** Step a whole-month list one month back (-1) or forward (+1). */
    public function shiftMonth(int $months): void
    {
        $month = $this->showingMonth() ? $this->listMonth() : null;
        if ($month === null) {
            return;
        }

        $month = $month->copy()->addMonthsNoOverflow($months > 0 ? 1 : -1);
        $this->from = $month->toDateString();
        $this->to = $month->copy()->endOfMonth()->toDateString();
        $this->resetPage();
    }

    /** Step a single-day list one day back (-1) or forward (+1). */
    public function shiftDay(int $days): void
    {
        $day = $this->singleDay();
        if ($day === null) {
            return;
        }

        $this->from = $this->to = $day->addDays($days > 0 ? 1 : -1)->toDateString();
        $this->resetPage();
    }

    /** "Today", "Tomorrow", "Yesterday", or the date itself for any other day. */
    private function dayName(Carbon $day): string
    {
        $today = Carbon::today();

        return match (true) {
            $day->isSameDay($today) => __('Today'),
            $day->isSameDay($today->copy()->addDay()) => __('Tomorrow'),
            $day->isSameDay($today->copy()->subDay()) => __('Yesterday'),
            default => $day->isoFormat('D MMM YYYY'),
        };
    }

    /**
     * The page title for a single day, and the names of the days either side
     * for the arrows. Null when the list covers a range (or everything).
     *
     * With the number of trips on the day and on each day either side, counted
     * the way the dashboard's Yesterday / Today / Tomorrow cards count them
     * (booking trips by pick-up date, cancelled ones left out), in one query.
     *
     * @return array{title: string, previous: string, next: string, count: int, previousCount: int, nextCount: int}|null
     */
    private function dayHeader(): ?array
    {
        $day = $this->singleDay();
        if ($day === null) {
            return null;
        }

        $counts = LimoLeg::query()
            ->whereMorphedTo('legable', LimoBooking::class)
            // A date lower bound and a datetime upper bound: SQLite compares
            // the stored text, so both ends must be written that way.
            ->where('start_at', '>=', $day->copy()->subDay()->toDateString())
            ->where('start_at', '<=', $day->copy()->addDay()->endOfDay()->toDateTimeString())
            ->where(fn ($q) => $q->where('status', '!=', LimoLeg::STATUS_CANCELLED)->orWhereNull('status'))
            ->selectRaw('DATE(start_at) as day, COUNT(*) as trips')
            ->groupByRaw('DATE(start_at)')
            ->pluck('trips', 'day')
            ->map(static fn (mixed $n): int => (int) $n);
        $countOn = static fn (Carbon $d): int => $counts->get($d->toDateString(), 0);

        $today = Carbon::today();
        $title = match (true) {
            $day->isSameDay($today) => __("Today's Bookings"),
            $day->isSameDay($today->copy()->addDay()) => __("Tomorrow's Bookings"),
            $day->isSameDay($today->copy()->subDay()) => __("Yesterday's Bookings"),
            default => __('Bookings for :date', ['date' => $day->isoFormat('D MMM YYYY')]),
        };

        return [
            'title' => $title,
            'previous' => $this->dayName($day->copy()->subDay()),
            'next' => $this->dayName($day->copy()->addDay()),
            'count' => $countOn($day),
            'previousCount' => $countOn($day->copy()->subDay()),
            'nextCount' => $countOn($day->copy()->addDay()),
        ];
    }

    /**
     * The invoice and receipts of each booking on the page, so a row's menu
     * can open them: two queries for the whole page, not two per row. Each
     * side only for a user who may read it.
     *
     * A receipt belongs to the booking when it names the booking or is written
     * against one of its invoices. Newest first.
     *
     * @param  list<int>  $bookingIds
     * @return array<int, array{invoice: array{id: int, reference: string}|null, receipts: list<array{id: int, reference: string, amount: float}>}>
     */
    private function paperwork(array $bookingIds): array
    {
        $bookingIds = array_values(array_unique($bookingIds));
        $user = Auth::user();
        $acl = app(AccessControl::class);
        $out = array_fill_keys($bookingIds, ['invoice' => null, 'receipts' => []]);

        if ($bookingIds === []) {
            return [];
        }

        $invoices = LimoInvoice::query()
            ->whereIn('booking_id', $bookingIds)
            ->orderByDesc('id')
            ->get(['id', 'reference', 'booking_id']);
        $invoiceBooking = $invoices->pluck('booking_id', 'id')->map(static fn ($b): int => (int) $b)->all();

        if ($acl->allows($user, 'limousine.invoice', Permission::Read)) {
            foreach ($invoices as $invoice) {
                $out[(int) $invoice->booking_id]['invoice'] ??= ['id' => (int) $invoice->id, 'reference' => (string) $invoice->reference];
            }
        }

        if ($acl->allows($user, 'limousine.receipt', Permission::Read)) {
            $receipts = LimoReceipt::query()
                ->where(fn ($q) => $q->whereIn('booking_id', $bookingIds)->orWhereIn('invoice_id', array_keys($invoiceBooking)))
                ->orderByDesc('id')
                ->get(['id', 'reference', 'amount', 'booking_id', 'invoice_id']);

            foreach ($receipts as $receipt) {
                $booking = $receipt->booking_id !== null ? (int) $receipt->booking_id : ($invoiceBooking[(int) $receipt->invoice_id] ?? null);
                if ($booking !== null && isset($out[$booking])) {
                    $out[$booking]['receipts'][] = ['id' => (int) $receipt->id, 'reference' => (string) $receipt->reference, 'amount' => (float) $receipt->amount];
                }
            }
        }

        return $out;
    }

    /**
     * The page title for a whole month (opened from a day page's tabs), and the
     * months either side for the arrows. Null unless the list is one month.
     *
     * @return array{title: string, previous: string, next: string}|null
     */
    private function monthHeader(): ?array
    {
        $month = $this->showingMonth() ? $this->listMonth() : null;
        if ($month === null) {
            return null;
        }

        return [
            'title' => __('Bookings for :month', ['month' => $month->isoFormat('MMMM YYYY')]),
            'previous' => $month->copy()->subMonthNoOverflow()->isoFormat('MMMM YYYY'),
            'next' => $month->copy()->addMonthNoOverflow()->isoFormat('MMMM YYYY'),
        ];
    }

    /**
     * Sort by a column, or turn it around if it is already the one sorting.
     *
     * First click on a column gives the end of it people actually want: newest
     * date, biggest amount, but names and places A→Z. Saves the second click
     * that "sort by date" almost always means.
     */
    public function sortBy(string $column): void
    {
        if (! in_array($column, LimoQueueRows::SORTS, true)) {
            return;
        }

        if ($this->sort === $column) {
            $this->dir = $this->dir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort = $column;
            $this->dir = in_array($column, [
                'from_date', 'to_date', 'booked_time', 'amount', 'received', 'balance',
            ], true) ? 'desc' : 'asc';
        }

        // The row that was on page 3 under the old order is somewhere else now.
        $this->resetPage();
    }

    /** Pick a driver tab ('' = every driver). */
    public function setDriver(string $key): void
    {
        $this->driver = mb_substr(trim($key), 0, 120);
        $this->resetPage();
    }

    public function updatedDriver(): void
    {
        $this->resetPage();
    }

    /** The driver tab in force: only a single day has driver tabs. */
    private function driverFilter(): string
    {
        return $this->singleDay() !== null ? $this->driver : '';
    }

    /**
     * Press a box on the Unpaid tab: Companies or Individuals. Pressing the one
     * already open closes it and shows everyone again.
     */
    public function setCustomerKind(string $kind): void
    {
        if (! in_array($kind, [LimoQueueRows::KIND_COMPANY, LimoQueueRows::KIND_INDIVIDUAL], true)) {
            $kind = '';
        }

        $this->customerKind = $this->customerKind === $kind ? '' : $kind;
        $this->customerId = 0;
        $this->resetPage();
    }

    /** Press a name under a box: that customer's trips only. Again = all of them. */
    public function setUnpaidCustomer(int $customerId): void
    {
        $customerId = max(0, $customerId);
        $this->customerId = $this->customerId === $customerId ? 0 : $customerId;
        $this->resetPage();
    }

    /** The box in force: only the Unpaid tab has them. */
    private function customerKindFilter(): string
    {
        return $this->tab === LimoQueueRows::TAB_UNPAID
            && in_array($this->customerKind, [LimoQueueRows::KIND_COMPANY, LimoQueueRows::KIND_INDIVIDUAL], true)
            ? $this->customerKind
            : '';
    }

    /** The one customer in force: only under an open box. */
    private function customerIdFilter(): int
    {
        return $this->customerKindFilter() !== '' ? max(0, $this->customerId) : 0;
    }

    public function updatedSearch(): void
    {
        // Typing while on a deep page would otherwise leave the user on a page
        // number the narrowed result set no longer has.
        $this->resetPage();
    }

    /**
     * Bookings ticked for deleting (super admin): booking ids, one per booking
     * whichever of its trips was ticked.
     *
     * @var list<int|string>
     */
    public array $deleteBookings = [];

    protected function deleteKind(): string
    {
        return 'booking';
    }

    /** @return list<int> */
    protected function idsToDelete(): array
    {
        return array_values(array_unique(array_map('intval', $this->deleteBookings)));
    }

    public function clearSelection(): void
    {
        $this->deleteBookings = [];
    }

    public function render(): View
    {
        // The list is of LEGS, not bookings. Each leg is dispatched separately —
        // its own reference, car and status — so the office works one row per
        // leg. The booking is still the money: payment hangs off the parent and
        // every one of its legs shows it.
        //
        // Rows come from LimoQueueRows, the same source the exports read, so a
        // printed sheet can never disagree with the screen.
        $rows = app(LimoQueueRows::class);
        $perPage = in_array($this->perPage, self::PER_PAGE_OPTIONS, true) ? $this->perPage : self::PER_PAGE_DEFAULT;
        $driver = $this->driverFilter();
        $kind = $this->customerKindFilter();
        // Who owes, split into companies and individuals, for the two boxes
        // on the Unpaid tab. Same dates and search as the list under them.
        $unpaidCustomers = $this->tab === LimoQueueRows::TAB_UNPAID
            ? $rows->unpaidCustomers($this->from, $this->to, $this->search)
            : [];
        // A name picked earlier may have left the list (paid, or the dates
        // changed): show the whole box again rather than an empty page with
        // nothing lit up to explain it.
        $customerId = $this->customerIdFilter();
        if ($customerId > 0 && ! in_array($customerId, array_column($unpaidCustomers[$kind] ?? [], 'id'), true)) {
            $customerId = 0;
        }
        $legs = $rows->paginate($this->tab, $this->from, $this->to, $this->search, $perPage, $this->sort, $this->dir, $driver, $kind, $customerId);

        // A search that finds nothing on this tab may still find trips on the
        // others (the list opens on Queue, and most trips are Completed); say
        // how many, so an empty tab is not read as "no such customer".
        $elsewhere = ($legs->total() === 0 && trim($this->search) !== '' && $this->tab !== 'all')
            ? $rows->query('all', $this->from, $this->to, $this->search)->count()
            : 0;

        // On a day or month page the tab counts are that month's trips, by
        // pick-up date; elsewhere every trip.
        $month = $this->listMonth();
        $monthFrom = $month?->toDateString() ?? '';
        $monthTo = $month?->copy()->endOfMonth()->toDateString() ?? '';
        $counts = LimoLeg::query()
            ->whereMorphedTo('legable', LimoBooking::class)
            ->when($month !== null, fn ($q) => $q->whereDate('start_at', '>=', $monthFrom)->whereDate('start_at', '<=', $monthTo))
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        // The booking behind the preview panel. Its legs are not necessarily on
        // the current page/tab, so they cannot reuse $legs above.
        //
        // NO trip message is built for the page, here or for the list: a trip
        // number asks for its message when it is pressed (TripCopy). A message
        // drawn with the page went on being copied long after the trip had
        // changed, which is how drivers kept getting the old one without links.
        $previewing = $this->previewingId !== null
            ? LimoBooking::query()->with(['customer:id,name,type,phone,email', 'legs' => fn ($q) => $q->orderBy('sequence')])->find($this->previewingId)
            : null;
        // Each previewed trip already has its booking in hand (no re-query per trip).
        $previewing?->legs->each(static fn (LimoLeg $l) => $l->setRelation('legable', $previewing));
        // Opened before the user was locked, or before a crew was taken off.
        if ($previewing !== null && TripDetailsLock::hidesBooking($previewing)) {
            $previewing = null;
        }

        // The booking the "Booking done successfully" banner is about, with its
        // trips, so the banner's 3-dot menu offers the same actions as a row.
        $savedId = session('booking_status_id');
        $savedBooking = is_numeric($savedId)
            ? LimoBooking::query()->with(['customer', 'legs' => fn ($q) => $q->orderBy('sequence')])->find((int) $savedId)
            : null;

        // Each trip's details, shown under the banner's message and copied
        // with it. Called-off trips are left out.
        $savedTrips = [];
        if ($savedBooking !== null) {
            foreach ($savedBooking->legs as $leg) {
                if ($leg->status === LimoLeg::STATUS_CANCELLED) {
                    continue;
                }
                $leg->setRelation('legable', $savedBooking);
                $savedTrips[] = ['reference' => (string) ($leg->reference ?? ''), 'lines' => $rows->confirmationLines($leg)];
            }
        }

        return view('limousine::bookings', [
            'mayDeleteBookings' => $this->mayDeleteRecords(),
            'savedBooking' => $savedBooking,
            'elsewhere' => $elsewhere,
            'savedTrips' => $savedTrips,
            'dayHeader' => $this->dayHeader(),
            // The day's drivers, for the pull-down driver tabs (phone).
            'dayDrivers' => $this->singleDay() !== null ? $rows->drivers($this->tab, $this->from, $this->to, $this->search) : [],
            'activeDriver' => $driver,
            'legs' => $legs,
            // Flattened through the shared builder so the table prints exactly
            // what the exports do, keyed by leg id.
            'rows' => collect($legs->items())->mapWithKeys(
                fn (LimoLeg $l): array => [$l->id => $rows->row($l)]
            )->all(),
            'headings' => $rows->headings(),
            // Sort rides along with the filters: an export is of what the user
            // is looking at, in the order they put it in.
            'exportQuery' => http_build_query([
                'tab' => $this->tab, 'from' => $this->from, 'to' => $this->to,
                'search' => $this->search, 'sort' => $this->sort, 'dir' => $this->dir,
                'driver' => $driver,
                'kind' => $kind, 'customer' => $customerId ?: '',
            ]),
            'unpaidCustomers' => $unpaidCustomers,
            'activeKind' => $kind,
            'activeCustomer' => $customerId,
            'counts' => $counts,
            // Each row's booking's invoice and receipts, for the 3-dot menu.
            'runningTrips' => \Modules\Limousine\Services\DriverTrip::runningLegs(array_map(static fn (LimoLeg $l): int => (int) $l->id, $legs->items())),
            'paperwork' => $this->paperwork(array_map(static fn (LimoLeg $l): int => (int) $l->legable_id, $legs->items())),
            // Bookings made on the website, for a "Website" badge on the row.
            'fromWebsite' => WebsiteOrigin::limoBookings(array_map(static fn (LimoLeg $l): int => (int) $l->legable_id, $legs->items())),
            'unpaidCount' => $rows->unpaidCount($monthFrom, $monthTo),
            // Counted from now whatever month the other tabs show.
            'needsCrewCount' => $rows->needsCrewCount(),
            'queueCount' => $rows->queueCount($monthFrom, $monthTo),
            'now' => Carbon::now(),
            // "October 2026" over the tabs when their counts are one month's.
            'countsMonth' => $month?->isoFormat('MMMM YYYY'),
            'monthHeader' => $this->monthHeader(),
            'perPageOptions' => self::PER_PAGE_OPTIONS,
            ...$this->assignDialogData(),
            'canAssign' => $this->mayAccess(Permission::Write),
            // A closed trip: what we pay for it stays open to the owner and
            // the Accountant (the Assign dialog, money questions only).
            'canCorrectPay' => $this->mayAccess(Permission::Write) && \Modules\Limousine\Support\TripLock::mayCorrect(Auth::user()),
            'customerEmailsOn' => app(\App\Erp\Mail\CustomerMailer::class)->enabled(),
            // Importing trips is a manager action, the same gate every other
            // CSV import in the app uses.
            'canManage' => Auth::user()?->canApproveMaintenance() ?? false,
            // For the per-trip section of the quick-edit dialog.
            'serviceTypes' => LimoLeg::serviceTypeOptions(),
            'rateBasisOptions' => LimoLeg::rateBasisOptions(),
            // The booking a payment is being taken against, with its trips, so
            // the dialog can show what the one balance is actually made of.
            'collecting' => $this->collectingId !== null
                ? LimoBooking::query()->with(['customer:id,name', 'legs'])->find($this->collectingId)
                : null,
            'paymentMethods' => LimoBooking::paymentMethodOptions(),
            // Who signs vs who is merely told: an individual travelled and can
            // attest to the trip; a company booked it for a guest and cannot.
            // Keyed by leg id so the row renders the right action without
            // re-querying per row.
            'signable' => collect($legs->items())->mapWithKeys(
                fn (LimoLeg $l): array => [$l->id => app(ServiceOrderSender::class)->isSignable($l)]
            )->all(),
            'editing' => $this->editingId !== null
                ? LimoBooking::query()->with('customer:id,name,type')->find($this->editingId)
                : null,
            // Every leg, in order, so the preview shows the whole job at a
            // glance rather than just the row that opened it.
            'previewing' => $previewing,
            // The dispatched crew for the clicked trip — shown read-only in the
            // dialog, since car and driver are assigned per leg from the queue.
            'editingLeg' => $this->editingLegId !== null
                ? LimoLeg::query()->find($this->editingLegId)
                : null,
            'cancellingLeg' => $this->cancellingId !== null
                ? LimoLeg::query()->with('legable')->find($this->cancellingId)
                : null,
            // What cancelling would mean, so the office sees the consequence
            // before committing rather than after.
            'cancelPreview' => $this->cancellingId !== null
                ? app(TripCancellation::class)->preview(
                    LimoLeg::query()->with('legable')->findOrFail($this->cancellingId)
                )
                : null,
            // The cancel box's coupon: who may give it no last day, whether a
            // dated one would be out of date at once, and the day it ends.
            'cancelCoupon' => $this->cancelCouponFacts(),
            // A recorded refund can be given as a coupon instead only while
            // the coupon rule is on: the switch that hides the tick above too.
            'couponRuleOn' => app(TripCancellation::class)->couponRuleOn(),
            // The open "coupon instead of the refund" box: the booking's
            // trips it can be done for, the ticks, the total and the last day.
            'refundCoupon' => $this->refundCouponBox(),
            'bookingTypes' => LimoBooking::bookingTypeOptions(),
            'rateTypes' => LimoBooking::rateTypeOptions(),
        ]);
    }
}
