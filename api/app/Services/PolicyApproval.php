<?php

namespace App\Services;

use App\Models\ReportingPolicy;
use App\Support\ConferenceClock;

/**
 * L256.15, L261.1: every route that writes a reporting policy names who approved it, the minute or
 * letter, and the day, as `approval: {by, reference, on}`. Kept on the policy row and in each
 * `reporting_policy.update` entry.
 */
final class PolicyApproval
{
    /**
     * The rules of the `approval` object; `required` false makes the whole object optional.
     *
     * @return array<string, list<string>>
     */
    public static function rules(?int $conferenceId, bool $required = true): array
    {
        $presence = $required ? 'required' : 'sometimes';
        $today = ConferenceClock::today($conferenceId);

        return [
            // L265.9: an empty or partial object is a 422, never a 500 further on.
            'approval' => [$presence, 'array:by,reference,on', 'required_array_keys:by,reference,on'],
            'approval.by' => ['required_with:approval', 'string', 'min:2', 'max:200'],
            'approval.reference' => ['required_with:approval', 'string', 'min:1', 'max:100'],
            'approval.on' => ['required_with:approval', 'date_format:Y-m-d', 'before_or_equal:'.$today],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  the validated request
     * @return array{by: string, reference: string, on: string}
     */
    public static function from(array $input): array
    {
        $a = (array) ($input['approval'] ?? []);

        return ['by' => trim((string) $a['by']), 'reference' => trim((string) $a['reference']), 'on' => (string) $a['on']];
    }

    /** @return array{approved_by: ?string, approval_reference: ?string, approved_on: ?string} the row's columns */
    public static function columns(?array $approval): array
    {
        return [
            'approved_by' => $approval['by'] ?? null,
            'approval_reference' => $approval['reference'] ?? null,
            'approved_on' => $approval['on'] ?? null,
        ];
    }

    /** @return array{by: string, reference: ?string, on: ?string}|null as the rows show it */
    public static function of(ReportingPolicy $row): ?array
    {
        if ($row->approved_by === null) {
            return null;
        }

        return ['by' => $row->approved_by, 'reference' => $row->approval_reference, 'on' => $row->approved_on?->toDateString()];
    }
}
