<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire\Concerns;

use App\Erp\Security\Permission;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoOutsideCompany;
use Modules\Limousine\Services\TripCrew;
use Modules\Limousine\Support\BorderPermitCheck;
use Modules\Limousine\Support\TripLock;

/**
 * The "Assign car & driver" dialog and the per-trip next step (Confirm →
 * Start → Complete), shared by the Bookings list and the Car & driver box
 * (TripCrewPanel) on the booking page and the trip record, so a trip can be
 * dispatched and closed from wherever the office opened it.
 *
 * The dialog first asks "Who does this trip?" (the owner, 2026-12-19): our
 * car and our driver, our car and a driver paid for the trip, or another
 * company's car. Whoever is paid for the trip gets ONE question with their
 * name in it, answered with an amount, "Not agreed yet" or "Nothing to pay".
 * The rules themselves live in {@see TripCrew}; this holds what is on screen.
 *
 * On a closed trip the same dialog opens for the owner and the Accountant
 * with the money questions alone ($assignPayOnly).
 *
 * The host uses GuardsModelAccess on `limousine.booking`. It may override
 * crewNotice() (where to say what happened) and crewChanged() (what to
 * refresh after a trip changed).
 */
trait AssignsTripCrew
{
    /** LEG whose car is being assigned, or null when the modal is shut. */
    #[Locked]
    public ?int $assigningId = null;

    /**
     * Who does the trip: 'own' (our car, our driver), 'driver' (our car, a
     * driver paid for this trip) or 'outside' (another company's car).
     *
     * Changed through chooseWho() alone, which asks before a saved company is
     * taken off the trip; the browser cannot set it.
     */
    #[Locked]
    public string $assignWho = 'own';

    /**
     * "Our car, outside driver" was chosen by hand, for a driver the list has
     * on a salary: picking another driver on a salary does not undo it.
     */
    #[Locked]
    public bool $assignWhoByHand = false;

    /**
     * The driver or the car was changed in this dialog (IT task #7, the
     * owner, 2026-12-28): the question of what we pay the driver is shown
     * again, even in "Our car, our driver", so a new price can be given. For
     * a driver on a salary it starts on "Nothing to pay", so a plain change
     * still saves in one press.
     */
    #[Locked]
    public bool $assignCrewChanged = false;

    /** The chosen car for that leg. */
    public string $assignCar = '';

    /**
     * Whose car runs the trip: 'own' (our fleet) or 'outside' (another
     * company's). It follows $assignWho; a page that sets it directly is
     * treated as having made that choice (updatedAssignCarSource()).
     */
    public string $assignCarSource = 'own';

    /** Another company's car: the company's name on the one list, the car as typed, what we pay them (BD). */
    public string $assignOutsideCompany = '';

    public string $assignOutsideCar = '';

    public string $assignOutsideCost = '';

    /** The answer to "We pay :company for this trip": one of LimoLeg::PAY_ANSWERS, or '' while unanswered. */
    public string $assignOutsideAnswer = '';

    /** Who drives another company's car: 'theirs', 'ours', or '' while unanswered. */
    public string $assignTheirDriver = '';

    /** The chosen driver for that leg. */
    public string $assignDriver = '';

    /** What the driver is paid for the trip, in BD. Only asked for a driver who is paid for it. */
    public string $assignDriverPay = '';

    /** The answer to "We pay :driver for this trip": one of LimoLeg::PAY_ANSWERS, or '' while unanswered. */
    public string $assignDriverAnswer = '';

    /** Why what we pay is being corrected on a closed trip (optional). */
    public string $assignPayReason = '';

    /**
     * The dialog was opened by pressing Start trip, not by the Assign buttons.
     *
     * Only changes what the dialog SAYS — that naming both sends the trip out —
     * so the office knows the press they made is still going to happen.
     */
    #[Locked]
    public bool $startAfterAssign = false;

    /**
     * The trip is closed: the dialog shows the money questions alone, to the
     * owner and the Accountant, and saves nothing else.
     */
    #[Locked]
    public bool $assignPayOnly = false;

    /**
     * The question waiting for a Yes or a No before another company's car is
     * taken off a trip that was saved with it: the choice asked for ('own',
     * 'driver'), 'release' for "Take the car and driver off", or ''.
     */
    #[Locked]
    public string $assignAskSwitch = '';

    /** Yes was answered: saving may clear the company and what we pay them. */
    #[Locked]
    public bool $assignClearConfirmed = false;

    /** What adding a name to the list did, said under the company picker. */
    #[Locked]
    public string $assignCompanyNote = '';

    /**
     * Another driver, or another company, was picked in THIS request.
     *
     * The pickers send their change at once, and an amount typed just before
     * travels with it. The browser's changes arrive in the order the
     * properties are declared, the pick first: without these, the amount
     * typed for the one who was on screen would land on the one just picked.
     * (Not public, so they last one request, which is all they are for.)
     */
    private bool $assignDriverJustPicked = false;

    private bool $assignCompanyJustPicked = false;

    /**
     * Open the car assignment for ONE leg.
     *
     * Deliberately per leg, not per booking: legs run at different times on
     * different days, so they are dispatched independently and each gets its
     * own vehicle. Assigning them together as a group would force the office to
     * think about a trip they aren't sending yet. All they really share is a
     * receipt, and that lives on the booking.
     */
    public function openAssign(int $legId): void
    {
        $this->guardAccess(Permission::Write);

        $leg = LimoLeg::query()->with('legable')->find($legId);
        if ($leg === null || ! $leg->legable instanceof LimoBooking) {
            return;
        }

        // A finished or cancelled trip is a record of what happened, not a draft.
        // The buttons are hidden for those rows; this refuses the action itself,
        // since a hidden button is not a rule. What we PAY for it can still be
        // added or corrected, by the owner and the Accountant alone.
        $locked = $this->isLocked($leg);
        if ($locked && ! TripLock::mayCorrect(Auth::user())) {
            $this->crewNotice(__('That trip is closed — its car and driver can no longer be changed.'));

            return;
        }
        if ($locked && ! $leg->hasOutsideCar() && TripCrew::payCorrectionDriver($leg) === null) {
            $this->crewNotice(__('That trip is closed, and nobody on it is paid for it: no other company and no driver from the list.'));

            return;
        }

        $this->closeAssign();
        $this->assigningId = $leg->id;
        $this->assignPayOnly = $locked;
        $this->fillAssignFrom($leg);
        $this->resetErrorBag();
    }

    /** Put what the trip holds on screen. */
    private function fillAssignFrom(LimoLeg $leg): void
    {
        $outside = $leg->hasOutsideCar();
        $driver = $this->assignPayOnly
            ? TripCrew::payCorrectionDriver($leg)
            : ($leg->driver_id !== null ? LimoDriver::query()->find($leg->driver_id) : null);

        $this->assignCar = $leg->car_id !== null ? (string) $leg->car_id : '';
        $this->assignCarSource = $outside ? 'outside' : 'own';
        $this->assignOutsideCompany = $outside ? $this->listedName((string) $leg->outside_company) : '';
        $this->assignOutsideCar = $outside ? (string) $leg->vehicle : '';
        [$this->assignOutsideAnswer, $this->assignOutsideCost] = $outside
            ? $this->shownAnswer($leg->outside_cost_answer, $leg->outside_cost)
            : ['', ''];
        $this->assignTheirDriver = $outside ? self::theirDriverChoice($leg->their_driver) : '';
        $this->assignDriver = $leg->driver_id !== null ? (string) $leg->driver_id : '';
        [$this->assignDriverAnswer, $this->assignDriverPay] = $this->shownAnswer($leg->driver_pay_answer, $leg->driver_payment);

        // A driver the list has as paid per trip is paid for this one; so is
        // one on a salary whose trip already carries an amount or an open
        // question, which must stay in sight.
        $paid = $driver !== null && ($driver->isCommissionDriver()
            || in_array($this->assignDriverAnswer, [LimoLeg::PAY_AMOUNT, LimoLeg::PAY_NOT_AGREED], true));
        $this->assignWho = match (true) {
            $outside => 'outside',
            $paid => 'driver',
            default => 'own',
        };
        $this->assignWhoByHand = $this->assignWho === 'driver' && $driver !== null && ! $driver->isCommissionDriver();

        // Closed trip, driver on a salary, nothing recorded: nothing is owed
        // to him unless the owner says otherwise.
        if ($this->assignPayOnly && $driver !== null && ! $driver->isCommissionDriver() && $this->assignDriverAnswer === '') {
            $this->assignDriverAnswer = LimoLeg::PAY_NOTHING;
        }
    }

    /**
     * A stored "what we pay" state as the dialog shows it: the answer and the
     * typed amount.
     *
     * A trip saved before the question existed has no answer. An amount on it
     * is shown as that amount (saving records it as the answer); none leaves
     * the question open, to be answered before the trip can be saved.
     *
     * @return array{0: string, 1: string}
     */
    private function shownAnswer(?string $answer, ?float $amount): array
    {
        if ($answer === LimoLeg::PAY_NOT_AGREED || $answer === LimoLeg::PAY_NOTHING) {
            return [$answer, ''];
        }
        if ($amount !== null && $amount > 0) {
            return [LimoLeg::PAY_AMOUNT, $this->plainAmount($amount)];
        }

        // A zero typed on an old trip said "nothing".
        return [$answer === null && $amount !== null ? LimoLeg::PAY_NOTHING : '', ''];
    }

    private static function theirDriverChoice(?bool $theirDriver): string
    {
        return match ($theirDriver) {
            true => 'theirs',
            false => 'ours',
            default => '',
        };
    }

    /** The name a company carries on the list; its own text when it is not on it. */
    private function listedName(string $company): string
    {
        return LimoOutsideCompany::forName($company)->name ?? trim($company);
    }

    /** "15.000" → "15", "12.500" → "12.5": what a person would have typed. */
    private function plainAmount(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 3, '.', ''), '0'), '.');
    }

    /**
     * Whether a trip is closed to changes: completed or cancelled.
     *
     * Both are history — one was driven, the other called off — and editing
     * either would make the record disagree with what actually happened. A
     * completed trip closes two days after it was completed (TripLock).
     */
    private function isLocked(LimoLeg $leg): bool
    {
        return TripLock::of($leg) === 'full';
    }

    public function closeAssign(): void
    {
        $this->assigningId = null;
        $this->assignWho = 'own';
        $this->assignWhoByHand = false;
        $this->assignCrewChanged = false;
        $this->assignCar = '';
        $this->assignCarSource = 'own';
        $this->assignOutsideCompany = '';
        $this->assignOutsideCar = '';
        $this->assignOutsideCost = '';
        $this->assignOutsideAnswer = '';
        $this->assignTheirDriver = '';
        $this->assignDriver = '';
        $this->assignDriverPay = '';
        $this->assignDriverAnswer = '';
        $this->assignPayReason = '';
        $this->startAfterAssign = false;
        $this->assignPayOnly = false;
        $this->assignAskSwitch = '';
        $this->assignClearConfirmed = false;
        $this->assignCompanyNote = '';
    }

    /**
     * Move one leg along its own track: queue → confirmed → active → completed.
     *
     * Each leg runs at its own hour with its own car, so one can be finished
     * while the next is still waiting. The booking's own status follows the
     * least-progressed leg, so the parent still reads as "active" until every
     * leg is done.
     *
     * A leg cannot go Active without a car — the same rule the booking form
     * enforced, kept here now that dispatch happens from this screen.
     */
    public function advanceLeg(int $legId, string $to): void
    {
        $this->guardAccess(Permission::Write);

        // Cancelling goes through the cancel dialog alone (TripCancellation:
        // refund, coupon and the bill), never through here.
        $order = [
            LimoLeg::STATUS_QUEUE => 0,
            LimoLeg::STATUS_CONFIRMED => 1,
            LimoLeg::STATUS_ACTIVE => 2,
            LimoLeg::STATUS_COMPLETED => 3,
        ];
        if (! isset($order[$to]) || $to === LimoLeg::STATUS_QUEUE) {
            return;
        }

        $leg = LimoLeg::query()->with('legable')->find($legId);
        if ($leg === null || ! $leg->legable instanceof LimoBooking) {
            return;
        }

        // Forward only, from where the trip really is now. The list does not
        // refresh by itself, so a stale row's button must not drag a trip that
        // was started from the staff app back to Confirmed, or move one that
        // was completed or cancelled meanwhile.
        if (! in_array($leg->status, LimoLeg::OPEN_STATUSES, true) || $order[$to] <= $order[$leg->status]) {
            return;
        }

        // Starting a trip IS dispatching it, and nothing goes out without a car
        // and a driver. Rather than refuse with a note telling the office to go
        // and do that somewhere else, open the dialog that does it — the same
        // one the Assign car / Assign driver buttons open. saveAssign() starts
        // the trip the moment both are named, so this button still ends where
        // it said it would, in one place.
        if ($to === LimoLeg::STATUS_ACTIVE && ! $leg->hasCarAndDriver()) {
            $this->openAssign($legId);

            // openAssign refuses a closed trip, so only follow through if it
            // actually opened.
            if ($this->assigningId !== null) {
                $this->startAfterAssign = true;
            }

            return;
        }

        $leg->status = $to;
        $leg->save();

        $leg->legable->syncStatusFromLegs();
        $this->crewChanged();
    }

    /**
     * One of the three answers to "Who does this trip?".
     *
     * Leaving another company's car on a trip that was SAVED with it clears
     * the company and what we pay them, so that is asked first
     * ($assignAskSwitch) and only happens after a Yes (confirmSwitch()).
     */
    public function chooseWho(string $who): void
    {
        $this->guardAccess(Permission::Write);

        if ($this->assigningId === null || $this->assignPayOnly || ! in_array($who, ['own', 'driver', 'outside'], true)) {
            return;
        }

        $leg = LimoLeg::query()->find($this->assigningId);
        if ($leg === null) {
            $this->closeAssign();

            return;
        }

        if ($who !== 'outside' && $leg->hasOutsideCar() && ! $this->assignClearConfirmed) {
            $this->assignAskSwitch = $who;
            $this->assignCarSource = $this->assignWho === 'outside' ? 'outside' : 'own';

            return;
        }

        $this->applyWho($who, $leg);
    }

    /** Yes: take the other company off, as asked. */
    public function confirmSwitch(): void
    {
        $this->guardAccess(Permission::Write);

        $asked = $this->assignAskSwitch;
        $this->assignAskSwitch = '';
        if ($this->assigningId === null || $this->assignPayOnly || $asked === '') {
            return;
        }

        $leg = LimoLeg::query()->with('legable')->find($this->assigningId);
        if ($leg === null) {
            $this->closeAssign();

            return;
        }

        if ($asked === 'release') {
            $this->releaseNow($leg);

            return;
        }

        $this->assignClearConfirmed = true;
        $this->applyWho($asked, $leg);
    }

    /** No: the trip stays as it is. */
    public function cancelSwitch(): void
    {
        $this->guardAccess(Permission::Write);

        $this->assignAskSwitch = '';
    }

    private function applyWho(string $who, LimoLeg $leg): void
    {
        $wasOutside = $this->assignWho === 'outside';
        $this->assignAskSwitch = '';

        if ($who === 'outside') {
            $this->assignWho = 'outside';
            $this->assignWhoByHand = false;
            // Back in the other company's car: nothing is being cleared any more.
            $this->assignClearConfirmed = false;
        } else {
            // A driver the list has as paid per trip is paid for this one,
            // whichever of the two "our car" answers was pressed.
            $perTrip = $this->pickedDriver()?->isCommissionDriver() ?? false;
            $this->assignWho = $who === 'driver' || $perTrip ? 'driver' : 'own';
            $this->assignWhoByHand = $who === 'driver' && ! $perTrip;
        }
        $this->assignCarSource = $this->assignWho === 'outside' ? 'outside' : 'own';

        if ($wasOutside !== ($this->assignWho === 'outside')) {
            // Another arrangement altogether: an amount typed for the driver
            // under the first one is not his amount under this one.
            $this->resetDriverPay($leg);
        } elseif ($this->assignWho === 'own') {
            // Our car, our driver: nothing extra to pay.
            $this->assignDriverPay = '';
            $this->assignDriverAnswer = $this->assignCrewChanged && $this->pickedDriver() !== null ? LimoLeg::PAY_NOTHING : '';
        }
    }

    /**
     * A page that sets the car source directly (an older copy of the dialog)
     * made one of the choices above; it goes through the same door, so the
     * question before a company is taken off cannot be skipped.
     */
    public function updatedAssignCarSource(string $value): void
    {
        $who = $value === 'outside' ? 'outside' : ($this->assignWho === 'outside' ? 'own' : $this->assignWho);
        $this->assignCarSource = $this->assignWho === 'outside' ? 'outside' : 'own';
        $this->chooseWho($who);
    }

    /**
     * Another driver was picked. The amount belongs to the driver it was
     * agreed with, so it never rides over to the next one.
     *
     * Our car: a driver the list has as paid per trip makes this "Our car,
     * outside driver" and brings his usual amount, to be changed if this trip
     * is different. Another company's car: nothing is filled in.
     */
    public function updatedAssignDriver(): void
    {
        if ($this->assignPayOnly) {
            return;
        }

        if ($this->assignWho !== 'outside') {
            if ($this->pickedDriver()?->isCommissionDriver() ?? false) {
                $this->assignWho = 'driver';
            } elseif (! $this->assignWhoByHand) {
                $this->assignWho = 'own';
            }
        }

        $this->assignDriverJustPicked = true;
        $this->resetDriverPay($this->openLeg());
        $this->markCrewChanged();
    }

    /** Another car was picked: what we pay the driver is asked again (markCrewChanged()). */
    public function updatedAssignCar(): void
    {
        if (! $this->assignPayOnly) {
            $this->markCrewChanged();
        }
    }

    /**
     * The driver or the car was changed: from now on the driver's question is
     * shown, in our car too. In "Our car, our driver" it starts on "Nothing
     * to pay", which is what that choice saves anyway.
     */
    private function markCrewChanged(): void
    {
        if ($this->assignWho === 'outside') {
            return;
        }

        $this->assignCrewChanged = true;
        if ($this->assignWho === 'own' && $this->assignDriverAnswer === '' && $this->pickedDriver() !== null) {
            $this->assignDriverAnswer = LimoLeg::PAY_NOTHING;
        }
    }

    /** An amount typed for the driver is his answer; for our car it also says he is paid for this trip. */
    public function updatedAssignDriverPay(): void
    {
        if ($this->assignDriverJustPicked) {
            // Typed for the driver who was on screen a moment ago.
            $this->resetDriverPay($this->openLeg());
            $this->markCrewChanged();

            return;
        }
        if (trim($this->assignDriverPay) === '') {
            return;
        }

        $this->assignDriverAnswer = LimoLeg::PAY_AMOUNT;
        if ($this->assignWho === 'own' && ! $this->assignPayOnly) {
            $this->assignWho = 'driver';
        }
    }

    public function updatedAssignDriverAnswer(): void
    {
        if ($this->assignDriverJustPicked) {
            $this->resetDriverPay($this->openLeg());
            $this->markCrewChanged();

            return;
        }
        if (! in_array($this->assignDriverAnswer, LimoLeg::PAY_ANSWERS, true)) {
            $this->assignDriverAnswer = '';
        }
        if ($this->assignDriverAnswer !== LimoLeg::PAY_AMOUNT) {
            $this->assignDriverPay = '';
        }
        // An amount, or a price still to agree, in "Our car, our driver": he
        // is paid for this trip after all.
        if ($this->assignWho === 'own' && ! $this->assignPayOnly
            && in_array($this->assignDriverAnswer, [LimoLeg::PAY_AMOUNT, LimoLeg::PAY_NOT_AGREED], true)) {
            $this->assignWho = 'driver';
        }
    }

    /** An amount typed for the company is the answer. */
    public function updatedAssignOutsideCost(): void
    {
        if ($this->assignCompanyJustPicked) {
            // Typed for the company that was on screen a moment ago.
            $this->assignOutsideCost = '';
            $this->assignOutsideAnswer = '';

            return;
        }
        if (trim($this->assignOutsideCost) !== '') {
            $this->assignOutsideAnswer = LimoLeg::PAY_AMOUNT;
        }
    }

    public function updatedAssignOutsideAnswer(): void
    {
        if ($this->assignCompanyJustPicked) {
            $this->assignOutsideCost = '';
            $this->assignOutsideAnswer = '';

            return;
        }
        if (! in_array($this->assignOutsideAnswer, LimoLeg::PAY_ANSWERS, true)) {
            $this->assignOutsideAnswer = '';
        }
        if ($this->assignOutsideAnswer !== LimoLeg::PAY_AMOUNT) {
            $this->assignOutsideCost = '';
        }
    }

    /**
     * Another company was picked in place of the first: the amount on screen
     * was the first one's, so the question starts again, empty.
     */
    public function updatingAssignOutsideCompany(mixed $value): void
    {
        $before = LimoOutsideCompany::keyFor($this->assignOutsideCompany);
        if ($before !== '' && $before !== LimoOutsideCompany::keyFor(is_string($value) ? $value : '')) {
            $this->assignOutsideCost = '';
            $this->assignOutsideAnswer = '';
            $this->assignCompanyJustPicked = true;
        }
        $this->assignCompanyNote = '';
    }

    /** Their driver or ours: it decides whether the driver is asked about at all. */
    public function updatedAssignTheirDriver(): void
    {
        if (! in_array($this->assignTheirDriver, ['theirs', 'ours'], true)) {
            $this->assignTheirDriver = '';
        }

        $this->assignDriverJustPicked = true;
        $this->resetDriverPay($this->openLeg());
    }

    /** The trip the dialog is open on, as stored. */
    private function openLeg(): ?LimoLeg
    {
        return $this->assigningId !== null ? LimoLeg::query()->find($this->assigningId) : null;
    }

    /**
     * What the driver question starts with for the driver now picked.
     *
     * The same driver in the same arrangement the trip was saved with keeps
     * what was agreed. Otherwise it is empty, except in our own car, where a
     * driver paid per trip brings his usual amount. In another company's car
     * no amount is ever filled in.
     */
    private function resetDriverPay(?LimoLeg $leg): void
    {
        $this->assignDriverPay = '';
        $this->assignDriverAnswer = '';

        $driver = $this->pickedDriver();
        if ($driver === null) {
            return;
        }

        // (A trip saved before "Who drives?" existed never said whose driver
        // he is: whatever it holds for him is shown, to be seen and corrected.)
        $outside = $this->assignWho === 'outside';
        if ($leg !== null && $leg->driver_id === $driver->id && $leg->hasOutsideCar() === $outside
            && (! $outside || $leg->their_driver === null || $this->assignTheirDriver === self::theirDriverChoice($leg->their_driver))) {
            [$this->assignDriverAnswer, $this->assignDriverPay] = $this->shownAnswer($leg->driver_pay_answer, $leg->driver_payment);

            return;
        }

        if (! $outside && $driver->isCommissionDriver() && (float) ($driver->commission_amount ?? 0) > 0) {
            $this->assignDriverPay = $this->plainAmount((float) $driver->commission_amount);
            $this->assignDriverAnswer = LimoLeg::PAY_AMOUNT;
        }
    }

    private function pickedDriver(): ?LimoDriver
    {
        return $this->assignDriver !== '' && ctype_digit($this->assignDriver)
            ? LimoDriver::query()->find((int) $this->assignDriver)
            : null;
    }

    /**
     * Add a company or a person to the one list and choose it. A name already
     * there (capitals, spaces and dots aside) is chosen, not added twice.
     */
    public function addOutsideCompany(string $name): void
    {
        $this->guardAccess(Permission::Write);

        if ($this->assigningId === null || $this->assignPayOnly) {
            return;
        }

        $this->resetErrorBag('assignOutsideCompany');
        $added = app(TripCrew::class)->addOutsideCompany($name);
        $entry = $added['entry'];
        if ($entry === null) {
            $this->addError('assignOutsideCompany', (string) $added['error']);

            return;
        }

        // Another company was on screen: its amount is not this one's.
        $before = LimoOutsideCompany::keyFor($this->assignOutsideCompany);
        if ($before !== '' && $before !== $entry->name_key) {
            $this->assignOutsideCost = '';
            $this->assignOutsideAnswer = '';
        }

        $this->assignOutsideCompany = $entry->name;
        $this->assignCompanyNote = $added['existed']
            ? (string) __(':name is already on the list, so it was chosen.', ['name' => $entry->name])
            : (string) __(':name was added to the list and chosen.', ['name' => $entry->name]);
    }

    /**
     * Save the chosen car onto the open leg.
     *
     * Writes `car_id` plus the label snapshot the rest of the app reads, so a
     * leg still names its vehicle if the fleet entry is later renamed. The leg
     * is re-read from `assigningId`, which is #[Locked] — the car id itself
     * comes from the browser, so an unknown vehicle is refused rather than
     * stored as a dangling reference.
     *
     * All or nothing: a save that is refused stores nothing (TripCrew).
     */
    public function saveAssign(): void
    {
        $this->guardAccess(Permission::Write);

        if ($this->assigningId === null) {
            return;
        }

        $leg = LimoLeg::query()->with('legable')->find($this->assigningId);
        if ($leg === null) {
            $this->closeAssign();

            return;
        }

        $this->resetErrorBag();

        // The trip closed, or was opened again, while this dialog sat open:
        // what it shows no longer fits the trip.
        $locked = $this->isLocked($leg);
        if ($locked !== $this->assignPayOnly) {
            $this->closeAssign();
            $this->crewNotice($locked
                ? __('That trip is closed — its car and driver can no longer be changed.')
                : __('That trip is open again. Open it once more to change it.'));

            return;
        }

        if ($this->assignPayOnly) {
            $this->savePayOnly($leg);

            return;
        }

        // A question is waiting for its Yes or its No. Saving now would answer
        // it by accident: the trip would stay in the other company's car while
        // the office believes it was taken off.
        if ($this->assignAskSwitch !== '') {
            if ($leg->hasOutsideCar()) {
                $this->addError('assignWho', __('Say first whether to take :company off this trip.', ['company' => trim((string) $leg->outside_company)]));

                return;
            }
            $this->assignAskSwitch = '';
        }

        // The rules are shared with the staff app (TripCrew). Whichever is
        // missing or wrong is said HERE, with the dialog still open on the
        // pickers, rather than closing with a note that sends the office off to
        // another button.
        // Another company's car replaces the fleet pick: no car id, the
        // company from the list and the typed car instead.
        $outside = $this->assignWho === 'outside'
            ? ['company' => $this->assignOutsideCompany, 'car' => $this->assignOutsideCar, 'cost' => $this->assignOutsideCost]
            : false;

        $result = app(TripCrew::class)->assign(
            $leg,
            $outside === false && $this->assignCar !== '' ? (int) $this->assignCar : null,
            $this->assignDriver !== '' ? (int) $this->assignDriver : null,
            $this->assignDriverPay,
            $this->startAfterAssign,
            $outside,
            [
                'pay_driver' => $this->assignWho === 'driver',
                'company_answer' => $this->assignOutsideAnswer,
                'their_driver' => match ($this->assignTheirDriver) {
                    'theirs' => true,
                    'ours' => false,
                    default => null,
                },
                'driver_answer' => $this->assignDriverAnswer,
                'clear_confirmed' => $this->assignClearConfirmed,
            ],
        );

        $fields = [
            'car' => 'assignCar', 'driver' => 'assignDriver', 'pay' => 'assignDriverPay',
            'outside_company' => 'assignOutsideCompany', 'outside_car' => 'assignOutsideCar', 'outside_cost' => 'assignOutsideCost',
            'their_driver' => 'assignTheirDriver', 'confirm' => 'assignWho',
        ];
        foreach ($result['errors'] as $field => $message) {
            $this->addError($fields[$field], $message);
        }
        if (isset($result['errors']['confirm'])) {
            // Somebody put this trip in another company's car after the dialog
            // opened: the question is put now.
            $this->assignAskSwitch = $this->assignWho;
        }
        if ($result['errors'] !== []) {
            return;
        }

        // Saved all the same: the warning is advice, not a lock. It is said
        // again here because the dialog that showed it has just closed.
        $permit = $outside === false
            ? app(BorderPermitCheck::class)->warning($leg->refresh(), $leg->car_id, $leg->driver_id)
            : null;

        $this->closeAssign();
        $this->crewNotice(($result['started'] ? __('Trip started.')
                : (($result['released'] ?? false) ? __('Car and driver taken off. The trip is back in the queue until they are named.') : __('Assignment saved.')))
            . ($permit !== null ? ' ' . $permit['message'] : ''));
        $this->crewChanged();
    }

    /** A closed trip: only what we pay, and only for the owner and the Accountant (TripCrew::correctPay()). */
    private function savePayOnly(LimoLeg $leg): void
    {
        $result = app(TripCrew::class)->correctPay($leg, [
            'company_answer' => $this->assignOutsideAnswer,
            'cost' => $this->assignOutsideCost,
            'driver_answer' => $this->assignDriverAnswer,
            'pay' => $this->assignDriverPay,
            'reason' => $this->assignPayReason,
        ]);

        $fields = ['driver' => 'assignDriver', 'pay' => 'assignDriverPay', 'outside_cost' => 'assignOutsideCost'];
        foreach ($result['errors'] as $field => $message) {
            $this->addError($fields[$field], $message);
        }
        if ($result['errors'] !== []) {
            return;
        }

        $this->closeAssign();
        $this->crewNotice($result['changed']
            ? __('What we pay for this trip is saved. It is in the activity log with your name and the time.')
            : __('Nothing was changed.'));
        if ($result['changed']) {
            $this->crewChanged();
        }
    }

    /**
     * "Take the car and driver off" in the dialog: the same save with no car
     * and no driver. An active trip the driver has not started goes back to
     * the queue.
     *
     * Another company's car goes with it, and what we pay them: that is asked
     * first, in the dialog (confirmSwitch()).
     */
    public function releaseAssignedDriver(): void
    {
        $this->guardAccess(Permission::Write);

        if ($this->assigningId === null || $this->assignPayOnly) {
            return;
        }

        $leg = LimoLeg::query()->with('legable')->find($this->assigningId);
        if ($leg === null) {
            $this->closeAssign();

            return;
        }

        if ($leg->hasOutsideCar()) {
            $this->assignAskSwitch = 'release';

            return;
        }

        $this->releaseNow($leg);
    }

    private function releaseNow(LimoLeg $leg): void
    {
        if ($this->isLocked($leg)) {
            $this->closeAssign();
            $this->crewNotice(__('That trip is closed — its car and driver can no longer be changed.'));

            return;
        }

        $this->resetErrorBag();
        $result = app(TripCrew::class)->releaseDriver($leg);
        if ($result['errors'] !== []) {
            $this->addError('assignDriver', (string) reset($result['errors']));

            return;
        }

        $this->closeAssign();
        $this->crewNotice(($result['released'] ?? false)
            ? __('Car and driver taken off. The trip is back in the queue until they are named.')
            : __('Assignment saved.'));
        $this->crewChanged();
    }

    /**
     * The travel-authorization warning for the car and driver now picked in
     * the assign dialog, before anything is saved.
     *
     * @return array{message: string, expired: bool}|null
     */
    private function permitWarning(?LimoLeg $leg): ?array
    {
        if ($leg === null || $this->assignPayOnly || $this->assignWho === 'outside' || $this->assignCar === '' || $this->assignDriver === '') {
            return null;
        }

        return app(BorderPermitCheck::class)->warning($leg, (int) $this->assignCar, (int) $this->assignDriver);
    }

    /**
     * Vehicles offerable for assignment — the list the staff app offers too
     * ({@see TripCrew::carOptions()}).
     *
     * @return list<array{value: int, label: string}>
     */
    public function carOptions(): array
    {
        return app(TripCrew::class)->carOptions($this->assignCar !== '' ? (int) $this->assignCar : null);
    }

    /**
     * Drivers offerable for assignment — the list the staff app offers too
     * ({@see TripCrew::driverOptions()}).
     *
     * @return list<array{value: int, label: string}>
     */
    public function driverOptions(): array
    {
        return app(TripCrew::class)->driverOptions($this->assignDriver !== '' ? (int) $this->assignDriver : null);
    }

    /**
     * The one list of other companies and people. A name on screen that is not
     * on it (its entry was removed) is still offered, so it does not read as
     * nothing chosen.
     *
     * @return list<array{value: string, label: string}>
     */
    public function companyOptions(): array
    {
        $options = LimoOutsideCompany::options();
        $current = trim($this->assignOutsideCompany);
        if ($current !== '' && ! in_array($current, array_column($options, 'value'), true)) {
            array_unshift($options, ['value' => $current, 'label' => $current]);
        }

        return $options;
    }

    /**
     * What the assign dialog partial (limousine::partials.assign-crew-modal)
     * reads. Empty while the dialog is shut, so nothing is queried for it.
     *
     * `assignBox` is what the dialog SAYS: whose names go in the two money
     * questions, whether the driver is asked about at all (the same test the
     * save applies, TripCrew::asksDriverPay()), and what a Yes would clear.
     *
     * @return array{carOptions: list<array{value: int, label: string}>, driverOptions: list<array{value: int, label: string}>, companyOptions: list<array{value: string, label: string}>, assigningLeg: ?LimoLeg, permitWarning: array{message: string, expired: bool}|null, assignBox: array{askCompany: bool, companyName: string, askDriver: bool, driverName: string, driverHint: string, savedCompany: string, savedPaid: string, clearsDriverPay: string, carText: string, driverText: string}}
     */
    protected function assignDialogData(): array
    {
        $leg = $this->assigningId !== null
            ? LimoLeg::query()->with('legable.customer:id,name')->find($this->assigningId)
            : null;

        $box = [
            'askCompany' => false, 'companyName' => '', 'askDriver' => false, 'driverName' => '', 'driverHint' => '',
            'savedCompany' => '', 'savedPaid' => '', 'clearsDriverPay' => '', 'carText' => '', 'driverText' => '',
        ];

        if ($leg === null) {
            return [
                'carOptions' => [], 'driverOptions' => [], 'companyOptions' => [],
                'assigningLeg' => null, 'permitWarning' => null, 'assignBox' => $box,
            ];
        }

        $payOnly = $this->assignPayOnly;
        $outside = $payOnly ? $leg->hasOutsideCar() : $this->assignWho === 'outside';
        $driver = $payOnly ? TripCrew::payCorrectionDriver($leg) : $this->pickedDriver();
        $theirDriver = match ($this->assignTheirDriver) {
            'theirs' => true,
            'ours' => false,
            default => null,
        };

        $box['askCompany'] = $outside;
        $box['companyName'] = $payOnly ? trim((string) $leg->outside_company) : trim($this->assignOutsideCompany);
        // Until "Who drives?" is answered nobody knows whether the driver is
        // ours to pay, so his question waits for it.
        $box['askDriver'] = match (true) {
            $payOnly => $driver !== null,
            $outside && $theirDriver === null => false,
            default => TripCrew::asksDriverPay($driver, $outside, $theirDriver, $this->assignWho === 'driver')
                || ($this->assignCrewChanged && ! $outside && $driver !== null),
        };
        $box['driverName'] = $driver !== null ? (string) $driver->name : '';
        $box['driverHint'] = $this->driverPayHint($driver, $outside, $theirDriver, $box['askDriver']);
        // Still "not agreed" with this driver, and something was added for him
        // after the trip: it is on the trip, so it is said, and an amount typed
        // now is typed as the whole of it.
        if ($box['askDriver'] && $driver !== null && $driver->id === $leg->driver_id
            && $leg->driver_pay_answer === LimoLeg::PAY_NOT_AGREED && (float) ($leg->driver_payment ?? 0) > 0) {
            $box['driverHint'] = trim($box['driverHint'] . ' ' . __(':amount BD was added for him after the trip. It stays while the answer is Not agreed yet. An amount typed here is the whole amount for the trip.', [
                'amount' => $this->plainAmount((float) $leg->driver_payment),
            ]));
        }
        $box['carText'] = trim((string) $leg->vehicle);
        $box['driverText'] = trim(explode(' · ', (string) $leg->driver)[0]);

        if ($leg->hasOutsideCar()) {
            $box['savedCompany'] = trim((string) $leg->outside_company);
            $box['savedPaid'] = $this->paidText($leg->outside_cost_answer, $leg->outside_cost);
        }

        // An amount already on the trip for its driver that this save would
        // wipe without anyone restating it (he is replaced, taken off, or no
        // longer asked about): said before it happens, logged when it does.
        $hadPay = (float) ($leg->driver_payment ?? 0) > 0 || $leg->driver_pay_answer === LimoLeg::PAY_NOT_AGREED;
        if (! $payOnly && $hadPay && ! ($box['askDriver'] && $driver !== null && $driver->id === $leg->driver_id)
            && ! ($outside && $theirDriver === null && $driver !== null && $driver->id === $leg->driver_id)) {
            $box['clearsDriverPay'] = (string) __('What is recorded for :name on this trip (:paid) will be cleared when you save. It is written in the activity log.', [
                'name' => $box['driverText'],
                'paid' => $this->paidText($leg->driver_pay_answer, $leg->driver_payment),
            ]);
        }

        return [
            'carOptions' => $payOnly ? [] : $this->carOptions(),
            'driverOptions' => $payOnly ? [] : $this->driverOptions(),
            'companyOptions' => $payOnly || ! $outside ? [] : $this->companyOptions(),
            'assigningLeg' => $leg,
            'permitWarning' => $this->permitWarning($leg),
            'assignBox' => $box,
        ];
    }

    /** A stored "what we pay" state in the reader's language, for the questions the dialog asks. */
    private function paidText(?string $answer, ?float $amount): string
    {
        return match (true) {
            $answer === LimoLeg::PAY_NOT_AGREED => (string) __('Not agreed yet')
                . ($amount !== null && $amount > 0 ? ' + ' . __(':amount BD', ['amount' => $this->plainAmount($amount)]) : ''),
            $answer === LimoLeg::PAY_NOTHING => (string) __('Nothing to pay'),
            $amount !== null => (string) __(':amount BD', ['amount' => $this->plainAmount($amount)]),
            default => (string) __('no amount entered'),
        };
    }

    /** The one line under the driver's question, or under the picker when he is not asked about. */
    private function driverPayHint(?LimoDriver $driver, bool $outside, ?bool $theirDriver, bool $asked): string
    {
        if ($driver === null) {
            return '';
        }

        $name = (string) $driver->name;

        if ($this->assignPayOnly) {
            return $driver->isCommissionDriver()
                ? ''
                : (string) __(':name is on a salary in the drivers list. An amount here makes him a driver paid per trip.', ['name' => $name]);
        }

        if ($outside) {
            return match (true) {
                $theirDriver === true => (string) __('Their driver is paid by them. We pay one amount, to the company.'),
                $asked => (string) __(':name is paid per trip. This is on top of what we pay the company.', ['name' => $name]),
                $theirDriver === false => (string) __(':name is on a salary. Nothing extra to pay him.', ['name' => $name]),
                default => '',
            };
        }

        if (! $asked) {
            return '';
        }

        if (! $driver->isCommissionDriver()) {
            return (string) __(':name is on a salary in the drivers list. An amount here makes him a driver paid per trip.', ['name' => $name]);
        }

        $usual = (float) ($driver->commission_amount ?? 0);

        return $usual > 0 && $this->assignDriverAnswer === LimoLeg::PAY_AMOUNT && $this->assignDriverPay === $this->plainAmount($usual)
            ? (string) __(':name is paid per trip. His usual amount is filled in. Change it if this trip is different.', ['name' => $name])
            : (string) __(':name is paid per trip.', ['name' => $name]);
    }

    /** Say what happened. The list shows it as the corner toast. */
    protected function crewNotice(string $message): void
    {
        session()->flash('toast', $message);
    }

    /** A trip's car, driver or status changed. */
    protected function crewChanged(): void
    {
    }
}
