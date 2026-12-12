<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One day of Abdullah's website chats, as anonymous counts kept for ever
 * ({@see \Modules\Limousine\AbdullahWeb\WebDayStats}). `date` is the chats'
 * start day in the company timezone, stored as plain `Y-m-d` text.
 *
 * @property int $id
 * @property string $date
 * @property int $chats
 * @property int $customer_messages
 * @property int $handovers
 * @property array<string, int>|null $handover_reasons
 * @property int $booking_requests
 * @property int $bookings_confirmed
 * @property int $bookings_paid
 * @property int $discounts_given
 * @property list<int>|null $booking_ids
 * @property bool $partial
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class AbdullahWebDay extends Model
{
    protected $table = 'abdullah_web_days';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chats' => 'integer',
            'customer_messages' => 'integer',
            'handovers' => 'integer',
            'handover_reasons' => 'array',
            'booking_requests' => 'integer',
            'bookings_confirmed' => 'integer',
            'bookings_paid' => 'integer',
            'discounts_given' => 'integer',
            'booking_ids' => 'array',
            'partial' => 'boolean',
        ];
    }
}
