<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Phase 11: a treasury document (App\Services\Treasury\TreasuryDocument) as one sheet laid out as
 * the paper exports are (D30, L315.5.11): the organisation and title, the lines, then each table
 * with its caption, header, rows and total. Every figure of a right-aligned column is a number
 * with a format that prints it as the PDF does ("1,250,000.00"); A4 in the document's orientation,
 * fitted to the page width; widths from the longest text of each column; the first table's
 * header frozen and repeated on every printed page. Values only: no cell is a formula (every
 * value goes through TextSafeValueBinder).
 */
final class TreasuryDocumentExport implements FromArray, WithEvents, WithStrictNullComparison, WithTitle
{
    private const MIN_WIDTH = 6;

    private const MAX_WIDTH = 45;

    /** @var list<list<mixed>> */
    private array $rows = [];

    /** @var array<string, string> number formats by cell */
    private array $formats = [];

    /** @var array<string, string> horizontal alignment by cell */
    private array $aligns = [];

    /** @var list<array{0: int, 1: int}> table ranges (first and last sheet row, header included) */
    private array $tables = [];

    /** @var list<int> header rows */
    private array $heads = [];

    /** @var list<int> bold rows (captions, totals) */
    private array $bold = [];

    /** @var list<int> rows of text merged across the sheet */
    private array $texts = [];

    /** @var array<int, int> characters by column index */
    private array $widths = [];

    private ?int $frozen = null;

    private int $width = 1;

    public function __construct(private readonly array $doc)
    {
        $this->layout();
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function title(): string
    {
        return mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', (string) $this->doc['title']) ?? 'Sheet', 0, 31);
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $event) => $this->decorate($event->sheet->getDelegate())];
    }

    private function layout(): void
    {
        foreach ($this->doc['tables'] ?? [] as $table) {
            $this->width = max($this->width, count($table['head'] ?? []));
        }
        if (($this->doc['organisation'] ?? '') !== '') {
            $this->bold[] = $this->text((string) $this->doc['organisation']);
        }
        $this->bold[] = $this->text((string) $this->doc['title']);
        foreach ($this->doc['lines'] ?? [] as $line) {
            $this->text((string) $line);
        }
        foreach ($this->doc['tables'] ?? [] as $table) {
            // A blank line before each table. Every row holds a written cell: the sheet drops an empty
            // row (and appends each chunk after the highest written row), which would shift the cell
            // addresses the formats and alignments are kept by.
            $this->rows[] = [''];
            if (($table['caption'] ?? '') !== '') {
                $this->bold[] = $this->text((string) $table['caption']);
            }
            $align = array_values((array) ($table['align'] ?? []));
            $first = $this->cells(array_values($table['head'] ?? []), $align, false);
            $this->heads[] = $first;
            $this->frozen ??= $first;
            foreach ($table['rows'] ?? [] as $row) {
                $this->cells(array_values($row), $align, true);
            }
            if (($table['rows'] ?? []) === [] && ($table['empty'] ?? '') !== '') {
                $this->cells([(string) $table['empty']], [], false);
            }
            if (! empty($table['foot'])) {
                $this->bold[] = $this->cells(array_values($table['foot']), $align, true);
            }
            $this->tables[] = [$first, count($this->rows)];
        }
    }

    /** A line of text merged across the sheet; returns its row. */
    private function text(string $text): int
    {
        $this->rows[] = [$text];
        $row = count($this->rows);
        $this->texts[] = $row;

        return $row;
    }

    /**
     * A table row: figures of right-aligned columns as numbers, the rest as text.
     *
     * @param  list<mixed>  $cells
     * @param  list<string>  $align
     */
    private function cells(array $cells, array $align, bool $figures): int
    {
        $row = count($this->rows) + 1;
        $values = [];
        foreach ($cells as $i => $cell) {
            $horizontal = in_array($align[$i] ?? 'left', ['left', 'center', 'right'], true) ? ($align[$i] ?? 'left') : 'left';
            $figure = $figures && $horizontal === 'right' ? self::figure($cell) : null;
            $values[] = $figure === null ? ($cell === '' ? null : $cell) : $figure[0];
            $ref = Coordinate::stringFromColumnIndex($i + 1).$row;
            if ($figure !== null) {
                $this->formats[$ref] = $figure[1];
            }
            if ($horizontal !== 'left') {
                $this->aligns[$ref] = $horizontal;
            }
            $this->widths[$i] = max($this->widths[$i] ?? 0, mb_strlen((string) $cell));
        }
        if ($values === [] || array_filter($values, fn ($v) => $v !== null) === []) {
            $values[0] = '';
        }
        $this->rows[] = $values;

        return $row;
    }

    /**
     * A printed figure as a number and the format that prints it the same way: "1,250,000.00" is
     * 1250000.0 with `#,##0.00`, "12.50" is 12.5 with `0.00`, "3" is 3 with `0`. Anything else is text.
     *
     * @return array{0: int|float, 1: string}|null
     */
    private static function figure(mixed $cell): ?array
    {
        if (is_int($cell)) {
            return [$cell, '0'];
        }
        if (! is_string($cell) || preg_match('/^-?(?:\d{1,3}(?:,\d{3})+|\d{1,15})(?:\.(\d{1,4}))?$/', $cell, $m) !== 1) {
            return null;
        }
        $decimals = isset($m[1]) ? strlen($m[1]) : 0;
        $format = (str_contains($cell, ',') ? '#,##0' : '0').($decimals > 0 ? '.'.str_repeat('0', $decimals) : '');
        $plain = str_replace(',', '', $cell);

        return [$decimals > 0 ? (float) $plain : (int) $plain, $format];
    }

    private function decorate(Worksheet $sheet): void
    {
        $last = Coordinate::stringFromColumnIndex(max(1, $this->width));
        for ($i = 0; $i < $this->width; $i++) {
            $chars = max(self::MIN_WIDTH, min(self::MAX_WIDTH, ($this->widths[$i] ?? 0) + 2));
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($chars);
        }
        foreach ($this->texts as $row) {
            if ($this->width > 1) {
                $sheet->mergeCells("A{$row}:{$last}{$row}");
            }
            $sheet->getStyle("A{$row}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        }
        $sheet->getStyle('A1:'.$last.'2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        foreach ($this->bold as $row) {
            $sheet->getStyle("A{$row}:{$last}{$row}")->getFont()->setBold(true);
        }
        foreach ($this->heads as $row) {
            $sheet->getStyle("A{$row}:{$last}{$row}")->applyFromArray([
                'font' => ['bold' => true],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F0F0F0']],
            ]);
        }
        foreach ($this->tables as [$first, $end]) {
            $sheet->getStyle("A{$first}:{$last}{$end}")->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            ]);
        }
        foreach ($this->aligns as $cell => $horizontal) {
            $sheet->getStyle($cell)->getAlignment()->setHorizontal($horizontal);
        }
        foreach ($this->formats as $cell => $format) {
            $sheet->getStyle($cell)->getNumberFormat()->setFormatCode($format);
        }

        $setup = $sheet->getPageSetup();
        $setup->setPaperSize(PageSetup::PAPERSIZE_A4);
        $setup->setOrientation(($this->doc['orientation'] ?? 'portrait') === 'landscape' ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT);
        $setup->setFitToWidth(1);
        $setup->setFitToHeight(0);
        if ($this->frozen !== null) {
            $setup->setRowsToRepeatAtTopByStartAndEnd($this->frozen, $this->frozen);
            $sheet->freezePane('A'.($this->frozen + 1));
        }
    }
}
