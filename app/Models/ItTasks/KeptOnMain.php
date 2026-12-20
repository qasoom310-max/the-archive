<?php

declare(strict_types=1);

namespace App\Models\ItTasks;

use App\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;

/**
 * IT tasks are ONE list for every company database (the owner, 2026-12-20),
 * so their tables are read and written on the Main database whichever
 * database the request is in, the same way the list of databases itself is
 * ({@see Workspace}).
 *
 * Two things follow, and this trait is both:
 *
 * 1. The connection is always Main's. A relation from one of these models to
 *    a person therefore finds the person's account on Main: every id kept in
 *    an IT table is a Main account id.
 * 2. Times are kept in UTC. Every company database runs on its own clock (its
 *    "company timezone"), and a stored time carries no clock of its own: a
 *    task sent from a database on one clock and read in a database on another
 *    would show hours off ("sent 3 hours ago" the second it arrives). So a
 *    time is turned to UTC on its way in, and to the clock of the database in
 *    use on its way out.
 *
 * A time written without a model (a raw query, a mass update) must go through
 * {@see fromDateTime()} too, or it lands on the wrong clock.
 */
trait KeptOnMain
{
    public function getConnectionName(): string
    {
        return Workspace::$landlordConnection;
    }

    /**
     * A time on its way into the database: always UTC.
     *
     * @param  mixed  $value
     */
    public function fromDateTime($value): mixed
    {
        return empty($value) ? $value : $this->asDateTime($value)->copy()->utc()->format($this->getDateFormat());
    }

    /**
     * A time on its way out: a stored one (text) was written in UTC and is
     * shown on the clock of the database in use. Anything else (a time made
     * in code) already knows its own clock.
     *
     * @param  mixed  $value
     */
    protected function asDateTime($value): CarbonInterface
    {
        if (is_string($value) && ! is_numeric($value)) {
            return Date::parse($value, 'UTC')->setTimezone(date_default_timezone_get());
        }

        return parent::asDateTime($value);
    }
}
