<?php

namespace App\Exceptions;

/** D66: 409 draft_conflict — paths both people changed; everything else of the save was kept. */
class DraftConflictException extends AppException
{
    /**
     * @param  list<array{path: string, theirs: mixed, mine: mixed, by: array, at: string}>  $paths
     * @param  array<string, list<int>>  $droppedRows  the rows the merged part dropped as blank (L334)
     */
    public function __construct(array $paths, int $answersVersion, array $droppedRows = [])
    {
        parent::__construct(409, 'draft_conflict', details: ['paths' => $paths, 'answers_version' => $answersVersion, 'dropped_rows' => (object) $droppedRows]);
    }
}
