<?php

namespace App\Forms;

/**
 * "Not applicable" marks (L190, docs/form-definition-v2.md: a field marked N/A counts as filled).
 * A mark is keyed by the field's key, or, inside a `blocks` section, by its block path
 * `<section>.<block>.<field>` (that block only). Only a field whose definition has `na: true` may
 * carry one; only `true` marks are kept.
 */
final class NaFlags
{
    /**
     * The marks the definition allows, sorted by key.
     *
     * @param  array<mixed>  $flags  as sent (key => bool)
     * @return array<string, true>
     */
    public static function sanitise(Definition $definition, array $flags): array
    {
        [$fieldKeys, $blockFields] = self::allowed($definition);
        $out = [];
        foreach ($flags as $key => $value) {
            if (! in_array($value, [true, 1, '1', 'true'], true)) {
                continue;
            }
            $key = (string) $key;
            $parts = explode('.', $key);
            if (count($parts) === 1 && isset($fieldKeys[$key])) {
                $out[$key] = true;
            } elseif (count($parts) === 3 && isset($blockFields[$parts[0]][$parts[2]]) && preg_match('/^[A-Za-z0-9_]+$/', $parts[1])) {
                $out[$key] = true;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The marks one block is measured and printed with: the field-key marks plus that block's own
     * block-path marks, by field key.
     *
     * @param  array<string, mixed>  $flags
     * @return array<string, mixed>
     */
    public static function forBlock(array $flags, string $section, string $blockKey): array
    {
        $prefix = $section.'.'.$blockKey.'.';
        $out = [];
        foreach ($flags as $key => $value) {
            $key = (string) $key;
            if (! str_contains($key, '.')) {
                $out[$key] = $value;
            } elseif (str_starts_with($key, $prefix)) {
                $out[substr($key, strlen($prefix))] = $value;
            }
        }

        return $out;
    }

    /**
     * The section a mark belongs to (for the history's section cut): a block path's first part, or
     * the section of the field with that key; null when the definition has no such field.
     */
    public static function sectionOf(Definition $definition, string $key): ?string
    {
        if (str_contains($key, '.')) {
            return explode('.', $key)[0];
        }
        foreach ($definition->fields() as $field) {
            if ($field['key'] === $key) {
                return $field['section_key'];
            }
        }
        foreach ($definition->sections() as $section) {
            if (($section['layout'] ?? null) === 'blocks') {
                foreach ($definition->blockDefinition($section)->fields() as $field) {
                    if ($field['key'] === $key) {
                        return $section['key'];
                    }
                }
            }
        }

        return null;
    }

    /**
     * One change per mark set or lifted: `{path: "na_flags.<key>", old, new}` with booleans.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{path: string, old: bool, new: bool}>
     */
    public static function changes(array $before, array $after): array
    {
        $keys = array_unique([...array_keys($before), ...array_keys($after)]);
        sort($keys);
        $out = [];
        foreach ($keys as $key) {
            $old = ($before[$key] ?? false) === true;
            $new = ($after[$key] ?? false) === true;
            if ($old !== $new) {
                $out[] = ['path' => 'na_flags.'.$key, 'old' => $old, 'new' => $new];
            }
        }

        return $out;
    }

    /** The prefix of a mark's path in `changed_paths` and in the history (L193). */
    public const PATH_PREFIX = 'na_flags.';

    /** Is this a mark's path (`na_flags.<key>`) rather than an answer's? */
    public static function isPath(string $path): bool
    {
        return str_starts_with($path, self::PATH_PREFIX) && strlen($path) > strlen(self::PATH_PREFIX);
    }

    /** The mark's key of a path `na_flags.<key>`. */
    public static function keyOf(string $path): string
    {
        return substr($path, strlen(self::PATH_PREFIX));
    }

    /**
     * L193: the marks after a save or an edit. A mark changes only where $paths names
     * `na_flags.<key>`: `$sent[<key>]` true sets it, false or absent lifts it. Every other key of
     * $sent is ignored, so a client that names no mark path never changes the stored marks.
     *
     * @param  array<string, mixed>  $stored  the marks now
     * @param  array<mixed>  $sent  the request's `na_flags`
     * @param  list<string>  $paths  the request's `changed_paths` (answer paths are skipped)
     * @return array<string, true>
     */
    public static function applyPaths(Definition $definition, array $stored, array $sent, array $paths): array
    {
        $flags = self::sanitise($definition, $stored);
        foreach ($paths as $path) {
            if (! self::isPath((string) $path)) {
                continue;
            }
            $key = self::keyOf((string) $path);
            if (in_array($sent[$key] ?? false, [true, 1, '1', 'true'], true)) {
                $flags[$key] = true;
            } else {
                unset($flags[$key]);
            }
        }

        return self::sanitise($definition, $flags);
    }

    /**
     * L193: a field marked not applicable has no value. The answers with the value of every marked
     * field removed (a field-key mark inside blocks clears that field in every block).
     *
     * @param  array<string, mixed>  $answers
     * @param  array<string, mixed>  $flags
     * @return array<string, mixed>
     */
    public static function clearMarked(Definition $definition, array $answers, array $flags): array
    {
        foreach (self::answerPaths($definition, $answers, $flags) as $path) {
            $answers = self::forget($answers, explode('.', $path));
        }

        return $answers;
    }

    /** $data without the value at $parts (unchanged when the path is not there). */
    private static function forget(array $data, array $parts): array
    {
        $head = array_shift($parts);
        if ($parts === []) {
            unset($data[$head]);
        } elseif (is_array($data[$head] ?? null)) {
            $data[$head] = self::forget($data[$head], $parts);
        }

        return $data;
    }

    /**
     * The answer paths the marks in $flags cover: `<section>.<field>`, or inside a block
     * `<section>.<block>.<inner section>.<field>` (every active block for a field-key mark).
     *
     * @param  array<string, mixed>  $answers
     * @param  array<string, mixed>  $flags
     * @return list<string>
     */
    public static function answerPaths(Definition $definition, array $answers, array $flags): array
    {
        $marked = fn (string $key) => ($flags[$key] ?? false) === true;
        $out = [];
        foreach ($definition->fields() as $field) {
            if (! empty($field['na']) && $marked($field['key'])) {
                $out[] = $field['section_key'].'.'.$field['key'];
            }
        }
        foreach ($definition->sections() as $section) {
            if (($section['layout'] ?? null) !== 'blocks' || ! is_array($answers[$section['key']] ?? null)) {
                continue;
            }
            $inner = $definition->blockDefinition($section)->fields();
            foreach ($answers[$section['key']] as $blockKey => $block) {
                if (! is_array($block) || str_starts_with((string) $blockKey, '_totals')) {
                    continue;
                }
                foreach ($inner as $field) {
                    if (! empty($field['na']) && ($marked($field['key']) || $marked($section['key'].'.'.$blockKey.'.'.$field['key']))) {
                        $out[] = $section['key'].'.'.$blockKey.'.'.$field['section_key'].'.'.$field['key'];
                    }
                }
            }
        }

        return $out;
    }

    /** @return array{0: array<string, true>, 1: array<string, array<string, true>>} field keys; blocks section => its field keys */
    private static function allowed(Definition $definition): array
    {
        $fieldKeys = [];
        $blockFields = [];
        foreach ($definition->fields() as $field) {
            if (! empty($field['na'])) {
                $fieldKeys[$field['key']] = true;
            }
        }
        foreach ($definition->sections() as $section) {
            if (($section['layout'] ?? null) !== 'blocks') {
                continue;
            }
            foreach ($definition->blockDefinition($section)->fields() as $field) {
                if (! empty($field['na'])) {
                    $fieldKeys[$field['key']] = true;
                    $blockFields[$section['key']][$field['key']] = true;
                }
            }
        }

        return [$fieldKeys, $blockFields];
    }
}
