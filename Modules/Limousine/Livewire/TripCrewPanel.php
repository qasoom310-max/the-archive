<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Limousine\Livewire\Concerns\AssignsTripCrew;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\DriverTrip;
use Modules\Limousine\Services\LimoQueueRows;
use Modules\Limousine\Services\ServiceOrderSender;
use Modules\Limousine\Support\TripDetailsLock;
use Modules\Limousine\Support\TripLock;
use Throwable;

/**
 * The "Car & driver" box: each trip of a booking with its car, its driver
 * (and the driver's phone) and the buttons the Bookings list keeps in its
 * 3-dot menu — assign, confirm / start / complete, end the trip for the
 * driver, trip record, service order, send to sign.
 *
 * Operations (Ali, Abbas) open trips from their task list, which lands on the
 * booking page or the trip record — neither showed who drives or could move
 * the trip on, so every task meant a detour through the list. This box sits
 * on the booking page, on the held-back booking page and on the trip record
 * (that one trip only).
 */
final class TripCrewPanel extends Component
{
    use GuardsModelAccess;
    // The two actions the browser can aim at any trip are wrapped below, so
    // this box only ever acts on the trips it shows. Protected, so the
    // unwrapped versions cannot be called from the browser.
    use AssignsTripCrew {
        openAssign as protected openAssignFor;
        advanceLeg as protected advanceLegFor;
    }

    #[Locked]
    public int $bookingId = 0;

    /** Just this trip (the trip record page), or null for every trip of the booking. */
    #[Locked]
    public ?int $legId = null;

    /**
     * Opened on a booking held back from this user until every trip has a car
     * and a driver. Once that is true the page reloads to show the booking.
     */
    #[Locked]
    public bool $held = false;

    /** What just happened, said in the box itself. */
    public string $notice = '';

    protected function accessModelKey(): string
    {
        return 'limousine.booking';
    }

    public function mount(int $booking, ?int $leg = null, bool $held = false): void
    {
        $this->guardAccess(Permission::Read);
        $this->bookingId = $booking;
        $this->legId = $leg;
        $this->held = $held;
    }

    protected function crewNotice(string $message): void
    {
        $this->notice = $message;
    }

    protected function crewChanged(): void
    {
        if ($this->held) {
            $booking = LimoBooking::query()->find($this->bookingId);
            if ($booking !== null && ! TripDetailsLock::hidesBooking($booking)) {
                $this->redirect(url('/app/limousine/booking/' . $booking->id), navigate: true);
            }

            return;
        }

        // The booking page's own status badge and buttons follow the trips.
        $this->dispatch('trip-crew-changed');
    }

    /** Email the customer the signing link, or tell the company the driver arrived. */
    public function sendServiceOrder(int $legId): void
    {
        $this->guardAccess(Permission::Write);

        $leg = $this->ownLeg($legId);
        if ($leg === null) {
            return;
        }

        try {
            $result = app(ServiceOrderSender::class)->send($leg);
        } catch (Throwable $e) {
            $this->notice = __('Could not send the service order: :error', ['error' => $e->getMessage()]);

            return;
        }

        if ($result === null) {
            $this->notice = __('That customer has no email address on file — add one first.');

            return;
        }

        $this->notice = $result['kind'] === ServiceOrderSender::KIND_NOTICE
            ? __('Service completed notice sent to :email.', ['email' => $result['email']])
            : __('Signing link sent to :email.', ['email' => $result['email']]);
    }

    /** A trip of THIS booking (and of this trip, on the trip record). */
    private function ownLeg(int $legId): ?LimoLeg
    {
        if ($this->legId !== null && $legId !== $this->legId) {
            return null;
        }

        return LimoLeg::query()
            ->whereMorphedTo('legable', LimoBooking::class)
            ->where('legable_id', $this->bookingId)
            ->find($legId);
    }

    public function openAssign(int $legId): void
    {
        if ($this->ownLeg($legId) === null) {
            return;
        }

        $this->openAssignFor($legId);
    }

    public function advanceLeg(int $legId, string $to): void
    {
        if ($this->ownLeg($legId) === null) {
            return;
        }

        $this->advanceLegFor($legId, $to);
    }

    public function render(): View
    {
        $booking = LimoBooking::query()->with(['customer:id,name', 'legs'])->find($this->bookingId);
        $legs = $booking?->legs->sortBy([['sequence', 'asc'], ['id', 'asc']])->values() ?? collect();
        if ($this->legId !== null) {
            $legs = $legs->where('id', $this->legId)->values();
        }

        $rows = app(LimoQueueRows::class);
        $sender = app(ServiceOrderSender::class);
        $drivers = LimoDriver::query()->whereIn('id', $legs->pluck('driver_id')->filter())->get(['id', 'name', 'phone'])->keyBy('id');
        $running = DriverTrip::runningLegs($legs->pluck('id')->map(static fn ($id): int => (int) $id)->all());
        $canWrite = $this->mayAccess(Permission::Write);
        // A closed trip keeps its car and driver; what we pay for it stays
        // open to the owner and the Accountant.
        $canCorrectPay = $canWrite && TripLock::mayCorrect(Auth::user());

        $trips = $legs->map(function (LimoLeg $leg) use ($booking, $rows, $sender, $drivers, $running, $canWrite, $canCorrectPay): array {
            $leg->setRelation('legable', $booking);
            $row = $rows->row($leg);
            $closed = TripLock::of($leg) === 'full';
            $driver = $leg->driver_id !== null ? $drivers->get($leg->driver_id) : null;

            return [
                'leg' => $leg,
                'row' => $row,
                'car' => $leg->carForCustomer(),
                // The driver's own record first; an old trip only has a typed name.
                'driver' => $driver !== null ? (string) $driver->name : $row['driver'],
                'phone' => $driver !== null ? trim((string) $driver->phone) : '',
                // Whether the trip number copies anything for this person. The
                // message itself is asked for at the press (TripCopy), never
                // drawn with the page: a page outlives the trip's driver.
                'copies' => ! TripDetailsLock::hides($leg),
                'notLinked' => $leg->driverNotLinked(),
                'running' => in_array((int) $leg->id, $running, true),
                'mayAssign' => $canWrite && ! $closed,
                'mayCorrectPay' => $canCorrectPay && $closed && ($leg->hasOutsideCar() || $leg->driver_id !== null),
                'next' => $canWrite ? [
                    LimoLeg::STATUS_QUEUE => [LimoLeg::STATUS_ACTIVE, __('Start trip')],
                    LimoLeg::STATUS_CONFIRMED => [LimoLeg::STATUS_ACTIVE, __('Start trip')],
                    LimoLeg::STATUS_ACTIVE => [LimoLeg::STATUS_COMPLETED, __('Complete trip')],
                ][$leg->status] ?? null : null,
                'signable' => $sender->isSignable($leg),
            ];
        })->all();

        return view('limousine::trip-crew-panel', [
            'trips' => $trips,
            'canWrite' => $canWrite,
            'listUrl' => url('/app/limousine/booking') . '?' . http_build_query(['tab' => 'all', 'search' => (string) ($booking->reference ?? '')]),
            ...$this->assignDialogData(),
        ]);
    }
}
