<?php

namespace App\Support\Observability;

use Illuminate\Http\Request;

/**
 * The app's three request headers (L268.1, L270.5): `X-App-Client` (web, ios or android),
 * `X-App-Version` (`<version>` or `<version>+<build>`) and `X-App-Screen` (the route pattern of
 * the screen). Each is optional; a value that breaks its rule is ignored, never an error.
 */
final class AppClient
{
    public const CLIENTS = ['web', 'ios', 'android'];

    public const PHONES = ['ios', 'android'];

    private const VERSION = '/^(\d{1,5}(?:\.\d{1,5}){0,3})(?:\+([A-Za-z0-9._-]{1,40}))?$/';

    private const SCREEN = '/^[A-Za-z0-9\/_\-\[\]().]{1,100}$/';

    public static function client(Request $request): ?string
    {
        $client = strtolower(trim((string) $request->headers->get('X-App-Client')));

        return in_array($client, self::CLIENTS, true) ? $client : null;
    }

    /** @return array{version: ?string, build: ?string} */
    public static function version(Request $request): array
    {
        return self::parseVersion((string) $request->headers->get('X-App-Version'));
    }

    /** @return array{version: ?string, build: ?string} */
    public static function parseVersion(string $value): array
    {
        if (preg_match(self::VERSION, trim($value), $m) !== 1) {
            return ['version' => null, 'build' => null];
        }

        return ['version' => $m[1], 'build' => ($m[2] ?? '') !== '' ? $m[2] : null];
    }

    public static function screen(Request $request): ?string
    {
        $screen = trim((string) $request->headers->get('X-App-Screen'));

        return preg_match(self::SCREEN, $screen) === 1 ? $screen : null;
    }

    /** A version as `X-App-Version`'s version part, for the minimum-version settings. */
    public static function isVersion(string $value): bool
    {
        return preg_match('/^\d{1,5}(?:\.\d{1,5}){0,3}$/', $value) === 1;
    }

    /** Is $version below $minimum? Number by number (1.10.0 is above 1.9.0); the build is not compared. */
    public static function below(string $version, string $minimum): bool
    {
        return version_compare(self::normalise($version), self::normalise($minimum), '<');
    }

    /** `1.2` and `1.2.0` compare as equal. */
    private static function normalise(string $version): string
    {
        $parts = array_map('intval', explode('.', $version));

        return implode('.', array_pad($parts, 4, 0));
    }
}
