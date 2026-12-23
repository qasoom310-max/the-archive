<?php

declare(strict_types=1);

namespace Modules\Limousine\Http\Controllers;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Erp\Tenancy\WorkspaceManager;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Limousine\Models\LimoDriverBill;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\BillScanner;
use Modules\Limousine\Services\DriverBillDuplicates;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The driver's own bill upload, from the link sent with his trip.
 *
 * Public: the driver has no account. The signed address is the credential
 * (trip + driver, no expiry), checked here rather than by middleware so a
 * dead link shows a plain "ask the office" page instead of an error. The
 * trip must still be his: a link stops working when the trip is given to
 * another driver. The same photo is not taken twice. Each photo is read by the bill reader when possible and
 * waits for the office; the driver never creates an expense himself.
 */
final class DriverBillController
{
    public function show(int $leg, int $driver, Request $request): Response
    {
        return $this->inBusiness($request, function () use ($leg, $driver, $request): Response {
            $trip = $this->trip($leg, $driver, $request);
            if ($trip === null) {
                return response(view('limousine::driver-bills-upload', ['expired' => true])->render(), 410);
            }

            return response(view('limousine::driver-bills-upload', [
                'expired' => false,
                'trip' => $trip,
                'driverName' => (string) ($trip->driver ?? ''),
                'sent' => $this->counted($trip->id, $driver),
                'max' => LimoDriverBill::MAX_PER_LINK,
                'uploadUrl' => $request->fullUrl(),
            ])->render());
        });
    }

    public function upload(int $leg, int $driver, Request $request, BillScanner $scanner, DriverBillDuplicates $duplicates): JsonResponse
    {
        return $this->inBusiness($request, function () use ($leg, $driver, $request, $scanner, $duplicates): JsonResponse {
            $trip = $this->trip($leg, $driver, $request);
            if ($trip === null) {
                return response()->json(['message' => __('This link no longer works. Ask the office.')], 410);
            }

            $sent = $this->counted($trip->id, $driver);
            if ($sent >= LimoDriverBill::MAX_PER_LINK) {
                return response()->json(['message' => __('This link has taken all the bills it can. Send the rest to the office.')], 422);
            }

            $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:12288']]);
            $file = $request->file('file');
            abort_if($file === null || is_array($file), 422);

            // The very same photo again (his own or another driver's): refused.
            $bytes = (string) $file->get();
            $hash = DriverBillDuplicates::hashes() ? DriverBillDuplicates::hash($bytes) : null;
            // …or the very photo the office already scanned into an expense.
            $scanned = $hash !== null && app(\Modules\Limousine\Services\ScannedBillDuplicates::class)->find($hash, '', '', '', 0.0) !== [];
            if ($hash !== null && ($scanned || $duplicates->samePhoto($hash) !== null)) {
                return response()->json(['message' => 'This photo was already sent. Each bill is sent once only. / هذه الصورة أُرسلت من قبل. كل فاتورة تُرسل مرة واحدة فقط.'], 422);
            }

            $path = $file->store(BillScanner::FOLDER . '/drivers', BillScanner::DISK);
            abort_if($path === false, 500);

            // Read it now when the reader is set up; a bill that cannot be read
            // is still kept, for the office to type in from the photo.
            $draft = null;
            if (BillScanner::isAvailable()) {
                try {
                    $read = $scanner->scan($bytes, (string) $file->getMimeType());
                    $draft = $read['readable'] ? $read : null;
                } catch (Throwable $e) {
                    Log::warning('Driver bill read failed: ' . $e->getMessage());
                }
            }

            LimoDriverBill::query()->create([
                'driver_id' => $driver,
                'leg_id' => $trip->id,
                'photo_path' => $path,
                'draft' => $draft,
            ] + ($hash !== null ? ['photo_hash' => $hash] : []));

            return response()->json(['sent' => $sent + 1, 'max' => LimoDriverBill::MAX_PER_LINK]);
        });
    }

    /** Bills that use up the link: a rejected one does not, so it can be sent again. */
    private function counted(int $legId, int $driverId): int
    {
        return LimoDriverBill::query()->where('leg_id', $legId)->where('driver_id', $driverId)
            ->where('status', '!=', LimoDriverBill::STATUS_REJECTED)->count();
    }

    /** The photo, for the office (signed in, Read on expenses). */
    public function photo(int $bill, Request $request): StreamedResponse
    {
        app(AccessControl::class)->authorize(Auth::user(), 'limousine.expense', Permission::Read);

        $model = LimoDriverBill::query()->findOrFail($bill);
        abort_unless(Storage::disk(BillScanner::DISK)->exists($model->photo_path), 404);

        return Storage::disk(BillScanner::DISK)->response($model->photo_path, null, self::keepHeaders($request));
    }

    /**
     * A photo asked for by its versioned address (LimoDriverBill::photoUrl()):
     * this browser alone may keep it for the working day, so opening the list
     * again does not ask the server for every photo again. Each photo is a
     * full request, and the host refuses more than 20 new database
     * connections a second. Never a shared cache: "private".
     *
     * @return array<string, string>
     */
    public static function keepHeaders(Request $request): array
    {
        return is_string($request->query('v')) && $request->query('v') !== ''
            ? ['Cache-Control' => 'private, max-age=28800']
            : [];
    }

    /**
     * The trip, if the link is genuine and the trip is still
     * this driver's and not cancelled.
     */
    private function trip(int $leg, int $driver, Request $request): ?LimoLeg
    {
        if (! $request->hasValidSignature()) {
            return null;
        }

        $trip = LimoLeg::query()->find($leg);

        return $trip !== null && (int) $trip->driver_id === $driver && $trip->status !== LimoLeg::STATUS_CANCELLED
            ? $trip
            : null;
    }

    /**
     * @template T
     * @param  Closure(): T  $callback
     * @return T
     */
    private function inBusiness(Request $request, Closure $callback): mixed
    {
        $ws = $request->query('ws');

        return app(WorkspaceManager::class)->runFor(is_string($ws) && ctype_digit($ws) ? (int) $ws : null, $callback);
    }
}
