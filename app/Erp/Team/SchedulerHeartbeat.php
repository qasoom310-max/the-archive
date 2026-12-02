<?php

declare(strict_types=1);

namespace App\Erp\Team;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Proof that the server's timer (the hPanel cron calling schedule:run) is on.
 * Every scheduler minute writes the time; the team page and `team:status`
 * read it. Kept in the file cache: one server, whichever database is active.
 */
final class SchedulerHeartbeat
{
    private const KEY = 'scheduler:heartbeat';

    /** Older than this, the timer is taken to be off. */
    public const STALE_MINUTES = 15;

    public static function beat(): void
    {
        try {
            Cache::store('file')->forever(self::KEY, Carbon::now()->toIso8601String());
        } catch (Throwable) {
            // Never break the scheduler over its own heartbeat.
        }
    }

    public static function last(): ?Carbon
    {
        try {
            $value = Cache::store('file')->get(self::KEY);
        } catch (Throwable) {
            return null;
        }

        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }

    /** Whether the timer has run in the last few minutes. */
    public static function running(): bool
    {
        $last = self::last();

        return $last !== null && $last->greaterThan(Carbon::now()->subMinutes(self::STALE_MINUTES));
    }
}
