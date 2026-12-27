<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Settings\Setting;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverAuthorization;
use Modules\Limousine\Models\LimoLeg;

/**
 * The two papers a driver carries: the welcome paper he holds up for the
 * passenger (name + flight number, from the trip), and his Wanaan
 * authorization letter.
 *
 * The authorization runs per period. The driver takes it ONCE from his trip
 * link; after that the link says when he took it and until when it is valid,
 * and only the office can issue another. That is how the office knows who
 * holds a letter and when it runs out.
 */
final class DriverPapers
{
    public const DAYS_SETTING = 'limousine.authorization_days';

    public const DEFAULT_DAYS = 30;

    /** A failed or repeated download right after the first still gets the file. */
    public const RETRY_MINUTES = 15;

    /** The Drivers page starts warning this many days before the end. */
    public const WARN_DAYS = 7;

    public static function ready(): bool
    {
        return Schema::hasTable('limo_driver_authorizations');
    }

    public function days(): int
    {
        return max(1, min(366, (int) Setting::get(self::DAYS_SETTING, self::DEFAULT_DAYS)));
    }

    /**
     * The passenger name and flight number the welcome paper prints for a trip.
     *
     * @return array{pax: string, flight: string}
     */
    public function welcomeFor(LimoLeg $leg): array
    {
        $leg->loadMissing('legable');
        $booking = $leg->legable instanceof LimoBooking ? $leg->legable : null;

        $pax = trim((string) ($booking->pax_name ?? ''));
        if ($pax === '' && $booking !== null) {
            $pax = trim((string) ($booking->customer->name ?? ''));
        }

        return ['pax' => $pax, 'flight' => trim((string) ($booking->flight_number ?? ''))];
    }

    /**
     * Whether the customer asked for someone to meet them (the booking's Meet &
     * greet tick): then the driver must not forget the welcome paper.
     */
    public function welcomeRequested(LimoLeg $leg): bool
    {
        $leg->loadMissing('legable');
        $booking = $leg->legable instanceof LimoBooking ? $leg->legable : null;

        return $booking !== null && (bool) $booking->getAttribute('meet_greet');
    }

    /** The welcome paper, A4 landscape. */
    public function welcomePdf(string $pax, string $flight): string
    {
        $pax = trim($pax);
        $length = mb_strlen($pax);

        return Pdf::loadView('limousine::welcome-paper-pdf', [
            'pax' => $pax,
            'flight' => mb_strtoupper(trim($flight)),
            // The name is the whole point: as big as its length allows.
            'size' => match (true) {
                $length <= 10 => 150,
                $length <= 16 => 118,
                $length <= 24 => 92,
                $length <= 40 => 74,
                default => 56,
            },
        ] + $this->brand())->setPaper('a4', 'landscape')->output();
    }

    /** The driver's letter still in force, newest first; null when he has none. */
    public function current(int $driverId): ?LimoDriverAuthorization
    {
        return LimoDriverAuthorization::query()
            ->where('driver_id', $driverId)
            ->whereDate('valid_until', '>=', Carbon::today())
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The driver asks for his letter. He gets it when he has none in force
     * (a new period starts today), when the office issued one he has not
     * taken yet, or within a few minutes of taking it. Otherwise null: he
     * already has it.
     */
    public function take(int $driverId): ?LimoDriverAuthorization
    {
        return DB::transaction(function () use ($driverId): ?LimoDriverAuthorization {
            LimoDriver::query()->whereKey($driverId)->lockForUpdate()->first();
            $current = $this->current($driverId);

            if ($current === null) {
                return $this->create($driverId, null, Carbon::now());
            }
            if ($current->downloaded_at === null) {
                $current->forceFill(['downloaded_at' => Carbon::now()])->save();

                return $current;
            }

            return $current->downloaded_at->gt(Carbon::now()->subMinutes(self::RETRY_MINUTES)) ? $current : null;
        });
    }

    /** The office gives the driver a fresh letter: a new period, waiting for him to take it. */
    public function issue(int $driverId, string $by): LimoDriverAuthorization
    {
        return $this->create($driverId, $by, null);
    }

    public function authorizationPdf(LimoDriverAuthorization $authorization): string
    {
        return Pdf::loadView('limousine::driver-authorization-pdf', [
            'authorization' => $authorization,
            'driver' => LimoDriver::query()->findOrFail($authorization->driver_id),
        ] + $this->brand())->setPaper('a4')->output();
    }

    /**
     * Every driver's newest letter, for the Drivers page: soonest to run out
     * first, so the ones to act on are on top.
     *
     * @return list<array{driver: LimoDriver, authorization: LimoDriverAuthorization, state: string}>
     */
    public function board(): array
    {
        $latest = LimoDriverAuthorization::query()
            ->whereIn('id', LimoDriverAuthorization::query()->selectRaw('max(id)')->groupBy('driver_id'))
            ->orderBy('valid_until')
            ->get();
        $drivers = LimoDriver::query()->whereIn('id', $latest->pluck('driver_id'))->get()->keyBy('id');

        $out = [];
        foreach ($latest as $authorization) {
            $driver = $drivers->get($authorization->driver_id);
            if ($driver === null) {
                continue;
            }
            $out[] = [
                'driver' => $driver,
                'authorization' => $authorization,
                'state' => match (true) {
                    ! $authorization->isValid() => 'expired',
                    $authorization->downloaded_at === null => 'waiting',
                    $authorization->daysLeft() <= self::WARN_DAYS => 'ending',
                    default => 'valid',
                },
            ];
        }

        return $out;
    }

    private function create(int $driverId, ?string $by, ?Carbon $downloadedAt): LimoDriverAuthorization
    {
        return LimoDriverAuthorization::query()->create([
            'driver_id' => $driverId,
            'valid_from' => Carbon::today(),
            'valid_until' => Carbon::today()->addDays($this->days() - 1),
            'downloaded_at' => $downloadedAt,
            'issued_by' => $by,
        ]);
    }

    /**
     * @return array{companyName: string, logoPath: string|null}
     */
    private function brand(): array
    {
        $rel = Setting::get('company.logo');
        $disk = Storage::disk('public');

        return [
            'companyName' => (string) Setting::get('company.name', 'Wanaan'),
            'logoPath' => is_string($rel) && $rel !== '' && $disk->exists($rel) ? $disk->path($rel) : null,
        ];
    }
}
