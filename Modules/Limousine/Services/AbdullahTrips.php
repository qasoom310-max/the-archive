<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Abdullah\Abdullah;
use App\Erp\Settings\CompanyTimezone;
use App\Models\AbdullahAlert;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;
use Throwable;

/**
 * Abdullah chases today's trips that still have no driver or no car.
 *
 * Run every minute (routes/console.php). He emails the operations address on
 * the owner's timer (every 15 minutes by default) ONE email listing every such
 * trip — one shared clock, not one per trip — with each trip
 * at most 12 times (by default), all of the trips due in ONE email so the
 * mailbox is not flooded. The people with "Trip reminders" on also see it in
 * their box the first time, with an "I'm handling it" button that stops the
 * emails for those trips. He stops by himself the moment the trip has its car
 * and driver, is cancelled, or its time has passed. A trip still missing them
 * after the last reminder is reported to the owner, once.
 *
 * The last hour is its own alarm (owner, 2026-12-16), for every limousine
 * trip, whatever day it is on and whatever was pressed before:
 *  - 60 minutes or less to pick-up and still no driver or car → the
 *    reservations address is emailed, at once and then on the same timer;
 *  - 20 minutes or less → the owner's own address is emailed, once per trip.
 * "I'm handling it" and the reminder limit do NOT stop these: pressing a
 * button is not assigning a driver. Only a crew, a cancellation or the
 * pick-up time passing does. The windows are counted from now, so a trip at
 * 00:15 is caught at 23:30 the night before.
 */
final class AbdullahTrips
{
    public function __construct(private readonly Abdullah $abdullah) {}

    /**
     * @return array{emails: int, escalations: int}
     */
    public function run(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $done = ['emails' => 0, 'escalations' => 0];

        if (! $this->abdullah->enabled() || ! Schema::hasTable('limo_legs')) {
            return $done;
        }

        // The last hour first, and on its own: it is the urgent one, and
        // nothing that goes wrong in it may stop the day's reminders either.
        try {
            $this->lastHour($now);
        } catch (Throwable $e) {
            Log::warning('Abdullah: the last-hour trip alarm failed', ['error' => $e->getMessage()]);
        }

        // "Today" is the company's day, whatever the server's clock says.
        $endOfToday = $now->copy()->setTimezone(CompanyTimezone::current())->endOfDay()->setTimezone(config('app.timezone'));

        $legs = $this->legsMissingCrew($now, $endOfToday);

        // Fixed, cancelled or gone by: stop chasing.
        $missingKeys = $legs->map(static fn (LimoLeg $leg): string => self::key($leg))->all();
        AbdullahAlert::query()->where('kind', 'trip')->whereNull('resolved_at')
            ->whereNotIn('key', $missingKeys === [] ? [''] : $missingKeys)
            ->update(['resolved_at' => $now]);

        $every = $this->abdullah->tripEveryMinutes();
        $max = $this->abdullah->tripMax();
        // A minute's give, so a run a few seconds early does not skip a round.
        $dueBefore = $now->copy()->subMinutes($every)->addMinute();

        // ONE clock for all trips (the owner's call, 2026-11-24): at most one
        // email per interval, holding every trip still missing its crew, rather
        // than each trip on its own timer and a stream of single-trip emails
        // (each one is a paid AI answer).
        $batch = $this->abdullah->alert(self::BATCH_KEY, 'trip_batch');
        $clockDue = $batch->last_sent_at === null || $batch->last_sent_at->lte($dueBefore);

        $due = [];
        $firstTime = [];
        $maxed = [];

        foreach ($legs as $leg) {
            $alert = $this->abdullah->alert(self::key($leg), 'trip');
            if ($alert->acknowledged_at !== null) {
                continue;
            }

            if ($alert->sent_count >= $max) {
                if ($alert->escalated_at === null) {
                    $maxed[] = [$leg, $alert];
                }

                continue;
            }

            if ($clockDue) {
                $due[] = [$leg, $alert];
                if ($alert->sent_count === 0) {
                    $firstTime[] = $leg;
                }
            }
        }

        if ($due !== []) {
            $round = max(array_map(static fn (array $pair): int => $pair[1]->sent_count, $due)) + 1;
            $dueLegs = array_map(static fn (array $pair): LimoLeg => $pair[0], $due);

            $sent = $this->abdullah->email(
                $this->abdullah->opsEmail(),
                'trip',
                ['trips' => $this->tripFacts($dueLegs), 'round' => $round, 'max' => $max],
                (string) __('Abdullah: :count trips today still without a driver', ['count' => count($dueLegs)], 'ar'),
                'ar',
                null,
                null,
                $this->rows($dueLegs, 'ar'),
                (string) __('Operations team', [], 'ar'),
            );
            if ($sent !== null) {
                $done['emails']++;
            }

            foreach ($due as [, $alert]) {
                $alert->forceFill(['sent_count' => $alert->sent_count + 1, 'last_sent_at' => $now])->save();
            }
            $batch->forceFill(['sent_count' => $batch->sent_count + 1, 'last_sent_at' => $now])->save();

            // The box hears about a trip once; the email is what repeats.
            if ($firstTime !== []) {
                foreach ($this->operations() as $user) {
                    $this->abdullah->tell($user, 'trip', [
                        'trips' => $this->tripFacts($firstTime),
                        'round' => 1,
                        'max' => $max,
                        'keys' => array_map(static fn (LimoLeg $leg): string => self::key($leg), $firstTime),
                    ]);
                }
            }
        }

        if ($maxed !== []) {
            $maxedLegs = array_map(static fn (array $pair): LimoLeg => $pair[0], $maxed);
            $facts = ['trips' => $this->tripFacts($maxedLegs), 'reminders' => $max];

            foreach ($this->owners() as $owner) {
                $language = $this->abdullah->languageFor($owner);
                $this->abdullah->email(
                    (string) $owner->email,
                    'escalation',
                    $facts,
                    (string) __('Abdullah: trips today still without a driver after :count reminders', ['count' => $max], $language === 'ar' ? 'ar' : 'en'),
                    $language,
                    (int) $owner->id,
                    null,
                    $this->rows($maxedLegs, $language),
                    (string) $owner->name,
                );
                $this->abdullah->tell($owner, 'escalation', $facts);
                $done['escalations']++;
            }

            foreach ($maxed as [, $alert]) {
                $alert->forceFill(['escalated_at' => $now])->save();
            }
        }

        return $done;
    }

    /**
     * The last hour before pick-up: reservations on the timer, the owner once.
     *
     * @return array{reservation: int, owner: int} emails sent
     */
    public function lastHour(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $done = ['reservation' => 0, 'owner' => 0];

        if (! $this->abdullah->enabled() || ! Schema::hasTable('limo_legs')) {
            return $done;
        }

        // Counted from now, not bounded by the end of the day.
        $legs = $this->legsMissingCrew($now, $now->copy()->addMinutes(self::URGENT_MINUTES));
        $ownerBefore = $now->copy()->addMinutes(self::OWNER_MINUTES);
        $ownerLegs = $legs->filter(static fn (LimoLeg $leg): bool => $leg->start_at !== null && $leg->start_at->lte($ownerBefore))->values();

        // Crewed, cancelled, moved or gone by: closed, so a trip that loses
        // its driver again inside the hour is said again.
        $this->closeAllBut('trip_urgent', $legs->map(static fn (LimoLeg $leg): string => self::urgentKey($leg))->all(), $now);
        $this->closeAllBut('trip_owner', $ownerLegs->map(static fn (LimoLeg $leg): string => self::ownerKey($leg))->all(), $now);

        $to = $this->abdullah->reservationEmail();
        if ($legs->isNotEmpty() && $to !== '') {
            $batch = $this->abdullah->alert(self::URGENT_BATCH_KEY, 'trip_urgent_batch');
            // A minute's give, as on the day's clock.
            $dueBefore = $now->copy()->subMinutes($this->abdullah->tripEveryMinutes())->addMinute();
            $clockDue = $batch->last_sent_at === null || $batch->last_sent_at->lte($dueBefore);

            $alerts = [];
            $fresh = false;
            foreach ($legs as $leg) {
                $alert = $this->abdullah->alert(self::urgentKey($leg), 'trip_urgent');
                $fresh = $fresh || $alert->sent_count === 0 || $alert->resolved_at !== null;
                $alerts[] = $alert;
            }

            // A trip that has just come inside the hour is said at once (an
            // hour is short); after that everything shares the one clock, and
            // every email lists ALL the trips, never one email per trip.
            if ($clockDue || $fresh) {
                $list = $legs->all();
                $sent = $this->abdullah->emailPlain(
                    $to,
                    'trip_urgent',
                    ['trips' => $this->tripFacts($list), 'minutes' => self::URGENT_MINUTES],
                    self::bothLanguages('Abdullah: pick-up within the hour, still no driver or car (:count)', ['count' => count($list)]),
                    'ar',
                    $this->rowsInBothLanguages($list),
                    '',
                    true,
                );
                // Counted only when it really went out, so a mail failure is tried again next minute.
                if ($sent) {
                    foreach ($alerts as $alert) {
                        $alert->forceFill(['sent_count' => $alert->sent_count + 1, 'last_sent_at' => $now, 'resolved_at' => null])->save();
                    }
                    $batch->forceFill(['sent_count' => $batch->sent_count + 1, 'last_sent_at' => $now])->save();
                    $done['reservation']++;
                }
            }
        }

        $owner = $this->abdullah->ownerEmail();
        if ($ownerLegs->isNotEmpty() && $owner !== '') {
            $due = [];
            foreach ($ownerLegs as $leg) {
                $alert = $this->abdullah->alert(self::ownerKey($leg), 'trip_owner');
                if ($alert->sent_count === 0 || $alert->resolved_at !== null) {
                    $due[] = [$leg, $alert];
                }
            }

            if ($due !== []) {
                $list = array_map(static fn (array $pair): LimoLeg => $pair[0], $due);
                $sent = $this->abdullah->emailPlain(
                    $owner,
                    'trip_owner',
                    ['trips' => $this->tripFacts($list), 'minutes' => self::OWNER_MINUTES],
                    self::bothLanguages('Abdullah: URGENT, pick-up within :minutes minutes, still no driver or car (:count)', ['count' => count($list), 'minutes' => self::OWNER_MINUTES]),
                    'ar',
                    $this->rowsInBothLanguages($list),
                    '',
                    true,
                );
                if ($sent) {
                    foreach ($due as [, $alert]) {
                        $alert->forceFill(['sent_count' => $alert->sent_count + 1, 'last_sent_at' => $now, 'escalated_at' => $now, 'resolved_at' => null])->save();
                    }
                    $done['owner']++;
                }
            }
        }

        return $done;
    }

    /**
     * Open limousine trips picking up after $from and up to $until that have
     * no driver or no car: the one definition both the day's reminders and
     * the last-hour alarm use.
     *
     * @return Collection<int, LimoLeg>
     */
    private function legsMissingCrew(Carbon $from, Carbon $until): Collection
    {
        return LimoLeg::query()
            ->whereMorphedTo('legable', LimoBooking::class)
            ->whereIn('status', LimoLeg::OPEN_STATUSES)
            ->where('start_at', '>', $from)
            ->where('start_at', '<=', $until)
            ->where(static fn ($q) => LimoLeg::whereMissingCrew($q))
            ->with('legable')
            ->orderBy('start_at')
            ->get()
            ->filter(static fn (LimoLeg $leg): bool => $leg->legable instanceof LimoBooking
                && $leg->legable->status !== LimoBooking::STATUS_CANCELLED
                // A website sale still waiting for the team is not a trip yet.
                && in_array($leg->legable->getAttribute('abdullah_state'), [null, \Modules\Limousine\AbdullahWeb\WebBooking::APPROVED], true))
            ->values();
    }

    /**
     * @param  list<string>  $openKeys
     */
    private function closeAllBut(string $kind, array $openKeys, Carbon $now): void
    {
        AbdullahAlert::query()->where('kind', $kind)->whereNull('resolved_at')
            ->whereNotIn('key', $openKeys === [] ? [''] : $openKeys)
            ->update(['resolved_at' => $now]);
    }

    /**
     * The reservations desk and the owner do not all read the same language,
     * and these two emails cannot wait for a translation.
     *
     * @param  array<string, int|string>  $replace
     */
    private static function bothLanguages(string $key, array $replace): string
    {
        return (string) __($key, $replace, 'en') . ' | ' . (string) __($key, $replace, 'ar');
    }

    /**
     * @param  list<LimoLeg>  $legs
     * @return list<array{reference: string, time: string, missing: string, url: string}>
     */
    private function rowsInBothLanguages(array $legs): array
    {
        $rows = $this->rows($legs, 'ar');
        foreach ($legs as $i => $leg) {
            $rows[$i]['missing'] .= ' · ' . $this->missing($leg, 'en');
        }

        return $rows;
    }

    /** The shared clock for the operations email. */
    public const BATCH_KEY = 'trip:batch';

    /** The shared clock for the last-hour email to reservations. */
    public const URGENT_BATCH_KEY = 'trip:urgent:batch';

    /** This close to pick-up with no driver or car: reservations are told, on the timer. */
    public const URGENT_MINUTES = 60;

    /** This close to pick-up with no driver or car: the owner is told, once. */
    public const OWNER_MINUTES = 20;

    public static function key(LimoLeg $leg): string
    {
        return 'trip:leg:' . $leg->id;
    }

    public static function urgentKey(LimoLeg $leg): string
    {
        return 'trip:urgent:leg:' . $leg->id;
    }

    public static function ownerKey(LimoLeg $leg): string
    {
        return 'trip:owner:leg:' . $leg->id;
    }

    /**
     * @param  list<LimoLeg>  $legs
     * @return list<array{reference: string, time: string, missing: string}>
     */
    private function tripFacts(array $legs): array
    {
        return array_map(fn (LimoLeg $leg): array => [
            'reference' => (string) $leg->reference,
            'time' => $leg->start_at?->copy()->setTimezone(CompanyTimezone::current())->format('H:i') ?? '',
            'missing' => $this->missing($leg, 'en'),
        ], $legs);
    }

    /**
     * @param  list<LimoLeg>  $legs
     * @return list<array{reference: string, time: string, missing: string, url: string}>
     */
    private function rows(array $legs, string $language): array
    {
        return array_map(fn (LimoLeg $leg): array => [
            'reference' => (string) $leg->reference,
            'time' => $leg->start_at?->copy()->setTimezone(CompanyTimezone::current())->format('H:i') ?? '',
            'missing' => $this->missing($leg, $language),
            'url' => url('/app/limousine/booking/' . $leg->legable_id),
        ], $legs);
    }

    private function missing(LimoLeg $leg, string $language): string
    {
        $locale = $language === 'ar' ? 'ar' : 'en';
        $noCar = $leg->car_id === null && trim((string) $leg->outside_company) === '';
        $noDriver = $leg->driver_id === null;

        return match (true) {
            $noCar && $noDriver => (string) __('Car and driver', [], $locale),
            $noCar => (string) __('Car', [], $locale),
            default => (string) __('Driver', [], $locale),
        };
    }

    /**
     * The people the owner switched "Trip reminders" on for (Settings → Users).
     *
     * @return Collection<int, User>
     */
    private function operations(): Collection
    {
        if (! Schema::hasColumn('users', 'trip_reminders')) {
            return collect();
        }

        return User::query()->where('trip_reminders', true)->get()
            ->filter(static fn (User $u): bool => $u->getsTripReminders())->values();
    }

    /** @return Collection<int, User> */
    private function owners(): Collection
    {
        return User::query()->where('is_super_admin', true)->get()
            ->reject(static fn (User $u): bool => $u->isPaused() || trim((string) $u->email) === '')
            ->values();
    }
}
