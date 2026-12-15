<?php

namespace App\Forms\Formula;

/**
 * Context over plain arrays — the shared test vectors' shape, and a useful
 * reference for how the real submission context resolves paths. Tables are
 * nested row maps: values['t']['r1']['v'].
 */
final class ArrayContext implements Context
{
    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $prev
     * @param  array<string, int>  $churchCounts
     */
    public function __construct(
        private readonly array $values,
        private readonly array $prev = [],
        private readonly array $churchCounts = [],
        private readonly array $statsMetrics = [],
        private readonly array $monthlySums = [],
        private readonly array $prevYear = [],
        private readonly int $churchStatCount = 0,
        private readonly int $deptReportsCount = 0,
    ) {}

    public function resolve(array $path): mixed
    {
        if (count($path) === 1) {
            return $this->values[$path[0]] ?? null;
        }
        if (count($path) === 2) {
            $rows = $this->values[$path[0]] ?? null;
            if (! is_array($rows)) {
                return null;
            }

            return array_map(
                fn ($row) => is_array($row) ? ($row[$path[1]] ?? null) : null,
                array_values($rows),
            );
        }
        if (count($path) === 3) {
            $row = $this->values[$path[0]][$path[1]] ?? null;

            return is_array($row) ? ($row[$path[2]] ?? null) : null;
        }

        return null;
    }

    public function prev(string $fieldKey): mixed
    {
        return $this->prev[$fieldKey] ?? null;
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

    public function prevYear(string $fieldKey): mixed
    {
        return $this->prevYear[$fieldKey] ?? null;
    }

    public function churchStatCount(): int
    {
        return $this->churchStatCount;
    }

    public function deptReportsCount(): int
    {
        return $this->deptReportsCount;
    }
}
