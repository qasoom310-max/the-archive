<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Assistant;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Log;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Modules\WhatsApp\Models\WhatsAppConfiguration;
use Throwable;

/**
 * Replies to a staff member inside their open 24-hour window: free-form text
 * and PDF documents. No templates are needed, because staff always write
 * first.
 *
 * Two providers carry the same messages: Meta's Cloud API directly (the
 * WhatsApp tab's credentials), or Karzoun (`https://waba.karzoun.chat`,
 * chosen on the WhatsApp assistant tab). Karzoun takes Meta's exact request
 * bodies; only the address and the key header differ, and its key already
 * names the phone number, so no phone number id is sent.
 *
 * Sent SYNCHRONOUSLY, not through the queue — the queue only drains once a
 * minute on this host, which is far too slow for a chat. Never throws: a
 * failed send is logged and reported as false.
 */
final class WhatsAppMessenger implements ReplySink
{
    use RecordsOutboundMessages;

    private const TIMEOUT_SECONDS = 15;

    public function __construct(private readonly HttpFactory $http)
    {
    }

    public function sendText(string $to, string $body, ?int $conversationId = null): bool
    {
        $sent = $this->post([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => true, 'body' => mb_substr($body, 0, 4000)],
        ]);

        $this->record($conversationId, 'text', $body);

        return $sent;
    }

    /**
     * Upload a PDF to the provider's media store, then send it as a document.
     * The file is never put on a public URL.
     */
    public function sendDocument(string $to, string $pdf, string $filename, string $caption, ?int $conversationId = null): bool
    {
        $client = $this->client();
        if ($client === null) {
            $this->record($conversationId, 'document', '[failed] ' . $filename);

            return false;
        }

        try {
            $upload = $client['request']
                ->attach('file', $pdf, $filename, ['Content-Type' => 'application/pdf'])
                ->post($client['base'] . '/media', [
                    'messaging_product' => 'whatsapp',
                    'type' => 'application/pdf',
                ]);

            $mediaId = $upload->successful() ? (string) $upload->json('id', '') : '';
            if ($mediaId === '') {
                Log::warning('WhatsApp assistant: media upload failed', ['provider' => $client['provider'], 'status' => $upload->status(), 'body' => $upload->body()]);
                $this->record($conversationId, 'document', '[failed] ' . $filename);

                return false;
            }
        } catch (Throwable $e) {
            Log::warning('WhatsApp assistant: media upload error', ['provider' => $client['provider'], 'error' => $e->getMessage()]);
            $this->record($conversationId, 'document', '[failed] ' . $filename);

            return false;
        }

        $sent = $this->post([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'document',
            'document' => ['id' => $mediaId, 'filename' => $filename, 'caption' => $caption],
        ]);

        $this->record($conversationId, 'document', $filename);

        return $sent;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function post(array $payload): bool
    {
        $client = $this->client();
        if ($client === null) {
            return false;
        }

        try {
            $response = $client['request']->post($client['base'] . '/messages', $payload);

            if (! $response->successful()) {
                // Karzoun answers 402 when its wallet can't cover the send.
                Log::warning('WhatsApp assistant: send failed', ['provider' => $client['provider'], 'status' => $response->status(), 'body' => $response->body()]);
            }

            return $response->successful();
        } catch (Throwable $e) {
            Log::warning('WhatsApp assistant: send error', ['provider' => $client['provider'], 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * The address and authenticated request for the chosen provider, or null
     * (logged) when its credentials are not set.
     *
     * @return array{provider: string, base: string, request: PendingRequest}|null
     */
    private function client(): ?array
    {
        $assistant = AssistantConfiguration::current();

        if ($assistant->usesKarzoun()) {
            $key = trim((string) $assistant->karzoun_api_key);
            if ($key === '') {
                Log::warning('WhatsApp assistant: the Karzoun API key is not set');

                return null;
            }

            return [
                'provider' => AssistantConfiguration::PROVIDER_KARZOUN,
                'base' => AssistantConfiguration::KARZOUN_BASE,
                'request' => $this->http->timeout(self::TIMEOUT_SECONDS)->withHeaders(['Karzoun-API-Key' => $key]),
            ];
        }

        $config = WhatsAppConfiguration::current();
        if ((string) $config->phone_number_id === '' || (string) $config->access_token === '') {
            Log::warning('WhatsApp assistant: Meta credentials are not set');

            return null;
        }

        $version = (string) $config->api_version !== '' ? (string) $config->api_version : 'v21.0';

        return [
            'provider' => AssistantConfiguration::PROVIDER_META,
            'base' => sprintf('https://graph.facebook.com/%s/%s', $version, (string) $config->phone_number_id),
            'request' => $this->http->timeout(self::TIMEOUT_SECONDS)->withToken((string) $config->access_token),
        ];
    }
}
