<?php

declare(strict_types=1);

namespace App\Erp\Push;

use App\Erp\Notifications\NotificationCenter;
use App\Erp\Notifications\NotificationItem;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Turns the bell's alerts into pop-ups. The bell works its alerts out live, so
 * this remembers, per person, which alerts were already seen (and the number in
 * each) and sends only an alert that is NEW, or whose number went UP — never the
 * backlog that was there when pop-ups were turned on, and never a number going
 * down (approving one of three is not news). Composed in each person's language;
 * a click opens the right database first. Run every minute for every database.
 */
final class PushAlerts
{
    /** More new alerts than this at once → one summary pop-up instead. */
    public const MAX_SINGLE = 3;

    public function __construct(
        private readonly NotificationCenter $center,
        private readonly PushSender $sender,
        private readonly WorkspaceManager $workspaces,
    ) {}

    /** @return int pop-ups sent */
    public function run(): int
    {
        if (! Schema::hasTable('push_subscriptions') || ! Schema::hasTable('push_alert_states')) {
            return 0;
        }

        $byUser = PushSubscription::query()->get()->groupBy('user_id');
        if ($byUser->isEmpty()) {
            return 0;
        }

        [$workspaceId, $databaseName] = $this->database();

        $messages = [];
        $previousLocale = app()->getLocale();
        try {
            foreach ($byUser as $userId => $subscriptions) {
                $user = User::query()->find((int) $userId);
                if (! $user instanceof User) {
                    PushSubscription::query()->where('user_id', (int) $userId)->delete();
                    continue;
                }

                app()->setLocale(in_array($user->language, ['en', 'ar'], true) ? (string) $user->language : (string) config('app.locale', 'en'));

                $items = $this->center->forUser($user);
                $current = [];
                foreach ($items as $item) {
                    $current[$this->fingerprint($item)] = $this->number($item);
                }

                $state = DB::table('push_alert_states')->where('user_id', $user->id)->first();
                $seen = $state !== null ? $this->decodeState((string) $state->fingerprints) : null;
                $this->remember($user->id, $current, $state !== null);

                if ($seen === null) {
                    continue; // first look: everything already there counts as seen
                }

                $new = [];
                foreach ($items as $item) {
                    $fp = $this->fingerprint($item);
                    $now = $current[$fp];
                    if (! array_key_exists($fp, $seen)) {
                        $new[] = $item; // an alert that was not there before
                        continue;
                    }
                    $was = $seen[$fp];
                    if ($now !== null && $was !== null && $now > $was) {
                        $new[] = $item;
                    }
                }
                if ($new === []) {
                    continue;
                }

                foreach ($this->payloads($new, count($items), $workspaceId, $databaseName) as $payload) {
                    foreach ($subscriptions as $subscription) {
                        $messages[] = ['subscription' => $subscription, 'payload' => $payload];
                    }
                }
            }
        } finally {
            app()->setLocale($previousLocale);
        }

        $gone = $this->sender->send($messages);
        if ($gone !== []) {
            PushSubscription::query()->whereIn('endpoint_hash', $gone)->delete();
        }
        if ($messages !== []) {
            $sentTo = array_unique(array_map(static fn (array $m): int => $m['subscription']->id, $messages));
            PushSubscription::query()->whereIn('id', $sentTo)->update(['last_sent_at' => now()]);
        }

        return count($messages);
    }

    /** Identity of an alert: NOT its description, which carries changing counts. */
    public function fingerprint(NotificationItem $item): string
    {
        return sha1($item->group . '|' . $item->title . '|' . $item->url);
    }

    /** The largest number in the alert's text ("5 expired" → 5), or null. */
    private function number(NotificationItem $item): ?int
    {
        if (preg_match_all('/\d+/', $item->title . ' ' . $item->description, $m) < 1) {
            return null;
        }

        return max(array_map('intval', $m[0]));
    }

    /**
     * @param  list<NotificationItem>  $new
     * @return list<array<string, mixed>>
     */
    private function payloads(array $new, int $total, ?int $workspaceId, ?string $databaseName): array
    {
        $prefix = $databaseName !== null ? $databaseName . ' · ' : '';

        if (count($new) > self::MAX_SINGLE) {
            return [[
                'title' => $prefix . __(':count new alerts', ['count' => count($new)]),
                'body' => implode(' · ', array_map(static fn (NotificationItem $i): string => $i->title, array_slice($new, 0, 3))) . ' …',
                'url' => $this->openUrl('/', $workspaceId),
                'tag' => 'erp-summary-' . ($workspaceId ?? 0),
                'count' => $total,
            ]];
        }

        return array_map(fn (NotificationItem $i): array => [
            'title' => $prefix . $i->title,
            'body' => $i->description,
            'url' => $this->openUrl($this->localUrl($i->url), $workspaceId),
            'tag' => 'erp-' . substr($this->fingerprint($i), 0, 12),
            'count' => $total,
        ], $new);
    }

    /** A click opens THIS database first (the browser may be on another one). */
    private function openUrl(string $path, ?int $workspaceId): string
    {
        return $workspaceId === null ? $path : '/push/open/' . $workspaceId . '?to=' . rawurlencode($path);
    }

    /** Only ever a path on this site: a notification must never open somewhere else. */
    private function localUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path) || $path === '' || $url === '#') {
            return '/';
        }
        $query = parse_url($url, PHP_URL_QUERY);

        return '/' . ltrim($path, '/') . (is_string($query) && $query !== '' ? '?' . $query : '');
    }

    /**
     * The database being run, and its name when there is more than one (so a
     * pop-up says which database it is about).
     *
     * @return array{0: ?int, 1: ?string}
     */
    private function database(): array
    {
        try {
            $id = $this->workspaces->activeWorkspaceId();
            if ($id === null || $this->workspaces->all()->count() < 2) {
                return [$id, null];
            }
            $name = $this->workspaces->find($id)?->name;

            return [$id, is_string($name) && $name !== '' ? $name : null];
        } catch (Throwable) {
            return [null, null];
        }
    }

    /** @return array<string, int|null>|null */
    private function decodeState(string $json): ?array
    {
        $data = json_decode($json, true);
        if (! is_array($data)) {
            return null;
        }
        if ($data !== [] && array_is_list($data)) {
            return null; // older format (different fingerprints): treat as a first look, never a burst
        }
        $out = [];
        foreach ($data as $fp => $n) {
            $out[(string) $fp] = is_int($n) ? $n : null;
        }

        return $out;
    }

    /** @param  array<string, int|null>  $current */
    private function remember(int $userId, array $current, bool $exists): void
    {
        $row = ['fingerprints' => json_encode($current === [] ? new \stdClass() : $current), 'updated_at' => now()];
        if ($exists) {
            DB::table('push_alert_states')->where('user_id', $userId)->update($row);
        } else {
            DB::table('push_alert_states')->insert($row + ['user_id' => $userId, 'created_at' => now()]);
        }
    }
}
