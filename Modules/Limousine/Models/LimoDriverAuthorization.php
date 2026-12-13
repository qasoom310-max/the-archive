<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One Wanaan authorization letter for one driver and one period.
 *
 * @property int $id
 * @property int $driver_id
 * @property Carbon $valid_from
 * @property Carbon $valid_until
 * @property Carbon|null $downloaded_at  When the driver took it from his trip link; null = issued, not taken yet
 * @property string|null $issued_by  Office user who issued it; null = made when the driver asked for it
 */
final class LimoDriverAuthorization extends Model
{
    protected $table = 'limo_driver_authorizations';

    protected $fillable = ['driver_id', 'valid_from', 'valid_until', 'downloaded_at', 'issued_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['valid_from' => 'date', 'valid_until' => 'date', 'downloaded_at' => 'datetime'];
    }

    /** The number printed on the letter. */
    public function reference(): string
    {
        return 'AUT-' . str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function isValid(): bool
    {
        return $this->valid_until->endOfDay()->isFuture();
    }

    /** Whole days left, today included; 0 once it has expired. */
    public function daysLeft(): int
    {
        return $this->isValid() ? (int) Carbon::today()->diffInDays($this->valid_until->copy()->startOfDay()) + 1 : 0;
    }
}
