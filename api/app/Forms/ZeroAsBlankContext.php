<?php

namespace App\Forms;

/**
 * blank_as_zero: scalar leaf references resolve to 0 instead of null.
 * Columns still skip nulls in aggregates — the substitution applies to
 * arithmetic inputs, which is where forms use it (totals that must print 0).
 */
final class ZeroAsBlankContext extends SubmissionContext
{
    public function resolve(array $path): mixed
    {
        $value = parent::resolve($path);
        if (count($path) === 1 && $value === null) {
            return 0;
        }

        return $value;
    }
}
