<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Erp\Office\OfficeTokens;
use App\Erp\Settings\CompanyTimezone;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\OfficeToken;
use App\Models\Workspace;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The AI office's door into the ERP: READ ONLY, by design and by force.
 *
 * 1. Only GET is let through. The exceptions are the write route groups in
 *    {@see WRITES}: each answers only its own methods and needs a key switched
 *    on for that one right. Nothing here ever answers DELETE.
 * 2. The key must be a live office key ({@see OfficeTokens}) — never a staff
 *    login, so it carries nobody's permissions.
 * 3. The request names one business database (`X-Workspace`) and the key must
 *    list it. There is no default: a key never lands somewhere by accident.
 * 4. Inside that database the connection is switched to SQLite's
 *    `query_only`, so even a mistake in a read endpoint cannot write. Only a
 *    write route group runs without it.
 *
 * Main, the database, the cache prefix and the timezone are put back after
 * the response, as {@see AppWorkspace} does.
 */
final class OfficeApi
{
    public const HEADER = 'X-Workspace';

    /** Request attribute: the business database being read. */
    public const WORKSPACE = 'office.workspace';

    /** Request attribute: the key used. */
    public const TOKEN = 'office.token';

    public function __construct(
        private readonly OfficeTokens $tokens,
        private readonly WorkspaceManager $workspaces,
    ) {
    }

    /** Middleware parameter: an SEO draft for a Rent Car Fares card. */
    public const WRITE_FARE_SEO = 'fare_seo';

    /** Middleware parameter: add an ad-calendar event, or edit one the office added. */
    public const WRITE_AD_CALENDAR = 'ad_calendar';

    /**
     * Every write an office key can ever do, by middleware parameter: the only
     * methods that route group answers, and what a key without the right is told.
     *
     * @var array<string, array{methods: list<string>, method_error: string, right_error: string}>
     */
    private const WRITES = [
        self::WRITE_FARE_SEO => [
            'methods' => ['POST'],
            'method_error' => 'Send the draft with POST.',
            'right_error' => 'This key may not write Rent Car Fares SEO drafts (office:key fare-seo switches it on).',
        ],
        self::WRITE_AD_CALENDAR => [
            'methods' => ['POST', 'PATCH'],
            'method_error' => 'Ad-calendar events are added with POST and edited with PATCH. Nothing else is allowed: the office cannot delete.',
            'right_error' => 'This key may not add or edit ad-calendar events (office:key ad-calendar switches it on).',
        ],
    ];

    /**
     * @param  string|null  $write  null on every read route; a key of {@see WRITES}
     *                              on a write route group, which answers only its
     *                              own methods, needs a key switched on for exactly
     *                              that right, and is the only kind of request that
     *                              runs without the read-only lock
     */
    public function handle(Request $request, Closure $next, ?string $write = null): Response
    {
        // A route that names a write this class does not know is a mistake in
        // the routes file: refuse it rather than guess which lock to apply.
        if ($write !== null && ! isset(self::WRITES[$write])) {
            return self::error(500, 'Unknown office write mode.');
        }

        $mode = $write !== null ? self::WRITES[$write] : null;
        if ($mode !== null) {
            if (! in_array($request->getMethod(), $mode['methods'], true)) {
                return self::error(405, $mode['method_error']);
            }
        } elseif (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return self::error(405, 'The office API is read only.');
        }

        $plain = $request->bearerToken();
        $token = is_string($plain) ? $this->tokens->find($plain) : null;
        if (! $token instanceof OfficeToken) {
            return self::error(401, 'Missing, unknown or revoked office key.');
        }
        if ($mode !== null && ! self::holdsRight($token, (string) $write)) {
            return self::error(403, $mode['right_error']);
        }

        // The one request without a company: which companies may this key read?
        // Never a write route, whatever the routes file says.
        if ($mode === null && $request->is('api/office/v1/workspaces')) {
            $this->touch($token);
            $request->attributes->set(self::TOKEN, $token);
            self::readOnly(true);
            try {
                return $next($request);
            } finally {
                self::readOnly(false);
            }
        }

        $asked = $request->header(self::HEADER);
        $workspace = (is_string($asked) && ctype_digit($asked))
            ? Workspace::query()->find((int) $asked)
            : null;
        if (! $workspace instanceof Workspace || ! $token->mayRead($workspace)) {
            return self::error(403, 'This key may not read that workspace. Send its id in the X-Workspace header.');
        }

        $this->touch($token);

        $before = [
            DB::getDefaultConnection(),
            config('database.connections.tenant.database'),
            config('cache.prefix'),
            CompanyTimezone::current(),
        ];

        try {
            if (! $workspace->is_main) {
                $this->workspaces->activate($workspace);
                // activate() stays on Main when the file is missing; never
                // answer with Main's data for another business.
                if (DB::getDefaultConnection() !== 'tenant') {
                    return self::error(503, 'That workspace database is not available.');
                }
            }

            $request->attributes->set(self::WORKSPACE, $workspace);
            $request->attributes->set(self::TOKEN, $token);

            // A write route writes its own few columns and nothing else (see
            // FareSeoDrafts and OfficeAdCalendarController); every other
            // request is locked read-only.
            self::readOnly($mode === null);

            try {
                return $next($request);
            } finally {
                self::readOnly(false);
            }
        } finally {
            [$connection, $path, $prefix, $timezone] = $before;
            config([
                'database.default' => $connection,
                'database.connections.tenant.database' => $path,
                'cache.prefix' => $prefix,
            ]);
            DB::setDefaultConnection($connection);
            DB::purge('tenant');
            CompanyTimezone::restore($timezone);
        }
    }

    /** On Main, before anything turns read-only. At most once a minute. */
    private function touch(OfficeToken $token): void
    {
        if ($token->last_used_at === null || $token->last_used_at->lt(Carbon::now()->subMinute())) {
            $token->forceFill(['last_used_at' => Carbon::now()])->saveQuietly();
        }
    }

    /** Each write needs its own right: holding one never opens another. */
    private static function holdsRight(OfficeToken $token, string $write): bool
    {
        return match ($write) {
            self::WRITE_FARE_SEO => $token->mayWriteFareSeo(),
            self::WRITE_AD_CALENDAR => $token->mayWriteAdCalendar(),
            default => false,
        };
    }

    private static function readOnly(bool $on): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() === 'sqlite') {
            $connection->statement('PRAGMA query_only = ' . ($on ? 'ON' : 'OFF'));
        }
    }

    private static function error(int $status, string $message): JsonResponse
    {
        return response()->json(['error' => $message], $status);
    }
}
