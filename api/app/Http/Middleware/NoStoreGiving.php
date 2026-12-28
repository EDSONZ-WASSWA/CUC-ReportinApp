<?php

namespace App\Http\Middleware;

use App\Services\GivingAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * G1 (phase 8, D2): an answer that showed members' giving to the caller is never kept by a browser
 * or a proxy and never revalidated: no ETag, no Last-Modified, `Cache-Control: no-store, private`.
 * GivingAccess::record() and GivingAccess::shown() mark the request.
 */
final class NoStoreGiving
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (GivingAccess::wasShown($request)) {
            $response->headers->remove('ETag');
            $response->headers->remove('Last-Modified');
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
