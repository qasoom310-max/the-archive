<?php

declare(strict_types=1);

namespace App\Erp\Push;

use App\Models\PushSubscription;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

final class WebPushSender implements PushSender
{
    public function __construct(private readonly PushKeys $keys) {}

    public function send(array $messages): array
    {
        if ($messages === []) {
            return [];
        }

        $keys = $this->keys->get();
        $from = config('mail.from.address');
        $subject = is_string($from) && $from !== '' ? 'mailto:' . $from : (string) config('app.url');

        $push = new WebPush(['VAPID' => ['subject' => $subject, 'publicKey' => $keys['public'], 'privateKey' => $keys['private']]], ['TTL' => 3600, 'urgency' => 'high']);

        foreach ($messages as $message) {
            $sub = $message['subscription'];
            $push->queueNotification(
                new Subscription($sub->endpoint, $sub->public_key, $sub->auth_token, ContentEncoding::aes128gcm),
                (string) json_encode($message['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            );
        }

        $gone = [];
        try {
            foreach ($push->flush() as $report) {
                $status = $report->getResponse()?->getStatusCode();
                // Gone (404/410), or made with a key we no longer sign with (401/403).
                if ($report->isSubscriptionExpired() || in_array($status, [401, 403], true)) {
                    $gone[] = PushSubscription::hashOf($report->getEndpoint());
                } elseif (! $report->isSuccess()) {
                    Log::warning('Pop-up notification not delivered', ['reason' => $report->getReason()]);
                }
            }
        } catch (Throwable $e) {
            Log::warning('Pop-up notifications failed', ['error' => $e->getMessage()]);
        }

        return $gone;
    }
}
