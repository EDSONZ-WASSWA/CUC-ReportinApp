<?php

namespace App\Forms;

use App\Forms\Formula\Evaluator;

/**
 * Evaluates a definition's checks against recalculated answers.
 * A check expression is the violation condition: true means violated, null or
 * false mean not violated (blank inputs must not block submission on their own).
 */
final class Checks
{
    /**
     * @param  array<string, mixed>  $answers  already recalculated
     * @return list<array{id: string, severity: string, message: string, row: string|null}>
     */
    public static function evaluate(Definition $definition, array $answers, array $prevAnswers = [], array $churchCounts = [], array $statsMetrics = [], array $monthlySums = [], array $extras = []): array
    {
        $violations = [];
        $context = new SubmissionContext(...self::contextArgs($answers, $prevAnswers, $churchCounts, $statsMetrics, $monthlySums, $extras));

        foreach ($definition->checks() as $check) {
            if (Evaluator::evaluateString($check['expr'], $context) === true) {
                $violations[] = [
                    'id' => $check['id'],
                    'severity' => $check['severity'],
                    'message' => $check['message']['en'] ?? $check['id'],
                    'row' => null,
                ];
            }
        }

        foreach (self::rangeViolations($definition, $answers) as $violation) {
            $violations[] = $violation;
        }

        foreach ($definition->rowChecks() as $check) {
            $rows = $answers[$check['section']] ?? [];
            if (! is_array($rows)) {
                continue;
            }
            foreach ($rows as $rowKey => $row) {
                if ($rowKey === '_totals' || ! is_array($row)) {
                    continue;
                }
                $rowContext = (new SubmissionContext(...self::contextArgs($answers, $prevAnswers, $churchCounts, $statsMetrics, $monthlySums, $extras)))->inRow($check['section'], $rowKey);
                if (Evaluator::evaluateString($check['expr'], $rowContext) === true) {
                    $violations[] = [
                        'id' => $check['id'],
                        'severity' => $check['severity'],
                        'message' => $check['message']['en'] ?? $check['id'],
                        'row' => (string) $rowKey,
                    ];
                }
            }
        }

        // Block checks and inner range limits run per active block with block scope.
        foreach ($definition->sections() as $section) {
            if ($section['layout'] !== 'blocks') {
                continue;
            }
            $inner = $definition->blockDefinition($section);
            foreach (Blocks::activeKeys($section, $answers) as $blockKey) {
                $block = $answers[$section['key']][$blockKey];
                $prevBlock = $prevAnswers[$section['key']][$blockKey] ?? [];
                foreach ($section['block_checks'] ?? [] as $check) {
                    $blockContext = new SubmissionContext(...self::contextArgs($block, is_array($prevBlock) ? $prevBlock : [], $churchCounts, $statsMetrics, $monthlySums, $extras));
                    if (Evaluator::evaluateString($check['expr'], $blockContext) === true) {
                        $violations[] = [
                            'id' => $check['id'],
                            'severity' => $check['severity'],
                            'message' => $check['message']['en'] ?? $check['id'],
                            'row' => (string) $blockKey,
                        ];
                    }
                }
                foreach (self::rangeViolations($inner, $block) as $violation) {
                    $violation['row'] = trim((string) $blockKey.($violation['row'] ? '.'.$violation['row'] : ''), '.');
                    $violations[] = $violation;
                }
            }
        }

        return $violations;
    }

    /**
     * A church_table section flagged `require_church_rows` must have at least one
     * register row — a district with no churches in the register cannot submit an
     * empty financial report.
     *
     * @return list<array{id: string, severity: string, message: string, row: string|null}>
     */
    public static function emptyChurchTables(Definition $definition, array $answers): array
    {
        $violations = [];
        foreach ($definition->sections() as $section) {
            if ($section['layout'] !== 'church_table' || empty($section['require_church_rows'])) {
                continue;
            }
            $hasChurch = false;
            foreach (($answers[$section['key']] ?? []) as $row) {
                if (is_array($row) && isset($row['_church_id'])) {
                    $hasChurch = true;
                    break;
                }
            }
            if (! $hasChurch) {
                $violations[] = [
                    'id' => $section['key'].'-no-churches',
                    'severity' => 'error',
                    'message' => '"'.($section['title']['en'] ?? $section['key']).'" has no churches — none are registered for this district.',
                    'row' => null,
                ];
            }
        }

        return $violations;
    }

    /** Repeating-table rows must be fully blank or fully filled; half-filled rows are violations. */
    public static function incompleteRepeatingRows(Definition $definition, array $answers): array
    {
        $violations = [];
        foreach ($definition->sections() as $section) {
            if ($section['layout'] !== 'repeating_table') {
                continue;
            }
            $inputColumns = array_filter(
                $definition->columnsOf($section),
                fn ($c) => empty($c['calc']) && empty($c['read_only']) && ($c['type'] ?? null) !== 'auto',
            );
            if (! $inputColumns) {
                continue;
            }
            foreach (($answers[$section['key']] ?? []) as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $filled = 0;
                $total = 0;
                foreach ($inputColumns as $column) {
                    if (! ($column['required'] ?? false)) {
                        continue;
                    }
                    $total++;
                    if (! self::isBlank($row[$column['key']] ?? null)) {
                        $filled++;
                    }
                }
                if ($total > 0 && $filled > 0 && $filled < $total) {
                    $violations[] = [
                        'id' => $section['key'].'-row-incomplete',
                        'severity' => 'error',
                        'message' => 'Row '.((int) $index + 1).' of "'.$section['title']['en'].'" is half-filled. Complete it or clear it.',
                        'row' => (string) $index,
                    ];
                }
            }
        }

        return $violations;
    }

    /**
     * Numeric inputs violating a declared min/max are error violations. Blanks are
     * exempt — missing values are a completeness matter, not a range violation.
     *
     * @return list<array{id: string, severity: string, message: string, row: string|null}>
     */
    public static function rangeViolations(Definition $definition, array $answers): array
    {
        $violations = [];

        $checkValue = function (mixed $value, array $meta, string $label, ?string $row) use (&$violations): void {
            if (! is_numeric($value)) {
                return;
            }
            $number = $value + 0;
            if (isset($meta['min']) && $number < $meta['min']) {
                $violations[] = [
                    'id' => 'range-min',
                    'severity' => 'error',
                    'message' => "{$label} cannot be less than {$meta['min']}.",
                    'row' => $row,
                ];
            }
            if (isset($meta['max']) && $number > $meta['max']) {
                $violations[] = [
                    'id' => 'range-max',
                    'severity' => 'error',
                    'message' => "{$label} cannot be more than {$meta['max']}.",
                    'row' => $row,
                ];
            }
        };

        foreach ($definition->fields() as $field) {
            if (! isset($field['min']) && ! isset($field['max'])) {
                continue;
            }
            $label = $field['label']['en'] ?? $field['key'];
            $checkValue($answers[$field['section_key']][$field['key']] ?? null, $field, $label, null);
        }

        foreach ($definition->sections() as $section) {
            if (! in_array($section['layout'], ['matrix', 'church_table', 'repeating_table'], true)) {
                continue;
            }
            $columns = array_filter(
                $definition->columnsOf($section),
                fn ($c) => isset($c['min']) || isset($c['max']),
            );
            if (! $columns) {
                continue;
            }
            foreach (($answers[$section['key']] ?? []) as $rowKey => $row) {
                if ($rowKey === '_totals' || ! is_array($row)) {
                    continue;
                }
                foreach ($columns as $column) {
                    $label = $column['label']['en'] ?? $column['key'];
                    $checkValue($row[$column['key']] ?? null, $column, $label, (string) $rowKey);
                }
            }
        }

        return $violations;
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /** SubmissionContext constructor args including the extras bag (row counts, prev-year answers). */
    private static function contextArgs(array $answers, array $prevAnswers, array $churchCounts, array $statsMetrics, array $monthlySums, array $extras): array
    {
        return [
            $answers, $prevAnswers, $churchCounts, $statsMetrics, $monthlySums,
            null, null,
            $extras['prev_year_answers'] ?? [],
            $extras['row_church_ids'] ?? [],
            $extras['church_stats_counts'] ?? [],
            (int) ($extras['dept_reports_count'] ?? 0),
        ];
    }
}
