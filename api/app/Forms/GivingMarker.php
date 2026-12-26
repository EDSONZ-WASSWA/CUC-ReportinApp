<?php

namespace App\Forms;

/**
 * L164 (D2): the giving marker cannot be taken off. A top-level section marked
 * `personal_data: "giving"` in a published version holds members' giving by name, which only the
 * D2 roles read. An element that keeps its key in a later version is the same data: when it now
 * sits in a section without the marker, its new reports would reach everyone the form's ticks
 * reach. So a draft in which a section is no longer marked while it keeps the key of a giving
 * section, or of a field, item or row of one (field keys are form-wide, inner block sections
 * included), cannot go to review or be published (`giving_marker_removed`).
 *
 * The elements: the section's own key (its rows and columns belong to it, as the D45 move copies
 * a table by its section key) and the keys of its scalar fields, items and table rows. Removing
 * an element, or the whole section, is allowed; so is moving a field into another giving section.
 *
 * This compares two definitions, so it is a review-flow check (FormChecks, FormSeeder), not a
 * definition vector.
 */
final class GivingMarker
{
    public const CODE = 'giving_marker_removed';

    /** Tables whose rows and columns are keyed inside their section, never form-wide. */
    private const SECTION_KEYED = ['matrix', 'church_table', 'repeating_table'];

    /**
     * @param  list<array<string, mixed>>  $published  the definitions (schema v2) of the form's published versions
     * @param  array<string, mixed>  $draft  the definition (schema v2) about to go to review or be published
     * @return list<array{path: string, code: string, message: string, severity: string, meta: array{keys: list<string>}}>
     */
    public static function removed(array $published, array $draft): array
    {
        $givingSections = [];
        $givingFields = [];
        foreach ($published as $definition) {
            foreach (self::sections($definition) as $section) {
                if (! self::isGiving($section)) {
                    continue;
                }
                if (is_string($section['key'] ?? null)) {
                    $givingSections[$section['key']] = true;
                }
                foreach (self::fieldKeys($section) as $key) {
                    $givingFields[$key] = true;
                }
            }
        }
        if ($givingSections === [] && $givingFields === []) {
            return [];
        }

        $issues = [];
        foreach (self::sections($draft) as $index => $section) {
            if (self::isGiving($section)) {
                continue;
            }
            $kept = [];
            if (is_string($section['key'] ?? null) && isset($givingSections[$section['key']])) {
                $kept[] = $section['key'];
            }
            foreach (self::fieldKeys($section) as $key) {
                if (isset($givingFields[$key]) && ! in_array($key, $kept, true)) {
                    $kept[] = $key;
                }
            }
            if ($kept !== []) {
                $issues[] = [
                    'path' => "sections[{$index}].personal_data",
                    'code' => self::CODE,
                    'message' => 'this section must keep personal_data "giving": it keeps elements of a giving section of a published version ('.implode(', ', $kept).')',
                    'severity' => 'error',
                    'meta' => ['keys' => $kept],
                ];
            }
        }

        return $issues;
    }

    /** @return array<int, array<string, mixed>> the top-level sections, by their index */
    private static function sections(array $definition): array
    {
        $sections = $definition['sections'] ?? null;

        return is_array($sections) && array_is_list($sections)
            ? array_filter($sections, 'is_array')
            : [];
    }

    private static function isGiving(array $section): bool
    {
        return ($section['personal_data'] ?? null) === 'giving';
    }

    /**
     * The form-wide keys a section holds: its fields, items and table rows, and those of its inner
     * block sections. Headings and blank rows hold no answer and are skipped.
     *
     * @return list<string>
     */
    private static function fieldKeys(array $section): array
    {
        $keys = [];
        if (! in_array($section['layout'] ?? null, self::SECTION_KEYED, true)) {
            foreach (['fields', 'items', 'rows'] as $list) {
                foreach (is_array($section[$list] ?? null) ? $section[$list] : [] as $element) {
                    if (is_array($element) && ! in_array($element['type'] ?? null, DefinitionValidator::MARKER_TYPES, true)
                        && is_string($element['key'] ?? null) && $element['key'] !== '') {
                        $keys[] = $element['key'];
                    }
                }
            }
        }
        foreach (is_array($section['block_sections'] ?? null) ? $section['block_sections'] : [] as $inner) {
            if (is_array($inner)) {
                array_push($keys, ...self::fieldKeys($inner));
            }
        }

        return $keys;
    }
}
