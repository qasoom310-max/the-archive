<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Erp\Push\PushKeys;
use App\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Pop-up notifications for the computer the person is using, in the database
 * they are in. A browser has one push address for the whole site; each database
 * keeps its own record of who receives on it.
 */
final class PushController
{
    /** Real browser push services only — the server posts to this address. */
    private const PUSH_HOSTS = [
        'fcm.googleapis.com',                 // Chrome, Edge (Chromium), Android
        'updates.push.services.mozilla.com',  // Firefox
        'web.push.apple.com',                 // Safari
        '.notify.windows.com',                // Edge legacy / Windows
        '.push.apple.com',
    ];

    public function key(PushKeys $keys): JsonResponse
    {
        return response()->json(['key' => $keys->publicKey()]);
    }

    /**
     * Is this browser registered for the signed-in person here? If it is
     * registered for SOMEONE ELSE (they signed out, or were signed out for being
     * idle, and another person signed in), that registration is removed: their
     * alerts must not keep popping up on this computer.
     */
    public function status(Request $request, PushKeys $keys): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);
        $row = PushSubscription::query()->where('endpoint_hash', PushSubscription::hashOf($data['endpoint']))->first();

        if ($row !== null && $row->user_id !== (int) Auth::id()) {
            $row->delete();
            $row = null;
        }

        // The key lets the browser spot an address made with an older key.
        return response()->json(['registered' => $row !== null, 'key' => $keys->publicKey()]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'url:https', 'max:2000', function (string $attr, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! self::isPushService($value)) {
                    $fail(__('This is not a browser push address.'));
                }
            }],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ]);

        $userId = (int) Auth::id();
        $hadOne = PushSubscription::query()->where('user_id', $userId)->exists();

        PushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => PushSubscription::hashOf($data['endpoint'])],
            [
                'user_id' => $userId,
                'endpoint' => $data['endpoint'],
                'public_key' => $data['keys']['p256dh'],
                'auth_token' => $data['keys']['auth'],
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ],
        );

        // First computer for this person: start from "everything already seen".
        if (! $hadOne) {
            DB::table('push_alert_states')->where('user_id', $userId)->delete();
        }

        return response()->json(['ok' => true]);
    }

    /** Stop pop-ups for this person on this computer, in this database. */
    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);

        PushSubscription::query()
            ->where('endpoint_hash', PushSubscription::hashOf($data['endpoint']))
            ->where('user_id', (int) Auth::id())
            ->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * A pop-up was clicked: enter the database it came from (with the same
     * access check as choosing a database), then land on its page.
     */
    public function open(Request $request, int $workspace): RedirectResponse
    {
        $to = (string) $request->query('to', '/');
        // Only a plain path on this site: starts with one "/", no host, no
        // scheme, no backslash tricks ("//evil.com", "/\\evil.com").
        $isLocal = str_starts_with($to, '/')
            && ! str_starts_with($to, '//')
            && ! str_contains($to, '\\')
            && parse_url($to, PHP_URL_HOST) === null
            && parse_url($to, PHP_URL_SCHEME) === null;
        $safe = $isLocal ? $to : '/';

        redirect()->setIntendedUrl(url($safe));

        return redirect()->route('workspaces.enter', ['workspace' => $workspace]);
    }

    public static function isPushService(string $endpoint): bool
    {
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        foreach (self::PUSH_HOSTS as $allowed) {
            if (str_starts_with($allowed, '.') ? str_ends_with($host, $allowed) : $host === $allowed) {
                return true;
            }
        }

        return false;
    }
}
