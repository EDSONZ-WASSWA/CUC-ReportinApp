<?php

namespace App\Forms;

/**
 * Percentage of required inputs that carry a typed value (or an na flag).
 * Blank is never zero; a typed zero counts as filled. na counts as complete.
 */
final class Completeness
{
    /**
     * @return array{pct: float, filled: int, total: int, missing: list<string>}
     */
    public static function measure(Definition $definition, array $answers, array $naFlags = []): array
    {
        $filled = 0;
        $total = 0;
        $missing = [];

        foreach ($definition->fields() as $field) {
            if (! ($field['required'] ?? false) || ! empty($field['calc'])) {
                continue;
            }
            $total++;
            $value = $answers[$field['section_key']][$field['key']] ?? null;
            $isNa = ($naFlags[$field['key']] ?? false) === true;
            if ($isNa || ($value !== null && $value !== '')) {
                $filled++;
            } else {
                $missing[] = $field['key'];
            }
        }

        // Required matrix columns count once per present row (a church row exists to be filled).
        foreach ($definition->sections() as $section) {
            if (! in_array($section['layout'], ['matrix', 'church_table'], true)) {
                continue;
            }
            $requiredColumns = array_filter($definition->columnsOf($section), fn ($c) => ($c['required'] ?? false) && empty($c['calc']));
            if (! $requiredColumns) {
                continue;
            }
            foreach (($answers[$section['key']] ?? []) as $rowKey => $row) {
                if ($rowKey === '_totals' || ! is_array($row)) {
                    continue;
                }
                foreach ($requiredColumns as $column) {
                    $total++;
                    $value = $row[$column['key']] ?? null;
                    if ($value !== null && $value !== '') {
                        $filled++;
                    } else {
                        $missing[] = $section['key'].'.'.$rowKey.'.'.$column['key'];
                    }
                }
            }
        }

        return [
            'pct' => $total === 0 ? 100.0 : round($filled / $total * 100, 2),
            'filled' => $filled,
            'total' => $total,
            'missing' => $missing,
        ];
    }
}
