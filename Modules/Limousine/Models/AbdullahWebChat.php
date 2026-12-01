<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One visitor's chat with Abdullah on wanaan-bh.com.
 *
 * Kept 3 days unless the owner saves it (the owner's rule for website chats).
 *
 * @property int $id
 * @property string $token
 * @property string $language
 * @property string $status
 * @property string|null $customer_name
 * @property string|null $customer_phone
 * @property string|null $customer_email
 * @property int $customer_messages
 * @property bool $first_trip_given
 * @property bool $extra_given
 * @property int|null $booking_id
 * @property string|null $summary
 * @property string|null $handover_reason
 * @property bool $saved
 * @property string|null $visitor_hash
 * @property Carbon|null $last_customer_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $link_sent_at
 * @property Carbon|null $link_emailed_at
 * @property Carbon|null $team_chased_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class AbdullahWebChat extends Model
{
    public const STATUS_OPEN = 'open';

    /** Abdullah stepped back; the team carries on (WhatsApp / phone). */
    public const STATUS_HANDED_OVER = 'handed_over';

    /** A booking was registered and is with the team. */
    public const STATUS_BOOKED = 'booked';

    protected $table = 'abdullah_web_chats';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_messages' => 'integer',
            'first_trip_given' => 'boolean',
            'extra_given' => 'boolean',
            'booking_id' => 'integer',
            'saved' => 'boolean',
            'last_customer_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'link_sent_at' => 'datetime',
            'link_emailed_at' => 'datetime',
            'team_chased_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<AbdullahWebMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(AbdullahWebMessage::class, 'chat_id')->orderBy('id');
    }

    public function say(string $role, string $body, ?string $link = null): AbdullahWebMessage
    {
        return AbdullahWebMessage::query()->create([
            'chat_id' => $this->id,
            'role' => $role,
            'body' => $body,
            'link' => $link,
            'created_at' => Carbon::now(),
        ]);
    }
}
