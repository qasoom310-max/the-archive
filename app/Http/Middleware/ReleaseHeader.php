<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Release;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stamps every answer with the live deploy ({@see Release}), so an open page
 * learns a newer ERP is live from any Livewire request or a HEAD on /up, and
 * reloads itself at a safe moment (resources/js/release-check.js).
 */
final class ReleaseHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $id = Release::id();
        if ($id !== '') {
            $response->headers->set('X-App-Release', $id);
        }

        return $response;
    }
}
