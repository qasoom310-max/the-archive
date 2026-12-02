<?php

declare(strict_types=1);

namespace App\Erp\Abdullah;

/**
 * The numbered "do this, go here" list under one of Abdullah's messages.
 *
 * A message keeps its tasks in facts['tasks'] as [{label, url}]. Only links that
 * stay inside the ERP are ever shown: a path on this site ("/limousine/…") or a
 * full address on this same host. Anything else (another site, "//host",
 * "javascript:", a backslash trick) is dropped, never shown as a link.
 */
final class TaskLinks
{
    /** The most tasks one message lists; the rest wait for the next reminder. */
    public const MAX = 15;

    /**
     * @param  array<string, mixed>|null  $facts
     * @return list<array{label: string, url: string}>
     */
    public static function from(?array $facts): array
    {
        $tasks = $facts['tasks'] ?? null;
        if (! is_array($tasks)) {
            return [];
        }

        $out = [];
        foreach ($tasks as $task) {
            if (! is_array($task)) {
                continue;
            }
            $label = trim(mb_substr((string) ($task['label'] ?? ''), 0, 200));
            $url = self::safeUrl((string) ($task['url'] ?? ''));
            if ($label === '' || $url === null) {
                continue;
            }
            $out[] = ['label' => $label, 'url' => $url];
            if (count($out) >= self::MAX) {
                break;
            }
        }

        return $out;
    }

    /** The link if it stays inside the ERP, else null. */
    public static function safeUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\s\\\\\x00-\x1F]/', $url) === 1) {
            return null;
        }

        // A path on this site: "/x", never "//host".
        if (str_starts_with($url, '/')) {
            return str_starts_with($url, '//') ? null : $url;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $ours = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $current = strtolower((string) request()->getHost());
        if ($host === '' || isset($parts['user']) || isset($parts['pass']) || ! in_array($host, array_filter([$ours, $current]), true)) {
            return null;
        }

        return $url;
    }
}
