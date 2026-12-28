<?php

namespace App\Http\Middleware;

use App\Exceptions\AppException;
use App\Services\Auth\SecondStep;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * L238.4: an account that must use the second step and has not set it up can only enrol, change its
 * password and sign out. Every route behind this middleware answers 403
 * second_step_enrolment_required until then, before any model is looked up; only GET /me,
 * POST /auth/logout, POST /auth/password and the three enrolment routes sit outside it (a test sweeps
 * the route list). It is read from the account on every request, so a user who becomes required
 * while signed in is stopped at once. A temporary password (D76, EnsurePasswordChanged) comes first.
 */
class EnsureSecondStep
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user !== null && SecondStep::enrolmentRequired($user)) {
            throw AppException::forbidden('second_step_enrolment_required');
        }

        return $next($request);
    }
}
