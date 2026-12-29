<?php

namespace App\Support\Observability;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The request line (L268.1, D90): one JSON line per API request, appended to
 * `requests-YYYY-MM-DD.jsonl` (UTC) with a lock. It holds the time, the request id, the method,
 * the route pattern (never the URL or the query), the status, the error envelope's code, the
 * duration, the peak memory, the user and conference ids, and the app's client, version and screen.
 * Never a body, another header's value, an IP address or a token. An append to a file needs no
 * database write and no daemon.
 */
final class RequestLines
{
    public const PREFIX = 'requests-';

    public const SLOW_PREFIX = 'slow-queries-';

    public const SUFFIX = '.jsonl';

    /** No line for these paths: the uptime check would crowd the log (L276.2). */
    private const SKIPPED = ['api/v1/health'];

    public static function directory(): string
    {
        return rtrim((string) config('cuc.observability.directory', storage_path('logs')), '/\\');
    }

    public static function enabled(): bool
    {
        return (bool) config('cuc.observability.request_lines', true);
    }

    public static function pathFor(CarbonImmutable $day, string $prefix = self::PREFIX): string
    {
        return self::directory().DIRECTORY_SEPARATOR.$prefix.$day->utc()->format('Y-m-d').self::SUFFIX;
    }

    public static function logged(Request $request): bool
    {
        return self::enabled() && $request->is('api/*') && ! in_array(trim($request->path(), '/'), self::SKIPPED, true);
    }

    /**
     * The line of a request that has been answered.
     *
     * @return array<string, mixed>
     */
    public static function line(Request $request, Response $response, float $startedAt): array
    {
        $user = self::user();
        $version = AppClient::version($request);
        $status = $response->getStatusCode();

        return [
            'time' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'request_id' => RequestId::for($request),
            'method' => $request->getMethod(),
            'route' => self::routeOf($request),
            'status' => $status,
            'error_code' => $status >= 400 ? self::errorCode($response) : null,
            'duration_ms' => (int) max(0, round((microtime(true) - $startedAt) * 1000)),
            'memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'user_id' => $user?->getAuthIdentifier(),
            'conference_id' => $user?->conference_id,
            'client' => AppClient::client($request),
            'app_version' => $version['version'],
            'app_build' => $version['build'],
            'screen' => AppClient::screen($request),
        ];
    }

    /** The route pattern (`api/v1/submissions/{submission}`), `(unmatched)` when no route answered. */
    public static function routeOf(Request $request): string
    {
        $route = $request->route();

        return is_object($route) && method_exists($route, 'uri') ? mb_substr((string) $route->uri(), 0, 191) : '(unmatched)';
    }

    /** Appends one line; a failure to write never fails the request. */
    public static function append(array $line, string $prefix = self::PREFIX): void
    {
        try {
            $directory = self::directory();
            if (! is_dir($directory)) {
                @mkdir($directory, 0775, true);
            }
            $json = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json !== false) {
                file_put_contents(self::pathFor(CarbonImmutable::now(), $prefix), $json."\n", FILE_APPEND | LOCK_EX);
            }
        } catch (Throwable) {
            // The request log is a help, never a reason to fail an answer.
        }
    }

    /** The signed-in account of an API request (Sanctum), only when authentication already found it. */
    public static function user(): mixed
    {
        $auth = app('auth');
        if (! $auth->hasResolvedGuards()) {
            return null;
        }
        $guard = $auth->guard('sanctum');

        return method_exists($guard, 'hasUser') && $guard->hasUser() ? $guard->user() : null;
    }

    /** The current Sanctum session, when one answered the request. */
    public static function token(): ?PersonalAccessToken
    {
        $user = self::user();
        $token = $user !== null && method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;

        return $token instanceof PersonalAccessToken ? $token : null;
    }

    /** `error.code` of the error envelope (L269), or null. */
    private static function errorCode(Response $response): ?string
    {
        if (! $response instanceof JsonResponse) {
            return null;
        }
        $code = $response->getData(true)['error']['code'] ?? null;

        return is_string($code) && preg_match('/^[a-z0-9_]{1,60}$/', $code) === 1 ? $code : null;
    }

    /**
     * The lines of one day's file, oldest first, from a byte offset; complete lines only (a line
     * still being written is left for the next read). L283.6: at most `$maxLines` lines and about
     * `$maxBytes` bytes (a line is never cut); the offset returned is where the next read starts.
     *
     * @return array{lines: list<array<string, mixed>>, offset: int}
     */
    public static function readFrom(string $path, int $offset, int $maxLines = PHP_INT_MAX, int $maxBytes = PHP_INT_MAX): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return ['lines' => [], 'offset' => $offset];
        }
        try {
            $size = (int) (fstat($handle)['size'] ?? 0);
            if ($offset > $size) {
                $offset = 0; // the file was replaced
            }
            fseek($handle, $offset);
            $lines = [];
            $read = $offset;
            $count = 0;
            while ($count < $maxLines && $read - $offset < $maxBytes && ($raw = fgets($handle)) !== false) {
                if (! str_ends_with($raw, "\n")) {
                    break; // a line still being written
                }
                $read += strlen($raw);
                $count++;
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $lines[] = $decoded;
                }
            }

            return ['lines' => $lines, 'offset' => $read];
        } finally {
            fclose($handle);
        }
    }
}
