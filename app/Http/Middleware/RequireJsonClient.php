<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Exceptions\HttpException;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Response;
use Closure;

/**
 * Guards session-creating API endpoints that cannot carry a CSRF token yet
 * (login, registration, invitation acceptance).
 *
 * A cross-site HTML form can only send a top-level POST with a form body and a
 * browser-chosen Accept header, and its response is the only cross-site response
 * allowed to set our SameSite=Lax session cookie. Requiring a JSON body, a JSON
 * Accept header or X-Requested-With, and refusing Sec-Fetch-Site: cross-site,
 * stops another site from signing a victim into the attacker's account.
 */
final class RequireJsonClient implements Middleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        if (strtolower((string) $request->header('Sec-Fetch-Site', '')) === 'cross-site') {
            throw new HttpException(403, 'Cross-site requests are not allowed here.', [], 'cross_site_request');
        }

        $acceptsJson = str_contains(strtolower((string) $request->header('Accept', '')), 'application/json');
        $ajax = strtolower((string) $request->header('X-Requested-With', '')) === 'xmlhttprequest';

        if (!$request->isJson() && !$acceptsJson && !$ajax) {
            throw new HttpException(
                415,
                'Send this request as JSON with an Accept: application/json header.',
                [],
                'json_required',
            );
        }

        return $next($request);
    }
}
