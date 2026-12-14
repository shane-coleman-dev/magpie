<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Guards the read-only /api/yeti/* endpoints that the household's Yeti (Core on
 * VM 120) calls: a shared bearer token (YETI_API_TOKEN) and, when set, the
 * caller's address (YETI_API_ALLOWED_IPS). With no token configured the
 * endpoints don't exist (404), so they are off by default.
 */
final class YetiToken
{
    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $token = (string) config('magpie.yeti.token');
        if ($token === '') {
            abort(404);
        }

        $allowed = config('magpie.yeti.allowed_ips', []);
        if ($allowed !== [] && ! in_array($request->ip(), $allowed, true)) {
            abort(403, 'This address may not use the Yeti API.');
        }

        if (! hash_equals($token, (string) $request->bearerToken())) {
            abort(401, 'Bad or missing Yeti API token.');
        }

        return $next($request);
    }
}
