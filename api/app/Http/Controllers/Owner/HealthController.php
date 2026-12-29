<?php

namespace App\Http\Controllers\Owner;

use App\Services\Owner\HealthOverview;
use App\Services\SystemHealth;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `/` Health (L268): response times, errors, routes, the server and the platform's checks. */
final class HealthController extends OwnerController
{
    public function __invoke(Request $request): Response
    {
        $range = in_array($request->query('range'), HealthOverview::RANGES, true) ? (string) $request->query('range') : 'day';

        return $this->page($request, 'health', ['range'], 'health', [
            'title' => __('owner.nav.health'),
            'range' => $range,
            'traffic' => HealthOverview::traffic($range),
            'server' => HealthOverview::server($range),
            'slow' => HealthOverview::slowQueries(),
            'platform' => HealthOverview::platform(),
            'database' => SystemHealth::database(),
        ]);
    }
}
