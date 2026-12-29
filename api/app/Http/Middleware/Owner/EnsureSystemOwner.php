<?php

namespace App\Http\Middleware\Owner;

use App\Models\User;
use App\Support\Owner\PortalAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every portal page but the sign-in pages (L267.1, L267.3): a session of the `owner` guard whose
 * account may still enter, opened at most 8 hours ago, used in the last 15 minutes and with the
 * fingerprint it was opened with. Anything else signs the session out and sends it to sign-in.
 */
final class EnsureSystemOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('owner');
        $user = $guard->user();
        if (! $user instanceof User) {
            return redirect('/sign-in');
        }
        $session = $request->session();
        $now = now()->getTimestamp();
        $signedInAt = (int) $session->get(PortalAccess::SIGNED_IN_AT, 0);
        $lastSeenAt = (int) $session->get(PortalAccess::LAST_SEEN_AT, 0);
        $expired = $signedInAt === 0
            || $now - $signedInAt >= (int) config('cuc.owner_portal.max_hours', 8) * 3600
            || $now - $lastSeenAt >= (int) config('cuc.owner_portal.idle_minutes', 15) * 60;
        // The guard read the account from the database for this request, so its state is current.
        $valid = ! $expired
            && hash_equals((string) $session->get(PortalAccess::FINGERPRINT, ''), PortalAccess::fingerprint($user))
            && PortalAccess::canEnter($user);
        if (! $valid) {
            $guard->logout();
            $session->invalidate();
            $session->regenerateToken();

            return redirect('/sign-in')->with('status', __('owner.sign_in.ended'));
        }
        $session->put(PortalAccess::LAST_SEEN_AT, $now);

        return $next($request);
    }
}
