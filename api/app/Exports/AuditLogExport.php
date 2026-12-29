<?php

namespace App\Exports;

use App\Support\ConferenceClock;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * The audit log in Excel (L243.1): the rows the screen shows for the same filters, redacted the same
 * way (L243.3). Times in the conference's timezone. Every cell goes through TextSafeValueBinder, so
 * no value becomes a formula.
 */
class AuditLogExport implements FromArray, WithHeadings
{
    /** @param  list<array<string, mixed>>  $rows  AuditLogController rows */
    public function __construct(private array $rows, private ?int $conferenceId) {}

    public function headings(): array
    {
        return ['Time', 'Action', 'Category', 'Person', 'Subject', 'IP', 'Details'];
    }

    public function array(): array
    {
        $zone = ConferenceClock::timezone($this->conferenceId);

        return array_map(fn (array $r) => [
            $r['at'] ? Carbon::parse($r['at'])->setTimezone($zone)->format('Y-m-d H:i:s') : '',
            $r['action'],
            $r['category'],
            $r['user']['name'] ?? '',
            $r['subject']['type'] ? $r['subject']['type'].' '.$r['subject']['id'] : '',
            $r['ip'] ?? '',
            self::details($r),
        ], $this->rows);
    }

    /** `meta` as JSON; a hidden note (L243.3) is null there and named after it. */
    private static function details(array $r): string
    {
        $text = $r['meta'] === null ? '' : (string) json_encode($r['meta'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $r['redacted'] === [] ? $text : trim($text.' (hidden: '.implode(', ', $r['redacted']).')');
    }
}
