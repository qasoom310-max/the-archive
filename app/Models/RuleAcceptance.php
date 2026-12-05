<?php

declare(strict_types=1);

namespace App\Models;

use App\Erp\Rules\CompanyRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * One person's "I have read and agree" for one version of the company rules.
 * Append-only: the app never updates or deletes a row.
 *
 * @property int $id
 * @property int $user_id
 * @property string $version
 * @property \Illuminate\Support\Carbon $accepted_at
 * @property string|null $ip_address
 * @property string|null $user_agent
 */
final class RuleAcceptance extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'version', 'accepted_at', 'ip_address', 'user_agent'];

    protected function casts(): array
    {
        return ['accepted_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Has this person agreed to the rules as they read today? Asked on every
     * page (the reminder strip), so a database whose migration has not run yet
     * counts as "agreed" instead of breaking every page.
     */
    public static function hasAcceptedCurrent(?User $user): bool
    {
        if (! $user instanceof User) {
            return true;
        }

        try {
            return self::query()
                ->where('user_id', $user->id)
                ->where('version', CompanyRules::VERSION)
                ->exists();
        } catch (QueryException $e) {
            // Logged once per request so a database that missed the
            // migration shows up in the logs instead of staying silent.
            static $logged = false;
            if (! $logged) {
                $logged = true;
                Log::warning('Company rules: acceptance check failed; reminder hidden.', ['error' => $e->getMessage()]);
            }

            return true;
        }
    }
}
