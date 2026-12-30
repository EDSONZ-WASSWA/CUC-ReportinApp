<?php

namespace App\Http\Middleware;

use App\Exceptions\AppException;
use App\Models\User;
use App\Services\System\AppVersions;
use App\Services\System\Maintenance;
use App\Support\Observability\AppClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API group, last (L274.3, L274.4):
 * - while a maintenance window is on, `503 maintenance` for every request but the few the
 *   maintenance screen needs and those of an IT admin or a system owner (sign-in decides itself
 *   once it knows the account, in LoginService);
 * - a phone app below the minimum version of its platform gets `426 update_required`.
 * Maintenance is checked first. Both read a 30-second cache, never the database per request.
 */
final class MaintenanceAndUpdate
{
    /** Never refused: what the maintenance and update screens need. */
    private const ALWAYS_GET = ['api/v1/config', 'api/v1/health', 'api/v1/i18n/*', 'api/v1/privacy'];

    private const ALWAYS_POST = ['api/v1/auth/logout'];

    /** Sign-in answers 503 itself, after the right password, for an account maintenance does not exempt. */
    private const SIGN_IN = ['api/v1/auth/login', 'api/v1/auth/second-step', 'api/v1/auth/second-step/email'];

    public function handle(Request $request, Closure $next): Response
    {
        if (self::always($request)) {
            return $next($request);
        }
        $window = Maintenance::current();
        if ($window !== null) {
            if ($request->isMethod('POST') && $request->is(...self::SIGN_IN)) {
                return $next($request);
            }
            $user = Auth::guard('sanctum')->user();
            if (! Maintenance::exempt($user instanceof User ? $user : null)) {
                throw AppException::maintenance($window);
            }
        }

        $client = AppClient::client($request);
        $version = AppClient::version($request)['version'];
        if (AppVersions::updateRequired($client, $version)) {
            throw new AppException(426, 'update_required', details: [
                'min_version' => AppVersions::minimum((string) $client),
                'store_url' => AppVersions::storeUrl((string) $client),
            ]);
        }

        return $next($request);
    }

    private static function always(Request $request): bool
    {
        return (($request->isMethod('GET') || $request->isMethod('HEAD')) && $request->is(...self::ALWAYS_GET))
            || ($request->isMethod('POST') && $request->is(...self::ALWAYS_POST));
    }
}
