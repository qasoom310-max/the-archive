<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Erp\Tenancy\WorkspaceManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\AbdullahWeb\WebChat;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Support\PortalSignature;
use Throwable;

/**
 * Abdullah's website chat. The visitor's browser talks to the Wanaan
 * WordPress plugin, which signs each request with the shared portal secret
 * (path-bound, like the pricing API) and passes the visitor's address on —
 * so no secret ever sits in a browser. Same workspace rules as the pricing
 * API: an unknown workspace never falls through to another database.
 *
 * Body: {"token": "...", "message": "...", "after": 123, "visitor": "ip"}.
 * An empty message just fetches new lines (the payment link after approval).
 */
final class AbdullahWebChatController
{
    public function __invoke(Request $request, WorkspaceManager $workspaces, string $ws): JsonResponse
    {
        if (! ctype_digit($ws) || (Schema::hasTable('workspaces') && $workspaces->find((int) $ws) === null)) {
            return $this->unauthorized();
        }

        try {
            /** @var JsonResponse $response */
            $response = $workspaces->runFor((int) $ws, fn (): JsonResponse => $this->respond($request));

            return $response;
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'unavailable'], 503);
        }
    }

    private function respond(Request $request): JsonResponse
    {
        if (! Schema::hasTable('limo_portal_configuration') || ! Schema::hasTable('abdullah_web_chats')) {
            return $this->unauthorized();
        }

        $secret = (string) LimoPortalConfiguration::current()->shared_secret;
        if ($secret === '' || ! PortalSignature::verifyRequest(
            $request->getMethod(),
            '/' . ltrim($request->getPathInfo(), '/'),
            $request->getContent(),
            (string) $request->header(PortalSignature::TIMESTAMP_HEADER, ''),
            (string) $request->header(PortalSignature::SIGNATURE_HEADER, ''),
            $secret,
        )) {
            return $this->unauthorized();
        }

        $data = json_decode($request->getContent(), true);
        if (! is_array($data)) {
            return response()->json(['error' => 'bad request'], 422);
        }

        $token = is_string($data['token'] ?? null) ? mb_substr($data['token'], 0, 64) : '';
        $message = is_string($data['message'] ?? null) ? $data['message'] : '';
        $after = is_numeric($data['after'] ?? null) ? max(0, (int) $data['after']) : 0;
        $visitor = is_string($data['visitor'] ?? null) ? mb_substr($data['visitor'], 0, 64) : '';

        // Per visitor: a person types far slower than this.
        if (trim($message) !== '' && $visitor !== '') {
            $key = 'abdullah-web:' . hash('sha256', $visitor);
            if (RateLimiter::tooManyAttempts($key, 20)) {
                return response()->json(['busy' => true, 'token' => $token, 'status' => 'slow_down', 'messages' => []], 429);
            }
            RateLimiter::hit($key, 60);
        }

        return response()->json(app(WebChat::class)->handle($token, $message, $visitor, $after), 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json(['error' => 'unauthorized'], 401);
    }
}
