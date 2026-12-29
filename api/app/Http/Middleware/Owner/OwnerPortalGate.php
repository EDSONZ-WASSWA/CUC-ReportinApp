<?php

namespace App\Http\Middleware\Owner;

use App\Support\Observability\RequestId;
use App\Support\Owner\OwnerHost;
use App\Support\Security\IpRanges;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Global (L266, L267): on the owner host only.
 * - The portal's own session cookie: `cuc_owner_session`, host-only, Secure, HttpOnly,
 *   SameSite=Strict, 15 minutes, set before the web group starts the session.
 * - The IP allow-list (`portal.ip_allowlist`): an address outside it gets a plain 403 page, before
 *   the sign-in pages too.
 * - The app's API is not served on the owner host (404).
 * - The portal's headers on every answer: a strict content security policy with no script at
 *   all, and `no-store`.
 */
final class OwnerPortalGate
{
    public const CSP = "default-src 'self'; script-src 'none'; style-src 'self'; img-src 'self' data:; font-src 'self'; "
        ."connect-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'";

    public const COOKIE = 'cuc_owner_session';

    private const HTML = ['Content-Type' => 'text/html; charset=UTF-8'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! OwnerHost::matches($request)) {
            return $next($request);
        }
        self::configureSession();

        if (! IpRanges::allows(self::allowList(), $request->ip())) {
            $response = response(view('owner.blocked', ['requestId' => RequestId::for($request)])->render(), 403, self::HTML);
        } elseif ($request->is('api', 'api/*')) {
            $response = response(view('owner.not-found', ['requestId' => RequestId::for($request)])->render(), 404, self::HTML);
        } else {
            $response = $next($request);
        }

        return self::withHeaders($response);
    }

    /** The portal's session settings; the store is made afresh when one under another cookie exists. */
    public static function configureSession(): void
    {
        config([
            'session.cookie' => self::COOKIE,
            'session.lifetime' => (int) config('cuc.owner_portal.idle_minutes', 15),
            'session.expire_on_close' => false,
            'session.domain' => null,
            'session.path' => '/',
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'strict',
            'session.partitioned' => false,
        ]);
        $manager = app('session');
        foreach ($manager->getDrivers() as $store) {
            if ($store->getName() !== self::COOKIE) {
                // A store made earlier in this process (a test, a worker) has the app's cookie: the
                // portal's store, and the guards that read it, are made afresh.
                $manager->forgetDrivers();
                app()->forgetInstance('session.store');
                Auth::forgetGuards();
                break;
            }
        }
    }

    public static function withHeaders(Response $response): Response
    {
        $headers = $response->headers;
        $headers->set('Content-Security-Policy', self::CSP);
        $headers->set('Cache-Control', 'no-store, private');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /** @return list<string> */
    private static function allowList(): array
    {
        try {
            return IpRanges::current();
        } catch (Throwable) {
            return []; // no settings table yet: nothing to enforce
        }
    }
}
