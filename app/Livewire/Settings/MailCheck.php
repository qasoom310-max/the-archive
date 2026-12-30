<?php

declare(strict_types=1);

namespace App\Livewire\Settings;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Mail\SystemSender;
use App\Models\MailServerConfiguration;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * "Does email leave this server?" — for the owner, on Settings → Users.
 *
 * A reset link or a new user's password can be accepted by the mail server
 * and still never arrive. Every screen then says "sent", so the only way to
 * know more is to see how the server is set up and what the mail server
 * answered. This shows both, with no password and nothing the system sent us.
 */
final class MailCheck extends Component
{
    public string $to = '';

    public string $host = '';

    public string $port = '587';

    public string $username = '';

    /** Write-only: never filled from what is stored. Blank on save keeps it. */
    public string $password = '';

    public bool $enabled = false;

    /** smtp | microsoft */
    public string $provider = MailServerConfiguration::SMTP;

    public string $tenantId = '';

    public string $clientId = '';

    /** Write-only, like the password. Blank on save keeps it. */
    public string $clientSecret = '';

    public string $secretExpiresOn = '';

    /** @var array{ok: bool, summary: string, lines: list<string>}|null */
    #[Locked]
    public ?array $result = null;

    public function mount(): void
    {
        $this->guard();

        try {
            $mailbox = MailServerConfiguration::current();
            $this->host = (string) $mailbox->host;
            $this->port = (string) $mailbox->port;
            $this->username = (string) $mailbox->username;
            $this->enabled = (bool) $mailbox->enabled;
            $this->provider = $mailbox->usesMicrosoft() ? MailServerConfiguration::MICROSOFT : MailServerConfiguration::SMTP;
            $this->tenantId = (string) $mailbox->ms_tenant_id;
            $this->clientId = (string) $mailbox->ms_client_id;
            $this->secretExpiresOn = $mailbox->ms_secret_expires_on?->toDateString() ?? '';
        } catch (Throwable) {
            // The table arrives with the next update; the box still shows.
        }
    }

    /** Save the mailbox the system sends through. */
    public function saveMailbox(): void
    {
        $this->guard();

        if ($this->provider === MailServerConfiguration::MICROSOFT) {
            $this->saveMicrosoft();

            return;
        }

        $this->validate([
            'host' => ['required', 'string', 'max:190', 'regex:/^[A-Za-z0-9.-]+$/'],
            'port' => 'required|integer|in:25,465,587,2525',
            'username' => 'required|email|max:190',
            'password' => 'nullable|string|max:500',
        ]);

        $mailbox = MailServerConfiguration::current();
        $mailbox->host = strtolower(trim($this->host));
        $mailbox->port = (int) $this->port;
        $mailbox->username = trim($this->username);
        if ($this->password !== '') {
            $mailbox->password = $this->password;
        }
        $mailbox->enabled = $this->enabled;
        $mailbox->provider = MailServerConfiguration::SMTP;

        if ($mailbox->enabled && ! $mailbox->isComplete()) {
            $this->addError('password', __('Type the mailbox password before switching this on.'));

            return;
        }

        $this->store($mailbox, 'through ' . $mailbox->host . ':' . $mailbox->port);
    }

    /** Save the Microsoft 365 app the system sends through (no password). */
    private function saveMicrosoft(): void
    {
        $guid = 'regex:/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';
        $this->validate([
            'tenantId' => ['required', 'string', 'max:190', 'regex:/^[A-Za-z0-9.-]+$/'],
            'clientId' => ['required', 'string', $guid],
            'clientSecret' => 'nullable|string|max:500',
            'secretExpiresOn' => 'nullable|date',
            'username' => 'required|email|max:190',
        ], [], [
            'tenantId' => __('Directory (tenant) ID'),
            'clientId' => __('Application (client) ID'),
            'clientSecret' => __('Client secret value'),
            'username' => __('Mailbox address'),
        ]);

        $mailbox = MailServerConfiguration::current();
        $mailbox->provider = MailServerConfiguration::MICROSOFT;
        $mailbox->ms_tenant_id = trim($this->tenantId);
        $mailbox->ms_client_id = strtolower(trim($this->clientId));
        if (trim($this->clientSecret) !== '') {
            $mailbox->ms_client_secret = trim($this->clientSecret);
        }
        $mailbox->setAttribute('ms_secret_expires_on', $this->secretExpiresOn !== '' ? $this->secretExpiresOn : null);
        $mailbox->username = trim($this->username);
        $mailbox->enabled = $this->enabled;

        if ($mailbox->enabled && ! $mailbox->isComplete()) {
            $this->addError('clientSecret', __('Type the client secret value before switching this on.'));

            return;
        }

        $this->store($mailbox, 'through Microsoft 365');
    }

    private function store(MailServerConfiguration $mailbox, string $how): void
    {
        $mailbox->save();
        $this->clientSecret = '';
        $this->password = '';
        $this->result = null;

        // Take effect for the test email in this same visit.
        if ($mailbox->isInUse()) {
            SystemSender::align();
            Mail::purge('smtp');
            Mail::purge('microsoft');
        }

        app(ActivityLogger::class)->log(
            'settings_updated',
            'Email',
            $mailbox->enabled
                ? 'Sending mailbox set: ' . $mailbox->username . ' ' . $how
                : 'Sending mailbox switched off',
        );

        session()->flash('mailbox_saved', $mailbox->enabled
            ? __('Saved. The system now sends through this mailbox. Send a test email below.')
            : __('Saved. This mailbox is switched off, so the server settings are used.'));
    }

    public function send(): void
    {
        $this->guard();
        $this->validate(['to' => 'required|email|max:200']);

        $key = 'mail-check:' . (string) Auth::id();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('to', __('Too many attempts. Try again in :seconds s.', ['seconds' => RateLimiter::availableIn($key)]));

            return;
        }
        RateLimiter::hit($key, 600);

        $to = trim($this->to);

        if (! SystemSender::delivers()) {
            $this->result = [
                'ok' => false,
                'summary' => __('This server is set to send no email at all. Emails are only written to a file. MAIL_MAILER must be "smtp" in the server settings file.'),
                'lines' => [],
            ];

            return;
        }

        try {
            $sent = Mail::raw(
                'This is a test message from ' . (string) config('app.name') . ', sent ' . now()->toDateTimeString() . '. If it arrived, email from this system is working.',
                static function (Message $message) use ($to): void {
                    $message->to($to)->subject('Email check');
                },
            );
        } catch (Throwable $e) {
            report($e);

            $this->result = [
                'ok' => false,
                'summary' => __('The mail server refused the email.'),
                'lines' => [mb_substr($e->getMessage(), 0, 600)],
            ];

            return;
        }

        $this->result = [
            'ok' => true,
            'summary' => __('The mail server accepted the email for :email. If it does not arrive in a few minutes, open the mailbox it was sent from and look for a "delivery failed" reply.', ['email' => $to]),
            'lines' => self::serverAnswers($sent?->getSymfonySentMessage()->getDebug() ?? ''),
        ];

        app(ActivityLogger::class)->log('settings_updated', $to, 'Email check sent');
    }

    /**
     * Only what the mail server SAID, never what we sent it: our side of the
     * conversation carries the mailbox password.
     *
     * @return list<string>
     */
    public static function serverAnswers(string $debug): array
    {
        $answers = [];

        foreach (preg_split('/\R/', $debug) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '< ')) {
                $answers[] = mb_substr(substr($line, 2), 0, 300);
            }
        }

        return array_slice($answers, -6);
    }

    public function render(): View
    {
        return view('livewire.settings.mail-check', [
            'mailer' => (string) config('mail.default'),
            // Not "host" / "port": a view value named like a public property
            // is replaced by the property (the form's boxes).
            'serverHost' => (string) config('mail.mailers.smtp.host'),
            'serverPort' => (string) config('mail.mailers.smtp.port'),
            'mailbox' => SystemSender::sendingMailbox(),
            'usesMicrosoft' => config('mail.default') === 'microsoft',
            'hasSecret' => $this->storedSecret(),
            'secretDaysLeft' => $this->secretDaysLeft(),
            'from' => (string) config('mail.from.address'),
            'delivers' => SystemSender::delivers(),
            'hasPassword' => $this->storedPassword(),
        ]);
    }

    private function storedSecret(): bool
    {
        try {
            return (string) MailServerConfiguration::current()->getRawOriginal('ms_client_secret') !== '';
        } catch (Throwable) {
            return false;
        }
    }

    /** Days until the Microsoft secret stops working; null when no date is known. */
    private function secretDaysLeft(): ?int
    {
        if ($this->provider !== MailServerConfiguration::MICROSOFT || $this->secretExpiresOn === '') {
            return null;
        }

        try {
            return (int) now()->startOfDay()->diffInDays(\Illuminate\Support\Carbon::parse($this->secretExpiresOn)->startOfDay(), false);
        } catch (Throwable) {
            return null;
        }
    }

    private function storedPassword(): bool
    {
        try {
            return (string) MailServerConfiguration::current()->getRawOriginal('password') !== '';
        } catch (Throwable) {
            return false;
        }
    }

    private function guard(): void
    {
        $user = Auth::user();

        abort_unless($user instanceof User && $user->isSuperAdmin(), 403);
    }
}
