<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Erp\Mail\EmailTracking;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * What a customer's mail program asks the ERP for: the hidden picture of an
 * email (it was opened) and the way on from its button (it was pressed).
 * See {@see EmailTracking}.
 */
final class EmailTrackController
{
    /** A transparent 1×1 GIF. */
    private const DOT = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public function __construct(private readonly EmailTracking $tracking) {}

    /**
     * Always the same dot, whatever the token: nobody can learn from the
     * answer whether an email exists. Never kept by a browser or a proxy, so
     * a second look asks again.
     */
    public function seen(Request $request, string $ws, string $token): Response
    {
        if ($request->isMethod('GET')) {
            try {
                $this->tracking->opened((int) $ws, $token);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return response((string) base64_decode(self::DOT, true), 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /**
     * On to where the email's own button was pointing. The address comes from
     * what was saved when the email was sent, never from the request, so this
     * cannot be used to send anyone anywhere else.
     */
    public function go(Request $request, string $ws, string $token): RedirectResponse
    {
        $url = $this->tracking->pressed((int) $ws, $token, $request->isMethod('GET'));

        abort_if($url === null, 404);

        return redirect()->away($url);
    }
}
