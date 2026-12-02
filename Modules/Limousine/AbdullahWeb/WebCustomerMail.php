<?php

declare(strict_types=1);

namespace Modules\Limousine\AbdullahWeb;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To a website customer who left the chat: their approved booking and the
 * Tap link to pay, in Arabic or English.
 */
final class WebCustomerMail extends Mailable
{
    use Queueable;

    /**
     * @param  list<string>  $trips
     */
    public function __construct(
        public string $language,
        public string $name,
        public string $reference,
        public array $trips,
        public string $amount,
        public string $link,
        public string $whatsapp,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->language === 'ar'
            ? 'حجزك مع وانان ' . $this->reference . ' — رابط الدفع'
            : 'Your Wanaan booking ' . $this->reference . ' — payment link');
    }

    public function content(): Content
    {
        return new Content(view: 'limousine::mail.abdullah-web-customer', with: [
            'rtl' => $this->language === 'ar',
            'name' => $this->name,
            'reference' => $this->reference,
            'trips' => $this->trips,
            'amount' => $this->amount,
            'link' => $this->link,
            'whatsapp' => $this->whatsapp,
        ]);
    }
}
