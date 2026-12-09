<?php

namespace App\Http\Middleware;

use App\Exceptions\AppException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only approved accounts reach the app proper; a pending account can still read /me (its status
 * screen). An account with a temporary password must change it first.
 */
class EnsureApproved
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user?->isApproved()) {
            throw AppException::forbidden('forbidden');
        }
        if ($user->must_change_password) {
            throw AppException::forbidden('password_change_required');
        }

        return $next($request);
    }
}
