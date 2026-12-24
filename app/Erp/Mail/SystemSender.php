<?php

declare(strict_types=1);

namespace App\Erp\Mail;

/**
 * The sender of the system's own emails: reset links, a new user's password,
 * an admin's confirmation code.
 *
 * Customer emails carry the From address typed in Settings. These do not: they
 * go out under the server's default sender (MAIL_FROM_ADDRESS). When that was
 * never set, or names another domain than the mailbox the server signs in to,
 * the mail server still takes the message and Gmail then refuses it for failing
 * the sender check. Nobody sees the refusal: the page says "Check your email",
 * and nothing arrives, not even in Spam.
 */
final class SystemSender
{
    /** Laravel's placeholders, which no real server should send as. */
    private const PLACEHOLDER_ADDRESS = 'hello@example.com';

    private const PLACEHOLDER_NAMES = ['', 'Example', 'Laravel'];

    /**
     * Send as the mailbox the server signs in to, unless the default sender is
     * already an address on that mailbox's own domain (an alias somebody chose).
     */
    public static function align(): void
    {
        self::useOwnersMailbox();

        $mailbox = trim((string) config('mail.mailers.smtp.username'));

        if (filter_var($mailbox, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        $from = trim((string) config('mail.from.address'));

        if ($from === ''
            || strcasecmp($from, self::PLACEHOLDER_ADDRESS) === 0
            || strcasecmp(self::domain($from), self::domain($mailbox)) !== 0) {
            config(['mail.from.address' => $mailbox]);
        }

        if (in_array(trim((string) config('mail.from.name')), self::PLACEHOLDER_NAMES, true)) {
            config(['mail.from.name' => (string) config('app.name')]);
        }
    }

    /**
     * Send through the mailbox the owner typed in Settings, when there is one
     * and it is switched on. It replaces what the server's settings file says.
     * Never stops the system from starting: with no table yet, or a password
     * that can no longer be read, the settings file decides as before.
     */
    public static function useOwnersMailbox(): void
    {
        try {
            $mailbox = \App\Models\MailServerConfiguration::current();

            if (! $mailbox->isInUse()) {
                return;
            }

            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp.url' => null,
                'mail.mailers.smtp.scheme' => null,
                'mail.mailers.smtp.host' => trim((string) $mailbox->host),
                'mail.mailers.smtp.port' => $mailbox->port,
                'mail.mailers.smtp.username' => trim((string) $mailbox->username),
                'mail.mailers.smtp.password' => (string) $mailbox->password,
                // A wrong server name must fail in seconds, not hang a Save.
                'mail.mailers.smtp.timeout' => 15,
            ]);
        } catch (\Throwable) {
            // Not migrated yet, no database, or an unreadable password.
        }
    }

    /**
     * False when the server only writes emails to a file (or keeps them in
     * memory) instead of sending them, which looks like success from inside.
     */
    public static function delivers(): bool
    {
        return ! in_array((string) config('mail.default'), ['log', 'array'], true);
    }

    private static function domain(string $address): string
    {
        return (string) substr((string) strrchr($address, '@'), 1);
    }
}
