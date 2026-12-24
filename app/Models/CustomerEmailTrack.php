<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One email sent to a customer about a record, and what is known of its fate
 * (see {@see \App\Erp\Mail\EmailTracking}).
 *
 * @property int $id
 * @property string $token
 * @property string $record_type
 * @property int $record_id
 * @property string|null $label
 * @property string|null $subject
 * @property string $to_address
 * @property string|null $link_url
 * @property Carbon|null $sent_at
 * @property Carbon|null $first_opened_at
 * @property Carbon|null $last_opened_at
 * @property int $open_count
 * @property Carbon|null $first_pressed_at
 * @property Carbon|null $last_pressed_at
 * @property int $press_count
 * @property Carbon|null $created_at
 */
final class CustomerEmailTrack extends Model
{
    protected $table = 'customer_email_tracks';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'record_id' => 'integer',
            'sent_at' => 'datetime',
            'first_opened_at' => 'datetime',
            'last_opened_at' => 'datetime',
            'open_count' => 'integer',
            'first_pressed_at' => 'datetime',
            'last_pressed_at' => 'datetime',
            'press_count' => 'integer',
        ];
    }
}
