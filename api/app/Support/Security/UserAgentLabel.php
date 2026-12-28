<?php

namespace App\Support\Security;

/**
 * "Chrome on Windows": the browser and system a web session's user agent names, for the device list
 * (L239.3, L256.3). Read once at sign-in from a few well-known markers; nothing else of the user
 * agent is kept. No library and no location database.
 */
final class UserAgentLabel
{
    /** Browser markers, checked in this order (Edge and Opera also say "Chrome", Chrome also says "Safari"). */
    private const BROWSERS = [
        'Edg/' => 'Edge', 'EdgA/' => 'Edge', 'EdgiOS/' => 'Edge',
        'OPR/' => 'Opera', 'Opera' => 'Opera',
        'SamsungBrowser/' => 'Samsung Internet',
        'Firefox/' => 'Firefox', 'FxiOS/' => 'Firefox',
        'CriOS/' => 'Chrome', 'Chrome/' => 'Chrome',
        'Safari/' => 'Safari',
    ];

    private const SYSTEMS = [
        'Windows' => 'Windows', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android',
        'CrOS' => 'ChromeOS', 'Macintosh' => 'macOS', 'Mac OS X' => 'macOS', 'Linux' => 'Linux',
    ];

    public static function of(?string $userAgent): string
    {
        $userAgent = (string) $userAgent;
        $browser = self::first(self::BROWSERS, $userAgent) ?? 'Browser';
        $system = self::first(self::SYSTEMS, $userAgent);

        return $system === null ? $browser : "{$browser} on {$system}";
    }

    /** @param  array<string, string>  $markers */
    private static function first(array $markers, string $text): ?string
    {
        foreach ($markers as $marker => $name) {
            if (str_contains($text, $marker)) {
                return $name;
            }
        }

        return null;
    }
}
