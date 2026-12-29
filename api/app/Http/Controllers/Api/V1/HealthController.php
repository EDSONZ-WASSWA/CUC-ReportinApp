<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Owner\HealthStatus;
use Illuminate\Http\JsonResponse;

/**
 * `GET /health` (L276.2, public): for the owners' external uptime check. 200 `{status: ok}`, or 503
 * `{status: unavailable}` when the database cannot be reached or the scheduler has not ticked in
 * 10 minutes. The body never holds anything else.
 */
final class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $ok = HealthStatus::check()['ok'];

        return response()->json(['status' => $ok ? 'ok' : 'unavailable'], $ok ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
