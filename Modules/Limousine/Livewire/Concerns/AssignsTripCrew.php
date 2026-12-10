<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire\Concerns;

use App\Erp\Security\Permission;
use Livewire\Attributes\Locked;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\TripCrew;
use Modules\Limousine\Support\BorderPermitCheck;

/**
 * The "Assign car & driver" dialog and the per-trip next step (Confirm →
 * Start → Complete), shared by the Bookings list and the Car & driver box
 * (TripCrewPanel) on the booking page and the trip record, so a trip can be
 * dispatched and closed from wherever the office opened it.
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

    /** The chosen car for that leg. */
    public string $assignCar = '';

    /** Whose car runs the trip: 'own' (our fleet) or 'outside' (another company's, our driver). */
    public string $assignCarSource = 'own';

    /** Another company's car: the company, the car as typed, what we pay them (BD). */
    public string $assignOutsideCompany = '';

    public string $assignOutsideCar = '';

    public string $assignOutsideCost = '';

    /** The chosen driver for that leg. */
    public string $assignDriver = '';

    /**
     * What a COMMISSION driver is paid for the trip, in BD. Only asked for
     * when the chosen driver is one; a company driver is on a salary.
     */
    public string $assignDriverPay = '';

    /**
     * The dialog was opened by pressing Start trip, not by the Assign buttons.
     *
     * Only changes what the dialog SAYS — that naming both sends the trip out —
     * so the office knows the press they made is still going to happen.
     */
    #[Locked]
    public bool $startAfterAssign = false;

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
        // since a hidden button is not a rule.
        if ($this->isLocked($leg)) {
            $this->crewNotice(__('That trip is closed — its car and driver can no longer be changed.'));

            return;
        }

        $this->assigningId = $leg->id;
        $this->assignCar = $leg->car_id !== null ? (string) $leg->car_id : '';
        $this->assignCarSource = $leg->hasOutsideCar() ? 'outside' : 'own';
        $this->assignOutsideCompany = $leg->hasOutsideCar() ? (string) $leg->outside_company : '';
        $this->assignOutsideCar = $leg->hasOutsideCar() ? (string) $leg->vehicle : '';
        $this->assignOutsideCost = $leg->hasOutsideCar() && $leg->outside_cost !== null ? $this->plainAmount((float) $leg->outside_cost) : '';
        $this->assignDriver = $leg->driver_id !== null ? (string) $leg->driver_id : '';
        $this->assignDriverPay = $leg->driver_payment !== null ? $this->plainAmount((float) $leg->driver_payment) : '';
        $this->resetErrorBag();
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
        return \Modules\Limousine\Support\TripLock::of($leg) === 'full';
    }

    public function closeAssign(): void
    {
        $this->assigningId = null;
        $this->assignCar = '';
        $this->assignCarSource = 'own';
        $this->assignOutsideCompany = '';
        $this->assignOutsideCar = '';
        $this->assignOutsideCost = '';
        $this->assignDriver = '';
        $this->assignDriverPay = '';
        $this->startAfterAssign = false;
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
     * Save the chosen car onto the open leg.
     *
     * Writes `car_id` plus the label snapshot the rest of the app reads, so a
     * leg still names its vehicle if the fleet entry is later renamed. The leg
     * is re-read from `assigningId`, which is #[Locked] — the car id itself
     * comes from the browser, so an unknown vehicle is refused rather than
     * stored as a dangling reference.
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

        // The rules are shared with the staff app (TripCrew). Whichever is
        // missing or wrong is said HERE, with the dialog still open on the
        // pickers, rather than closing with a note that sends the office off to
        // another button.
        // Another company's car replaces the fleet pick: no car id, the typed
        // company and car instead.
        $outside = $this->assignCarSource === 'outside'
            ? ['company' => $this->assignOutsideCompany, 'car' => $this->assignOutsideCar, 'cost' => $this->assignOutsideCost]
            : false;

        $result = app(TripCrew::class)->assign(
            $leg,
            $outside === false && $this->assignCar !== '' ? (int) $this->assignCar : null,
            $this->assignDriver !== '' ? (int) $this->assignDriver : null,
            $this->assignDriverPay,
            $this->startAfterAssign,
            $outside,
        );

        $fields = [
            'car' => 'assignCar', 'driver' => 'assignDriver', 'pay' => 'assignDriverPay',
            'outside_company' => 'assignOutsideCompany', 'outside_car' => 'assignOutsideCar', 'outside_cost' => 'assignOutsideCost',
        ];
        foreach ($result['errors'] as $field => $message) {
            $this->addError($fields[$field], $message);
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

    /**
     * "Take the car and driver off" in the dialog: the same save with no car
     * and no driver. An active trip the driver has not started goes back to
     * the queue.
     */
    public function releaseAssignedDriver(): void
    {
        $this->assignCar = '';
        $this->assignCarSource = 'own';
        $this->assignOutsideCompany = '';
        $this->assignOutsideCar = '';
        $this->assignOutsideCost = '';
        $this->assignDriver = '';
        $this->assignDriverPay = '';
        $this->startAfterAssign = false;
        $this->saveAssign();
    }

    /**
     * The travel-authorization warning for the car and driver now picked in
     * the assign dialog, before anything is saved.
     *
     * @return array{message: string, expired: bool}|null
     */
    private function permitWarning(?LimoLeg $leg): ?array
    {
        if ($leg === null || $this->assignCarSource === 'outside' || $this->assignCar === '' || $this->assignDriver === '') {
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
     * The commission drivers in the picker, each with their usual amount
     * (blank when their record has none). The dialog shows the payment box only
     * for these, and pre-fills it from here.
     *
     * @return array<string, string>
     */
    public function commissionDrivers(): array
    {
        return LimoDriver::query()->where('pay_type', LimoDriver::PAY_TYPE_COMMISSION)
            ->get(['id', 'commission_amount'])
            ->mapWithKeys(fn (LimoDriver $d): array => [
                (string) $d->id => $d->commission_amount !== null ? $this->plainAmount((float) $d->commission_amount) : '',
            ])
            ->all();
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
     * What the assign dialog partial (limousine::partials.assign-crew-modal)
     * reads. Empty while the dialog is shut, so nothing is queried for it.
     *
     * @return array{carOptions: list<array{value: int, label: string}>, driverOptions: list<array{value: int, label: string}>, commissionDrivers: array<string, string>, assigningLeg: ?LimoLeg, permitWarning: array{message: string, expired: bool}|null}
     */
    protected function assignDialogData(): array
    {
        $leg = $this->assigningId !== null
            ? LimoLeg::query()->with('legable.customer:id,name')->find($this->assigningId)
            : null;

        return [
            'carOptions' => $leg !== null ? $this->carOptions() : [],
            'driverOptions' => $leg !== null ? $this->driverOptions() : [],
            'commissionDrivers' => $leg !== null ? $this->commissionDrivers() : [],
            'assigningLeg' => $leg,
            'permitWarning' => $this->permitWarning($leg),
        ];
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
