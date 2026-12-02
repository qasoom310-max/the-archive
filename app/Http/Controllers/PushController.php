<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Erp\Push\PushKeys;
use App\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Turn pop-up notifications on/off for the computer the person is using. */
final class PushController
{
    public function key(PushKeys $keys): JsonResponse
    {
        return response()->json(['key' => $keys->publicKey()]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'url:https', 'max:2000'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ]);

        $userId = (int) Auth::id();
        $hash = PushSubscription::hashOf($data['endpoint']);

        PushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => $hash],
            [
                'user_id' => $userId,
                'endpoint' => $data['endpoint'],
                'public_key' => $data['keys']['p256dh'],
                'auth_token' => $data['keys']['auth'],
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ],
        );

        // Start from "everything already seen" if this person had no computer on before.
        if (PushSubscription::query()->where('user_id', $userId)->count() === 1) {
            DB::table('push_alert_states')->where('user_id', $userId)->delete();
        }

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);

        PushSubscription::query()
            ->where('endpoint_hash', PushSubscription::hashOf($data['endpoint']))
            ->where('user_id', (int) Auth::id())
            ->delete();

        return response()->json(['ok' => true]);
    }
}
