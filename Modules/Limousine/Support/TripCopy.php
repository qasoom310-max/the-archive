<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use App\Erp\Tenancy\WorkspaceManager;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\LimoQueueRows;

/**
 * What the trip-number button needs to copy the trip's message as it stands at
 * the moment it is pressed, instead of as it stood when the page was drawn.
 *
 * A page can be much older than the trip on it: a phone keeps the ERP open for
 * days and is never signed out for idling, Back puts the previous screen on
 * from memory without asking the server, and somebody else may have named the
 * driver since. The message used to ride in the page (data-copy), so such a
 * page went on copying the full message without the driver's links. The button
 * now asks {@see \Modules\Limousine\Http\Controllers\TripCopyTextController}
 * at {@see url()} on every press.
 */
final class TripCopy
{
    /** The log line of the tell-tale in {@see answer()}. */
    public const NAME_ONLY_NOTE = 'Limousine: a trip number copied the FULL message for a trip whose driver is a name only, not a driver from the register.';

    /**
     * Where the button asks. The business database the page was drawn in rides
     * along, so a page left open in one database can never be answered with
     * another database's trip of the same number.
     */
    public static function url(LimoLeg $leg): string
    {
        // A path, not a full address: the press must reach the very site the
        // page came from, whatever name or scheme the server thinks it has.
        return '/app/limousine/trip/' . (int) $leg->id . '/copy-text?ws=' . self::workspace();
    }

    /**
     * What a press is answered with: the trip's message as it stands now,
     * which of the two it is (LimoQueueRows::COPY_*), and the version the page
     * compares with its own.
     *
     * Leaves a tell-tale in the log when a trip that READS as having a driver
     * is answered with the full message, because that name is not a driver
     * from the register (typed in, or imported). That is the one way left for
     * "the old message without links" to go out for a trip with a driver on
     * it, so it must never pass unseen again. The trip's id and the database
     * only: no names, nothing of the customer's.
     *
     * @return array{text: string, kind: string, version: string}
     */
    public static function answer(LimoLeg $leg, LimoQueueRows $rows): array
    {
        $kind = $rows->copyKind($leg);

        if ($kind === LimoQueueRows::COPY_FULL && $leg->driverIsNameOnly()) {
            Log::warning(self::NAME_ONLY_NOTE, ['leg' => (int) $leg->id, 'workspace' => self::workspace()]);
        }

        return [
            'text' => $rows->whatsappText($leg),
            'kind' => $kind,
            'version' => self::version($leg),
        ];
    }

    /** The business database in use right now; 0 is the main one. */
    public static function workspace(): int
    {
        return app(WorkspaceManager::class)->activeTenantId() ?? 0;
    }

    /**
     * Changes whenever the trip, or the booking it belongs to, is saved. The
     * page carries the one it was drawn with and the answer carries today's:
     * when they differ the page is behind the trip, and redraws itself.
     */
    public static function version(LimoLeg $leg): string
    {
        $booking = $leg->legable;

        return substr(sha1(implode('|', [
            (int) $leg->id,
            (string) $leg->status,
            $leg->crewKey(),
            self::savedAt($leg),
            $booking instanceof LimoBooking ? self::savedAt($booking) : '',
        ])), 0, 16);
    }

    /** When a record was last saved, to the second. */
    private static function savedAt(Model $record): string
    {
        $at = $record->getAttribute((string) $record->getUpdatedAtColumn());

        return $at instanceof DateTimeInterface ? (string) $at->getTimestamp() : '';
    }
}
