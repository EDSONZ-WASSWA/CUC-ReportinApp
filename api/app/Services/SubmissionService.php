<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Forms\Calculator;
use App\Forms\Checks;
use App\Forms\Completeness;
use App\Forms\Definition;
use App\Forms\MetricsFlattener;
use App\Models\Church;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Submission;
use App\Models\SubmissionRevision;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The reporting pipeline: draft → save → submit → metrics.
 * Never trusts the client: inputs are sanitised against the definition, calculated
 * values are recomputed, checks run server-side, one report per subject per period
 * is enforced by the database unique key.
 */
final class SubmissionService
{
    /**
     * The subject a user reports for: their active posting's district (district-level
     * forms) or zone (zone-level forms, zone leaders and delegates).
     *
     * @return array{subject_type: string, district_id: ?int, zone_id: ?int}
     */
    public static function subjectFor(User $user, Form $form): array
    {
        if ($form->subject_level === 'zone') {
            $zoneId = $user->zoneLeaderships()->whereNull('ends_on')->value('zone_id')
                ?? $user->delegations()
                    ->where(fn ($q) => $q->where('form_id', $form->id)->orWhereNull('form_id'))
                    ->whereNull('revoked_at')
                    ->where('scope_type', 'zone')
                    ->value('scope_id');
            if (! $zoneId) {
                throw AppException::forbidden('not_a_zone_reporter');
            }

            return ['subject_type' => 'zone', 'district_id' => null, 'zone_id' => $zoneId];
        }

        $posting = $user->postings()->where('status', 'active')->with('district')->first();
        if (! $posting) {
            throw AppException::forbidden('no_active_posting', 'You have no active district posting.');
        }

        return ['subject_type' => 'district', 'district_id' => $posting->district_id, 'zone_id' => $posting->district->zone_id];
    }

    /** Get or create the draft row for this subject and period. */
    public static function draft(User $user, Form $form, Period $period): Submission
    {
        $subject = self::subjectFor($user, $form);
        $version = $form->currentVersion;
        if (! $version) {
            throw AppException::invalid('form_not_published', 'form');
        }

        $submission = Submission::withoutGlobalScope('conference')->firstOrCreate(
            [
                'conference_id' => $user->conference_id,
                'form_id' => $form->id,
                'period_id' => $period->id,
                'subject_type' => $subject['subject_type'],
                'district_id' => $subject['district_id'],
                'zone_id' => $subject['zone_id'],
            ],
            [
                'form_version_id' => $version->id,
                'status' => 'draft',
                'answers' => self::prefill($user, $form, new Definition($version->definition), $subject),
            ],
        );

        if ($submission->wasRecentlyCreated) {
            self::applyPrefillValues($submission, new Definition($version->definition));
        }

        return $submission;
    }

    /**
     * Register- and cross-form starting values for prefilled fields. Runs once at draft
     * creation; after that the value is the pastor's (they may correct it unless the
     * field is read-only).
     */
    private static function applyPrefillValues(Submission $submission, Definition $definition): void
    {
        $answers = $submission->answers ?? [];
        $stats = self::statsMetrics($submission);
        $changed = false;

        foreach ($definition->fields() as $field) {
            $prefill = $field['prefill'] ?? null;
            if (! $prefill) {
                continue;
            }
            $value = match (true) {
                $prefill === 'districts_in_zone' => $submission->zone_id
                    ? \App\Models\District::withoutGlobalScope('conference')->where('zone_id', $submission->zone_id)->where('status', 'active')->count()
                    : null,
                $prefill === 'church_count.organised' => self::contextData($submission)[1]['organised'] ?? null,
                $prefill === 'church_count.company' => self::contextData($submission)[1]['company'] ?? null,
                $prefill === 'church_count.congregations' => self::contextData($submission)[1]['congregations'] ?? null,
                $prefill === 'last_membership' => $stats['stats.6'] ?? null,
                default => null,
            };
            if ($value !== null) {
                $answers[$field['section_key']][$field['key']] = $value;
                $changed = true;
            }
        }

        // Carry-forward columns (church-table cells like beginning-of-quarter membership):
        // seed each church row from the previous submitted report's same cell and lock it.
        [$prevAnswers] = self::contextData($submission);
        foreach ($definition->sections() as $section) {
            if ($section['layout'] !== 'church_table') {
                continue;
            }
            $carryColumns = array_filter($definition->columnsOf($section), fn ($c) => ! empty($c['carry_forward']));
            if (! $carryColumns) {
                continue;
            }
            $prevColumn = self::carryForwardSourceColumn($section, $carryColumns);
            foreach (($answers[$section['key']] ?? []) as $rowKey => $row) {
                if (! is_array($row) || $rowKey === '_totals') {
                    continue;
                }
                foreach ($carryColumns as $column) {
                    if (! self::isBlankCell($row[$column['key']] ?? null)) {
                        continue;
                    }
                    $carried = $prevAnswers[$section['key']][$rowKey][$prevColumn] ?? null;
                    if (is_numeric($carried)) {
                        $answers[$section['key']][$rowKey][$column['key']] = $carried + 0;
                        $answers['_meta']['carry'][$section['key'].'.'.$rowKey.'.'.$column['key']] = true;
                        $changed = true;
                    }
                }
            }
        }

        if ($changed) {
            $submission->answers = $answers;
            $submission->save();
        }
    }

    /** The carried value of a column is the previous report's calculated end column (e.g. 3c ← 6). */
    private static function carryForwardSourceColumn(array $section, array $carryColumns): string
    {
        // A carry-forward column names its source explicitly, or falls back to column '6' —
        // the statistical report's calculated "at end of quarter" membership column.
        foreach ($carryColumns as $column) {
            if (! empty($column['carry_from'])) {
                return $column['carry_from'];
            }
        }
        return '6';
    }

    private static function isBlankCell(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    /**
     * Register-driven starting values: prefilled fields (church counts, targets)
     * and the empty rows of church tables, so the pastor only types numbers.
     *
     * @param array{subject_type: string, district_id: ?int, zone_id: ?int} $subject
     * @return array<string, mixed>
     */
    public static function prefill(User $user, Form $form, Definition $definition, array $subject): array
    {
        $answers = [];

        // Church tables start with one empty row per active church in the district register.
        foreach ($definition->sections() as $section) {
            if ($section['layout'] !== 'church_table' || ! $subject['district_id']) {
                continue;
            }
            $rows = [];
            $churches = Church::withoutGlobalScope('conference')
                ->where('district_id', $subject['district_id'])->where('active', true)
                ->orderBy('name')->get();
            foreach ($churches as $church) {
                $rows['church_'.$church->id] = ['_church_id' => $church->id, '_church_name' => $church->name];
            }
            if ($rows) {
                $answers[$section['key']] = $rows;
            }
        }

        return $answers;
    }

    /**
     * Save a draft: sanitise inputs against the definition, drop calculated values
     * the client sent, recalculate server-side, measure completeness.
     *
     * @param array<string, mixed> $clientAnswers
     * @param array<string, bool> $naFlags
     */
    public static function saveDraft(Submission $submission, array $clientAnswers, array $naFlags = []): Submission
    {
        abort_if($submission->status === 'submitted', 422, 'A submitted report cannot be edited.');

        $definition = new Definition($submission->formVersion->definition);
        $sanitised = self::sanitise($definition, $clientAnswers, $submission);

        // Structural rows the server owns (church register rows) survive every save.
        $sanitised = self::mergeStructure($submission, $definition, $sanitised);

        [$prevAnswers, $churchCounts, $statsMetrics] = self::contextData($submission);
        $recalculated = Calculator::recalculate($definition, $sanitised, $prevAnswers, $churchCounts, $statsMetrics);
        $completeness = Completeness::measure($definition, $recalculated, $naFlags);

        $submission->answers = $recalculated;
        $submission->answers_version = $submission->answers_version + 1;
        $submission->completeness_pct = $completeness['pct'];
        $submission->save();

        return $submission->refresh();
    }

    /**
     * Submit: completeness must be full on required fields, error checks must pass,
     * warnings need explicit acknowledgement. Writes metrics in the same transaction.
     *
     * @param list<string> $acknowledgedWarnings check ids the submitter ticked off
     * @param array<string, string> $warningNotes optional notes per warning
     */
    public static function submit(Submission $submission, User $user, array $acknowledgedWarnings = [], array $warningNotes = []): Submission
    {
        if ($submission->status === 'submitted') {
            throw AppException::invalid('already_submitted', 'submission');
        }

        $definition = new Definition($submission->formVersion->definition);
        [$prevAnswers, $churchCounts, $statsMetrics] = self::contextData($submission);

        $answers = Calculator::recalculate($definition, $submission->answers ?? [], $prevAnswers, $churchCounts, $statsMetrics);
        $completeness = Completeness::measure($definition, $answers);

        if ($completeness['missing'] !== []) {
            $fields = implode(', ', array_slice($completeness['missing'], 0, 8)).(count($completeness['missing']) > 8 ? '…' : '');
            throw AppException::invalid('incomplete_submission', 'answers', ['fields' => $fields]);
        }

        $violations = array_merge(
            Checks::evaluate($definition, $answers, $prevAnswers, $churchCounts, $statsMetrics),
            Checks::incompleteRepeatingRows($definition, $answers),
        );
        $errors = array_filter($violations, fn ($v) => $v['severity'] === 'error');
        if ($errors) {
            $first = array_values($errors)[0];
            throw AppException::invalid('check_failed', 'answers', [], $first['message']);
        }
        $warnings = array_filter($violations, fn ($v) => $v['severity'] === 'warning');
        $unacknowledged = array_filter($warnings, fn ($w) => ! in_array($w['id'], $acknowledgedWarnings, true));
        if ($unacknowledged) {
            $first = array_values($unacknowledged)[0];
            throw AppException::invalid('warnings_unacknowledged', 'answers', ['warning' => $first['message']]);
        }

        return DB::transaction(function () use ($submission, $user, $definition, $answers, $completeness) {
            $submission->answers = $answers;
            $submission->status = 'submitted';
            $submission->submitted_by = $user->id;
            $submission->submitted_at = now();
            $submission->completeness_pct = $completeness['pct'];
            $submission->is_late = $submission->period->due_on->endOfDay()->isPast();
            if (! $submission->reference_no) {
                $submission->reference_no = self::referenceNo($submission);
            }
            $submission->save();

            SubmissionRevision::create([
                'conference_id' => $submission->conference_id,
                'submission_id' => $submission->id,
                'version' => ($submission->revisions()->max('version') ?? 0) + 1,
                'snapshot' => ['answers' => $answers, 'status' => 'submitted'],
                'action' => 'submit',
                'actor_id' => $user->id,
            ]);

            self::writeMetrics($submission, $definition, $answers);

            return $submission->refresh();
        });
    }

    /** Replace all metrics rows for a submission — dashboards never read answers JSON. */
    public static function writeMetrics(Submission $submission, Definition $definition, array $answers): void
    {
        $submission->metrics()->delete();

        $churchIds = [];
        foreach (($definition->sections()) as $section) {
            if ($section['layout'] !== 'church_table') {
                continue;
            }
            foreach (($answers[$section['key']] ?? []) as $rowKey => $row) {
                if (is_array($row) && isset($row['_church_id'])) {
                    $churchIds[$section['key'].'.'.$rowKey] = (int) $row['_church_id'];
                }
            }
        }

        $rows = MetricsFlattener::flatten($definition, $answers, $churchIds);
        foreach ($rows as $row) {
            $submission->metrics()->create([
                'conference_id' => $submission->conference_id,
                'form_id' => $submission->form_id,
                'period_id' => $submission->period_id,
                'district_id' => $submission->district_id,
                'zone_id' => $submission->zone_id,
                'church_id' => $row['church_id'],
                'field_key' => $row['field_key'],
                'row_key' => $row['row_key'],
                'value_num' => $row['value_num'],
                'value_text' => $row['value_text'],
            ]);
        }
    }

    /**
     * Previous-period answers, register counts and cross-form stats metrics for formula context.
     *
     * @return array{0: array<string, mixed>, 1: array<string, int>, 2: array<string, mixed>}
     */
    public static function contextData(Submission $submission): array
    {
        $previous = Submission::withoutGlobalScope('conference')
            ->where('form_id', $submission->form_id)
            ->where('subject_type', $submission->subject_type)
            ->where('district_id', $submission->district_id)
            ->where('zone_id', $submission->zone_id)
            ->where('status', 'submitted')
            ->whereHas('period', function ($q) use ($submission) {
                $q->withoutGlobalScope('conference')
                    ->where('conference_id', $submission->conference_id)
                    ->where(function ($qq) use ($submission) {
                        $qq->where('year', '<', $submission->period->year)
                            ->orWhere(function ($q3) use ($submission) {
                                $q3->where('year', $submission->period->year)
                                    ->where('number', '<', $submission->period->number);
                            });
                    });
            })
            ->join('periods', 'periods.id', '=', 'submissions.period_id')
            ->orderByDesc('periods.year')->orderByDesc('periods.number')
            ->select('submissions.*')
            ->first();

        $counts = [];
        if ($submission->district_id) {
            $rows = Church::withoutGlobalScope('conference')
                ->where('district_id', $submission->district_id)->where('active', true)
                ->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type');
            $counts = [
                'organised' => (int) ($rows['organised'] ?? 0),
                'company' => (int) ($rows['company'] ?? 0),
                'branch' => (int) ($rows['branch'] ?? 0),
                'congregations' => (int) (($rows['organised'] ?? 0) + ($rows['company'] ?? 0) + ($rows['branch'] ?? 0)),
            ];
        }

        return [$previous?->answers ?? [], $counts, self::statsMetrics($submission)];
    }

    /**
     * Totals-row and scalar metrics of the district's most recent submitted Secretary's
     * Statistical Report at or before this submission's period — what stats_metric() reads.
     *
     * @return array<string, mixed>
     */
    public static function statsMetrics(Submission $submission): array
    {
        $statsForm = Form::withoutGlobalScope('conference')
            ->where('conference_id', $submission->conference_id)
            ->where('key', 'secretary_stats_q')->first();
        if (! $statsForm) {
            return [];
        }

        $statsSubmission = Submission::withoutGlobalScope('conference')
            ->where('form_id', $statsForm->id)
            ->where('subject_type', $submission->subject_type)
            ->where('district_id', $submission->district_id)
            ->where('zone_id', $submission->zone_id)
            ->where('status', 'submitted')
            ->join('periods', 'periods.id', '=', 'submissions.period_id')
            ->where(function ($qq) use ($submission) {
                $qq->where('periods.year', '<', $submission->period->year)
                    ->orWhere(function ($q3) use ($submission) {
                        $q3->where('periods.year', $submission->period->year)
                            ->where('periods.number', '<=', $submission->period->number);
                    });
            })
            ->orderByDesc('periods.year')->orderByDesc('periods.number')
            ->select('submissions.*')
            ->first();
        if (! $statsSubmission) {
            return [];
        }

        $map = [];
        foreach ($statsSubmission->metrics as $metric) {
            if ($metric->row_key === '_totals' || $metric->row_key === null) {
                $map[$metric->field_key] = $metric->value_num ?? $metric->value_text;
            }
        }

        return $map;
    }

    /** CUC-2026-M11-BUSEGA-0001: conference, year, cycle+number, subject, sequence. */
    public static function referenceNo(Submission $submission): string
    {
        $conference = $submission->conference;
        $period = $submission->period;
        $cycleCode = match ($period->cycle) {
            'monthly' => 'M'.str_pad((string) $period->number, 2, '0', STR_PAD_LEFT),
            'quarterly' => 'Q'.$period->number,
            'biannual' => 'H'.$period->number,
            default => 'X',
        };
        $subject = strtoupper(preg_replace('/[^A-Z0-9]/', '', strtoupper(
            $submission->district?->name ?? $submission->zone?->code ?? 'GEN',
        )));
        $seq = Submission::withoutGlobalScope('conference')
            ->where('conference_id', $submission->conference_id)
            ->whereNotNull('reference_no')->count() + 1;

        return sprintf('%s-%d-%s-%s-%04d', strtoupper($conference->slug ?? 'CUC'), $period->year, $cycleCode, substr($subject, 0, 12), $seq);
    }

    /**
     * Drops anything the definition does not declare, coerces types, clamps lengths.
     * The structure rows (_church_id/_church_name) pass through untouched.
     *
     * @return array<string, mixed>
     */
    private static function sanitise(Definition $definition, array $clientAnswers, Submission $submission): array
    {
        $out = [];
        $scalarTypes = [];
        foreach ($definition->fields() as $field) {
            $scalarTypes[$field['key']] = $field;
        }

        foreach ($definition->sections() as $section) {
            $sectionKey = $section['key'];
            $input = $clientAnswers[$sectionKey] ?? null;
            if (! is_array($input)) {
                continue;
            }
            $layout = $section['layout'];

            if (in_array($layout, ['matrix', 'church_table'], true)) {
                $columns = [];
                foreach ($definition->columnsOf($section) as $column) {
                    $columns[$column['key']] = $column;
                }
                foreach ($input as $rowKey => $row) {
                    if (! is_array($row) || $rowKey === '_totals') {
                        continue;
                    }
                    foreach ($row as $colKey => $value) {
                        if (str_starts_with((string) $colKey, '_')) {
                            $out[$sectionKey][$rowKey][$colKey] = $value; // structure metadata
                            continue;
                        }
                        if (! isset($columns[$colKey]) || ! empty($columns[$colKey]['calc'])) {
                            continue; // undeclared or calculated — never trusted
                        }
                        $out[$sectionKey][$rowKey][$colKey] = self::coerce($columns[$colKey]['type'] ?? 'integer', $value);
                    }
                }
                continue;
            }

            if ($layout === 'repeating_table') {
                $columns = [];
                foreach ($definition->columnsOf($section) as $column) {
                    $columns[$column['key']] = $column;
                }
                $rowsOut = [];
                foreach ($input as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $rowOut = [];
                    $anyValue = false;
                    foreach ($row as $colKey => $value) {
                        if (! isset($columns[$colKey]) || ! empty($columns[$colKey]['calc'])) {
                            continue;
                        }
                        $coerced = self::coerce($columns[$colKey]['type'] ?? 'text', $value);
                        $rowOut[$colKey] = $coerced;
                        if ($coerced !== null && $coerced !== '') {
                            $anyValue = true;
                        }
                    }
                    if ($anyValue) {
                        $rowsOut[] = $rowOut;
                    }
                    // fully blank rows are dropped entirely (spec 9.3)
                }
                $out[$sectionKey] = $rowsOut;
                continue;
            }

            // scalar layouts
            foreach ($input as $key => $value) {
                if (! isset($scalarTypes[$key]) || $scalarTypes[$key]['section_key'] !== $sectionKey) {
                    continue;
                }
                $field = $scalarTypes[$key];
                if (! empty($field['calc']) || ($field['read_only'] ?? false) && $field['type'] === 'auto') {
                    continue;
                }
                $out[$sectionKey][$key] = self::coerce($field['type'], $value);
            }
        }

        return $out;
    }

    private static function coerce(string $type, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($type) {
            'integer' => is_numeric($value) ? (int) round((float) $value) : null,
            'decimal', 'percent', 'currency' => is_numeric($value) ? (float) $value : null,
            'yes_no', 'declaration' => (bool) $value,
            'text' => mb_substr(trim((string) $value), 0, 500),
            'long_text' => mb_substr(trim((string) $value), 0, 5000),
            'date' => self::coerceDate($value),
            'single_choice', 'multi_choice', 'attachment', 'auto', 'calculated' => $value,
            default => null,
        };
    }

    private static function coerceDate(mixed $value): ?string
    {
        try {
            return CarbonImmutable::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Church-table rows come from the register — the client cannot invent or rename churches. */
    private static function mergeStructure(Submission $submission, Definition $definition, array $sanitised): array
    {
        $existing = $submission->answers ?? [];
        if (isset($existing['_meta']) && is_array($existing['_meta'])) {
            $sanitised['_meta'] = $existing['_meta'];
        }
        foreach ($definition->sections() as $section) {
            if ($section['layout'] !== 'church_table') {
                continue;
            }
            $key = $section['key'];
            foreach (($existing[$key] ?? []) as $rowKey => $row) {
                if (! is_array($row)) {
                    continue;
                }
                foreach (['_church_id', '_church_name'] as $meta) {
                    if (array_key_exists($meta, $row)) {
                        $sanitised[$key][$rowKey][$meta] = $row[$meta];
                    }
                }
            }
        }

        return $sanitised;
    }
}
