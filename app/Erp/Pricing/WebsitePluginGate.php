<?php

declare(strict_types=1);

namespace App\Erp\Pricing;

/**
 * Keeps a service away from a website that cannot show it properly yet.
 *
 * The website's booking box (the Fare Finder plugin) knows how to draw each
 * service: which boxes to ask for, which way the trip runs. A service it has
 * never heard of would still arrive in the fares, and the box would offer it
 * with no date, no time and no direction, and take money for a trip nobody can
 * run. So a service that needs a newer plugin is held back from an older one
 * until the plugin on the website is updated.
 *
 * The plugin names its version in the User-Agent of every read
 * ("WanaanFareFinder/2.9.1"). That header is not signed, and does not need to
 * be: the only thing it can do is hide a service from the caller that sent it,
 * or show a correctly signed caller a service it could have read anyway.
 */
final class WebsitePluginGate
{
    /**
     * Service id → the first plugin version that can show it.
     *
     * @var array<string, string>
     */
    private const NEEDS = [
        'qatar' => '3.0.0',
        'kuwait' => '3.0.0',
    ];

    /**
     * The services to keep back from the caller with this User-Agent. A caller
     * that does not say what it is counts as old.
     *
     * @return list<string>
     */
    public static function withheld(?string $userAgent): array
    {
        $version = preg_match('~WanaanFareFinder/(\d+(?:\.\d+){0,3})~', (string) $userAgent, $found) === 1
            ? $found[1]
            : null;

        $held = [];
        foreach (self::NEEDS as $service => $minimum) {
            if ($version === null || version_compare($version, $minimum, '<')) {
                $held[] = $service;
            }
        }

        return $held;
    }

    /** The first plugin version that can show this service, or null when any can. */
    public static function needs(string $serviceId): ?string
    {
        return self::NEEDS[$serviceId] ?? null;
    }
}
