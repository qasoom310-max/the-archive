<?php

declare(strict_types=1);

namespace Modules\Limousine\AbdullahWeb;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Abdullah to the team about a website chat: a short summary of what the
 * customer wants (never the whole chat — owner's rule) and the facts.
 */
final class WebTeamMail extends Mailable
{
    use Queueable;

    /**
     * @param  array<string, string>  $facts
     */
    public function __construct(
        public string $subjectLine,
        public string $intro,
        public string $summary,
        public array $facts,
        public string $url = '',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'limousine::mail.abdullah-web-team', with: [
            'intro' => $this->intro,
            'summary' => $this->summary,
            'facts' => array_filter($this->facts, static fn (string $v): bool => trim($v) !== ''),
            'url' => $this->url,
        ]);
    }
}
