<?php

namespace App\Support\Logging;

use App\Support\Observability\RequestId;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Sentry\UserDataBag;
use Throwable;

/**
 * L270.2: every Sentry event and breadcrumb of the API passes here before it is sent, with the
 * deny list of MaskSensitive (L269.2). What leaves the server:
 * - exceptions: class, masked message (a query by its SQLSTATE and its SQL with placeholders,
 *   never its bindings), frames with file, line and source lines, never their arguments;
 * - the request: method and URL without the query string; never a body, a cookie, a header or a
 *   query string;
 * - the user as an id only; the request id as a tag, to find the request line in the portal;
 * - extra, contexts, tags and breadcrumbs masked; breadcrumbs keep their category and level.
 * Referenced from `config/sentry.php` as `[class, method]`, so the config can still be cached.
 */
final class SentryScrubber
{
    /** The request fields that are kept; `url` loses its query string. */
    private const REQUEST_KEPT = ['method', 'url'];

    /** The contexts Sentry builds itself, about the server, never about a person. */
    private const TYPED_CONTEXTS = ['os', 'runtime', 'trace'];

    public static function beforeSend(Event $event, ?EventHint $hint = null): ?Event
    {
        $message = $event->getMessage();
        if ($message !== null) {
            $formatted = $event->getMessageFormatted();
            $event->setMessage(
                MaskSensitive::text($message),
                MaskSensitive::values($event->getMessageParams()),
                $formatted === null ? null : MaskSensitive::text($formatted),
            );
        }

        $event->setExceptions(self::exceptions($event->getExceptions(), $hint?->exception));
        $stacktrace = $event->getStacktrace();
        if ($stacktrace !== null) {
            $event->setStacktrace(self::stacktrace($stacktrace));
        }

        $event->setRequest(self::request($event->getRequest()));
        $event->setExtra(MaskSensitive::values($event->getExtra()));
        foreach ($event->getContexts() as $name => $data) {
            if (! in_array($name, self::TYPED_CONTEXTS, true) && is_array($data)) {
                $event->setContext((string) $name, MaskSensitive::values($data));
            }
        }
        $event->setTags(array_map(fn ($v) => MaskSensitive::text((string) $v), MaskSensitive::values($event->getTags())));
        $requestId = RequestId::current();
        if ($requestId !== null) {
            $event->setTag('request_id', $requestId);
        }

        $event->setUser(self::user($event->getUser()));
        $event->setBreadcrumb(array_values(array_filter(array_map(
            fn (Breadcrumb $b) => self::beforeBreadcrumb($b), $event->getBreadcrumbs()))));
        $event->setLogs([]);

        return $event;
    }

    public static function beforeBreadcrumb(Breadcrumb $breadcrumb): ?Breadcrumb
    {
        $message = $breadcrumb->getMessage();

        return new Breadcrumb(
            $breadcrumb->getLevel(),
            $breadcrumb->getType(),
            $breadcrumb->getCategory(),
            $message === null ? null : MaskSensitive::text($message),
            MaskSensitive::values($breadcrumb->getMetadata()),
            $breadcrumb->getTimestamp(),
        );
    }

    /**
     * Each exception's value masked; a database error by its codes and SQL only. The thrown
     * exception and the ones it wraps are matched to Sentry's entries by class.
     *
     * @param  list<ExceptionDataBag>  $bags
     * @return list<ExceptionDataBag>
     */
    private static function exceptions(array $bags, ?Throwable $thrown): array
    {
        $chain = [];
        for ($e = $thrown, $i = 0; $e !== null && $i < 10; $e = $e->getPrevious(), $i++) {
            $chain[] = $e;
        }
        foreach ($bags as $bag) {
            $match = null;
            foreach ($chain as $k => $e) {
                if (get_class($e) === $bag->getType()) {
                    $match = $e;
                    unset($chain[$k]);
                    break;
                }
            }
            $bag->setValue($match !== null ? MaskSensitive::message($match) : MaskSensitive::text($bag->getValue()));
            $stacktrace = $bag->getStacktrace();
            if ($stacktrace !== null) {
                $bag->setStacktrace(self::stacktrace($stacktrace));
            }
        }

        return array_values($bags);
    }

    /** Frames without their arguments. */
    private static function stacktrace(Stacktrace $stacktrace): Stacktrace
    {
        array_map(fn (Frame $frame) => $frame->setVars([]), $stacktrace->getFrames());

        return $stacktrace;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private static function request(array $request): array
    {
        $kept = array_intersect_key($request, array_flip(self::REQUEST_KEPT));
        if (isset($kept['url']) && is_string($kept['url'])) {
            $kept['url'] = MaskSensitive::text((string) strtok($kept['url'], '?#'));
        }

        return $kept;
    }

    private static function user(?UserDataBag $user): ?UserDataBag
    {
        $id = $user?->getId();

        return $id === null || $id === '' ? null : UserDataBag::createFromUserIdentifier($id);
    }
}
