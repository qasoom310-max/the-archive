<?php

declare(strict_types=1);

namespace App\Livewire\Settings;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Mail\SystemSender;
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

    /** @var array{ok: bool, summary: string, lines: list<string>}|null */
    #[Locked]
    public ?array $result = null;

    public function mount(): void
    {
        $this->guard();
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
            'host' => (string) config('mail.mailers.smtp.host'),
            'port' => (string) config('mail.mailers.smtp.port'),
            'mailbox' => (string) config('mail.mailers.smtp.username'),
            'from' => (string) config('mail.from.address'),
            'delivers' => SystemSender::delivers(),
        ]);
    }

    private function guard(): void
    {
        $user = Auth::user();

        abort_unless($user instanceof User && $user->isSuperAdmin(), 403);
    }
}
