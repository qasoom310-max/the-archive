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
 * @property Carbon $pickup_at
 * @property Carbon $return_at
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
            'pickup_at' => 'datetime',
            'return_at' => 'datetime',
            'handled_at' => 'datetime',
            'reminded_at' => 'datetime',
            'paid_at' => 'datetime',
            'fare_car_id' => 'integer',
            'rental_order_id' => 'integer',
            'payment_link_id' => 'integer',
            'handled_by_user_id' => 'integer',
        ];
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
