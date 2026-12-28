<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The compiled report's workbook (L197): the paper layout with the totals first, then the
 * "Districts" sheet (one row per district, zone subtotals and the conference total). Values only.
 */
final class CompiledWorkbookExport implements Export, WithMultipleSheets
{
    /** @param array<string, mixed> $compiled Compiler::build() */
    public function __construct(private array $compiled, private ?string $currency, private int $conferenceId) {}

    public function sheets(): array
    {
        return [
            new PaperSheetExport($this->compiled['paper'], $this->currency, $this->conferenceId),
            new CompiledDistrictsSheet($this->compiled['sheet'], $this->currency, (string) ($this->compiled['paper']['locale'] ?? 'en')),
        ];
    }
}
