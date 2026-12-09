<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Http\Controllers;

use App\Erp\Tenancy\WorkspaceManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use Modules\WhatsApp\Assistant\StaffAssistant;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Modules\WhatsApp\Models\WhatsAppConfiguration;

use function Illuminate\Support\defer;

/**
 * The WhatsApp staff assistant's webhook, one URL per database:
 *
 *   GET|POST /integrations/whatsapp/{workspace}/webhook
 *
 * Two providers post here in the same (Meta) format:
 *  - Meta directly: signed `X-Hub-Signature-256` with the WhatsApp tab's app
 *    secret, after a GET verify-token handshake;
 *  - Karzoun: signed `X-Karzoun-Signature-256` with the signing secret saved
 *    on the WhatsApp assistant tab. No handshake; when the URL is saved in
 *    Karzoun it posts a signed test event (`object: karzoun`) that only needs
 *    a 2xx back. Karzoun shows the signing secret only AFTER the URL is
 *    saved, so that first test event cannot be checked: see
 *    {@see firstKarzounTest()}.
 *
 * The workspace is in the path because those secrets are per database — the
 * request has to be checked against the RIGHT database's secret before
 * anything is trusted.
 *
 * POST always answers 200 quickly, and the reply is worked out AFTER the
 * response has gone (`defer`): Meta retries anything slow, and a chat turn with
 * the AI can take several seconds. The work still happens in this same PHP
 * worker — the queue only drains once a minute here, far too slow for a chat.
 */
final class AssistantWebhookController
{
    public function __construct(private readonly WorkspaceManager $workspaces)
    {
    }

    public function verify(Request $request, string $workspace): Response
    {
        $this->resolve($workspace);

        return $this->workspaces->runFor((int) $workspace, function () use ($request): Response {
            $expected = (string) WhatsAppConfiguration::current()->webhook_verify_token;

            $mode = $this->param($request, 'hub.mode');
            $token = $this->param($request, 'hub.verify_token');

            if ($expected === '' || $mode !== 'subscribe' || ! hash_equals($expected, $token)) {
                abort(403, 'WhatsApp webhook verification failed.');
            }

            return response($this->param($request, 'hub.challenge'), 200)->header('Content-Type', 'text/plain');
        });
    }

    public function handle(Request $request, StaffAssistant $assistant, string $workspace): JsonResponse
    {
        $this->resolve($workspace);
        $raw = $request->getContent();
        $id = (int) $workspace;

        $messages = $this->workspaces->runFor($id, function () use ($request, $raw): ?array {
            if ($this->firstKarzounTest($raw)) {
                return []; // answered 200, nothing processed
            }

            return $this->signed($request, $raw) ? $this->inbound($raw) : null;
        });

        if ($messages === null) {
            abort(403, 'Invalid WhatsApp webhook signature.');
        }

        if ($messages !== []) {
            defer(function () use ($assistant, $messages, $id): void {
                $this->workspaces->runFor($id, function () use ($assistant, $messages): void {
                    foreach ($messages as $message) {
                        $assistant->handle($message['from'], $message['id'], $message['type'], $message['text']);
                    }
                });
            });
        }

        return response()->json(['received' => true]);
    }

    /**
     * Karzoun's test event while Karzoun is the chosen provider and no signing
     * secret is saved yet. It is answered 200 unchecked, because Karzoun
     * saves the URL (and only then shows the secret) on a 2xx. Nothing in it
     * is processed, so a forged one gains nothing; once a secret is saved,
     * test events are checked like everything else.
     */
    private function firstKarzounTest(string $raw): bool
    {
        $config = AssistantConfiguration::current();
        $secret = $config->karzoun_webhook_secret;
        if (! $config->usesKarzoun() || (is_string($secret) && trim($secret) !== '')) {
            return false;
        }

        $payload = json_decode($raw, true);

        return is_array($payload)
            && ($payload['object'] ?? null) === 'karzoun'
            && ($payload['event'] ?? null) === 'webhook.test'
            && ! array_key_exists('entry', $payload);
    }

    /**
     * Checked against the secret of whichever provider signed it. Karzoun
     * also sends `-Previous` for 24 hours after its secret is changed, so a
     * request still matches while the new secret is being entered here.
     */
    private function signed(Request $request, string $raw): bool
    {
        $karzoun = $request->header('X-Karzoun-Signature-256');
        if (is_string($karzoun)) {
            $secret = AssistantConfiguration::current()->karzoun_webhook_secret;
            $secret = is_string($secret) ? trim($secret) : '';
            if ($secret === '') {
                return false;
            }

            $expected = 'sha256=' . hash_hmac('sha256', $raw, $secret);
            $previous = $request->header('X-Karzoun-Signature-256-Previous');

            return hash_equals($expected, $karzoun) || (is_string($previous) && hash_equals($expected, $previous));
        }

        $secret = (string) WhatsAppConfiguration::current()->app_secret;
        $header = $request->header('X-Hub-Signature-256');

        return $secret !== '' && is_string($header) && hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $header);
    }

    /**
     * An unknown or deleted database must never fall through to Main — the
     * same rule the pricing API follows.
     */
    private function resolve(string $workspace): void
    {
        if (Schema::hasTable('workspaces') && $this->workspaces->find((int) $workspace) === null) {
            abort(404);
        }
    }

    /**
     * The inbound messages in a Meta payload (status callbacks are ignored).
     *
     * @return list<array{from: string, id: string, type: string, text: string}>
     */
    private function inbound(string $raw): array
    {
        $payload = json_decode($raw, true);
        if (! is_array($payload) || ! is_array($payload['entry'] ?? null)) {
            return [];
        }

        $out = [];
        foreach ($payload['entry'] as $entry) {
            foreach ((is_array($entry) && is_array($entry['changes'] ?? null)) ? $entry['changes'] : [] as $change) {
                $value = is_array($change) && is_array($change['value'] ?? null) ? $change['value'] : [];
                foreach (is_array($value['messages'] ?? null) ? $value['messages'] : [] as $message) {
                    if (! is_array($message)) {
                        continue;
                    }

                    $type = is_string($message['type'] ?? null) ? $message['type'] : '';
                    $text = '';
                    if ($type === 'text' && is_array($message['text'] ?? null) && is_string($message['text']['body'] ?? null)) {
                        $text = $message['text']['body'];
                    } elseif ($type === 'button' && is_array($message['button'] ?? null) && is_string($message['button']['text'] ?? null)) {
                        $type = 'text';
                        $text = $message['button']['text'];
                    }

                    $from = is_string($message['from'] ?? null) ? $message['from'] : '';
                    if ($from === '') {
                        // A sender with a WhatsApp username can arrive without a
                        // phone number; staff are matched by number, so there is
                        // no one to answer.
                        Log::info('WhatsApp assistant: message without a phone number ignored');

                        continue;
                    }

                    $out[] = [
                        'from' => $from,
                        'id' => is_string($message['id'] ?? null) ? $message['id'] : '',
                        'type' => $type,
                        'text' => $text,
                    ];
                }
            }
        }

        return $out;
    }

    private function param(Request $request, string $dotted): string
    {
        $value = $request->query($dotted, $request->query(str_replace('.', '_', $dotted)));

        return is_string($value) ? $value : '';
    }
}
