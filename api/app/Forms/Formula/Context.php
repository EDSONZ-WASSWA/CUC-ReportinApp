<?php

namespace App\Forms\Formula;

/**
 * Host-provided resolution for field references and host functions.
 * The evaluator never touches answers directly — everything goes through here,
 * which is what lets `prev()` reach into previous submissions and
 * `church_count()` reach into the church register.
 */
interface Context
{
    /**
     * Resolves a field path: one segment for a plain field, two for a table
     * column (a list of values in row order), three for one table cell.
     * Unknown references must return null, never throw.
     *
     * @param  list<string>  $path
     */
    public function resolve(array $path): mixed;

    /** Same field in the same subject's previous period submission; null when there is none. */
    public function prev(string $fieldKey): mixed;

    /** Number of active entries of the given type in the subject's church register. */
    public function churchCount(string $type): int;

    /**
     * Cross-form reference: a metric from the subject's most recent Secretary's
     * Statistical Report at or before the current period. Null when none exists.
     */
    public function statsMetric(string $fieldKey): mixed;

    /**
     * Cross-form reference: the metric summed over the subject's monthly submissions
     * (district_monthly) that fall inside the current quarterly period. Null when none.
     */
    public function monthlySum(string $fieldKey): mixed;

    /**
     * Same field in the subject's latest earlier submission *of the same year* —
     * running-total columns compare against it; null across a year boundary and
     * when no earlier same-year submission exists. Row-aware like prev().
     */
    public function prevYear(string $fieldKey): mixed;

    /**
     * church_monthly column 14: submitted Secretary's Statistical Reports this
     * year containing a row for the church in the current row scope. District
     * scope or an unknown church returns 0.
     */
    public function churchStatCount(): int;

    /**
     * church_monthly column 15: submitted departmental forms for the subject
     * district this year (every form with an owning department). 0 when none.
     */
    public function deptReportsCount(): int;
}
