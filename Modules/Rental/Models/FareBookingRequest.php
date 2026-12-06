<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A booking request sent from the website (Rent Car Fares step 4, REQUEST
 * mode). The quote is the ERP's own, frozen at request time. It raises a draft
 * order at once; the team then confirms (and the customer gets a Tap link) or
 * declines. See {@see \Modules\Rental\Services\FareBookingRequests}.
 *
 * @property int $id
 * @property string|null $reference
 * @property string $request_key
 * @property string $body_hash
 * @property int|null $fare_car_id
 * @property string $car_name
 * @property string $sourcing
 * @property string $customer_name
 * @property string $phone
 * @property string|null $email
 * @property string|null $notes
 * @property string $language
 * @property string $pickup_at  Bahrain wall-clock "Y-m-d H:i:s" — read with pickupLocal()
 * @property string $return_at  Bahrain wall-clock — read with returnLocal()
 * @property string|null $email_key  the email normalised for counting (lower case, no +tag, Gmail dots removed)
 * @property string|null $drop_off_place
 * @property string|null $collection_place
 * @property array<string, mixed> $quote
 * @property float $total
 * @property float $deposit
 * @property string|null $availability
 * @property string $status
 * @property int|null $rental_order_id
 * @property int|null $payment_link_id
 * @property string|null $decline_reason
 * @property int|null $handled_by_user_id
 * @property Carbon|null $handled_at
 * @property Carbon|null $reminded_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $created_at
 */
final class FareBookingRequest extends Model
{
    protected $table = 'rental_fare_booking_requests';

    /** Waiting for the team to confirm or decline. */
    public const STATUS_RECEIVED = 'received';

    /** Confirmed; the customer has a Tap link and has not paid yet. */
    public const STATUS_PAYMENT_SENT = 'payment_sent';

    public const STATUS_PAID = 'paid';

    public const STATUS_DECLINED = 'declined';

    /** Its order was cancelled (by hand, or never handled for a week) before it was paid. */
    public const STATUS_CANCELLED = 'cancelled';

    /** Money arrived for a request that was cancelled / declined, or after its link expired: the office must refund or re-check. */
    public const STATUS_REFUND_DUE = 'refund_due';

    /** Transient: a person is raising its payment link right now. */
    public const STATUS_CONFIRMING = 'confirming';

    /** Bahrain wall-clock, the way the dates are stored. */
    public const TIMEZONE = 'Asia/Bahrain';

    /** No mass assignment: every field is set by the service, on purpose. */
    protected $guarded = ['*'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::STATUS_RECEIVED, 'language' => 'en', 'sourcing' => 'owned'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quote' => 'array',
            'total' => 'float',
            'deposit' => 'float',
            'handled_at' => 'datetime',
            'reminded_at' => 'datetime',
            'paid_at' => 'datetime',
            'fare_car_id' => 'integer',
            'rental_order_id' => 'integer',
            'payment_link_id' => 'integer',
            'handled_by_user_id' => 'integer',
        ];
    }

    /**
     * The pick-up as Bahrain wall-clock time. The columns hold Bahrain local
     * time (written by the service as a plain string), so they are read back
     * in that zone rather than in whatever zone PHP happens to run in.
     */
    public function pickupLocal(): \Carbon\CarbonImmutable
    {
        return \Carbon\CarbonImmutable::parse((string) $this->getRawOriginal('pickup_at'), self::TIMEZONE);
    }

    public function returnLocal(): \Carbon\CarbonImmutable
    {
        return \Carbon\CarbonImmutable::parse((string) $this->getRawOriginal('return_at'), self::TIMEZONE);
    }

    public function isArabic(): bool
    {
        return $this->language === 'ar';
    }

    public function isWaiting(): bool
    {
        return $this->status === self::STATUS_RECEIVED;
    }

    /** @return list<array{label: string, amount: float}> the quote's lines, in the request's language */
    public function quoteLines(): array
    {
        $lines = [];
        foreach ((array) ($this->quote['lines'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }
            $label = (array) ($line['label'] ?? []);
            $text = $this->isArabic() ? ($label['ar'] ?? $label['en'] ?? '') : ($label['en'] ?? '');
            $lines[] = ['label' => (string) $text, 'amount' => (float) ($line['amount'] ?? 0)];
        }

        return $lines;
    }
}
