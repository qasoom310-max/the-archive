<?php

declare(strict_types=1);

namespace App\Erp\Push;

use App\Erp\Notifications\NotificationCenter;
use App\Erp\Notifications\NotificationItem;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Turns the bell's alerts into pop-ups. The bell works its alerts out live, so
 * this remembers, per person, which ones were already seen and sends only the
 * NEW ones — never the backlog that was there when they turned pop-ups on.
 * Run every minute for every database (routes/console.php).
 */
final class PushAlerts
{
    /** More new alerts than this at once → one summary pop-up instead. */
    public const MAX_SINGLE = 3;

    public function __construct(
        private readonly NotificationCenter $center,
        private readonly PushSender $sender,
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

        $messages = [];
        foreach ($byUser as $userId => $subscriptions) {
            $user = User::query()->find((int) $userId);
            if (! $user instanceof User) {
                PushSubscription::query()->where('user_id', (int) $userId)->delete();
                continue;
            }

            $items = $this->center->forUser($user);
            $current = array_map(fn (NotificationItem $i): string => $this->fingerprint($i), $items);

            $state = DB::table('push_alert_states')->where('user_id', $user->id)->first();
            $seen = $state !== null ? json_decode((string) $state->fingerprints, true) : null;

            $this->remember($user->id, $current, $state !== null);
            if (! is_array($seen)) {
                continue; // first look: everything already there counts as seen
            }

            $new = array_values(array_filter($items, fn (NotificationItem $i): bool => ! in_array($this->fingerprint($i), $seen, true)));
            if ($new === []) {
                continue;
            }

            foreach ($this->payloads($new, count($items)) as $payload) {
                foreach ($subscriptions as $subscription) {
                    $messages[] = ['subscription' => $subscription, 'payload' => $payload];
                }
            }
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

    public function fingerprint(NotificationItem $item): string
    {
        return sha1($item->group . '|' . $item->title . '|' . $item->description . '|' . $item->url);
    }

    /**
     * @param  list<NotificationItem>  $new
     * @return list<array<string, mixed>>
     */
    private function payloads(array $new, int $total): array
    {
        if (count($new) > self::MAX_SINGLE) {
            return [[
                'title' => __(':count new alerts', ['count' => count($new)]),
                'body' => implode(' · ', array_map(static fn (NotificationItem $i): string => $i->title, array_slice($new, 0, 3))) . ' …',
                'url' => '/',
                'tag' => 'erp-summary',
                'count' => $total,
            ]];
        }

        return array_map(fn (NotificationItem $i): array => [
            'title' => $i->title,
            'body' => $i->description,
            'url' => $this->localUrl($i->url),
            'tag' => 'erp-' . substr($this->fingerprint($i), 0, 12),
            'count' => $total,
        ], $new);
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

    /** @param  list<string>  $fingerprints */
    private function remember(int $userId, array $fingerprints, bool $exists): void
    {
        $row = ['fingerprints' => json_encode(array_values(array_unique($fingerprints))), 'updated_at' => now()];
        if ($exists) {
            DB::table('push_alert_states')->where('user_id', $userId)->update($row);
        } else {
            DB::table('push_alert_states')->insert($row + ['user_id' => $userId, 'created_at' => now()]);
        }
    }
}
