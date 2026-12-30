<?php

namespace App\Services\Treasury;

use App\Exports\TreasuryDocumentExport;
use App\Support\Settings\Settings;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * One model for the treasury's generated documents, printed as PDF (dompdf) and Excel
 * (maatwebsite) from the same tables (D30): `{title, lines, tables: [{caption, head, align, rows, foot}]}`.
 * Money cells are 4-place decimal strings shown with thousands separators and no float on the way.
 */
final class TreasuryDocument
{
    /**
     * @param  list<string>  $lines
     * @param  list<array{caption?: ?string, head: list<string>, align?: list<string>, rows: list<list<string>>, foot?: ?list<string>, empty?: string}>  $tables
     */
    public static function make(int $conferenceId, string $title, array $lines, array $tables, string $orientation = 'portrait'): array
    {
        return [
            'organisation' => self::organisation($conferenceId),
            'title' => $title,
            'lines' => $lines,
            'tables' => $tables,
            'orientation' => $orientation,
            'locale' => 'en',
            'footer' => __('cuc.treasury.printed_on', ['date' => now()->format('j M Y H:i')]),
        ];
    }

    public static function pdf(array $doc, string $filename): Response
    {
        return Pdf::loadView('reports.treasury', $doc)->setPaper('a4', $doc['orientation'] ?? 'portrait')->download($filename);
    }

    public static function xlsx(array $doc, string $filename): BinaryFileResponse
    {
        return Excel::download(new TreasuryDocumentExport($doc), $filename);
    }

    /** "1,250,000.00" from "1250000.0000": two places as printed on the paper forms (L312). */
    public static function money(string $decimal): string
    {
        $negative = str_starts_with($decimal, '-');
        $decimal = ltrim($decimal, '-');
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');
        $fraction = substr(str_pad($fraction, 4, '0'), 0, 4);
        // Round the 4 places to 2, half up, on the digits.
        $cents = (int) substr($fraction, 0, 2);
        if ((int) $fraction[2] >= 5) {
            $cents++;
        }
        if ($cents === 100) {
            $cents = 0;
            $whole = self::increment($whole === '' ? '0' : $whole);
        }
        $whole = ltrim($whole, '0') === '' ? '0' : ltrim($whole, '0');

        return ($negative && ($whole !== '0' || $cents !== 0) ? '-' : '').strrev(implode(',', str_split(strrev($whole), 3))).'.'.str_pad((string) $cents, 2, '0', STR_PAD_LEFT);
    }

    private static function increment(string $digits): string
    {
        $i = strlen($digits) - 1;
        while ($i >= 0) {
            if ($digits[$i] !== '9') {
                $digits[$i] = (string) ((int) $digits[$i] + 1);

                return $digits;
            }
            $digits[$i] = '0';
            $i--;
        }

        return '1'.$digits;
    }

    private static function organisation(int $conferenceId): string
    {
        $name = Settings::instance()->get('org.name', $conferenceId);

        return is_array($name) ? (string) ($name['en'] ?? '') : (string) ($name ?? '');
    }
}
