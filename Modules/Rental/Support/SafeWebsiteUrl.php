<?php

declare(strict_types=1);

namespace Modules\Rental\Support;

use Closure;

/**
 * The website address the ERP pings (Rent Car Fares step 3) must be a real
 * public website, never a door into the server's own network (SSRF): the
 * ERP itself makes this request, from inside Hostinger.
 *
 * Accepted: https, a host NAME (no IP literal), no user:password@, no port
 * other than 443, and every address the name resolves to public — not
 * loopback, private (10/8, 172.16/12, 192.168/16), link-local (169.254/16,
 * where cloud metadata lives), CGNAT (100.64/10) or reserved.
 *
 * Checked when the address is saved AND again just before each ping, which is
 * then sent to the IP that was checked (curl's resolve pin), so a name that
 * re-resolves to an internal address between the check and the request
 * (DNS rebinding) still cannot reach it.
 */
final class SafeWebsiteUrl
{
    /** Test seam: host name => resolved IPs. Null uses the real DNS. */
    public static ?Closure $resolver = null;

    /**
     * Why the address is refused (English), or null when it is safe.
     */
    public static function problem(string $url): ?string
    {
        return self::check($url)['problem'];
    }

    /**
     * @return array{problem: string|null, host: string|null, ip: string|null}
     */
    public static function check(string $url): array
    {
        $refuse = static fn (string $why): array => ['problem' => $why, 'host' => null, 'ip' => null];
        $parts = parse_url(trim($url));
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            return $refuse('The address must start with https:// and name a website.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return $refuse('The address must not contain a user name or password.');
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return $refuse('The address must use the normal https port.');
        }
        $host = strtolower(trim($parts['host'], '[]'));
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || ! str_contains($host, '.') || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return $refuse('Give the website by its name, not a number.');
        }

        $ips = self::resolve($host);
        if ($ips === []) {
            return $refuse('That website name could not be found.');
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                return $refuse('That address points inside a private network.');
            }
        }

        return ['problem' => null, 'host' => $host, 'ip' => $ips[0]];
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return array_values((self::$resolver)($host));
        }
        $ips = gethostbynamel($host) ?: [];
        $v6 = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($v6 as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = (string) $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        // CGNAT 100.64.0.0/10 is not in PHP's private list.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);

            return ! ($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255'));
        }
        // IPv6: refuse unique-local (fc00::/7) and link-local (fe80::/10) explicitly.
        $first = strtolower(substr($ip, 0, 4));

        return ! (str_starts_with($first, 'fc') || str_starts_with($first, 'fd') || preg_match('/^fe[89ab]/', $first) === 1);
    }
}
