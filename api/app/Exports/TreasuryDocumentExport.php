<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Phase 11: a treasury document (App\Services\Treasury\TreasuryDocument) as one sheet: the title,
 * the lines, then each table with its caption, header, rows and total, a blank row between.
 */
final class TreasuryDocumentExport implements FromArray, WithStrictNullComparison, WithTitle
{
    public function __construct(private readonly array $doc) {}

    public function array(): array
    {
        $rows = [];
        if (($this->doc['organisation'] ?? '') !== '') {
            $rows[] = [$this->doc['organisation']];
        }
        $rows[] = [$this->doc['title']];
        foreach ($this->doc['lines'] ?? [] as $line) {
            $rows[] = [$line];
        }
        foreach ($this->doc['tables'] ?? [] as $table) {
            $rows[] = [];
            if (($table['caption'] ?? '') !== '') {
                $rows[] = [$table['caption']];
            }
            $rows[] = $table['head'];
            foreach ($table['rows'] as $row) {
                $rows[] = array_values($row);
            }
            if (! empty($table['foot'])) {
                $rows[] = $table['foot'];
            }
        }

        return $rows;
    }

    public function title(): string
    {
        return mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', (string) $this->doc['title']) ?? 'Sheet', 0, 31);
    }
}
