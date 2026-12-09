<?php

namespace App\Http\Middleware;

use App\Support\CurrentConference;
use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/** Puts the signed-in user's conference in context for tenant scopes and spatie role lookups. */
class ConferenceContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $conferenceId = $request->user()?->conference_id;
        app(CurrentConference::class)->set($conferenceId);
        app(PermissionRegistrar::class)->setPermissionsTeamId($conferenceId ?? 0);

        return $next($request);
    }
}
