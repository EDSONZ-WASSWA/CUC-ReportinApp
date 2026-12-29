<?php

namespace App\Services\System;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Release history (L252.3). The build writes `release.json` beside the code (version, commit, build
 * time); on each deploy `release:record` appends it, with the deploy time, to the history file. Both
 * files are read defensively: a missing or broken file reads as no release, never an error.
 */
final class Releases
{
    /** The history keeps the newest entries only. */
    public const KEEP = 200;

    /** @return array{version: ?string, commit: ?string, built_at: ?string}|null the release file, or null without one */
    public static function current(): ?array
    {
        $data = self::readJson((string) config('cuc.release.file'));

        return is_array($data) && ! array_is_list($data) ? self::entry($data) : null;
    }

    /** Phase 10 (L272.1): the Expo SDK the build used (`expo_sdk` in the release file), or null. */
    public static function expoSdk(): ?string
    {
        $data = self::readJson((string) config('cuc.release.file'));

        return is_array($data) ? self::text($data['expo_sdk'] ?? null, 20, '/^[0-9A-Za-z.~^\-]+$/') : null;
    }

    /**
     * The history, newest first.
     *
     * @return list<array{version: ?string, commit: ?string, built_at: ?string, deployed_at: ?string}>
     */
    public static function history(): array
    {
        $data = self::readJson((string) config('cuc.release.history'));
        if (! is_array($data) || ! array_is_list($data)) {
            return [];
        }
        $entries = [];
        foreach ($data as $row) {
            if (is_array($row)) {
                $entries[] = self::entry($row) + ['deployed_at' => self::time($row['deployed_at'] ?? null)];
            }
        }

        return array_reverse($entries);
    }

    /** When the current release was deployed, from its history entry; null when it was not recorded. */
    public static function deployedAt(array $release): ?string
    {
        foreach (self::history() as $entry) {
            if ($entry['commit'] === $release['commit'] && $entry['built_at'] === $release['built_at']) {
                return $entry['deployed_at'];
            }
        }

        return null;
    }

    /**
     * Appends the release file to the history with the deploy time. Returns the new entry, `false`
     * when the newest entry is already this release, or null when there is no release file.
     *
     * @return array<string, ?string>|false|null
     */
    public static function record(?CarbonImmutable $at = null): array|false|null
    {
        $release = self::current();
        if ($release === null) {
            return null;
        }
        $history = array_reverse(self::history()); // oldest first, as stored
        $last = end($history) ?: null;
        if ($last !== null && $last['commit'] === $release['commit'] && $last['built_at'] === $release['built_at']) {
            return false;
        }
        $entry = $release + ['deployed_at' => ($at ?? CarbonImmutable::now())->utc()->toIso8601String()];
        $history[] = $entry;
        $history = array_slice($history, -self::KEEP);
        self::writeAtomically((string) config('cuc.release.history'), $history);

        return $entry;
    }

    /** @return array{version: ?string, commit: ?string, built_at: ?string} */
    private static function entry(array $data): array
    {
        return [
            'version' => self::text($data['version'] ?? null, 50, '/^[0-9A-Za-z.+\-]+$/'),
            'commit' => self::text($data['commit'] ?? null, 40, '/^[0-9a-f]+$/i'),
            'built_at' => self::time($data['built_at'] ?? null),
        ];
    }

    private static function text(mixed $value, int $max, string $pattern): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value !== '' && strlen($value) <= $max && preg_match($pattern, $value) ? $value : null;
    }

    private static function time(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc()->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    private static function readJson(string $path): mixed
    {
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $raw = @file_get_contents($path);

        return $raw === false ? null : json_decode($raw, true);
    }

    /** Written to a temporary file in the same folder, then renamed over the old one. */
    private static function writeAtomically(string $path, array $data): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n", LOCK_EX);
        if (! @rename($tmp, $path)) {
            // Windows will not rename over an existing file: remove it first.
            @unlink($path);
            rename($tmp, $path);
        }
    }
}
