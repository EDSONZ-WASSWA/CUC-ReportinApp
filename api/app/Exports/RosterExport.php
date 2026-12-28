<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * GET submissions/roster.xlsx (L225.3): the roster, one row per entry. The Status column never shows
 * lateness (D53): a sent report is "Submitted", on time or late.
 */
class RosterExport implements FromArray, WithHeadings, WithTitle
{
    /** @param  list<list<string>>  $rows */
    public function __construct(private array $rows) {}

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return ['Zone', 'District', 'Form', 'Period', 'Due on', 'Status', 'Reference', 'Submitted at', 'Received at'];
    }

    public function title(): string
    {
        return 'Reports';
    }

    /** The paper word of an entry (D53, L230.1): Submitted, Waived, Returned, Not submitted or Not due. */
    public static function status(array $entry): string
    {
        return match (true) {
            in_array($entry['status'], ['sent', 'late'], true) => 'Submitted',
            $entry['waiver'] !== null => 'Waived',
            (bool) $entry['returned'] => 'Returned',
            $entry['status'] === 'not_submitted' => 'Not submitted',
            default => 'Not due',
        };
    }
}
