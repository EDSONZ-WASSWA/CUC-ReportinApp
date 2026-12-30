<?php

namespace App\Exceptions;

/** D66: 409 draft_conflict — paths both people changed; everything else of the save was kept. */
class DraftConflictException extends AppException
{
    /**
     * @param  list<array{path: string, theirs: mixed, mine: mixed, by: ?array, at: ?string, reason?: string}>  $paths
     * @param  array<string, list<string>>  $droppedRows  the rows the merged part dropped as blank, by id (L334, L335)
     * @param  array<string, list<string>>  $removedRows  the rows this save's cell paths named that the table no longer holds, by id (L335)
     */
    public function __construct(array $paths, int $answersVersion, array $droppedRows = [], array $removedRows = [])
    {
        parent::__construct(409, 'draft_conflict', details: [
            'paths' => $paths, 'answers_version' => $answersVersion,
            'dropped_rows' => (object) $droppedRows, 'removed_rows' => (object) $removedRows,
        ]);
    }
}
