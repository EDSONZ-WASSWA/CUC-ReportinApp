<?php

namespace App\Forms;

/**
 * Which blocks of a `blocks` section are live under the stored scope switch.
 * Per church: every church block. Whole district: only the `_district` block —
 * entries in the other mode are kept in answers but ignored everywhere.
 */
final class Blocks
{
    public const DISTRICT_KEY = '_district';

    /** @return list<int|string> */
    public static function activeKeys(array $section, array $answers): array
    {
        $blocks = $answers[$section['key']] ?? [];
        if (! is_array($blocks)) {
            return [];
        }
        $keys = array_keys(array_filter($blocks, 'is_array'));
        $scope = self::scope($answers, $keys);

        if ($scope === 'district') {
            return in_array(self::DISTRICT_KEY, $keys, true) ? [self::DISTRICT_KEY] : $keys;
        }

        return array_values(array_filter($keys, fn ($key) => $key !== self::DISTRICT_KEY));
    }

    /**
     * The stored scope (`_meta.scope`), defaulting to per-church when church
     * blocks exist and district otherwise.
     */
    public static function scope(array $answers, array $blockKeys): string
    {
        $stored = $answers['_meta']['scope'] ?? null;
        if (in_array($stored, ['per_church', 'district'], true)) {
            return $stored;
        }

        return in_array(self::DISTRICT_KEY, $blockKeys, true) && count($blockKeys) === 1
            ? 'district'
            : 'per_church';
    }
}
