<?php

declare(strict_types=1);

namespace App\Erp\Mail;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Message;

/**
 * Sends email through Microsoft 365's own mail API (Microsoft Graph) as an
 * approved app, instead of signing in to SMTP with the mailbox password.
 *
 * Microsoft refuses password sign-in to SMTP on most accounts (security
 * defaults, sign-in codes, accounts run through a reseller), and is switching
 * it off for everyone. An app signs in with its own ID and secret, so none of
 * that applies.
 *
 * The whole message is sent as it was built (MIME), so attachments, the logo
 * picture and the tracking dot arrive exactly as they would over SMTP.
 */
final class MicrosoftGraphTransport extends AbstractTransport
{
    /** Microsoft refuses a request over 4 MB; MIME is sent base64, a third larger. */
    public const MAX_BYTES = 4 * 1024 * 1024;

    private ?string $token = null;

    private int $tokenExpiresAt = 0;

    public function __construct(
        private readonly HttpFactory $http,
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $mailbox,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'microsoft-graph://' . $this->mailbox;
    }

    protected function doSend(SentMessage $message): void
    {
        $body = base64_encode($this->mime($message));

        if (strlen($body) > self::MAX_BYTES) {
            throw new TransportException('Microsoft refused the email: it is larger than 4 MB with its attachments.');
        }

        $response = $this->http
            ->withToken($this->token())
            ->withBody($body, 'text/plain')
            ->timeout(20)
            ->post('https://graph.microsoft.com/v1.0/users/' . rawurlencode($this->mailbox) . '/sendMail');

        if ($response->status() !== 202) {
            throw new TransportException('Microsoft refused the email: ' . self::reason($response));
        }

        $message->appendDebug('< Microsoft accepted the email (202), sent from ' . $this->mailbox . "\n");
    }

    /**
     * The message as built, with a Bcc line put back: Symfony takes Bcc out of
     * the message (it travels in the envelope over SMTP), but Microsoft reads
     * the recipients from the message itself.
     */
    private function mime(SentMessage $sent): string
    {
        $raw = $sent->getMessage()->toString();
        $original = $sent->getOriginalMessage();

        $shown = [];
        if ($original instanceof Message) {
            foreach (['To', 'Cc'] as $name) {
                $header = $original->getHeaders()->get($name);
                foreach ($header instanceof \Symfony\Component\Mime\Header\MailboxListHeader ? $header->getAddresses() : [] as $address) {
                    $shown[strtolower($address->getAddress())] = true;
                }
            }
        }

        $hidden = array_filter(
            $sent->getEnvelope()->getRecipients(),
            static fn (Address $address): bool => ! isset($shown[strtolower($address->getAddress())]),
        );

        if ($hidden === []) {
            return $raw;
        }

        return 'Bcc: ' . implode(', ', array_map(static fn (Address $a): string => $a->getAddress(), $hidden)) . "\r\n" . $raw;
    }

    /** A token for the app, kept in memory only and reused until near expiry. */
    private function token(): string
    {
        if ($this->token !== null && time() < $this->tokenExpiresAt) {
            return $this->token;
        }

        $response = $this->http->asForm()->timeout(15)->post(
            'https://login.microsoftonline.com/' . rawurlencode($this->tenantId) . '/oauth2/v2.0/token',
            [
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'scope' => 'https://graph.microsoft.com/.default',
            ],
        );

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new TransportException('Microsoft refused the app sign-in: ' . self::reason($response));
        }

        $this->token = $token;
        $this->tokenExpiresAt = time() + max(60, (int) $response->json('expires_in', 3600) - 300);

        return $token;
    }

    /** Microsoft's own words, never what we sent (which carries the secret). */
    private static function reason(Response $response): string
    {
        $code = $response->json('error.code') ?? $response->json('error');
        $text = $response->json('error.message') ?? $response->json('error_description');

        $parts = array_filter([
            'HTTP ' . $response->status(),
            is_string($code) ? $code : null,
            is_string($text) ? strtok($text, "\r\n") : null,
        ]);

        return mb_substr(implode(': ', $parts), 0, 400);
    }
}
