<?php

declare(strict_types=1);

namespace Modules\Limousine\Http\Controllers;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\LimoQueueRows;
use Modules\Limousine\Support\TripCopy;

/**
 * One trip's WhatsApp message, as it stands right now — what the trip-number
 * button copies ({@see TripCopy}).
 *
 * Built by the same {@see LimoQueueRows::whatsappText()} the page uses, under
 * the same permission as the Bookings list, so it is the list's own message
 * minus the page's age: a trip with its driver gives the short message with
 * his two links however old the page asking is. Held back from a user who
 * sees trips only once crewed (the text is empty, exactly as on the list).
 */
final class TripCopyTextController
{
    public function __invoke(Request $request, int $leg, LimoQueueRows $rows): JsonResponse
    {
        app(AccessControl::class)->authorize(Auth::user(), 'limousine.booking', Permission::Read);

        // The page says which business database it was drawn in. Another one
        // is active now (it was switched in another tab): the same trip id
        // there is somebody else's trip, so nothing is answered and the page
        // reloads itself (409 — nobody reads a message here, the button does).
        if ((string) $request->query('ws', '') !== (string) TripCopy::workspace()) {
            return $this->answer(['reason' => 'database'], 409);
        }

        // A booking's trip, never a quotation's.
        $trip = LimoLeg::query()
            ->whereMorphedTo('legable', LimoBooking::class)
            ->with('legable.customer')
            ->findOrFail($leg);

        return $this->answer(TripCopy::answer($trip, $rows));
    }

    /**
     * Never kept by a browser or anything in between: an answer that could be
     * replayed later is the very thing this address exists to end.
     *
     * @param  array<string, string>  $data
     */
    private function answer(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
