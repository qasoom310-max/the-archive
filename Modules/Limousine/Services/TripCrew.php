<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Activity\ActivityLogger;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoOutsideCompany;
use Modules\Limousine\Models\LimoTripRun;
use Modules\Limousine\Support\TripLock;
use Modules\Rental\Models\Vehicle;

/**
 * Puts a car and a driver on one trip — the rules the Bookings list's assign
 * dialog and the staff app share, so neither can do what the other refuses.
 *
 * Car and driver are resolved independently: an unknown id clears that one
 * field rather than being stored as a dangling reference, and none
 * un-assigns. Naming a driver IS dispatching: a queued or confirmed trip with a
 * car and a driver goes Active — and one being dispatched without both is
 * refused, saying which is missing.
 *
 * Taking the driver off an active trip he has not started puts it back in the
 * queue, so it waits there until a crew is named nearer the time (the time was
 * moved, or the plan changed). releaseDriver() takes the car off with him.
 *
 * "Who does this trip?" (the owner, 2026-12-19). The Assign box also asks what
 * we pay for the trip, once per NAME: the other company when the car is
 * theirs, the driver when he is paid for the trip. Each is answered with an
 * amount, "not agreed yet" or "nothing to pay", and the answer is stored
 * beside the amount ({@see LimoLeg::PAY_ANSWERS}), so an empty amount is never
 * left to be guessed at. The other company's own driver is never asked about:
 * their car with their driver is one amount, to the company.
 *
 * Saving is all or nothing: everything is checked first, and a save refused
 * for something wrong or unanswered stores nothing at all. One thing is not
 * such a refusal: a trip that cannot go out yet because the car or the driver
 * is still to be named. What was given is kept (a driver can be named before
 * the car is chosen, as it always could), the trip stays where it is, and
 * the box says which of the two is missing.
 */
final class TripCrew
{
    public function __construct(
        private readonly ActivityLogger $activity,
        private readonly CustomerDocumentEmails $emails,
    ) {
    }

    /**
     * @param  string|null  $pay  what the driver is paid for this trip, as typed ('' = none); null = the
     *                           caller has no pay field (the staff app): the amount already agreed stays
     *                           while the driver does
     * @param  bool  $startRequested  "Start trip" was pressed: going out even before a driver is named
     * @param  array{company: string, car: string, cost: string}|false|null  $outside  another company's car:
     *                           the company (from the one list, added to it when new), the car as typed and
     *                           what we pay them; false = one of ours (clears any other company's car);
     *                           null = the caller has no such choice (the staff app): a trip already in
     *                           another company's car keeps it unless a fleet car is picked
     * @param  array{pay_driver: bool, company_answer: string, their_driver: bool|null, driver_answer: string, clear_confirmed: bool}|null  $box
     *                           what the Assign box asked on top of the car and the driver: whether the
     *                           driver is paid for this trip ("Our car, outside driver"), the answer for the
     *                           company and for the driver, whose driver drives another company's car, and
     *                           whether taking another company's car off was agreed to. Null = a caller
     *                           that asks none of this (the staff app, a release): nothing more is required
     *                           of it, and it records an answer only where it gives an amount
     * @return array{errors: array<'car'|'driver'|'pay'|'outside_company'|'outside_car'|'outside_cost'|'their_driver'|'confirm', string>, started: bool, released?: bool}
     */
    public function assign(LimoLeg $leg, ?int $carId, ?int $driverId, ?string $pay = '', bool $startRequested = false, array|false|null $outside = null, ?array $box = null): array
    {
        // A completed or cancelled trip is locked: no re-assigning, from the
        // list or the staff app, except by the owner or the Accountant.
        if (TripLock::blocks($leg, Auth::user(), fullOnly: true)) {
            return ['errors' => ['driver' => TripLock::message($leg)], 'started' => false];
        }

        // Everything below is worked out first and stored last: a save that is
        // refused, for any reason, leaves the trip exactly as it was.
        $crewBefore = $leg->crewKey();
        $driverBefore = $leg->driver_id;
        $wasOutside = $leg->hasOutsideCar();
        $errors = [];

        // ── The car: one of ours, or another company's ──
        $car = null;
        $company = '';
        $model = '';
        if (is_array($outside)) {
            $company = trim($outside['company']);
            $model = trim($outside['car']);
            if ($company === '') {
                $errors['outside_company'] = __('Pick the company whose car it is, or add it to the list.');
            } elseif (mb_strlen($company) > LimoOutsideCompany::NAME_MAX) {
                $errors['outside_company'] = __('Keep the company name under 150 characters.');
            }
            if ($model === '') {
                $errors['outside_car'] = __('Type the car, so the customer knows what to look for.');
            } elseif (mb_strlen($model) > 150) {
                $errors['outside_car'] = __('Keep the car under 150 characters.');
            }
        } else {
            $car = $carId !== null ? Vehicle::query()->find($carId) : null;
        }
        $keepsOutside = $outside === null && $car === null && $wasOutside;
        $inOutside = is_array($outside) || $keepsOutside;

        // Leaving another company's car wipes the company and what we pay
        // them. The box asks first; whoever does it, it is written down.
        $clearsOutside = $wasOutside && ! $inOutside;
        if ($clearsOutside && $box !== null && ! $box['clear_confirmed']) {
            $errors['confirm'] = __('Say first whether to take :company off this trip.', ['company' => trim((string) $leg->outside_company)]);
        }

        // ── The driver ──
        $driver = $driverId !== null ? LimoDriver::query()->find($driverId) : null;
        $sameDriver = $driver !== null && $driver->id === $driverBefore;
        $sameCompany = is_array($outside) && $wasOutside && $company !== '' && self::sameCompany($leg, $company);

        // A trip that is already out is not held up for a question nobody
        // asked when it went out (it was saved before these questions
        // existed): its car can be swapped at once. That goes only for a name
        // that stays on the trip as it was, and a question left open changes
        // nothing of what is recorded for that name.
        $out = $box !== null && $leg->status === LimoLeg::STATUS_ACTIVE;

        // The licence is checked HERE as well as hidden from the picker: a
        // dropped option is a courtesy, not a rule, and a trip must not go out
        // behind an expired licence because somebody kept a stale page open.
        if ($driver !== null && ! $driver->canBeDispatched()) {
            $errors['driver'] = (string) $driver->dispatchBlockReason();
        }

        // In another company's car: their driver, or one of ours. It decides
        // whether there is a second amount, so the box must say which.
        $theirDriver = null;
        $unsaidDriver = false;
        if ($inOutside) {
            if ($box !== null) {
                $theirDriver = $box['their_driver'];
                $unsaidDriver = $theirDriver === null && $out && $sameDriver && $sameCompany && $leg->their_driver === null;
                if ($driver !== null && $theirDriver === null && ! $unsaidDriver) {
                    $errors['their_driver'] = __('Say who drives: their driver or one of ours.');
                }
            } elseif ($keepsOutside) {
                $theirDriver = $leg->their_driver;
            }
        }

        // ── What we pay the other company ──
        $cost = null;
        $costAnswer = null;
        if (is_array($outside)) {
            if ($box !== null && $out && $sameCompany && $leg->outside_cost_answer === null
                && trim($box['company_answer']) === '' && trim($outside['cost']) === '') {
                // Left open on a trip that went out without it being asked.
                $cost = $leg->outside_cost;
            } elseif ($box !== null) {
                $said = $this->payAnswer($box['company_answer'], $outside['cost'], $company !== '' ? $company : (string) __('the company'), true);
                if ($said['error'] !== null) {
                    $errors['outside_cost'] = $said['error'];
                }
                $cost = $said['amount'];
                $costAnswer = $said['answer'];
            } else {
                // No question was put: the amount as given, and an answer only
                // where there is one.
                $typed = trim($outside['cost']);
                if ($typed !== '' && (! is_numeric($typed) || (float) $typed < 0 || (float) $typed > 100000)) {
                    $errors['outside_cost'] = __('Enter the cost as an amount in BD, or leave it blank.');
                } elseif ($typed !== '') {
                    $cost = round((float) $typed, 3);
                    $costAnswer = $cost > 0 ? LimoLeg::PAY_AMOUNT : null;
                }
            }
        }

        // ── What we pay the driver ──
        // An amount for a driver on the company's books makes them a commission
        // driver on their record (the owner's rule), with this as their usual
        // amount: makeCommissionDriver(). No driver, no amount.
        $payment = null;
        $payAnswer = null;
        $convert = false;
        // Whether the amount is what somebody said for THIS driver (or the one
        // already agreed with him, kept). A stored amount that goes any other
        // way is written in the activity log, below.
        $paySaid = false;
        if ($driver !== null) {
            $perTrip = $driver->isCommissionDriver();
            if ($unsaidDriver) {
                // Whose driver he is was never said, and still is not: what
                // the trip holds for him stays exactly as it is.
                $payment = $leg->driver_payment;
                $payAnswer = $leg->driver_pay_answer;
                $paySaid = true;
            } elseif ($box !== null && $out && $sameDriver && $perTrip && $inOutside === $wasOutside && ! isset($errors['their_driver'])
                && $leg->driver_pay_answer === null && trim($box['driver_answer']) === '' && trim((string) $pay) === ''
                && self::asksDriverPay($driver, $inOutside, $theirDriver, $box['pay_driver'])) {
                // His question, left open on a trip that went out without it
                // being asked.
                $payment = $leg->driver_payment;
                $paySaid = true;
            } elseif ($box !== null) {
                // (Whose driver he is comes first: until that is said, nobody
                // knows whether he is ours to pay.)
                if (! isset($errors['their_driver']) && self::asksDriverPay($driver, $inOutside, $theirDriver, $box['pay_driver'])) {
                    $said = $this->payAnswer($box['driver_answer'], (string) $pay, (string) $driver->name, $perTrip);
                    if ($said['error'] !== null) {
                        $errors['pay'] = $said['error'];
                    }
                    $payment = $said['amount'];
                    $payAnswer = $said['answer'];
                    // Still not agreed with the same driver: what was added
                    // for him after the trip (TripAdditions) stays on it.
                    if (self::keepsAdded($leg, $driver, $payAnswer)) {
                        $payment = $leg->driver_payment;
                    }
                    $convert = $payAnswer === LimoLeg::PAY_AMOUNT;
                    $paySaid = true;
                } else {
                    // Not asked about: on a salary, or the other company's own
                    // driver. Nothing is owed to him for this trip, and
                    // whatever was typed for someone else is not his.
                    $payAnswer = LimoLeg::PAY_NOTHING;
                    $payment = $perTrip ? 0.0 : null;
                }
            } elseif ($pay === null) {
                // Not asked (the staff app has no pay field): the amount agreed
                // with this driver stands — and the driver's record is left as
                // it is. A different driver starts with none; it was agreed
                // with someone else. So does the other company's own driver
                // once the trip leaves their car: "nothing to pay him" was
                // never said of him, it followed from the car being theirs.
                $leftTheirCar = $wasOutside && ! $inOutside && $leg->their_driver === true;
                if ($driver->id === $leg->driver_id && ! $leftTheirCar) {
                    $payment = $leg->driver_payment;
                    $payAnswer = $leg->driver_pay_answer;
                    $paySaid = true;
                } elseif ($inOutside && $theirDriver === true) {
                    // Still the other company's driver: still nothing to pay him.
                    $payAnswer = LimoLeg::PAY_NOTHING;
                    $payment = $perTrip ? 0.0 : null;
                }
            } elseif (trim($pay) !== '') {
                $typed = trim($pay);
                if (! is_numeric($typed) || (float) $typed < 0 || (float) $typed > 100000) {
                    $errors['pay'] = __('Enter the payment as an amount in BD, or leave it blank.');
                } else {
                    $payment = round((float) $typed, 3);
                    $payAnswer = $payment > 0 ? LimoLeg::PAY_AMOUNT : null;
                    $convert = true;
                    $paySaid = true;
                }
            }
        }

        if ($errors !== []) {
            return ['errors' => $errors, 'started' => false];
        }

        // The driver taken off an active trip he has not started: the trip
        // goes back to the queue, so it is no longer locked and is listed as
        // needing a driver again. The 12-hour "your driver" notice belongs to
        // the driver who was on it, so it goes again for the next one.
        $released = $driverBefore !== null && $driver === null
            && $leg->status === LimoLeg::STATUS_ACTIVE
            && ! self::started($leg);
        $status = $released ? LimoLeg::STATUS_QUEUE : $leg->status;

        // Only from queue/confirmed: editing the driver on a leg that already
        // ran must not drag a completed or cancelled trip back to Active.
        $dispatchable = in_array($status, [LimoLeg::STATUS_QUEUE, LimoLeg::STATUS_CONFIRMED], true);
        $started = false;

        // Either a driver was named (which is itself the act of dispatching) or
        // Start trip was pressed. Both mean the same thing: this trip goes out.
        $goingOut = $driver !== null || $startRequested;

        // A trip needs a car and someone to drive it — both, or it does not
        // leave. Whichever is missing is said, so it can be picked there, and
        // what WAS given is stored all the same: the driver is often known
        // before the car is.
        $missing = [];
        if ($goingOut && $dispatchable) {
            if (! $inOutside && $car === null) {
                $missing = ['car' => (string) __('Pick the car — a trip cannot go out without one.')];
            } elseif ($driver === null) {
                $missing = ['driver' => (string) __('Pick the driver — a trip cannot go out without one.')];
            } else {
                $status = LimoLeg::STATUS_ACTIVE;
                $started = true;
            }
        }

        // What is about to be wiped, read before it goes: nothing that was
        // on the trip disappears without a line in the activity log.
        $companyWas = trim((string) $leg->outside_company) . ', we pay them: ' . self::payText($leg->outside_cost_answer, $leg->outside_cost);
        $clearedCompany = $clearsOutside ? $companyWas : null;
        $replacedCompany = is_array($outside) && $wasOutside && ! $sameCompany ? $companyWas : null;

        // The amount agreed with the driver who was on the trip: gone with
        // him when he is taken off or replaced, and gone when he stays but
        // nobody restated it (he is the other company's driver, or on a salary).
        $droppedPay = null;
        $hadPay = (float) ($leg->driver_payment ?? 0) > 0 || $leg->driver_pay_answer === LimoLeg::PAY_NOT_AGREED;
        if ($hadPay && (! $sameDriver || ! $paySaid)) {
            $droppedPay = match (true) {
                $driver === null => 'Driver taken off. ',
                ! $sameDriver => 'Driver changed. ',
                default => '',
            } . 'What we pay ' . self::bareName((string) $leg->driver) . ' was cleared: '
                . self::payText($leg->driver_pay_answer, $leg->driver_payment) . '.'
                . match (true) {
                    ! $sameDriver => '',
                    $theirDriver === true => " He is the other company's driver on this trip.",
                    $box !== null => ' He is a driver on a salary.',
                    default => ' No amount was given.',
                };
        }

        $leg->getConnection()->transaction(function () use (
            $leg, $outside, $keepsOutside, $sameCompany, $car, $company, $model, $cost, $costAnswer, $theirDriver,
            $driver, $payment, $payAnswer, $convert, $released, $started, $status,
            $clearedCompany, $replacedCompany, $droppedPay,
        ): void {
            $subject = 'Trip ' . (string) $leg->reference;

            if (is_array($outside)) {
                // Another company's car: no fleet car, the company from the one
                // list, the car as typed, and what we pay them for it.
                $entry = $this->listedCompany($company);
                $leg->car_id = null;
                $leg->vehicle = $model;
                // The same company keeps the name as it already reads on the
                // trip: stored text is not rewritten, only linked.
                if (! $sameCompany) {
                    $leg->outside_company = $entry->name;
                }
                $leg->outside_company_id = $entry->id;
                $leg->outside_cost = $cost;
                $leg->outside_cost_answer = $costAnswer;
                $leg->their_driver = $theirDriver;
            } elseif (! $keepsOutside) {
                $leg->car_id = $car?->id;
                $leg->vehicle = $car?->displayName();
                $leg->outside_company = null;
                $leg->outside_company_id = null;
                $leg->outside_cost = null;
                $leg->outside_cost_answer = null;
                $leg->their_driver = null;
            }

            $leg->driver_id = $driver?->id;
            $leg->driver = $driver?->displayName();
            $leg->driver_payment = $payment;
            $leg->driver_pay_answer = $payAnswer;

            if ($released) {
                $leg->crew_notified_at = null;
                $leg->crew_notified_for = null;
            }
            $leg->status = $status;
            $leg->save();

            if ($convert && $driver !== null && $payment !== null) {
                $this->makeCommissionDriver($driver, $payment);
            }

            if ($released) {
                $this->activity->log(
                    'updated',
                    $subject,
                    ($leg->hasCar() ? 'Driver' : 'Car and driver') . ' taken off; the trip is back in the queue.',
                );
            }
            if ($clearedCompany !== null) {
                $this->activity->log(
                    'updated',
                    $subject,
                    "No longer in another company's car. Cleared with it: " . $clearedCompany . '.',
                );
            }
            if ($replacedCompany !== null) {
                $this->activity->log(
                    'updated',
                    $subject,
                    'Other company changed to ' . trim((string) $leg->outside_company) . '. Was: ' . $replacedCompany . '.',
                );
            }
            if ($droppedPay !== null) {
                $this->activity->log('updated', $subject, $droppedPay);
            }

            if (($started || $released) && $leg->legable instanceof LimoBooking) {
                // The booking summarises its legs, so it follows them up.
                $leg->legable->syncStatusFromLegs();
            }
        });

        // The customer is emailed their driver and car the moment a trip has
        // both: once per pair, so a later change of car or driver sends the new
        // details and re-saving the same two sends nothing. Never for a trip
        // that is over or already past its pick-up (dispatch typed in after the
        // fact is record-keeping, not news to the customer).
        if ($leg->hasCarAndDriver()
            && $leg->crewKey() !== $crewBefore
            && $leg->legable instanceof LimoBooking
            && in_array($leg->status, LimoLeg::OPEN_STATUSES, true)
            && ($leg->start_at === null || $leg->start_at->isFuture())) {
            $this->emails->driverAssigned((int) $leg->id);
        }

        if ($missing !== []) {
            return ['errors' => $missing, 'started' => false];
        }

        return ['errors' => [], 'started' => $started, 'released' => $released];
    }

    /**
     * Take the car and the driver off a trip (our car or another company's).
     * On an active trip the driver has not started, it goes back to the queue
     * (see assign()). Another company and what we pay them go with the car,
     * and that is written in the activity log.
     *
     * @return array{errors: array<'car'|'driver'|'pay'|'outside_company'|'outside_car'|'outside_cost'|'their_driver'|'confirm', string>, started: bool, released?: bool}
     */
    public function releaseDriver(LimoLeg $leg): array
    {
        return $this->assign($leg, null, null, '', false, false);
    }

    /**
     * Whether the Assign box asks what this driver is paid for the trip.
     *
     * Never for the other company's own driver (their car with their driver
     * is one amount, to the company). Always for a driver said to be paid for
     * this trip ("Our car, outside driver"), and for one whose record says he
     * is paid per trip. A driver on a salary is not asked about.
     */
    public static function asksDriverPay(?LimoDriver $driver, bool $outsideCar, ?bool $theirDriver, bool $payDriver): bool
    {
        if ($driver === null || ($outsideCar && $theirDriver === true)) {
            return false;
        }

        return (! $outsideCar && $payDriver) || $driver->isCommissionDriver();
    }

    /**
     * Add or correct what we pay for a LOCKED trip (completed more than two
     * days ago, or cancelled): the owner and the Accountant only, and only the
     * money. The car, the driver and the company stay as they are.
     *
     * One question per name on the trip: the other company when the car is
     * theirs, and the driver unless he is the other company's own. Each takes
     * one of the three answers. What changed is written in the activity log,
     * which records who did it and when.
     *
     * @param  array{company_answer: string, cost: string, driver_answer: string, pay: string, reason?: string}  $answers
     * @return array{errors: array<'driver'|'pay'|'outside_cost', string>, changed: bool}
     */
    public function correctPay(LimoLeg $leg, array $answers): array
    {
        $user = Auth::user();
        if (! TripLock::mayCorrect($user)) {
            return [
                'errors' => ['driver' => __('Only the owner or the accountant can correct what we pay on a closed trip.')],
                'changed' => false,
            ];
        }

        // An open trip is changed in the Assign box, with all of its rules.
        if (TripLock::of($leg) !== 'full') {
            return [
                'errors' => ['driver' => __('This trip is open again. Close this box and open it once more.')],
                'changed' => false,
            ];
        }

        $errors = [];
        $changes = [];

        $cost = $leg->outside_cost;
        $costAnswer = $leg->outside_cost_answer;
        if ($leg->hasOutsideCar()) {
            $company = trim((string) $leg->outside_company);
            $said = $this->payAnswer($answers['company_answer'], $answers['cost'], $company, true);
            if ($said['error'] !== null) {
                $errors['outside_cost'] = $said['error'];
            } else {
                $cost = $said['amount'];
                $costAnswer = $said['answer'];
                if (! self::samePay($leg->outside_cost_answer, $leg->outside_cost, $costAnswer, $cost)) {
                    $changes[] = $company . ': ' . self::payText($costAnswer, $cost)
                        . ' (was: ' . self::wasText($leg->outside_cost_answer, $leg->outside_cost) . ')';
                }
            }
        }

        $driver = self::payCorrectionDriver($leg);
        $payment = $leg->driver_payment;
        $payAnswer = $leg->driver_pay_answer;
        $convert = false;
        if ($driver !== null) {
            $said = $this->payAnswer($answers['driver_answer'], $answers['pay'], (string) $driver->name, $driver->isCommissionDriver());
            if ($said['error'] !== null) {
                $errors['pay'] = $said['error'];
            } else {
                $payment = $said['amount'];
                $payAnswer = $said['answer'];
                if (self::keepsAdded($leg, $driver, $payAnswer)) {
                    $payment = $leg->driver_payment;
                }
                if (! self::samePay($leg->driver_pay_answer, $leg->driver_payment, $payAnswer, $payment, ! $driver->isCommissionDriver())) {
                    $changes[] = (string) $driver->name . ': ' . self::payText($payAnswer, $payment)
                        . ' (was: ' . self::wasText($leg->driver_pay_answer, $leg->driver_payment) . ')';
                    $convert = $payAnswer === LimoLeg::PAY_AMOUNT;
                }
            }
        }

        if ($errors !== []) {
            return ['errors' => $errors, 'changed' => false];
        }
        if ($changes === []) {
            return ['errors' => [], 'changed' => false];
        }

        $reason = trim($answers['reason'] ?? '');
        $by = $user instanceof User ? (string) $user->name : '';

        $leg->getConnection()->transaction(function () use ($leg, $cost, $costAnswer, $driver, $payment, $payAnswer, $convert, $changes, $reason, $by): void {
            if ($leg->hasOutsideCar()) {
                $leg->outside_cost = $cost;
                $leg->outside_cost_answer = $costAnswer;
                // An answered trip is always on the list: the name it already
                // carries is linked, never rewritten.
                if ($leg->outside_company_id === null) {
                    $leg->outside_company_id = $this->listedCompany((string) $leg->outside_company)->id;
                }
            }
            if ($driver !== null) {
                $leg->driver_payment = $payment;
                $leg->driver_pay_answer = $payAnswer;
            }
            $leg->save();

            if ($convert && $driver !== null && $payment !== null) {
                $this->makeCommissionDriver($driver, $payment);
            }

            // The same line the booking page writes when a locked trip is
            // corrected; the log itself records who and when.
            $this->activity->log(
                'booking_corrected',
                'Trip ' . (string) $leg->reference,
                'What we pay corrected on a locked trip by ' . $by . ': ' . implode('; ', $changes) . '.'
                    . ($reason !== '' ? ' Reason: ' . mb_substr($reason, 0, 255) : ''),
            );
        });

        return ['errors' => [], 'changed' => true];
    }

    /**
     * Whether the company picked now is the one the trip already has.
     *
     * The list decides, not the spelling: a database that compares names
     * without their accents (MySQL does; "أحمد" and "احمد" are one name to
     * it) finds one entry for both, and they are one company then, whatever
     * this code's own comparison says. Two names that are not on the list yet
     * are compared the way the list will compare them.
     */
    private static function sameCompany(LimoLeg $leg, string $picked): bool
    {
        $was = (string) $leg->outside_company;
        if (LimoOutsideCompany::keyFor($was) === LimoOutsideCompany::keyFor($picked)) {
            return true;
        }

        $before = $leg->outside_company_id ?? LimoOutsideCompany::forName($was)?->id;

        return $before !== null && $before === LimoOutsideCompany::forName($picked)?->id;
    }

    /**
     * The driver the locked-trip correction asks about: whoever is linked to
     * the trip, unless the trip says he is the other company's own driver.
     */
    public static function payCorrectionDriver(LimoLeg $leg): ?LimoDriver
    {
        if ($leg->driver_id === null || ($leg->hasOutsideCar() && $leg->their_driver === true)) {
            return null;
        }

        return LimoDriver::query()->find($leg->driver_id);
    }

    /** Whether the driver has pressed Start trip on his link for this trip. */
    public static function started(LimoLeg $leg): bool
    {
        return LimoTripRun::query()->where('leg_id', $leg->id)->whereNotNull('started_at')->exists();
    }

    /**
     * Cars offerable for a trip: everything free in the Rent A Car fleet,
     * plus whatever is already on it, so an existing choice does not vanish
     * from its own list once the car is marked rented.
     *
     * @return list<array{value: int, label: string}>
     */
    public function carOptions(?int $current = null): array
    {
        $ids = Vehicle::query()->where('active', true)
            ->where('status', Vehicle::STATUS_AVAILABLE)->pluck('id')->all();
        if ($current !== null) {
            $ids[] = $current;
        }
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return [];
        }

        return Vehicle::query()->whereIn('id', $ids)->orderBy('name')
            ->get(['id', 'name', 'plate_no', 'color', 'is_outside'])
            ->map(fn (Vehicle $v): array => [
                'value' => $v->id,
                'label' => $v->displayName() . ($v->is_outside ? ' · ' . __('Outside') : ''),
            ])
            ->all();
    }

    /**
     * Drivers offerable for a trip: everyone active whose licence lets them
     * drive, plus whoever is already on it (said to be expired, so a refused
     * save makes sense rather than the name silently vanishing).
     *
     * @return list<array{value: int, label: string}>
     */
    public function driverOptions(?int $current = null): array
    {
        $query = LimoDriver::query()->where('active', true);
        if ($current !== null) {
            $query->orWhere('id', $current);
        }

        return $query->orderBy('name')->get()
            ->filter(static fn (LimoDriver $d): bool => $d->canBeDispatched() || $d->id === $current)
            ->map(static fn (LimoDriver $d): array => [
                'value' => $d->id,
                'label' => $d->licenceExpired()
                    ? $d->displayName() . ' · ' . __('licence expired')
                    : $d->displayName(),
            ])
            ->values()
            ->all();
    }

    /**
     * A commission given to a company driver moves them onto commission, with
     * that figure as their usual amount. A commission driver with no usual
     * amount yet takes this one; one who has an amount keeps it (this trip's
     * figure is a one-off).
     */
    private function makeCommissionDriver(LimoDriver $driver, float $amount): void
    {
        if ($driver->isCommissionDriver() && $driver->commission_amount !== null) {
            return;
        }

        $wasCompany = ! $driver->isCommissionDriver();
        $driver->forceFill(['pay_type' => LimoDriver::PAY_TYPE_COMMISSION, 'commission_amount' => $amount])->save();

        $this->activity->log(
            'updated',
            __('Driver').' '.$driver->displayName(),
            $wasCompany
                ? __('Now a commission driver (:amount BD), set when assigning a trip.', ['amount' => self::plainAmount($amount)])
                : __('Usual commission set to :amount BD when assigning a trip.', ['amount' => self::plainAmount($amount)]),
        );
    }

    /**
     * Add a company (or a person) to the one list the Assign box picks from.
     * A name that is already there, whatever its capitals, spaces and dots,
     * is found again rather than added twice.
     *
     * @return array{entry: LimoOutsideCompany|null, existed: bool, error: string|null}
     */
    public function addOutsideCompany(string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            return ['entry' => null, 'existed' => false, 'error' => (string) __('Type the name of the company or the person.')];
        }
        if (mb_strlen($name) > LimoOutsideCompany::NAME_MAX) {
            return ['entry' => null, 'existed' => false, 'error' => (string) __('Keep the company name under 150 characters.')];
        }

        $entry = $this->listedCompany($name);

        return ['entry' => $entry, 'existed' => ! $entry->wasRecentlyCreated, 'error' => null];
    }

    /** The list entry for a name, added (and written in the activity log) when it is new. */
    private function listedCompany(string $name): LimoOutsideCompany
    {
        $entry = LimoOutsideCompany::resolve($name);
        if ($entry->wasRecentlyCreated) {
            $this->activity->log('created', 'Other company ' . $entry->name, 'Added to the list of other companies and people we pay for trips.');
        }

        return $entry;
    }

    /** "Driver One · 3xxxxxxx" → "Driver One": the name without the phone the snapshot carries. */
    private static function bareName(string $driver): string
    {
        $name = trim(explode(' · ', $driver)[0]);

        return $name !== '' ? $name : 'the driver';
    }

    /**
     * "Not agreed yet" answered again for the driver the trip already has
     * with that answer: an amount on it can only be what was added for him
     * after the trip (TripAdditions), and that is not this answer's to wipe.
     */
    private static function keepsAdded(LimoLeg $leg, LimoDriver $driver, ?string $answer): bool
    {
        return $answer === LimoLeg::PAY_NOT_AGREED
            && $leg->driver_pay_answer === LimoLeg::PAY_NOT_AGREED
            && $leg->driver_id === $driver->id;
    }

    /**
     * One "what we pay :name for this trip" answer, turned into what is stored.
     *
     * `nothing` stores zero, so the amount can be added up as it stands;
     * except for a driver on a salary ($zeroWhenNothing false), who keeps an
     * empty amount, as before: a figure there, even zero, would list him among
     * the drivers paid per trip.
     *
     * @return array{amount: float|null, answer: string|null, error: string|null}
     */
    private function payAnswer(string $answer, string $typed, string $name, bool $zeroWhenNothing): array
    {
        if ($answer === LimoLeg::PAY_NOT_AGREED) {
            return ['amount' => null, 'answer' => LimoLeg::PAY_NOT_AGREED, 'error' => null];
        }

        if ($answer === LimoLeg::PAY_NOTHING) {
            return ['amount' => $zeroWhenNothing ? 0.0 : null, 'answer' => LimoLeg::PAY_NOTHING, 'error' => null];
        }

        if ($answer !== LimoLeg::PAY_AMOUNT) {
            return ['amount' => null, 'answer' => null, 'error' => (string) __('Say what we pay :name for this trip: an amount, Not agreed yet, or Nothing to pay.', ['name' => $name])];
        }

        $typed = trim($typed);
        $error = match (true) {
            $typed === '' => (string) __('Type the amount we pay :name, or choose Not agreed yet or Nothing to pay.', ['name' => $name]),
            ! is_numeric($typed) || (float) $typed < 0 || (float) $typed > 100000 => (string) __('Enter the amount as a number in BD.'),
            round((float) $typed, 3) <= 0.0 => (string) __('0 is not an amount. If we pay nothing, choose Nothing to pay.'),
            default => null,
        };

        return $error !== null
            ? ['amount' => null, 'answer' => null, 'error' => $error]
            : ['amount' => round((float) $typed, 3), 'answer' => LimoLeg::PAY_AMOUNT, 'error' => null];
    }

    /**
     * Whether two stored "what we pay" states say the same thing.
     *
     * A trip nobody was asked about says what its amount says ({@see saidAs()}),
     * so a closed trip opened and saved as it was shown is not a correction,
     * and is not written in the activity log as one.
     *
     * @param  bool  $emptyIsNothing  a driver on a salary: no amount and no answer is "nothing to pay" as well
     */
    private static function samePay(?string $answerA, ?float $amountA, ?string $answerB, ?float $amountB, bool $emptyIsNothing = false): bool
    {
        $said = self::saidAs($answerA, $amountA, $emptyIsNothing);
        if ($said !== self::saidAs($answerB, $amountB, $emptyIsNothing)) {
            return false;
        }

        // "Nothing" is nothing with a zero beside it or without one, and a
        // question still open has no figure to compare.
        return $said === null || $said === LimoLeg::PAY_NOTHING
            || abs((float) ($amountA ?? 0) - (float) ($amountB ?? 0)) < 0.0005;
    }

    /**
     * The answer a stored state amounts to. With no answer recorded (a trip
     * saved before the question existed), an amount is that amount and a zero
     * is "nothing"; an empty amount is an open question, except for a driver
     * on a salary, who is owed nothing for a trip unless somebody says so.
     */
    private static function saidAs(?string $answer, ?float $amount, bool $emptyIsNothing): ?string
    {
        if ($answer !== null) {
            return $answer;
        }

        return match (true) {
            $amount !== null && $amount > 0 => LimoLeg::PAY_AMOUNT,
            $amount !== null, $emptyIsNothing => LimoLeg::PAY_NOTHING,
            default => null,
        };
    }

    /** A stored "what we pay" state in plain words, for the activity log. */
    private static function payText(?string $answer, ?float $amount): string
    {
        return match (true) {
            $answer === LimoLeg::PAY_NOT_AGREED => 'not agreed yet'
                . ($amount !== null && $amount > 0 ? ', with ' . self::plainAmount($amount) . ' BD added after the trip' : ''),
            $answer === LimoLeg::PAY_NOTHING => 'nothing to pay',
            $amount !== null => self::plainAmount($amount) . ' BD',
            default => 'no amount entered',
        };
    }

    /** The state a correction replaces: a trip nobody was asked about says so. */
    private static function wasText(?string $answer, ?float $amount): string
    {
        if ($answer !== null) {
            return self::payText($answer, $amount);
        }

        return $amount !== null ? 'no answer, ' . self::plainAmount($amount) . ' BD on the trip' : 'no answer';
    }

    /** "15.000" → "15", "12.500" → "12.5": what a person would have typed. */
    private static function plainAmount(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 3, '.', ''), '0'), '.');
    }
}
