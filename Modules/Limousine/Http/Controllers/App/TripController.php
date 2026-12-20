<?php

declare(strict_types=1);

namespace Modules\Limousine\Http\Controllers\App;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\AppTrips;
use Modules\Limousine\Services\LimoQueueRows;
use Modules\Limousine\Services\TripCrew;
use Modules\Limousine\Support\TripCopy;

/**
 * The staff app's trips: the lists operations work from, one trip in full,
 * and putting a car and a driver on it — under the same permission as the
 * Bookings list (limousine.booking: Read to look, Write to assign) and the
 * same rules (TripCrew), running in the person's own business database.
 */
final class TripController
{
    public function __construct(
        private readonly LimoQueueRows $rows,
        private readonly AppTrips $trips,
        private readonly TripCrew $crew,
    ) {
    }

    /**
     * ?scope=needs_crew (default) — waiting for a car or a driver;
     * today — every trip today; upcoming — the next seven days.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize(Permission::Read);

        $today = now()->toDateString();
        [$tab, $from, $to] = match ((string) $request->query('scope', 'needs_crew')) {
            'today' => [LimoQueueRows::TAB_ALL, $today, $today],
            'upcoming' => [LimoQueueRows::TAB_ALL, $today, now()->addDays(7)->toDateString()],
            default => [LimoQueueRows::TAB_NEEDS_CREW, '', ''],
        };

        // A phone lists what needs a crew now, not every trip missed since October.
        $this->rows->everyPastTrip = false;
        $legs = $this->rows->query($tab, $from, $to, '', 'from_date', 'asc')->limit(200)->get();

        return $this->fresh([
            'data' => $legs->map(fn (LimoLeg $leg): array => $this->trips->present($leg))->values()->all(),
        ]);
    }

    public function show(int $leg): JsonResponse
    {
        $this->authorize(Permission::Read);

        return $this->fresh(['data' => $this->trips->present($this->trip($leg), detail: true)]);
    }

    /**
     * The trip's WhatsApp message as it stands NOW: what the app must ask for
     * at the moment Copy is tapped, instead of copying the copy_text it was
     * sent when the trip was opened. A trip opened before its driver was named
     * (by somebody else, on another phone) still held the full message with no
     * links, and that is what went to the driver.
     *
     * `kind` says which message it is: "driver" (his link message), "full"
     * (the full details: no driver is linked to the trip) or "" (held back
     * from this person; `text` is empty). `version` changes whenever the trip
     * or its crew does, so the app can tell its own copy is out of date.
     */
    public function copyText(int $leg): JsonResponse
    {
        $this->authorize(Permission::Read);

        return $this->fresh(['data' => TripCopy::answer($this->trip($leg), $this->rows)]);
    }

    public function crewOptions(int $leg): JsonResponse
    {
        $this->authorize(Permission::Write);
        $trip = $this->trip($leg);

        return $this->fresh([
            'cars' => $this->crew->carOptions($trip->car_id),
            'drivers' => $this->crew->driverOptions($trip->driver_id),
        ]);
    }

    public function assign(Request $request, int $leg): JsonResponse
    {
        $this->authorize(Permission::Write);

        $data = $request->validate([
            'car_id' => ['nullable', 'integer'],
            'driver_id' => ['nullable', 'integer'],
            'remove_car' => ['sometimes', 'boolean'],
            'remove_driver' => ['sometimes', 'boolean'],
            'driver_payment' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        $trip = $this->trip($leg);

        // A finished or cancelled trip is a record of what happened, as on the
        // Bookings list.
        if (! in_array($trip->status, LimoLeg::OPEN_STATUSES, true)) {
            return response()->json(['message' => __('That trip is closed — its car and driver can no longer be changed.')], 422);
        }

        // What is NOT sent stays as it is. A phone that sends the car alone
        // (or a blank driver) used to take the driver off without a word, and
        // the trip then copied the full message with no links. Only saying so
        // takes one off: remove_driver / remove_car. (The web dialog is
        // different on purpose: it always sends both fields as the person
        // left them.)
        $removeCar = (bool) ($data['remove_car'] ?? false);
        $removeDriver = (bool) ($data['remove_driver'] ?? false);

        $result = $this->crew->assign(
            $trip,
            $removeCar ? null : (isset($data['car_id']) ? (int) $data['car_id'] : $trip->car_id),
            $removeDriver ? null : (isset($data['driver_id']) ? (int) $data['driver_id'] : $trip->driver_id),
            // Not sent (the app has no pay field): the pay already agreed stays.
            isset($data['driver_payment']) ? (string) $data['driver_payment'] : null,
            false,
            // Taking the car off takes another company's car off as well;
            // otherwise a trip in one keeps it unless a fleet car is picked.
            $removeCar ? false : null,
        );

        if ($result['errors'] !== []) {
            $fields = ['car' => 'car_id', 'driver' => 'driver_id', 'pay' => 'driver_payment'];
            $errors = [];
            foreach ($result['errors'] as $field => $message) {
                $errors[$fields[$field]] = [$message];
            }

            return response()->json(['message' => reset($result['errors']), 'errors' => $errors], 422);
        }

        return $this->fresh([
            'data' => $this->trips->present($this->trip($leg), detail: true),
            'started' => $result['started'],
        ]);
    }

    /**
     * A trip changes under the app's feet (somebody else names the driver), so
     * no answer about one may be kept and shown again by the phone or anything
     * between it and the server.
     *
     * @param  array<string, mixed>  $data
     */
    private function fresh(array $data): JsonResponse
    {
        return response()->json($data, 200, ['Cache-Control' => 'no-store, private']);
    }

    private function authorize(Permission $permission): void
    {
        app(AccessControl::class)->authorize(Auth::user(), 'limousine.booking', $permission);
    }

    /** A booking's trip (never a quotation's), with what its row reads. */
    private function trip(int $id): LimoLeg
    {
        return LimoLeg::query()
            ->whereMorphedTo('legable', LimoBooking::class)
            ->with('legable.customer')
            ->findOrFail($id);
    }
}
