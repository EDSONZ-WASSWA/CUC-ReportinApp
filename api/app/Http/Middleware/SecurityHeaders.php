<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * L240.3, G11: every answer of the API says not to guess its type, not to be framed and not to send
 * a referrer; over HTTPS, browsers are told to use HTTPS only for a year (HSTS). The web app's own
 * headers, with its content security policy, are in the `.htaccess` deploy/build-package.sh writes.
 */
final class SecurityHeaders
{
    public const HSTS = 'max-age=31536000; includeSubDomains';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'no-referrer');
        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', self::HSTS);
        }

        return $response;
    }
}
