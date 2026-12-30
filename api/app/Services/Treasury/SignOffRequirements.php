<?php

namespace App\Services\Treasury;

use App\Models\Attachment;
use App\Models\AuditedPeriod;
use App\Models\Submission;
use App\Models\User;

/**
 * Phase 11 (L305.2, L305.4, L310.5): what a treasury report needs before the pastor confirms it
 * (`sign_off_requires`, the deposit slip), the Official Use record and the "Audited" mark, as
 * parts of the `sign_off` summary.
 */
final class SignOffRequirements
{
    /** @return list<string> the definition's conditions, e.g. `attachment:deposit_slips` */
    public static function conditions(array $definition): array
    {
        return array_values(array_filter((array) ($definition['sign_off_requires'] ?? []), 'is_string'));
    }

    /** The attachment fields named by the conditions (the slips' fields). @return list<string> */
    public static function slipFields(array $definition): array
    {
        $out = [];
        foreach (self::conditions($definition) as $condition) {
            if (str_starts_with($condition, 'attachment:')) {
                $out[] = substr($condition, strlen('attachment:'));
            }
        }

        return $out;
    }

    /** The first unmet condition's field, or null when all are met. */
    public static function firstMissing(Submission $submission): ?string
    {
        foreach (self::met($submission) as $row) {
            if (! $row['met']) {
                return substr($row['condition'], strlen('attachment:'));
            }
        }

        return null;
    }

    /** @return list<array{condition: string, met: bool}> */
    public static function met(Submission $submission): array
    {
        $definition = (array) ($submission->formVersion?->definition ?? []);
        $fields = self::slipFields($definition);
        if ($fields === []) {
            return [];
        }
        $present = Attachment::query()->where('submission_id', $submission->id)->whereIn('field_key', $fields)
            ->distinct()->pluck('field_key')->all();

        return array_map(fn (string $f) => ['condition' => 'attachment:'.$f, 'met' => in_array($f, $present, true)], $fields);
    }

    /**
     * The keys phase 11 adds to `sign_off` (only for forms that name a condition, a receipt or can be audited).
     *
     * @return array<string, mixed>
     */
    public static function summary(Submission $submission): array
    {
        $definition = (array) ($submission->formVersion?->definition ?? []);
        $requires = self::met($submission);
        $hasReceipt = self::hasReceiptEntry($definition);
        if ($requires === [] && ! $hasReceipt && ! self::isTreasury($submission)) {
            return [];
        }
        $receipt = is_array($submission->conference_receipt) ? $submission->conference_receipt : null;
        $recorder = $receipt !== null && isset($receipt['recorded_by']) ? User::query()->find((int) $receipt['recorded_by'], ['id', 'name']) : null;

        return [
            'requires' => $requires,
            'deposit_slip_missing' => collect($requires)->contains(fn ($r) => ! $r['met']),
            'conference_receipt' => $receipt === null ? null : [
                'received_by' => $receipt['received_by'] ?? null,
                'date' => $receipt['date'] ?? null,
                'receipt_no' => $receipt['receipt_no'] ?? null,
                'recorded_by' => $recorder ? ['id' => $recorder->id, 'name' => $recorder->name] : null,
                'recorded_at' => $receipt['recorded_at'] ?? null,
            ],
            'audited' => self::audited($submission),
        ];
    }

    /** Whether the definition has a `conference_receipt` sign-off entry (L305.4). */
    public static function hasReceiptEntry(array $definition): bool
    {
        foreach ($definition['sections'] ?? [] as $section) {
            if (($section['layout'] ?? null) !== 'sign_off') {
                continue;
            }
            foreach ($section['roles'] ?? $section['entries'] ?? [] as $entry) {
                if ((is_array($entry) ? ($entry['role'] ?? null) : $entry) === 'conference_receipt') {
                    return true;
                }
            }
        }

        return false;
    }

    /** The audited period the report's Sabbath (or its period's start) falls in, or null (L310.5). */
    public static function auditedPeriod(Submission $submission): ?AuditedPeriod
    {
        if ($submission->church_id === null || ! self::isTreasury($submission)) {
            return null;
        }
        $day = GiverRows::sabbathOf($submission->period);
        if ($day === null) {
            return null;
        }

        return AuditedPeriod::query()->with(['auditor:id,name', 'period:id,label'])->where('church_id', $submission->church_id)
            ->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)->orderBy('id')->first();
    }

    /** @return array{by: ?string, at: ?string, period: ?string}|null */
    public static function audited(Submission $submission): ?array
    {
        $mark = self::auditedPeriod($submission);

        return $mark === null ? null : [
            'by' => $mark->auditor?->name, 'at' => $mark->audited_at?->toIso8601String(), 'period' => $mark->period?->label,
        ];
    }

    public static function isTreasury(Submission $submission): bool
    {
        return ($submission->form?->filler ?? null) === 'treasury';
    }
}
