<?php

namespace App\Forms;

use App\Forms\Formula\Context;

/**
 * Resolves formula references against one submission's answers.
 *
 * Answers shape (nested by section key):
 *  - scalar fields:            answers[section][key] = scalar|null
 *  - single-value table rows:  answers[section][rowKey] = scalar|null
 *  - matrix/church tables:     answers[section][rowKey][colKey] = scalar|null
 *  - repeating tables:         answers[section] = list of row maps
 *  - blocks (scope switch):    answers[section][blockKey][key] = scalar|null
 *
 * Resolution rules for $x / $t.c / $t[r].c:
 *  - one segment: the current row scope first (when evaluating a row calc), then scalar fields
 *    anywhere in the form. Unknown is null, never an error. L325: inside a table row, a column of
 *    that table is read from that row only (blank when the row does not hold it), and the search
 *    for a field never enters a table (repeating table, matrix, church table), whatever its
 *    stored shape (a list, or rows keyed with `_totals`).
 *  - two segments: column list across the rows of that table/section.
 *  - three segments: one cell.
 */
class SubmissionContext implements Context
{
    /**
     * @param  array<string, mixed>  $answers
     * @param  array<string, mixed>  $prevAnswers  decoded answers of the previous period's submission
     * @param  array<string, int>  $churchCounts  register counts by type for the subject
     */
    public function __construct(
        private readonly array $answers,
        private readonly array $prevAnswers = [],
        private readonly array $churchCounts = [],
        private readonly array $statsMetrics = [],
        private readonly array $monthlySums = [],
        private readonly ?string $rowSection = null,
        private readonly int|string|null $rowKey = null,
        private readonly array $prevYearAnswers = [],
        private readonly array $rowChurchIds = [],
        private readonly array $churchStatCounts = [],
        private readonly int $deptReportsCount = 0,
        private readonly array $tables = [],
    ) {}

    /**
     * L325: the tables of these sections (repeating table, matrix, church table) with their
     * column keys, so a row reads only its own row and the field search never enters a table.
     * L330.5: a `blocks` section's own tables are listed as `<blocks>.*.<table>` (any block).
     *
     * @param  list<array<string, mixed>>  $sections
     * @return array<string, list<string>>
     */
    public static function tablesOf(array $sections): array
    {
        $out = [];
        foreach ($sections as $section) {
            if (! is_array($section) || ! is_string($section['key'] ?? null)) {
                continue;
            }
            if (($section['layout'] ?? null) === 'blocks') {
                foreach (self::tablesOf(is_array($section['block_sections'] ?? null) ? $section['block_sections'] : []) as $inner => $columns) {
                    $out[$section['key'].'.*.'.$inner] = $columns;
                }

                continue;
            }
            if (! in_array($section['layout'] ?? null, ['matrix', 'church_table', 'repeating_table'], true)) {
                continue;
            }
            $out[$section['key']] = array_values(array_filter(array_map(
                fn ($c) => is_array($c) && is_string($c['key'] ?? null) ? $c['key'] : null, $section['columns'] ?? [])));
        }

        return $out;
    }

    /** L330.5: the tables inside each block of a `blocks` section, by that section's key. @return array<string, array<string, true>> */
    private function blockTables(): array
    {
        $out = [];
        foreach (array_keys($this->tables) as $name) {
            $parts = explode('.*.', (string) $name, 2);
            if (count($parts) === 2) {
                $out[$parts[0]][$parts[1]] = true;
            }
        }

        return $out;
    }

    /** Same answers with a row scope for evaluating one row's calculated cells. */
    public function inRow(string $section, int|string $rowKey): self
    {
        return new static(
            $this->answers, $this->prevAnswers, $this->churchCounts, $this->statsMetrics, $this->monthlySums,
            $section, $rowKey, $this->prevYearAnswers, $this->rowChurchIds, $this->churchStatCounts, $this->deptReportsCount,
            $this->tables,
        );
    }

    public function resolve(array $path): mixed
    {
        return match (count($path)) {
            1 => $this->resolveScalar($path[0]),
            2 => $this->resolveColumn($path[0], $path[1]),
            3 => $this->resolveCell($path[0], $path[1], $path[2]),
            default => null,
        };
    }

    public function prev(string $fieldKey): mixed
    {
        // In a row scope the previous value for *this row* wins; the flat search
        // stays as the fallback for scalar fields (key is unique per form).
        if ($this->isRowColumn($this->prevAnswers, $fieldKey)) {
            return $this->prevInRow($this->prevAnswers, $fieldKey);
        }

        return $this->prevInRow($this->prevAnswers, $fieldKey)
            ?? $this->findScalar($this->prevAnswers, $fieldKey);
    }

    public function prevYear(string $fieldKey): mixed
    {
        if ($this->isRowColumn($this->prevYearAnswers, $fieldKey)) {
            return $this->prevInRow($this->prevYearAnswers, $fieldKey);
        }

        return $this->prevInRow($this->prevYearAnswers, $fieldKey)
            ?? $this->findScalar($this->prevYearAnswers, $fieldKey);
    }

    public function churchStatCount(): int
    {
        $churchId = $this->rowChurchIds[$this->rowSection.'.'.$this->rowKey] ?? null;

        return $churchId === null ? 0 : (int) ($this->churchStatCounts[$churchId] ?? 0);
    }

    public function deptReportsCount(): int
    {
        return $this->deptReportsCount;
    }

    /** The row-scoped cell of a previous submission's answers, when in a table row. */
    private function prevInRow(array $answers, string $fieldKey): mixed
    {
        if ($this->rowSection === null || $this->rowKey === null) {
            return null;
        }
        $row = $answers[$this->rowSection][$this->rowKey] ?? null;

        return is_array($row) && array_key_exists($fieldKey, $row) ? $row[$fieldKey] : null;
    }

    public function churchCount(string $type): int
    {
        return (int) ($this->churchCounts[$type] ?? 0);
    }

    public function statsMetric(string $fieldKey): mixed
    {
        return $this->statsMetrics[$fieldKey] ?? null;
    }

    public function monthlySum(string $fieldKey): mixed
    {
        return $this->monthlySums[$fieldKey] ?? null;
    }

    private function resolveScalar(string $key): mixed
    {
        if ($this->rowSection !== null) {
            $row = $this->answers[$this->rowSection][$this->rowKey] ?? null;
            if (is_array($row) && array_key_exists($key, $row)) {
                return self::cell($row[$key]);
            }
            // L325: a column of this table the row does not hold is blank, never another row's.
            if ($this->isRowColumn($this->answers, $key)) {
                return null;
            }
        }

        return $this->findScalar($this->answers, $key);
    }

    /**
     * L325: in a row scope, whether the key is a column of the row's table: by the definition's
     * columns when known, else when another row or the `_totals` row of the table holds it.
     */
    private function isRowColumn(array $answers, string $key): bool
    {
        if ($this->rowSection === null) {
            return false;
        }
        if (isset($this->tables[$this->rowSection])) {
            return in_array($key, $this->tables[$this->rowSection], true);
        }
        foreach (is_array($answers[$this->rowSection] ?? null) ? $answers[$this->rowSection] : [] as $row) {
            if (is_array($row) && ! array_is_list($row) && array_key_exists($key, $row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Depth-first search for a field with this key anywhere in the answers: a scalar leaf, or the
     * list a list-valued field holds (checkbox_group, multi_choice: the ticked values, L121). A
     * list of row maps is a repeating table, not a field, and its cells are never searched.
     * L325: nor are a table's of the definition, nor a stored table's (rows keyed with `_totals`).
     * L330.5: nor a table inside a block of a `blocks` section, with or without `_totals`.
     * L333: and a table of the level is never taken for the field, even stored empty (`[]`).
     *
     * @param  array<array-key, mixed>|null  $skip  the keys at this level that are tables (null: the top)
     */
    private function findScalar(array $answers, string $key, ?array $skip = null): mixed
    {
        $top = $skip === null;
        $skip ??= $this->tables;
        foreach ($answers as $k => $value) {
            // L333: a table of this level is never the field, not even stored empty (`[]`).
            if ($k === $key && ! isset($skip[$k]) && (! is_array($value) || self::isValueList($value))) {
                return $value;
            }
        }
        $blocks = $top ? $this->blockTables() : [];
        foreach ($answers as $k => $value) {
            if (is_array($value)) {
                // Repeating-table row lists are numerically indexed; their cells are not scalar fields.
                if (array_is_list($value) || array_key_exists('_totals', $value) || isset($skip[$k])) {
                    continue;
                }
                if (isset($blocks[$k])) {
                    foreach ($value as $block) {
                        $found = is_array($block) ? $this->findScalar($block, $key, $blocks[$k]) : null;
                        if ($found !== null) {
                            return $found;
                        }
                    }

                    continue;
                }
                $found = $this->findScalar($value, $key, []);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /** A list of plain values (a list-valued answer), empty included; a list of row maps is not. */
    private static function isValueList(array $value): bool
    {
        if (! array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (is_array($item)) {
                return false;
            }
        }

        return true;
    }

    private function resolveColumn(string $table, string $column): ?array
    {
        $rows = $this->answers[$table] ?? null;
        if (! is_array($rows)) {
            return null;
        }

        $out = [];
        if (array_is_list($rows)) {
            // repeating table: list of row maps
            foreach ($rows as $row) {
                $out[] = is_array($row) ? self::cell($row[$column] ?? null) : null;
            }

            return $out;
        }
        foreach ($rows as $rowKey => $row) {
            if (! is_array($row)) {
                continue;
            }
            if (array_is_list($row)) {
                continue; // blocks layer — not a table row
            }
            if ($rowKey === '_totals') {
                continue; // the computed totals row is never part of an aggregate
            }
            // L322.1: a giver cell reads as in a list (its id, or null for loose cash).
            $out[] = self::cell($row[$column] ?? null);
        }

        return $out === [] ? null : $out;
    }

    private function resolveCell(string $table, int|string $row, string $column): mixed
    {
        $rows = $this->answers[$table] ?? null;
        if (! is_array($rows)) {
            return null;
        }
        if (array_is_list($rows) && is_numeric($row)) {
            $target = $rows[(int) $row] ?? null;
        } else {
            $target = $rows[$row] ?? null;
        }

        return is_array($target) ? self::cell($target[$column] ?? null) : null;
    }

    /**
     * Phase 11 (L302.5): a `giver` cell reads as the giver's id, or null for loose cash (and for a
     * masked or anonymised cell), so `count` counts named rows and `countdistinct` counts givers.
     */
    public static function cell(mixed $value): mixed
    {
        if (is_array($value) && ! array_is_list($value) && (array_key_exists('giver_id', $value) || isset($value['loose']) || isset($value['masked']) || isset($value['anonymised']))) {
            return isset($value['giver_id']) && is_numeric($value['giver_id']) ? (int) $value['giver_id'] : null;
        }

        return $value;
    }
}
