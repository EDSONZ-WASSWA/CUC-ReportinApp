<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Owner\HealthStatus;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * `GET /health` (L276.2, public): for the owners' external uptime check. 200 `{status: ok}`, or 503
 * `{status: unavailable}` when the database cannot be reached or the scheduler has not ticked in
 * 10 minutes. The body never holds anything else.
 * L283.14: the database is checked before the throttle (60 a minute an address), whose store is
 * the database too: a database that is down answers 503 `unavailable`, never 500.
 */
final class HealthController extends Controller
{
    public const PER_MINUTE = 60;

    public function __invoke(Request $request): JsonResponse
    {
        $status = HealthStatus::check();
        if ($status['database']) {
            try {
                $key = 'health:'.$request->ip();
                if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
                    throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
                }
                RateLimiter::hit($key, 60);
            } catch (ThrottleRequestsException $e) {
                throw $e;
            } catch (Throwable) {
                // The throttle's store failed after the check: answer as the check found.
            }
        }

        return response()->json(['status' => $status['ok'] ? 'ok' : 'unavailable'], $status['ok'] ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
