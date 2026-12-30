<?php

namespace App\Services\Treasury;

use App\Forms\DefinitionValidator;
use App\Models\Giver;
use App\Services\SubmissionService;

/**
 * Phase 11 (L310.4): the paths a finding may name in its report's own version. They are the answer
 * paths of `answers` and of the N/A marks; a repeating table's row is its 0-based index in the
 * JSON array (`cash_book.3.fund_tithe` is the fourth row). A correction may name any input field:
 * not calculated, read-only or automatic, not an attachment, sign-off or heading, not a seeded cell.
 */
final class FindingPaths
{
    private const NOT_INPUT = ['calculated', 'auto', 'attachment', 'static_text', 'heading', 'blank', 'declaration'];

    private const NUMBERS = ['integer', 'decimal', 'percent', 'currency', 'rating'];

    /**
     * L336.8: a path as the report's rows stand now: a `~<id>` row segment becomes the row's place
     * (0-based); null when no row of the report holds that id. An index path is returned as it is.
     */
    public static function place(array $answers, string $path): ?string
    {
        return SubmissionService::resolvePath($answers, $path);
    }

    /**
     * L336.8: a path with each repeating-table row named by its id (`cash_book.~k3x9m2p7qa.fund_tithe`),
     * read from the row at that place in $answers, inside blocks too; a row without an id keeps its place.
     */
    public static function byId(array $definition, array $answers, string $path): string
    {
        $parts = explode('.', $path);
        $section = self::section($definition, $parts[0]);

        return $section === null ? $path : implode('.', [$parts[0], ...self::ids($section, (array) ($answers[$parts[0]] ?? []), array_slice($parts, 1))]);
    }

    /**
     * L336.8: a stored path as a person reads it: the row's place now, or, for a row named by an id
     * the report no longer holds, `$removed` in that row's place (never the id).
     */
    public static function printed(array $answers, ?string $path, string $removed): string
    {
        if ($path === null || $path === '') {
            return '';
        }

        return self::place($answers, $path) ?? (string) preg_replace('/(^|\.)~[a-z0-9]{10}(?=\.|$)/', '$1'.$removed, $path);
    }

    /**
     * @param  list<string>  $rest
     * @return list<string>
     */
    private static function ids(array $section, array $answers, array $rest): array
    {
        if ($rest === []) {
            return $rest;
        }
        $layout = $section['layout'] ?? 'fields';
        if ($layout === 'repeating_table' && ctype_digit($rest[0])) {
            $id = is_array($answers[(int) $rest[0]] ?? null) ? ($answers[(int) $rest[0]][SubmissionService::ROW_ID] ?? null) : null;
            if (SubmissionService::isRowId($id)) {
                $rest[0] = '~'.$id;
            }

            return $rest;
        }
        if ($layout === 'blocks' && count($rest) >= 3) {
            foreach ($section['block_sections'] ?? [] as $sub) {
                if (is_array($sub) && ($sub['key'] ?? null) === $rest[1]) {
                    return [$rest[0], $rest[1], ...self::ids($sub, (array) ($answers[$rest[0]][$rest[1]] ?? []), array_slice($rest, 2))];
                }
            }
        }

        return $rest;
    }

    /** Whether a path names a section, a row or a cell of the version (and, for rows, one that exists). */
    public static function exists(array $definition, array $answers, string $path): bool
    {
        // L336.8: a row may be named by its id; it is checked at its place.
        $path = self::place($answers, $path);
        if ($path === null) {
            return false;
        }
        $parts = explode('.', $path);
        $section = self::section($definition, $parts[0]);
        if ($section === null) {
            return false;
        }
        if (count($parts) === 1) {
            return true;
        }

        return self::resolve($section, (array) ($answers[$parts[0]] ?? []), array_slice($parts, 1), true) !== null;
    }

    /**
     * The element (field, row or column) an input cell path names, or null when it names none.
     *
     * @return array<string, mixed>|null
     */
    public static function inputCell(array $definition, array $answers, string $path): ?array
    {
        $path = self::place($answers, $path);
        if ($path === null) {
            return null;
        }
        $parts = explode('.', $path);
        $section = self::section($definition, $parts[0]);
        if ($section === null || count($parts) < 2) {
            return null;
        }
        $element = self::resolve($section, (array) ($answers[$parts[0]] ?? []), array_slice($parts, 1), false);

        return $element !== null && self::isInput($element) ? $element : null;
    }

    /** Whether a correction's value suits the element's type (null clears it). */
    public static function validValue(array $element, mixed $value, int $churchId): bool|string
    {
        if ($value === null) {
            return true;
        }
        $type = (string) ($element['type'] ?? 'text');

        return match (true) {
            $type === 'integer' => is_int($value) || (is_string($value) && preg_match('/^-?\d{1,15}$/', $value) === 1),
            in_array($type, self::NUMBERS, true) => (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) && abs((float) $value) < 1e15,
            $type === 'yes_no' => is_bool($value),
            $type === 'single_choice' => is_string($value) && in_array($value, self::options($element), true),
            in_array($type, ['multi_choice', 'checkbox_group'], true) => is_array($value) && array_is_list($value)
                && array_diff($value, self::options($element)) === [],
            $type === 'giver' => self::giverValue($value, $churchId),
            default => is_string($value) && mb_strlen($value) <= 1000,
        };
    }

    /** `{giver_id}` of a live giver of the church, or `{loose: true}`; `giver_not_in_church` otherwise. */
    private static function giverValue(mixed $value, int $churchId): bool|string
    {
        if (! is_array($value)) {
            return false;
        }
        if (($value['loose'] ?? null) === true && count($value) === 1) {
            return true;
        }
        $id = $value['giver_id'] ?? null;
        if (! is_int($id) || count($value) !== 1) {
            return false;
        }
        $known = Giver::query()->whereKey($id)->where('church_id', $churchId)->whereNull('merged_into_id')->whereNull('anonymised_at')->exists();

        return $known ? true : 'giver_not_in_church';
    }

    /** @return list<string> */
    private static function options(array $element): array
    {
        return array_values(array_filter(array_map(fn ($o) => is_array($o) ? ($o['value'] ?? null) : null, (array) ($element['options'] ?? [])), 'is_string'));
    }

    private static function isInput(array $element): bool
    {
        return empty($element['calc']) && empty($element['read_only']) && empty($element['auto']) && empty($element['_seeded'])
            && ! in_array($element['type'] ?? null, self::NOT_INPUT, true) && ($element['layout'] ?? null) !== 'sign_off'
            && empty($element['row']);
    }

    private static function section(array $definition, string $key): ?array
    {
        foreach ($definition['sections'] ?? [] as $section) {
            if (is_array($section) && ($section['key'] ?? null) === $key) {
                return $section;
            }
        }

        return null;
    }

    /**
     * The element the rest of a path names inside a section, or null. With `$rows`, a path that
     * stops at a row (a repeating, matrix, church or block row) names that row.
     *
     * @param  list<string>  $rest
     * @return array<string, mixed>|null
     */
    private static function resolve(array $section, array $answers, array $rest, bool $rows): ?array
    {
        $layout = $section['layout'] ?? 'fields';
        $find = fn (array $list, string $key) => collect($list)->first(fn ($e) => is_array($e) && ($e['key'] ?? null) === $key
            && ! in_array($e['type'] ?? null, DefinitionValidator::MARKER_TYPES, true));

        switch ($layout) {
            case 'fields':
            case 'two_column_items':
            case 'narrative':
            case 'table':
                return count($rest) === 1 ? $find([...($section['fields'] ?? []), ...($section['items'] ?? []), ...($section['rows'] ?? [])], $rest[0]) : null;
            case 'repeating_table':
                if (! ctype_digit($rest[0]) || ! array_key_exists((int) $rest[0], $answers) || ! is_array($answers[(int) $rest[0]])) {
                    return null;
                }
                if (count($rest) === 1) {
                    return $rows ? ['key' => $rest[0], 'row' => true] : null;
                }
                $column = count($rest) === 2 ? $find($section['columns'] ?? [], $rest[1]) : null;
                $seed = is_array($section['seed_rows'] ?? null) ? ($section['seed_rows'][(int) $rest[0]] ?? null) : null;

                return $column === null ? null : $column + (is_array($seed) && array_key_exists($rest[1], $seed) ? ['_seeded' => true] : []);
            case 'church_table':
                if ($rest[0] === '_totals' || ! is_array($answers[$rest[0]] ?? null)) {
                    return null;
                }

                return count($rest) === 1 ? ($rows ? ['key' => $rest[0], 'row' => true] : null)
                    : (count($rest) === 2 ? $find($section['columns'] ?? [], $rest[1]) : null);
            case 'matrix':
                $row = $find($section['rows'] ?? [], $rest[0]);
                if ($row === null) {
                    return null;
                }
                if (count($rest) === 1) {
                    return $rows ? $row : null;
                }
                $column = count($rest) === 2 ? $find($section['columns'] ?? [], $rest[1]) : null;
                if ($column === null) {
                    return null;
                }

                // A cell is an input only when neither its row nor its column is calculated or filled.
                return array_merge($row, $column, [
                    'calc' => ($row['calc'] ?? null) ?: ($column['calc'] ?? null),
                    'read_only' => ! empty($row['read_only']) || ! empty($column['read_only']),
                    'rollup' => $row['rollup'] ?? $column['rollup'] ?? null,
                    'type' => ($column['type'] ?? null) ?: ($row['type'] ?? null),
                ]);
            case 'blocks':
                if (! is_array($answers[$rest[0]] ?? null)) {
                    return null;
                }
                if (count($rest) === 1) {
                    return $rows ? ['key' => $rest[0], 'row' => true] : null;
                }
                foreach ($section['block_sections'] ?? [] as $sub) {
                    if (is_array($sub) && ($sub['key'] ?? null) === $rest[1] && count($rest) >= 3) {
                        return self::resolve($sub, (array) ($answers[$rest[0]][$rest[1]] ?? []), array_slice($rest, 2), $rows);
                    }
                }

                return null;
            default:
                return null;
        }
    }
}
