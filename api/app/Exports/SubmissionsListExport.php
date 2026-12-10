<?php

namespace App\Exports;

use App\Models\Submission;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/** Filtered list export — chunked so large scopes stay inside shared-hosting memory. */
class SubmissionsListExport implements FromQuery, WithChunkReading, WithHeadings, WithMapping
{
    public function __construct(private Builder $query)
    {
    }

    public function query(): Builder
    {
        return $this->query;
    }

    public function chunkSize(): int
    {
        return 200;
    }

    public function headings(): array
    {
        return ['Reference', 'Form', 'Period', 'District', 'Zone', 'Status', 'Late', 'Completeness %', 'Submitted at', 'Received at'];
    }

    public function map($submission): array
    {
        /** @var Submission $submission */
        return [
            $submission->reference_no ?? 'draft',
            $submission->form?->title['en'] ?? $submission->form?->key,
            $submission->period?->label,
            $submission->district?->name ?? '',
            $submission->zone?->name ?? $submission->district?->zone?->name ?? '',
            $submission->status,
            $submission->is_late ? 'yes' : 'no',
            $submission->completeness_pct,
            optional($submission->submitted_at)->format('Y-m-d H:i'),
            optional($submission->received_at)->format('Y-m-d H:i'),
        ];
    }
}
