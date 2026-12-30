<?php

namespace App\Http\Middleware;

use App\Support\Observability\AppClient;
use App\Support\Observability\RequestId;
use App\Support\Observability\RequestLines;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Global, first (L268.1, L269.3, L270.5): gives the request its id, answers with `X-Request-Id`,
 * appends the request line of an API request once it is answered, and keeps the session's app
 * version current (written only when the version sent differs from the one stored).
 */
final class RequestLog
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);
        $id = RequestId::for($request);
        $response = $next($request);
        $response->headers->set(RequestId::HEADER, $id);

        if (RequestLines::logged($request)) {
            RequestLines::append(RequestLines::line($request, $response, $startedAt));
        }
        self::rememberVersion($request);

        return $response;
    }

    /** L270.5: the app version on the session, changed only when the app sent another one. */
    private static function rememberVersion(Request $request): void
    {
        if (! $request->is('api/*')) {
            return;
        }
        $version = AppClient::version($request);
        if ($version['version'] === null) {
            return;
        }
        try {
            $token = RequestLines::token();
            if ($token === null || ! $token->exists) {
                return;
            }
            if ($token->getAttribute('app_version') !== $version['version'] || $token->getAttribute('app_build') !== $version['build']) {
                $token->forceFill(['app_version' => $version['version'], 'app_build' => $version['build']])->saveQuietly();
            }
        } catch (Throwable) {
            // Never a reason to fail an answer.
        }
    }
}
