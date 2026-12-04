<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Abdullah\Abdullah;
use App\Erp\Team\TeamAccess;
use App\Models\AbdullahMessage;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Limousine\Models\LimoTripRun;
use Modules\Rental\Models\Vehicle;
use Throwable;

/**
 * The office's check of a trip's dashboard photos, KM and fuel (the owner's
 * call, 2026-12-05: drivers sent photos of other cars and the AI misread KM).
 *
 * Every ended trip waits for one of three answers:
 * - approve: the photos are of this car and the numbers match them;
 * - correct: the photos are right but a number is not; the checker types the
 *   right KM / fuel, and the driver's own values are kept beside them;
 * - reject: wrong car or a fake photo. A reason is required, the owner is told
 *   in Abdullah's box, and the trip keeps the mark.
 *
 * An answer is final from this page: a second check of the same trip is
 * refused, so who decided what can never be overwritten quietly.
 */
final class TripPhotoReview
{
    public function __construct(private readonly Abdullah $abdullah) {}

    public function approve(LimoTripRun $run, User $by): ?string
    {
        return $this->decide($run, LimoTripRun::REVIEW_APPROVED, $by, '', []);
    }

    /**
     * @param  array{start_km?: int|null, end_km?: int|null, start_fuel?: int|null, end_fuel?: int|null}  $values
     */
    public function correct(LimoTripRun $run, User $by, array $values, string $note): ?string
    {
        $changes = [];
        foreach (['start_km', 'end_km', 'start_fuel', 'end_fuel'] as $field) {
            if (! array_key_exists($field, $values) || $values[$field] === null) {
                continue;
            }
            if ((int) $values[$field] !== $run->getAttribute($field)) {
                $changes[$field] = (int) $values[$field];
            }
        }
        if ($changes === []) {
            return (string) __('Nothing was changed. Press Approve if the numbers are right.');
        }

        $startKm = $changes['start_km'] ?? $run->start_km;
        $endKm = $changes['end_km'] ?? $run->end_km;
        if ($startKm !== null && $endKm !== null && $endKm < $startKm) {
            return (string) __('The end KM cannot be lower than the start KM (:km).', ['km' => $startKm]);
        }

        return $this->decide($run, LimoTripRun::REVIEW_CORRECTED, $by, $note, $changes);
    }

    public function reject(LimoTripRun $run, User $by, string $reason): ?string
    {
        if (trim($reason) === '') {
            return (string) __('Write why the photo is rejected.');
        }

        $error = $this->decide($run, LimoTripRun::REVIEW_REJECTED, $by, $reason, []);
        if ($error === null) {
            $this->undoOdometer($run->refresh());
            $this->tellOwners($run->refresh(), $by, trim($reason));
        }

        return $error;
    }

    /**
     * The last KM recorded for this car on an earlier trip, for the checker to
     * compare against (a rejected trip's numbers do not count).
     */
    public static function previousKm(LimoTripRun $run): ?int
    {
        if ($run->car_id === null) {
            return null;
        }

        $km = LimoTripRun::query()
            ->where('car_id', $run->car_id)
            ->where('id', '!=', $run->id)
            ->whereNotNull('end_km')
            ->where(static fn ($q) => $q->whereNull('review_state')->orWhere('review_state', '!=', LimoTripRun::REVIEW_REJECTED))
            ->where('ended_at', '<=', $run->started_at ?? $run->ended_at ?? Carbon::now())
            ->orderByDesc('ended_at')
            ->value('end_km');

        return $km === null ? null : (int) $km;
    }

    /**
     * @param  array<string, int>  $changes
     */
    private function decide(LimoTripRun $run, string $state, User $by, string $note, array $changes): ?string
    {
        if (! $run->isEnded()) {
            return (string) __('This trip has not ended yet.');
        }

        $done = DB::transaction(function () use ($run, $state, $by, $note, $changes): bool {
            // Locked re-read: two checkers pressing at once must not both win.
            $fresh = LimoTripRun::query()->whereKey($run->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->review_state !== null) {
                return false;
            }

            $original = [];
            foreach ($changes as $field => $value) {
                $original[$field] = $fresh->getAttribute($field);
            }

            $fresh->forceFill([
                ...$changes,
                'review_state' => $state,
                'reviewed_by_user_id' => $by->id,
                'reviewed_by' => mb_substr((string) $by->name, 0, 120),
                'reviewed_at' => Carbon::now(),
                'review_note' => $note !== '' ? mb_substr(trim($note), 0, 500) : null,
                'review_original' => $original !== [] ? $original : null,
            ])->save();

            if (isset($changes['end_km']) || isset($changes['start_km'])) {
                $this->fixOdometer($fresh, $original);
            }

            return true;
        });

        if (! $done) {
            return (string) __('Someone has already checked this trip.');
        }
        $run->refresh();

        return null;
    }

    /**
     * The car's KM was raised to whatever the driver saved. When the checker
     * lowers a reading that the car's KM was taken from, the car's KM comes
     * down to the corrected reading; otherwise it is left alone (the car's KM
     * only goes up from other trips and rentals).
     *
     * @param  array<string, int|null>  $original
     */
    private function fixOdometer(LimoTripRun $run, array $original): void
    {
        $car = $run->car_id !== null ? Vehicle::query()->find($run->car_id) : null;
        if ($car === null || $car->odometer === null) {
            return;
        }

        $best = max((int) ($run->start_km ?? 0), (int) ($run->end_km ?? 0));
        $wrong = max((int) ($original['start_km'] ?? 0), (int) ($original['end_km'] ?? 0));
        if ($wrong > 0 && (int) $car->odometer === $wrong && $best > 0 && $best < $wrong) {
            $car->odometer = $best;
            $car->save();
        } elseif ($best > (int) $car->odometer) {
            $car->odometer = $best;
            $car->save();
        }
    }

    /**
     * A rejected trip's KM went into the car's KM when it was saved. When the
     * car's KM is still that number, it goes back to the KM before the trip,
     * so the next honest driver is not flagged against a forged reading.
     */
    private function undoOdometer(LimoTripRun $run): void
    {
        $car = $run->car_id !== null ? Vehicle::query()->find($run->car_id) : null;
        $forged = max((int) ($run->start_km ?? 0), (int) ($run->end_km ?? 0));
        if ($car === null || $forged <= 0 || (int) $car->odometer !== $forged) {
            return;
        }

        $before = self::previousKm($run);
        if ($before !== null && $before < $forged) {
            $car->odometer = $before;
            $car->save();
            $run->forceFill(['review_original' => ['car_km' => $forged]])->save();
        }
    }

    /** A rejected photo goes to the owner, in Abdullah's box with a link to the trip. */
    private function tellOwners(LimoTripRun $run, User $by, string $reason): void
    {
        try {
            $ref = (string) ($run->leg->reference ?? $run->leg_id);
            $owners = User::query()->where('is_admin', true)->get()
                ->filter(fn (User $u): bool => TeamAccess::isOwner($u) && $this->abdullah->isOnFor($u));
            if ($owners->isEmpty()) {
                Log::warning('Trip photo rejected but no owner has Abdullah on to be told.', ['run' => $run->id]);
            }

            foreach ($owners as $owner) {
                $language = $this->abdullah->languageFor($owner);
                $before = app()->getLocale();
                app()->setLocale($language === 'ar' ? 'ar' : 'en');
                try {
                    AbdullahMessage::query()->create([
                        'user_id' => $owner->id, 'role' => 'abdullah', 'kind' => 'trip_photo_rejected', 'channel' => 'box',
                        'language' => $language,
                        'body' => (string) __(':name rejected the dashboard photos of trip :ref: :reason', [
                            'name' => (string) $by->name, 'ref' => $ref, 'reason' => $reason,
                        ]),
                        'facts' => ['tasks' => [['label' => (string) __('Open the trip record'), 'url' => '/app/limousine/trip-record/' . $run->leg_id]]],
                    ]);
                } finally {
                    app()->setLocale($before);
                }
            }
        } catch (Throwable $e) {
            // Telling the owner must never undo the decision.
            Log::warning('Trip photo rejection: owner message failed: ' . $e->getMessage());
        }
    }
}
