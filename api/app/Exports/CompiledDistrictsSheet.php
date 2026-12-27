<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

/**
 * The "Districts" sheet of a compiled report (L197, D36): zone or station, district, status, then
 * every compiled number; a subtotal row per zone and the conference total. Never late or on time
 * (D53). Numbers are cells (money `#,##0`), never formulas (L75).
 */
final class CompiledDistrictsSheet implements FromArray, WithEvents, WithStrictNullComparison, WithTitle
{
    /** @param array{headings: list<string>, columns: list<array{path: string, label: string, money: bool}>, rows: list<array<string, mixed>>} $sheet */
    public function __construct(private array $sheet, private ?string $currency, private string $locale) {}

    public function title(): string
    {
        return mb_substr(__('cuc.compile.districts_sheet', [], $this->locale), 0, 31);
    }

    public function array(): array
    {
        $header = $this->sheet['headings'];
        foreach ($this->sheet['columns'] as $c) {
            $header[] = $c['money'] && $this->currency !== null && ! str_contains($c['label'], $this->currency)
                ? $c['label'].' ('.$this->currency.')' : $c['label'];
        }
        $rows = [$header];
        foreach ($this->sheet['rows'] as $row) {
            $line = [$row['zone'], $row['district'], $row['status']];
            foreach ($this->sheet['columns'] as $c) {
                $value = $row['values'][$c['path']] ?? null;
                $line[] = is_string($value) && is_numeric($value) ? (float) $value : $value;
            }
            $rows[] = $line;
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event) {
            $sheet = $event->sheet->getDelegate();
            $last = Coordinate::stringFromColumnIndex(3 + count($this->sheet['columns']));
            $rows = count($this->sheet['rows']) + 1;
            $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
            $sheet->getStyle("A1:{$last}1")->getAlignment()->setWrapText(true);
            $sheet->freezePane('D2');
            foreach ($this->sheet['rows'] as $i => $row) {
                if ($row['kind'] !== 'subject') {
                    $sheet->getStyle('A'.($i + 2).":{$last}".($i + 2))->getFont()->setBold(true);
                }
            }
            foreach ($this->sheet['columns'] as $k => $c) {
                if ($c['money']) {
                    $col = Coordinate::stringFromColumnIndex(4 + $k);
                    $sheet->getStyle("{$col}2:{$col}{$rows}")->getNumberFormat()->setFormatCode('#,##0');
                }
            }
            foreach (range(1, 3 + count($this->sheet['columns'])) as $i) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setWidth($i <= 2 ? 24 : 14);
            }
            $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setFitToWidth(1)->setFitToHeight(0);
            $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 1);
        }];
    }
}
