<?php

declare(strict_types=1);

namespace Modules\Limousine\Mail;

use App\Erp\Mail\CustomerDocument;
use App\Erp\Views\ValueFormat;
use App\Mail\Concerns\UsesCustomerLayout;
use Illuminate\Bus\Queueable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Everything a customer holds in coupons, as one balance, sent to them with
 * the paper attached (2026-12-24). It goes out from the Coupons page, and
 * after a booking used some of the balance, so the customer's copy shows what
 * is left. The wording is the "Coupon balance" template on Settings → Customer
 * emails.
 *
 * The figures are handed in already worked out: a mail that read the coupons
 * itself could show a different balance from the paper attached to it.
 */
final class CouponBalanceMail extends Mailable
{
    use Queueable;
    use SerializesModels;
    use UsesCustomerLayout;

    public function __construct(
        public string $customerName,
        public float $balance,
        /** The last day in words: a date, "No limit", or empty when nothing is left. */
        public string $lastDay,
        public bool $noLimit,
        /** Raw PDF bytes, attached as the customer's paper. */
        public string $pdf,
        public string $filename,
        /** The record the email is followed under (Opened / Link pressed). */
        public ?Model $about = null,
    ) {
        $this->locale('en');
    }

    public function document(): CustomerDocument
    {
        $value = ValueFormat::money($this->balance);

        $lines = ['Your coupon balance'];
        if ($this->noLimit) {
            $lines[] = 'No last day';
        } elseif ($this->lastDay !== '') {
            $lines[] = 'Valid until ' . $this->lastDay;
        }

        return CustomerDocument::fromTemplate(
            type: 'coupon_balance',
            customerName: $this->customerName,
            vars: ['value' => $value, 'valid_until' => $this->noLimit ? 'No limit' : $this->lastDay],
            facts: [],
            attachments: [],
            label: 'Coupon balance',
            callout: ['title' => $value, 'lines' => $lines],
        )->about($this->about);
    }

    public function envelope(): Envelope
    {
        return $this->customerEnvelope($this->document()->subject);
    }

    public function content(): Content
    {
        return $this->customerContent($this->document(), [$this->filename]);
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->pdf, $this->filename)
                ->withMime('application/pdf'),
        ];
    }
}
