<?php

namespace App\Support\Logging;

use App\Support\Observability\AppClient;
use App\Support\Observability\RequestId;
use App\Support\Observability\RequestLines;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * L269.3, L269.4: every log record written while a request is served carries, in `extra`, the
 * request id, the route pattern, the signed-in account's id (only when authentication has already
 * found it: this never looks anyone up) and the app's screen, so the log viewer can filter by them.
 */
final class RequestContext implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        try {
            $id = RequestId::current();
            if ($id === null) {
                return $record;
            }
            $request = app('request');
            $user = RequestLines::user() ?? self::ownerUser();

            return $record->with(extra: [
                ...$record->extra,
                'request_id' => $id,
                'route' => $request->route() !== null ? RequestLines::routeOf($request) : null,
                'user_id' => $user?->getAuthIdentifier(),
                'screen' => AppClient::screen($request),
            ]);
        } catch (Throwable) {
            return $record;
        }
    }

    /** The owner portal's account, when its guard has already read it. */
    private static function ownerUser(): mixed
    {
        $auth = app('auth');
        if (! $auth->hasResolvedGuards()) {
            return null;
        }
        $guard = $auth->guard('owner');

        return method_exists($guard, 'hasUser') && $guard->hasUser() ? $guard->user() : null;
    }
}
