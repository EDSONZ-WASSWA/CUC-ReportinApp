<?php

namespace App\Http\Middleware\Owner;

use App\Http\Controllers\Owner\StylesheetController;
use App\Support\Observability\RequestId;
use App\Support\Owner\OwnerHost;
use App\Support\Security\IpRanges;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Global (L266, L267): on the owner host only.
 * - The portal's own session cookie: `cuc_owner_session`, host-only, Secure, HttpOnly,
 *   SameSite=Strict, 15 minutes, set before the web group starts the session.
 * - The IP allow-list (`portal.ip_allowlist`): an address outside it gets a plain 403 page, before
 *   the sign-in pages too. L283.14: it fails closed: only a missing settings table (a fresh
 *   install) means "no list"; any other error reading it answers a plain 500 page.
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

        try {
            $allowList = self::allowList();
        } catch (Throwable $e) {
            report($e);
            $allowList = null;
        }
        if ($allowList === null) {
            $response = response(view('owner.plain-error', ['status' => 500, 'message' => __('owner.errors.500'),
                'requestId' => RequestId::for($request)])->render(), 500, self::HTML);
        } elseif (! IpRanges::allows($allowList, $request->ip())) {
            $response = response(view('owner.blocked', ['requestId' => RequestId::for($request)])->render(), 403, self::HTML);
        } elseif ($request->is('api', 'api/*')) {
            $response = response(view('owner.not-found', ['requestId' => RequestId::for($request)])->render(), 404, self::HTML);
        } else {
            $response = $next($request);
        }
        $stylesheet = $request->is('owner.css') && $response->getStatusCode() === 200;

        return tap(self::withHeaders($response), function (Response $response) use ($stylesheet) {
            if ($stylesheet) {
                $response->headers->set('Cache-Control', StylesheetController::CACHE_CONTROL);
            }
        });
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

    /**
     * The allow-list. The settings reader turns a database error into the default (no list), so
     * the table is probed first: a missing table is a fresh install (nothing to enforce), any other
     * error is thrown, and the gate fails closed.
     *
     * @return list<string>
     */
    private static function allowList(): array
    {
        try {
            DB::table('settings')->limit(1)->exists();
        } catch (QueryException $e) {
            if (self::missingTable($e)) {
                return [];
            }
            throw $e;
        }

        return IpRanges::current();
    }

    /** MariaDB/MySQL 1146 (42S02), PostgreSQL 42P01, SQLite "no such table". */
    private static function missingTable(QueryException $e): bool
    {
        $info = $e->errorInfo ?? [];

        return ($info[0] ?? null) === '42S02' || ($info[0] ?? null) === '42P01' || (int) ($info[1] ?? 0) === 1146
            || str_contains(strtolower((string) ($info[2] ?? '')), 'no such table');
    }
}
