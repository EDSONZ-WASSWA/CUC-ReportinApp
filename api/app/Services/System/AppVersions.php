<?php

namespace App\Services\System;

use App\Support\Observability\AppClient;
use App\Support\Settings\Settings;
use Throwable;

/**
 * The forced update (L274.4): the minimum version and the store link per phone platform, from the
 * system settings, read through the same 30-second cache as maintenance so a phone's request costs
 * no settings query. Cleared when the settings change.
 */
final class AppVersions
{
    public const CACHE_KEY = 'cuc:app-versions';

    /** @return array{min_version: array{android: ?string, ios: ?string}, store_url: array{android: ?string, ios: ?string}} */
    public static function all(): array
    {
        return Maintenance::cache()->remember(self::CACHE_KEY, Maintenance::CACHE_SECONDS, fn () => self::load());
    }

    public static function minimum(string $client): ?string
    {
        return self::all()['min_version'][$client] ?? null;
    }

    public static function storeUrl(string $client): ?string
    {
        return self::all()['store_url'][$client] ?? null;
    }

    /** Must a request of $client at $version update first? Never for the web or an unknown version. */
    public static function updateRequired(?string $client, ?string $version): bool
    {
        if ($client === null || $version === null || ! in_array($client, AppClient::PHONES, true)) {
            return false;
        }
        $minimum = self::minimum($client);

        return $minimum !== null && AppClient::below($version, $minimum);
    }

    public static function forget(): void
    {
        Maintenance::cache()->forget(self::CACHE_KEY);
    }

    /** @return array{min_version: array{android: ?string, ios: ?string}, store_url: array{android: ?string, ios: ?string}} */
    private static function load(): array
    {
        $out = ['min_version' => ['android' => null, 'ios' => null], 'store_url' => ['android' => null, 'ios' => null]];
        try {
            $settings = Settings::instance();
            foreach (AppClient::PHONES as $client) {
                $min = trim((string) $settings->system("app.min_version.{$client}"));
                $url = trim((string) $settings->system("app.store_url.{$client}"));
                $out['min_version'][$client] = AppClient::isVersion($min) ? $min : null;
                $out['store_url'][$client] = $url === '' ? null : $url;
            }
        } catch (Throwable) {
            // No settings table yet: no minimum.
        }

        return $out;
    }
}
