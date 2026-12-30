<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Exceptions\DraftConflictException;
use App\Forms\Blocks;
use App\Forms\Calculator;
use App\Forms\Checks;
use App\Forms\Completeness;
use App\Forms\Definition;
use App\Forms\MetricsFlattener;
use App\Forms\NaFlags;
use App\Forms\Visibility;
use App\Models\Church;
use App\Models\Correction;
use App\Models\District;
use App\Models\DraftFieldEdit;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Metric;
use App\Models\Period;
use App\Models\PeriodWaiver;
use App\Models\Posting;
use App\Models\StructureType;
use App\Models\Submission;
use App\Models\SubmissionRevision;
use App\Models\SubmissionRow;
use App\Models\Target;
use App\Models\User;
use App\Services\Forms\VersionMove;
use App\Services\Structure\StructureTimeline;
use App\Services\Treasury\GiverCells;
use App\Services\Treasury\RollupFill;
use App\Services\Treasury\ServerChecks;
use App\Support\ReportingStart;
use App\Support\Settings\FigureSources;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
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
     * The subject a user reports for: their current pastorate's district (district-level forms),
     * their zone (zone-level forms, zone leaders and delegates) or a church (church-level forms:
     * the treasurer's church, or a church of the pastor's district chosen with $churchId).
     * $on is the period's start: the churches of a district and the zone of a district are the ones
     * listed on that date (L17); without it, today.
     *
     * @return array{subject_type: string, district_id: ?int, zone_id: ?int, church_id: ?int}
     */
    public static function subjectFor(User $user, Form $form, ?string $level = null, ?int $churchId = null, ?string $on = null): array
    {
        $level ??= $form->subject_level;
        $on ??= StructureTimeline::today((int) $user->conference_id);
        if ($level === 'church') {
            $allowed = $form->filler === 'treasury'
                ? $user->currentChurchIds()
                : $user->rememberPosting('pastorate_churches:'.$on, fn () => collect(StructureTimeline::churchIdsOf(
                    $user->currentDistrictIds(), $on, (int) $user->conference_id)));
            // A treasurer's new work is for the churches listed on the date (L83); a single posted
            // church is still the default, so its retirement answers subject_retired, not church_required.
            $listed = $form->filler === 'treasury'
                ? $allowed->filter(fn ($id) => StructureTimeline::churchListed((int) $id, $on, (int) $user->conference_id))->values()
                : $allowed;
            $churchId ??= match (true) {
                $listed->count() === 1 => (int) $listed->first(),
                $allowed->count() === 1 => (int) $allowed->first(),
                default => null,
            };
            if (! $churchId) {
                throw AppException::invalid('church_required', 'church_id');
            }
            if (! $allowed->contains($churchId)) {
                throw AppException::forbidden();
            }
            $church = $user->rememberPosting('church:'.$churchId, fn () => Church::query()->with('district')->findOrFail($churchId));
            $districtId = StructureTimeline::districtOf($church->id, $on, (int) $church->conference_id) ?? (int) $church->district_id;
            $zoneId = StructureTimeline::zoneOf($districtId, $on, (int) $church->conference_id) ?? $church->district?->zone_id;

            return ['subject_type' => 'church', 'district_id' => $districtId, 'zone_id' => $zoneId, 'church_id' => $church->id];
        }

        if ($level === 'zone') {
            // L177: only a zone of type `zone` reports as a zone; a station director fills nothing.
            $zoneId = $user->currentFillZoneIds()->first()
                ?? self::delegatedScope($user, $form, 'zone');
            if (! $zoneId) {
                throw AppException::forbidden('not_a_zone_reporter');
            }

            return ['subject_type' => 'zone', 'district_id' => null, 'zone_id' => (int) $zoneId, 'church_id' => null];
        }

        $posting = $user->activePastoratePosting();
        if (! $posting) {
            $districtId = self::delegatedScope($user, $form, 'district');
            $district = $districtId
                ? District::withoutGlobalScope('conference')->find($districtId)
                : null;
            if (! $district) {
                throw AppException::forbidden('no_active_posting', 'You have no active district posting.');
            }

            return ['subject_type' => 'district', 'district_id' => $district->id,
                'zone_id' => StructureTimeline::zoneOf($district->id, $on, (int) $district->conference_id) ?? $district->zone_id, 'church_id' => null];
        }

        return ['subject_type' => 'district', 'district_id' => $posting->district_id,
            'zone_id' => StructureTimeline::zoneOf((int) $posting->district_id, $on, (int) $posting->conference_id) ?? $posting->district->zone_id, 'church_id' => null];
    }

    /** The scope id of the user's live delegation of this type for the form (ReportScope's rules, D62). */
    private static function delegatedScope(User $user, Form $form, string $type): ?int
    {
        $id = ReportScope::activeDelegations($user)
            ->first(fn ($d) => $d->scope_type === $type && ($d->form_id === null || (int) $d->form_id === (int) $form->id))
            ?->scope_id;

        return $id === null ? null : (int) $id;
    }

    /**
     * Get or create the draft row for this subject and period. The version governing the period
     * decides the subject level (D65: a new version may change it from a chosen period).
     */
    public static function draft(User $user, Form $form, Period $period, ?int $churchId = null): Submission
    {
        $version = $form->versionForPeriod($period);
        if (! $version) {
            throw AppException::invalid('form_not_published', 'form');
        }
        $start = $period->starts_on->toDateString();
        $subject = self::subjectFor($user, $form, $version->subject_level ?? $form->subject_level, $churchId, $start);

        // One report per subject and period (the unique key on subject_key): the existing one is
        // found whatever zone or district it was stored under (a move changes neither for sent ones).
        $existing = fn () => Submission::withoutGlobalScope('conference')->where('conference_id', $user->conference_id)
            ->where('form_id', $form->id)->where('period_id', $period->id)
            ->where('subject_key', self::subjectKeyOf($subject))->first();
        $submission = $existing();
        if (! $submission) {
            // L145: a retired form takes no new report for a period it is closed for; a draft
            // already started is found above and can still be saved, synced and sent (D45).
            if (! $form->isOpenFor($period)) {
                throw AppException::invalid('form_retired', 'period');
            }
            // No new work on retired structure (L83): only subjects listed on the period's start.
            if (! self::subjectListed($subject, $start, (int) $user->conference_id)) {
                throw AppException::invalid('subject_retired');
            }
            // L315.4 (B20): no new week in a period its church has marked audited.
            if ($form->filler === 'treasury' && ($subject['church_id'] ?? null) !== null) {
                SubmissionEditService::assertDayNotAudited((int) $subject['church_id'], $period);
            }
            try {
                $submission = Submission::withoutGlobalScope('conference')->create([
                    'conference_id' => $user->conference_id,
                    'form_id' => $form->id,
                    'period_id' => $period->id,
                    ...$subject,
                    'form_version_id' => $version->id,
                    'status' => 'draft',
                    'answers' => self::prefill($user, $form, new Definition($version->definition), $subject, $start),
                ]);
            } catch (UniqueConstraintViolationException) {
                $submission = $existing() ?? throw AppException::conflict('draft_conflict');
            }
        }

        if ($submission->wasRecentlyCreated) {
            self::applyPrefillValues($submission, new Definition($version->definition), $user);
            // Database defaults (answers_version, edit_count) are not on a freshly created model.
            $submission->refresh();
        }

        return $submission;
    }

    /**
     * Register- and cross-form starting values for prefilled fields. Runs once at draft
     * creation; after that the value is the pastor's (they may correct it unless the
     * field is read-only).
     */
    public static function applyPrefillValues(Submission $submission, Definition $definition, ?User $user): void
    {
        $answers = $submission->answers ?? [];
        $stats = self::statsMetrics($submission);
        $changed = false;
        $counts = null;

        foreach ($definition->fields() as $field) {
            $prefill = $field['prefill'] ?? null;
            if (! $prefill) {
                continue;
            }
            $value = self::prefillValue($submission, (string) $prefill, $user, $counts, $stats);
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

        // Church-table column prefills from the targets table (e.g. quarterly tithe targets).
        foreach ($definition->sections() as $section) {
            if ($section['layout'] !== 'church_table') {
                continue;
            }
            $targeted = array_filter($definition->columnsOf($section), fn ($c) => ($c['prefill'] ?? null) === 'target');
            if (! $targeted) {
                continue;
            }
            foreach (($answers[$section['key']] ?? []) as $rowKey => $row) {
                if (! is_array($row) || $rowKey === '_totals' || ! isset($row['_church_id'])) {
                    continue;
                }
                foreach ($targeted as $column) {
                    if (! self::isBlankCell($row[$column['key']] ?? null)) {
                        continue;
                    }
                    $target = Target::withoutGlobalScope('conference')
                        ->where('form_id', $submission->form_id)
                        ->where('field_key', $column['key'])
                        ->where('scope_type', 'church')->where('scope_id', $row['_church_id'])
                        ->where('year', $submission->period->year)
                        ->where(function ($q) use ($submission) {
                            $q->whereNull('quarter')->orWhere('quarter', $submission->period->number);
                        })
                        ->orderByDesc('quarter')->value('value');
                    if ($target !== null) {
                        $answers[$section['key']][$rowKey][$column['key']] = $target + 0;
                        $changed = true;
                    }
                }
            }
        }

        // Blocks sections: per-church prefills (e.g. total membership from the last stats report).
        foreach ($definition->sections() as $section) {
            if ($section['layout'] !== 'blocks' || ! is_array($answers[$section['key']] ?? null)) {
                continue;
            }
            $inner = $definition->blockDefinition($section);
            foreach ($answers[$section['key']] as $blockKey => $block) {
                if (! is_array($block)) {
                    continue;
                }
                $churchId = $block['_church_id'] ?? null;
                $blockStats = $churchId
                    ? self::statsMetricsForChurch($submission, (int) $churchId)
                    : $stats;
                foreach ($inner->fields() as $field) {
                    $prefill = $field['prefill'] ?? null;
                    if (! $prefill || ! self::isBlankCell($block[$field['section_key']][$field['key']] ?? null)) {
                        continue;
                    }
                    $value = match (true) {
                        $prefill === 'last_membership' => $blockStats['stats.6'] ?? null,
                        default => null,
                    };
                    if ($value !== null) {
                        $answers[$section['key']][$blockKey][$field['section_key']][$field['key']] = $value;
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
     * The starting value a `prefill` names: register counts and cross-form figures, null when
     * there is none.
     *
     * @param  array<string, int>|null  $counts  the church counts, filled on first use
     * @param  array<string, mixed>  $stats
     */
    private static function prefillValue(Submission $submission, string $prefill, ?User $user, ?array &$counts, array $stats): mixed
    {
        return match (true) {
            $prefill === 'user.name' => $user?->name,
            $prefill === 'period.label' => $submission->period?->label,
            $prefill === 'districts_in_zone' => $submission->zone_id
                ? count(StructureTimeline::districtIds((int) $submission->zone_id, $submission->period->starts_on->toDateString(), (int) $submission->conference_id))
                : null,
            // church_count.<type key> and church_count.congregations (every listed church), L82.
            str_starts_with($prefill, 'church_count.') => ($counts ??= self::contextData($submission)[1])[substr($prefill, 13)] ?? null,
            $prefill === 'last_membership' => $stats['stats.6'] ?? null,
            default => null,
        };
    }

    /** A read-only field with a `prefill` holds a server value (R11): the client never writes it. */
    private static function serverPrefilled(array $field): bool
    {
        return ($field['read_only'] ?? false) && is_string($field['prefill'] ?? null) && $field['prefill'] !== '';
    }

    /**
     * Register-driven starting values: prefilled fields (church counts, targets)
     * and the empty rows of church tables, so the pastor only types numbers.
     *
     * The rows are the churches listed in the district on $on (the period's start, L17; else today).
     *
     * @param  array{subject_type: string, district_id: ?int, zone_id: ?int}  $subject
     * @return array<string, mixed>
     */
    public static function prefill(?User $user, Form $form, Definition $definition, array $subject, ?string $on = null): array
    {
        $answers = [];

        $conferenceId = (int) $form->conference_id;
        $churches = $subject['district_id']
            ? Church::withoutGlobalScope('conference')
                ->whereIn('id', StructureTimeline::churchIds((int) $subject['district_id'], $on ?? StructureTimeline::today($conferenceId), $conferenceId))
                ->orderBy('name')->get()
            : collect();

        foreach ($definition->sections() as $section) {
            if (in_array($section['layout'], ['church_table', 'blocks'], true) && $churches->isNotEmpty()) {
                $rows = [];
                // Every declared column key exists (null = blank) so row-scope formula
                // resolution never falls through to another church's cell.
                $columnKeys = array_fill_keys(array_filter(array_map(
                    fn ($c) => $c['key'] ?? null,
                    $definition->columnsOf($section),
                )), null);
                foreach ($churches as $church) {
                    $rows['church_'.$church->id] = self::churchRowSkeleton($definition, $section, $church);
                }
                $answers[$section['key']] = $rows;
            }
            if ($section['layout'] === 'blocks') {
                // Whole-district mode keeps its own block so switching scope never loses entries.
                $answers[$section['key']][Blocks::DISTRICT_KEY] = ['_church_name' => 'All churches in the district'];
                $answers['_meta']['scope'] = $answers['_meta']['scope'] ?? 'per_church';
            }
            // Phase 11 (B3): a table seeded from a setting at publish (the declaration's notes and coins).
            if ($section['layout'] === 'repeating_table' && is_array($section['seed_rows'] ?? null) && $section['seed_rows'] !== []) {
                $answers[$section['key']] = array_values($section['seed_rows']);
            }
        }

        // L335: a seeded row holds its id from the start, so the app can name it.
        return self::withRowIds($definition, $answers);
    }

    /** A church's empty row in a church table or blocks section: its id, name and every declared column blank. */
    public static function churchRowSkeleton(Definition $definition, array $section, Church $church): array
    {
        // Every declared column key exists (null = blank) so row-scope formula resolution never
        // falls through to another church's cell.
        $columnKeys = array_fill_keys(array_filter(array_map(
            fn ($c) => $c['key'] ?? null,
            $definition->columnsOf($section),
        )), null);

        return ['_church_id' => $church->id, '_church_name' => $church->name] + $columnKeys;
    }

    /**
     * The subject key (`district:<id>`, `zone:<id>`, `church:<id>`) of a subject from subjectFor().
     *
     * @param  array{subject_type: string, district_id: ?int, zone_id: ?int, church_id: ?int}  $subject
     */
    public static function subjectKeyOf(array $subject): string
    {
        return $subject['subject_type'].':'.match ($subject['subject_type']) {
            'church' => $subject['church_id'],
            'district' => $subject['district_id'],
            default => $subject['zone_id'],
        };
    }

    /**
     * Is the subject listed on the date (L17, L83)? A church or district retired on it (or not yet
     * placed) is not; a zone is listed unless retired.
     *
     * @param  array{subject_type: string, district_id: ?int, zone_id: ?int, church_id: ?int}  $subject
     */
    public static function subjectListed(array $subject, string $on, int $conferenceId): bool
    {
        return match ($subject['subject_type']) {
            'church' => StructureTimeline::churchListed((int) $subject['church_id'], $on, $conferenceId),
            'zone' => StructureTimeline::zoneListed((int) $subject['zone_id'], $on, $conferenceId),
            default => StructureTimeline::districtListed((int) $subject['district_id'], $on, $conferenceId),
        };
    }

    /** The stored subject key of a submission (`district:<id>`, `zone:<id>`, `church:<id>`). */
    private static function subjectKey(Submission $submission): string
    {
        return $submission->subject_key ?? $submission->subject_type.':'.match ($submission->subject_type) {
            'church' => $submission->church_id,
            'district' => $submission->district_id,
            default => $submission->zone_id,
        };
    }

    /**
     * A structure change rewrites a draft's church rows (L66): $mutate gets and returns the stored
     * answers; totals and completeness are recalculated as on a save, and answers_version moves on so
     * open editors refresh. Drafts only: never called for a sent report.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    public static function restructureDraft(Submission $submission, callable $mutate): Submission
    {
        return DB::transaction(function () use ($submission, $mutate) {
            $locked = Submission::withoutGlobalScope('conference')->lockForUpdate()->findOrFail($submission->id);
            abort_unless($locked->status === 'draft', 409, 'Only a draft follows a structure change.');
            $definition = new Definition($locked->formVersion->definition);
            $answers = $mutate($locked->answers ?? []);
            $locked->answers = $answers;
            [$prevAnswers, $churchCounts, $statsMetrics, $monthlySums, $extras] = self::contextData($locked);
            $recalculated = Calculator::recalculate($definition, $answers, $prevAnswers, $churchCounts, $statsMetrics, $monthlySums, $extras);
            $locked->answers = $recalculated;
            $locked->answers_version = $locked->answers_version + 1;
            $locked->completeness_pct = Completeness::measure($definition, $recalculated, $locked->na_flags ?? [])['pct'];
            $locked->save();

            return $locked;
        });
    }

    /**
     * Autosave. Two modes:
     *  - full replace (no changed_paths): the payload is the whole answers document;
     *  - path apply (changed_paths set): only the listed dot paths are taken from the payload and
     *    written onto the stored answers, so two authors can edit different fields of a shared draft
     *    without clobbering each other (D24, D63). Each path lands a draft_field_edits row carrying
     *    the answers_version it produced. A listed path absent from the payload removes that node
     *    (how a repeating_table row is deleted).
     * D66: with base_version, a path another person changed after base_version is NOT written; the
     * save still keeps every other path and then answers 409 draft_conflict listing theirs and mine.
     * When the save merged with another person's changes, or resolves earlier conflicts
     * ($resolvedPaths), both people get a draft.merged notification.
     *
     * @param  array<string, mixed>  $clientAnswers
     * @param  array<string, bool>|null  $naFlags  the "not applicable" marks sent (L190, L193): only the keys
     *                                             `$changedPaths` names as `na_flags.<key>` are read; true sets a mark, false lifts it
     * @param  list<string>|null  $resolvedPaths
     */
    /**
     * @param  array<string, list<int>>|null  $droppedRows  set to the rows the save dropped as blank, by table path (L334)
     */
    public static function saveDraft(Submission $submission, array $clientAnswers, ?array $naFlags = null, ?User $editor = null, ?array $changedPaths = null, ?int $baseVersion = null, ?array $resolvedPaths = null, ?int $formVersion = null, ?array &$droppedRows = null): Submission
    {
        // L209.6: a sent report changes only through POST /submissions/{id}/edits (with base_version).
        // This is the fast path; the locked row below decides.
        if ($submission->status === 'submitted') {
            throw new AppException(422, 'report_sent');
        }

        $result = DB::transaction(function () use ($submission, $clientAnswers, $naFlags, $editor, $changedPaths, $baseVersion, $resolvedPaths, $formVersion) {
            SubmissionEditService::lockTreasuryChurch($submission);
            $submission = Submission::withoutGlobalScope('conference')->lockForUpdate()->findOrFail($submission->id);
            // L211.2: sent while this save waited for the lock (the PUT, the church row PATCH and the
            // queue all save here): nothing is written.
            if ($submission->status === 'submitted') {
                throw new AppException(422, 'report_sent');
            }
            // L315.4: a week of an audited period is not saved.
            SubmissionEditService::assertNotAudited($submission);
            $newVersion = $submission->answers_version + 1;
            // D45, L146: a save made (offline) against the version the draft moved from is merged
            // by key into the version it is on now, never refused because the form changed.
            $offline = $formVersion !== null ? VersionMove::mapSave($submission, $formVersion, $clientAnswers, $changedPaths) : null;
            if ($offline !== null) {
                if ($offline['dropped'] !== []) {
                    // Giving the version on now has no giving place for: a revision copy only (D2).
                    VersionMove::keepOfflineCopy($submission, $offline, $editor);
                }
                $clientAnswers = $offline['answers'];
                $changedPaths = $offline['paths'];
            }
            $conflicts = [];
            $mergedWith = collect();
            $definition = new Definition($submission->formVersion->definition);
            if ($changedPaths !== null) {
                // L196: a mark path the definition does not allow (a bare key of a field inside
                // blocks, an unknown field) changes nothing and is never recorded as an edit.
                $changedPaths = array_values(array_filter(array_map('strval', $changedPaths),
                    fn (string $p) => ! NaFlags::isPath($p) || NaFlags::allows($definition, NaFlags::keyOf($p))));
            }

            $removedRows = [];
            // L335: a path into a row named by its id (`<table>.~<id>.<column>`).
            $rowCells = $changedPaths !== null
                && collect($changedPaths)->contains(fn (string $p) => preg_match('/\.~[a-z0-9]{10}\./', $p) === 1);
            if ($changedPaths !== null && ($rowCells || ($editor && $baseVersion !== null))) {
                $mine = self::sanitise($definition, $clientAnswers, $submission, asSent: true);
                if ($rowCells) {
                    // L335: a cell path to a row someone removed is not written; it is a conflict.
                    [$conflicts, $removedRows] = self::removedRowConflicts($submission, $changedPaths, $mine);
                    $changedPaths = array_values(array_diff($changedPaths, array_column($conflicts, 'path')));
                }
                if ($editor && $baseVersion !== null) {
                    $theirs = DraftFieldEdit::query()->with('user:id,name')
                        ->where('submission_id', $submission->id)->where('user_id', '!=', $editor->id)
                        ->where('answers_version', '>', $baseVersion)->orderBy('id')->get();
                    $mergedWith = $theirs->pluck('user')->filter()->unique('id');
                    [$clashes, $excluded] = self::draftConflicts($definition, $submission, $theirs, $changedPaths, $mine, $naFlags ?? []);
                    $conflicts = [...$conflicts, ...$clashes];
                    $changedPaths = array_values(array_diff($changedPaths, $excluded));
                }
                // L196 (D2): members' giving in a conflict is shown only to D2, and that is a read.
                $conflicts = self::guardConflictGiving($submission, $editor, $conflicts);
            }

            $moved = [];
            // L334: a save across a version move dropped the blank rows of a whole document there.
            $dropped = $offline['dropped_rows'] ?? [];
            $sanitised = self::applyPaths($submission, $clientAnswers, $changedPaths, $moved, $dropped);
            if ($changedPaths !== null && $editor) {
                // L330.1 (D66): the rows a dropped blank row moved count as changed by this save, so
                // a concurrent edit naming one of them is a conflict, not a stray part-row. L335: a
                // dropped row is recorded by its id too, so a later row_removed names who dropped it.
                $droppedPaths = [];
                foreach ($dropped as $table => $ids) {
                    foreach ($ids as $id) {
                        $droppedPaths[] = "{$table}.~{$id}";
                    }
                }
                foreach (array_values(array_unique([...$changedPaths, ...$moved, ...$droppedPaths])) as $path) {
                    DraftFieldEdit::create([
                        'conference_id' => $submission->conference_id,
                        'submission_id' => $submission->id,
                        'field_path' => (string) $path,
                        'answers_version' => $newVersion,
                        'user_id' => $editor->id,
                        'edited_at' => now(),
                    ]);
                }
            }

            // L190, L193: a mark changes only where `changed_paths` names `na_flags.<key>`; a save
            // without paths (an older client's whole document) keeps the stored marks. A marked field
            // has no value, so it is cleared before the recalculation.
            $flags = $changedPaths === null
                ? NaFlags::sanitise($definition, $submission->na_flags ?? [])
                : NaFlags::applyPaths($definition, $submission->na_flags ?? [], $naFlags ?? [], $changedPaths);
            $submission->na_flags = $flags === [] ? null : $flags;
            $sanitised = NaFlags::clearMarked($definition, $sanitised, $flags);
            // Phase 11 (L307.4): a live church's `rollup` figures come from the final weekly totals.
            [$sanitised] = RollupFill::apply($submission, $definition->data, $sanitised);
            [$prevAnswers, $churchCounts, $statsMetrics, $monthlySums, $extras] = self::contextData($submission);
            // L335: every repeating row keeps (or gets) its id, the derived and seeded rows too.
            $recalculated = self::withRowIds($definition, Calculator::recalculate($definition, $sanitised, $prevAnswers, $churchCounts, $statsMetrics, $monthlySums, $extras));
            $completeness = Completeness::measure($definition, $recalculated, $flags);
            if (($offline['removed'] ?? []) !== []) {
                // The old screen's answers to fields the new version dropped stay with the others (unread).
                $from = (string) $offline['from'];
                $recalculated['_meta']['removed'][$from] = array_replace($recalculated['_meta']['removed'][$from] ?? [], $offline['removed']);
            }

            $submission->answers = $recalculated;
            $submission->answers_version = $newVersion;
            $submission->completeness_pct = $completeness['pct'];
            $submission->save();
            // L174: each church row's status follows its cells after every save.
            self::deriveRowStatuses($submission, $definition, $editor);

            if ($editor && ($mergedWith->isNotEmpty() || ! empty($resolvedPaths))) {
                self::notifyMerged($submission, $editor, $mergedWith, $conflicts, $resolvedPaths ?? []);
            }

            return [$submission->refresh(), $conflicts, $dropped, $removedRows];
        });
        [$saved, $conflicts, $dropped, $removedRows] = $result;
        $droppedRows = self::droppedRows($dropped);
        if ($conflicts !== []) {
            // What merged is committed; the client chooses for the remaining paths and re-sends.
            throw new DraftConflictException($conflicts, $saved->answers_version, $droppedRows, $removedRows);
        }

        return $saved;
    }

    /**
     * D66, L193, L196: the paths of this save that another person changed after the editor's
     * base version, and the paths of this save they hold back. A path clashes with theirs when the
     * two overlap; a mark `na_flags.<key>` also clashes with a typed value of the field it marks,
     * in either direction (a mark this save sets against their typed value; their mark, while it
     * stands, against a value this save types), and that entry carries `value_path` (the field's answer path) and
     * `value` (the typed value, from whichever side typed it). `theirs` and `mine` are the values
     * (for a mark, the mark) on each side.
     *
     * @param  Collection<int, DraftFieldEdit>  $theirs
     * @param  list<string>  $paths
     * @param  array<string, mixed>  $mine  the editor's sanitised answers
     * @param  array<mixed>  $sentFlags  the request's `na_flags`
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private static function draftConflicts(Definition $definition, Submission $submission, Collection $theirs, array $paths, array $mine, array $sentFlags): array
    {
        $stored = $submission->answers ?? [];
        $storedMark = fn (string $markPath) => (($submission->na_flags ?? [])[NaFlags::keyOf($markPath)] ?? false) === true;
        $sentMark = fn (string $markPath) => in_array($sentFlags[NaFlags::keyOf($markPath)] ?? false, [true, 1, '1', 'true'], true);
        $covers = fn (string $markPath) => NaFlags::answerPaths($definition, array_replace_recursive($stored, $mine), [NaFlags::keyOf($markPath) => true]);
        $who = fn (DraftFieldEdit $e) => ['by' => ['id' => $e->user_id, 'name' => $e->user?->name], 'at' => $e->edited_at->toIso8601String()];
        $conflicts = [];
        $excluded = [];
        foreach ($paths as $path) {
            $isMark = NaFlags::isPath($path);
            $clash = $theirs->last(fn (DraftFieldEdit $e) => self::pathsOverlap($e->field_path, $path));
            if ($clash) {
                // The same path (or one inside the other): a mark's values are the marks.
                $conflicts[] = [
                    'path' => $path,
                    'theirs' => $isMark ? $storedMark($path) : self::readPath($stored, $path)[1],
                    'mine' => $isMark ? $sentMark($path) : self::readPath($mine, $path)[1],
                ] + $who($clash);
                $excluded[] = $path;

                continue;
            }
            if ($isMark) {
                // My mark set against their typed value of the field it marks (lifting a mark clears nothing).
                foreach ($sentMark($path) ? $covers($path) : [] as $valuePath) {
                    $typed = $theirs->last(fn (DraftFieldEdit $e) => ! NaFlags::isPath($e->field_path) && self::pathsOverlap($e->field_path, $valuePath));
                    if ($typed) {
                        $conflicts[] = ['path' => $path, 'theirs' => $storedMark($path), 'mine' => $sentMark($path),
                            'value_path' => $valuePath, 'value' => self::readPath($stored, $valuePath)[1]] + $who($typed);
                        $excluded[] = $path;

                        continue 2;
                    }
                }

                continue;
            }
            // My typed value against their mark of that field, while it stands.
            foreach ($theirs->filter(fn (DraftFieldEdit $e) => NaFlags::isPath($e->field_path) && $storedMark($e->field_path))->reverse()->unique('field_path') as $mark) {
                foreach ($covers($mark->field_path) as $valuePath) {
                    if (self::pathsOverlap($path, $valuePath)) {
                        $conflicts[] = ['path' => $mark->field_path, 'theirs' => $storedMark($mark->field_path), 'mine' => $sentMark($mark->field_path),
                            'value_path' => $valuePath, 'value' => self::readPath($mine, $valuePath)[1]] + $who($mark);
                        $excluded[] = $path;

                        continue 3;
                    }
                }
            }
        }

        return [$conflicts, $excluded];
    }

    /**
     * L335: the cell paths of this save that name, by its id, a row the stored table no longer holds
     * while the client's answers still hold it (someone removed it). Each is a `row_removed`
     * conflict entry and is not written; a row this save adds by a whole-row path is held. `by` and
     * `at` name the latest recorded edit of that row (its removal, a clear that dropped it), else null.
     *
     * @param  list<string>  $paths
     * @param  array<string, mixed>  $mine  the client's answers as sent (sanitised)
     * @return array{0: list<array<string, mixed>>, 1: array<string, list<string>>} the entries, and the ids by table path
     */
    private static function removedRowConflicts(Submission $submission, array $paths, array $mine): array
    {
        $stored = $submission->answers ?? [];
        $adds = [];
        foreach ($paths as $path) {
            $segments = explode('.', $path);
            if (self::rowIdOf((string) end($segments)) !== null && self::readPath($mine, $path)[0]) {
                $adds[$path] = true;
            }
        }
        $entries = [];
        $removed = [];
        foreach ($paths as $path) {
            if (NaFlags::isPath($path)) {
                continue;
            }
            $segments = explode('.', $path);
            foreach (array_slice($segments, 0, -1) as $i => $segment) {
                $id = self::rowIdOf($segment);
                if ($id === null) {
                    continue;
                }
                $rowPath = implode('.', array_slice($segments, 0, $i + 1));
                if (! isset($adds[$rowPath]) && ! self::readPath($stored, $rowPath)[0] && self::readPath($mine, $rowPath)[0]) {
                    $table = implode('.', array_slice($segments, 0, $i));
                    $removed[$table][$id] = true;
                    $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $rowPath).'.%';
                    $edit = DraftFieldEdit::query()->with('user:id,name')->where('submission_id', $submission->id)
                        ->where(fn ($q) => $q->where('field_path', $rowPath)->orWhere('field_path', 'like', $like))
                        ->orderByDesc('id')->first();
                    $entries[] = [
                        'path' => $path, 'reason' => 'row_removed', 'theirs' => null, 'mine' => self::readPath($mine, $path)[1],
                        'by' => $edit ? ['id' => $edit->user_id, 'name' => $edit->user?->name] : null,
                        'at' => $edit?->edited_at?->toIso8601String(),
                    ];
                }
                break;
            }
        }

        return [$entries, array_map(fn (array $ids) => array_map('strval', array_keys($ids)), $removed)];
    }

    /**
     * L196, D2: a conflict whose values are members' giving (an answer path, or a mark's typed
     * value, in a giving section) is a read of giving. For a caller in D2 it is shown and audited
     * once (`giving.view`, context `draft_conflict`); for anyone else its values are masked. A
     * mark's own true/false is never masked.
     *
     * @param  list<array<string, mixed>>  $conflicts
     * @return list<array<string, mixed>>
     */
    private static function guardConflictGiving(Submission $submission, ?User $editor, array $conflicts): array
    {
        $giving = GivingAccess::givingSections($submission->formVersion->definition);
        if ($giving === [] || $conflicts === []) {
            return $conflicts;
        }
        $showsGiving = fn (array $c) => array_key_exists('value_path', $c)
            ? in_array(explode('.', (string) $c['value_path'])[0], $giving, true)
            : ! NaFlags::isPath((string) $c['path']) && in_array(explode('.', (string) $c['path'])[0], $giving, true);
        $count = count(array_filter($conflicts, $showsGiving));
        if ($count === 0) {
            return $conflicts;
        }
        if ($editor !== null && GivingAccess::canViewSubmission($editor, $submission)) {
            GivingAccess::record($editor, $submission, 'draft_conflict', $count);

            return $conflicts;
        }

        return array_map(function (array $c) use ($showsGiving) {
            if (! $showsGiving($c)) {
                return $c;
            }

            return match (true) {
                array_key_exists('value_path', $c) => array_replace($c, ['value' => GivingAccess::MASK]),
                // L335: a removed row has no value of theirs to mask.
                ($c['reason'] ?? null) === 'row_removed' => array_replace($c, ['mine' => GivingAccess::MASK]),
                default => array_replace($c, ['theirs' => GivingAccess::MASK, 'mine' => GivingAccess::MASK]),
            };
        }, $conflicts);
    }

    /**
     * L334, L335: the dropped rows by table path, each the distinct `_row` ids in the order they stood.
     *
     * @param  array<string, list<string>>  $dropped
     * @return array<string, list<string>>
     */
    private static function droppedRows(array $dropped): array
    {
        $out = [];
        foreach ($dropped as $path => $rows) {
            $rows = array_values(array_unique(array_map('strval', $rows)));
            if ($rows !== []) {
                $out[(string) $path] = $rows;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Sanitised answers after applying the client's payload to the stored answers: full replace
     * without paths, otherwise only the listed paths. Server-owned structure survives.
     *
     * @param  list<string>|null  $changedPaths
     * @param  list<string>  $moved  set to the row paths that dropping blank rows moved or removed (L330.1)
     * @param  array<string, list<string>>  $dropped  set to the ids of the rows dropped as blank, by table path (L334, L335)
     * @param  bool  $trim  the text is trimmed (an edit of a sent report, L335)
     */
    public static function applyPaths(Submission $submission, array $clientAnswers, ?array $changedPaths, array &$moved = [], array &$dropped = [], bool $trim = false): array
    {
        $definition = new Definition($submission->formVersion->definition);
        // L327.2: with paths, the client's rows keep their keys and a cleared row stays (blank), so
        // each path reads the row it names; blank rows are dropped once the paths are applied.
        $sanitised = self::sanitise($definition, $clientAnswers, $submission, $changedPaths !== null, $dropped);

        if ($changedPaths !== null) {
            $base = $submission->answers ?? [];
            foreach ($changedPaths as $path) {
                if (NaFlags::isPath((string) $path)) {
                    continue; // L193: a mark's path is the marks', never an answer's
                }
                [$found, $value] = self::readPath($sanitised, (string) $path);
                if ($found) {
                    self::writePath($base, (string) $path, $value);
                } else {
                    self::removePath($base, (string) $path);
                }
            }
            // L335: an edit of a sent report trims its text, so a row of spaces is dropped too.
            $sanitised = self::dropBlankRows($definition, $trim ? self::trimText($definition, $base) : $base, $moved, '', $dropped);
        } elseif ($trim) {
            $sanitised = self::trimText($definition, $sanitised);
        }

        // Structural rows the server owns (church register rows) survive every save.
        $sanitised = self::mergeStructure($submission, $definition, $sanitised);

        // Derived repeating rows (e.g. land documentation mirrors the land inventory).
        return self::deriveRepeatingRows($definition, $sanitised);
    }

    /** Two dot paths touch the same data when one equals or contains the other. */
    private static function pathsOverlap(string $a, string $b): bool
    {
        return $a === $b || str_starts_with($a, $b.'.') || str_starts_with($b, $a.'.');
    }

    /** D66: both people hear that the shared draft was merged, with any resolved fields. */
    private static function notifyMerged(Submission $submission, User $editor, Collection $others, array $conflicts, array $resolved): void
    {
        $others = $others->isNotEmpty() ? $others : DraftFieldEdit::query()->with('user:id,name')
            ->where('submission_id', $submission->id)->where('user_id', '!=', $editor->id)
            ->whereIn('field_path', $resolved)->get()->pluck('user')->filter()->unique('id');
        $paths = array_map(fn ($p) => ['path' => $p, 'by' => ['id' => $editor->id, 'name' => $editor->name], 'at' => now()->toIso8601String()], $resolved);
        $text = $resolved === [] ? '' : 'Resolved by '.$editor->name.': '.implode(', ', array_slice($resolved, 0, 8));
        $data = ['submission_id' => $submission->id, 'paths' => $paths, 'conflicts' => array_column($conflicts, 'path')];
        foreach ($others as $other) {
            NotificationService::notify([$editor], $submission->conference_id, 'draft.merged',
                ['form' => $submission->form->displayName(), 'subject' => self::subjectName($submission), 'name' => $other->name, 'resolved' => $text], $data);
            NotificationService::notify([$other], $submission->conference_id, 'draft.merged',
                ['form' => $submission->form->displayName(), 'subject' => self::subjectName($submission), 'name' => $editor->name, 'resolved' => $text], $data);
        }
    }

    /**
     * The figures a reviewer sees before deciding: server-recalculated answers, completeness
     * and every check outcome (errors and warnings). No state changes — submit() runs the
     * same evaluation before it writes.
     *
     * @return array{answers: array, completeness: array{pct: float, missing: list<string>}, violations: list<array>}
     */
    public static function preview(Submission $submission): array
    {
        $result = self::evaluate($submission);
        unset($result['definition'], $result['flags']);

        return $result;
    }

    /**
     * Recalculate the stored answers against the current definition and run every check.
     *
     * @return array{definition: Definition, answers: array, completeness: array, violations: list<array>, flags: array<string, true>}
     */
    private static function evaluate(Submission $submission): array
    {
        $definition = new Definition($submission->formVersion->definition);
        [$prevAnswers, $churchCounts, $statsMetrics, $monthlySums, $extras] = self::contextData($submission);

        // L193, L196: the marks the definition allows, and a marked field has no value at the send
        // either (as at a save and an edit), whatever the stored answers still hold.
        $flags = NaFlags::sanitise($definition, $submission->na_flags ?? []);
        // L335: a draft keeps text as typed; the send trims it, and a row that held only spaces is
        // then blank and dropped, as at a save.
        $stored = $submission->answers ?? [];
        $trimmed = self::trimText($definition, $stored);
        if ($trimmed !== $stored) {
            $stored = self::dropBlankRows($definition, $trimmed);
        }
        // Phase 11 (L307.4): the roll-up figures are filled again at the send.
        [$filled] = RollupFill::apply($submission, $definition->data, NaFlags::clearMarked($definition, $stored, $flags));
        $answers = Calculator::recalculate($definition, $filled,
            $prevAnswers, $churchCounts, $statsMetrics, $monthlySums, $extras);
        $completeness = Completeness::measure($definition, $answers, $flags);
        $violations = array_values(array_merge(
            Checks::evaluate($definition, $answers, $prevAnswers, $churchCounts, $statsMetrics, $monthlySums, $extras),
            Checks::incompleteRepeatingRows($definition, $answers),
            Checks::emptyChurchTables($definition, $answers),
            // Phase 11 (L306): the server checks (usual_range), warnings like the formula ones.
            ServerChecks::evaluate($definition, $submission, $answers),
        ));

        return ['definition' => $definition, 'answers' => $answers, 'completeness' => $completeness, 'violations' => $violations, 'flags' => $flags];
    }

    /**
     * Submit (or resubmit a returned report): completeness must be full on required fields,
     * error checks must pass, warnings need explicit acknowledgement. Writes metrics in the
     * same transaction. A resubmit resolves the open corrections and keeps the reference number.
     *
     * @param  list<string>  $acknowledgedWarnings  check ids the submitter ticked off
     * @param  array<string, string>  $warningNotes  optional notes per warning
     */
    public static function submit(Submission $submission, User $user, array $acknowledgedWarnings = [], array $warningNotes = []): Submission
    {
        // D63, D24: one sender. A row lock makes a second (often offline-queued) send fail clearly.
        return DB::transaction(function () use ($submission, $user, $acknowledgedWarnings, $warningNotes) {
            SubmissionEditService::lockTreasuryChurch($submission);
            $locked = Submission::withoutGlobalScope('conference')->lockForUpdate()->findOrFail($submission->id);
            // L315.4 (B20): a week of an audited period is not sent.
            SubmissionEditService::assertNotAudited($locked);
            if ($locked->status === 'submitted') {
                $sender = $locked->submitter()->first();
                throw new AppException(409, 'already_sent', ['name' => $sender?->name ?? __('cuc.errors.someone')], details: [
                    'sent_by' => $sender ? ['id' => $sender->id, 'name' => $sender->name] : null,
                    'sent_at' => $locked->submitted_at?->toIso8601String(),
                ]);
            }

            return self::submitLocked($locked, $user, $acknowledgedWarnings, $warningNotes);
        });
    }

    /**
     * The notes kept with a send or an edit (L191, L193): only those for a warning it raised, as
     * trimmed, non-empty strings.
     *
     * @param  array<mixed>  $notes
     * @param  list<array<string, mixed>>  $violations
     * @return array<string, string>
     */
    public static function notesFor(array $notes, array $violations): array
    {
        $ids = array_map(fn ($v) => (string) $v['id'], array_filter($violations, fn ($v) => ($v['severity'] ?? null) === 'warning'));
        $out = [];
        foreach ($notes as $id => $note) {
            if (in_array((string) $id, $ids, true) && is_string($note) && trim($note) !== '') {
                $out[(string) $id] = trim($note);
            }
        }

        return $out;
    }

    private static function submitLocked(Submission $submission, User $user, array $acknowledgedWarnings, array $warningNotes): Submission
    {
        $isResubmit = $submission->status === 'returned';

        ['definition' => $definition, 'answers' => $answers, 'completeness' => $completeness, 'violations' => $violations, 'flags' => $flags] = self::evaluate($submission);

        if ($completeness['missing'] !== []) {
            $fields = implode(', ', array_slice($completeness['missing'], 0, 8)).(count($completeness['missing']) > 8 ? '…' : '');
            throw AppException::invalid('incomplete_submission', 'answers', ['fields' => $fields]);
        }

        // Per-church forms (church_monthly): every active church's row must be filled before the
        // district's report can go in. The statuses are derived again first (L174).
        if (! empty($definition->data['row_statuses'])) {
            self::deriveRowStatuses($submission, $definition, $user);
            self::assertAllRowsFilled($submission);
        }

        // The send gate of the reporting policy (D33): any time, after the period ends and/or
        // after the period's monthly reports are submitted or waived.
        SendGate::assertOpen($submission);

        $errors = array_filter($violations, fn ($v) => $v['severity'] === 'error');
        if ($errors) {
            $first = array_values($errors)[0];
            throw AppException::invalid('check_failed', 'answers', [], $first['message']);
        }
        $warnings = array_filter($violations, fn ($v) => $v['severity'] === 'warning');
        $unacknowledged = array_filter($warnings, fn ($w) => ! in_array($w['id'], $acknowledgedWarnings, true));
        if ($unacknowledged) {
            // L182: every unacknowledged warning is listed; the message names the first.
            throw AppException::warningsUnacknowledged(array_values($unacknowledged));
        }

        return DB::transaction(function () use ($submission, $user, $definition, $answers, $completeness, $isResubmit, $warnings, $warningNotes, $flags) {
            $returners = [];
            if ($isResubmit) {
                $openCorrections = Correction::query()
                    ->where('submission_id', $submission->id)
                    ->whereNull('resolved_at')
                    ->get();
                $returners = $openCorrections->pluck('requested_by')->unique()->all();
                Correction::query()
                    ->where('submission_id', $submission->id)
                    ->whereNull('resolved_at')
                    ->update(['resolved_at' => now(), 'resolved_by' => $user->id]);
            }

            $submission->answers = $answers;
            // The marks the send counted (L196: only those the definition allows).
            $submission->na_flags = $flags === [] ? null : $flags;
            $submission->status = 'submitted';
            $submission->submitted_by = $user->id;
            $submission->submitted_at = now();
            $submission->first_submitted_by ??= $user->id;
            $submission->first_submitted_at ??= now();
            // D26, D35, N17: every send opens the edit window; the hours are snapshotted here.
            $hours = (int) ReportingRules::value($submission->form, $submission->period, 'edit_window_hours');
            $submission->edit_window_ends_at = $hours > 0 ? now()->addHours($hours) : null;
            $submission->completeness_pct = $completeness['pct'];
            $submission->is_late = $submission->form->pastDue($submission->period);
            if (! $submission->reference_no) {
                $submission->reference_no = self::referenceNo($submission);
            }
            $submission->save();

            SubmissionRevision::create([
                'conference_id' => $submission->conference_id,
                'submission_id' => $submission->id,
                'version' => ($submission->revisions()->max('version') ?? 0) + 1,
                'snapshot' => [
                    'answers' => $answers,
                    'na_flags' => $submission->na_flags ?? [],
                    'status' => 'submitted',
                    'warnings' => array_values($warnings),
                    // L193: only the notes of warnings this send raised, trimmed.
                    'warning_notes' => self::notesFor($warningNotes, array_values($warnings)),
                ],
                'action' => $isResubmit ? 'resubmit' : 'submit',
                'actor_id' => $user->id,
            ]);

            self::writeMetrics($submission, $definition, $answers);
            SignOffService::recordSend($submission, $user);
            SignOffService::notifyWaiting($submission, $user);

            AuditLogger::record($isResubmit ? 'submission.resubmit' : 'submission.submit', $submission->conference_id, $user->id, 'submission', $submission->id, [
                'reference_no' => $submission->reference_no,
            ]);

            $submission->refresh();
            self::notifySubmitted($submission, $user, $isResubmit, $returners);

            return $submission;
        });
    }

    /**
     * Send a submitted report back for correction (build prompt section 3). Lifts the
     * carry-forward locks so the author may correct carried cells (section 10.5).
     */
    public static function returnToAuthor(Submission $submission, User $actor, string $note): Submission
    {
        if ($submission->status !== 'submitted') {
            throw AppException::invalid('not_submitted', 'submission');
        }

        return DB::transaction(function () use ($submission, $actor, $note) {
            // L315.4: nothing reopens an audited period (the church row first, as the mark takes it).
            SubmissionEditService::lockTreasuryChurch($submission);
            SubmissionEditService::assertNotAudited($submission);
            $answers = $submission->answers ?? [];
            unset($answers['_meta']['carry']);

            $submission->answers = $answers;
            $submission->status = 'returned';
            $submission->edit_window_ends_at = null;
            $submission->save();
            SignOffService::clear($submission, 'returned');

            Correction::create([
                'conference_id' => $submission->conference_id,
                'submission_id' => $submission->id,
                'requested_by' => $actor->id,
                'note' => $note,
                'requested_at' => now(),
            ]);

            SubmissionRevision::create([
                'conference_id' => $submission->conference_id,
                'submission_id' => $submission->id,
                'version' => ($submission->revisions()->max('version') ?? 0) + 1,
                'snapshot' => ['answers' => $answers, 'status' => 'returned'],
                'action' => 'return',
                'actor_id' => $actor->id,
                'note' => $note,
            ]);

            AuditLogger::record('submission.return', $submission->conference_id, $actor->id, 'submission', $submission->id, [
                'reference_no' => $submission->reference_no, 'note' => $note,
            ]);

            $recipients = self::subjectReporters($submission)
                ->when($submission->submitted_by, fn ($c) => $c->push($submission->submitter))
                ->whereNotNull('id')->unique('id')->reject(fn (User $u) => $u->id === $actor->id);
            NotificationService::notify($recipients, $submission->conference_id, 'report_returned', [
                'form' => $submission->form->displayName(),
                'subject' => self::subjectName($submission),
                'reference' => $submission->reference_no,
                'name' => $actor->name,
                'note' => $note,
            ], ['submission_id' => $submission->id, 'note' => $note]);

            return $submission->refresh();
        });
    }

    /** A recipient marks a sent report received for their unit (D64, D74); see ReceiptService. */
    public static function markReceived(Submission $submission, User $actor): Submission
    {
        return ReceiptService::mark($submission, $actor, 'manual');
    }

    /**
     * A first submit notifies the form's recipients (RecipientResolver: users posted to a
     * recipient unit), never the sender; fellow reporters of the subject are not notified. A resubmit after a return notifies only the users who returned it.
     */
    private static function notifySubmitted(Submission $submission, User $user, bool $isResubmit, array $returners): void
    {
        // L214.3: a notification names the form by its display name, else its title.
        $replace = [
            'form' => $submission->form->displayName(),
            'subject' => self::subjectName($submission),
            'reference' => $submission->reference_no,
            'name' => $user->name,
        ];

        if ($isResubmit) {
            NotificationService::notify(
                User::query()->whereIn('id', $returners)->get(),
                $submission->conference_id, 'report_resubmitted', $replace,
                ['submission_id' => $submission->id],
            );

            return;
        }

        $reviewers = RecipientResolver::recipientUsers($submission->form)->reject(fn (User $u) => $u->id === $user->id);
        NotificationService::notify($reviewers, $submission->conference_id, 'report_submitted', $replace, [
            'submission_id' => $submission->id,
        ]);
    }

    /** Users who report for this subject: its current pastorate, its zone's leaders or its treasurers. */
    public static function subjectReporters(Submission $submission): Collection
    {
        $postings = fn ($q) => match (true) {
            $submission->subject_type === 'church' && $submission->form->filler === 'treasury' => $q->current()
                ->where('post_type', Posting::TYPE_CHURCH)->where('church_id', $submission->church_id),
            $submission->district_id !== null => $q->activePastorate()->where('district_id', $submission->district_id),
            default => $q->current()->where('post_type', Posting::TYPE_ZONE)->where('zone_id', $submission->zone_id),
        };

        return User::query()->where('status', 'approved')->whereHas('postings', $postings)->get();
    }

    public static function subjectName(Submission $submission): string
    {
        return $submission->church?->name ?? $submission->district?->name ?? $submission->zone?->name ?? '';
    }

    /** L335: the key of a repeating-table row's id. */
    public const ROW_ID = '_row';

    /** L335: a row id is 10 characters of `[a-z0-9]`. */
    public static function isRowId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-z0-9]{10}$/', $value) === 1;
    }

    /** L335: a new random row id; it holds nothing about the row's content or giver. */
    public static function newRowId(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $id = '';
        for ($i = 0; $i < 10; $i++) {
            $id .= $alphabet[random_int(0, 35)];
        }

        return $id;
    }

    /** L335: the id a path segment names a row by (`~k3x9m2p7qa`), else null. */
    private static function rowIdOf(string $segment): ?string
    {
        $id = substr($segment, 1);

        return str_starts_with($segment, '~') && self::isRowId($id) ? $id : null;
    }

    /** L335: the key of the row of a table whose `_row` is $id, else null (`_` keys are not rows). */
    private static function rowKeyOf(mixed $rows, string $id): int|string|null
    {
        if (! is_array($rows)) {
            return null;
        }
        foreach ($rows as $key => $row) {
            if (is_array($row) && ! str_starts_with((string) $key, '_') && ($row[self::ROW_ID] ?? null) === $id) {
                return $key;
            }
        }

        return null;
    }

    /**
     * L335: a path with its `~<id>` row segments turned into the keys the rows have in $data (an
     * index path is returned as it is); null when $data holds no row with one of the ids.
     */
    public static function resolvePath(array $data, string $path): ?string
    {
        $node = $data;
        $out = [];
        foreach (explode('.', $path) as $segment) {
            $id = self::rowIdOf($segment);
            if ($id !== null) {
                $key = self::rowKeyOf($node, $id);
                if ($key === null) {
                    return null;
                }
                $segment = (string) $key;
            }
            $out[] = $segment;
            $node = is_array($node) && array_key_exists($segment, $node) ? $node[$segment] : null;
        }

        return implode('.', $out);
    }

    /**
     * L335: every repeating-table row (inside blocks too) holds a valid `_row`, distinct in its
     * table: a row without one, or with an id an earlier row of the table holds, gets a new one.
     * Matrices and church tables have none.
     */
    public static function withRowIds(Definition $definition, array $answers): array
    {
        foreach ($definition->sections() as $section) {
            $key = $section['key'];
            if (! is_array($answers[$key] ?? null)) {
                continue;
            }
            if ($section['layout'] === 'blocks') {
                $inner = $definition->blockDefinition($section);
                foreach ($answers[$key] as $blockKey => $block) {
                    if (is_array($block) && ! in_array((string) $blockKey, ['_meta', '_totals'], true)) {
                        $answers[$key][$blockKey] = self::withRowIds($inner, $block);
                    }
                }

                continue;
            }
            if ($section['layout'] === 'repeating_table') {
                $answers[$key] = self::rowsWithIds($answers[$key]);
            }
        }

        return $answers;
    }

    /** L335: one table's rows, each with a valid `_row` of its own (`_totals` and other `_` keys are not rows). */
    private static function rowsWithIds(array $rows): array
    {
        $seen = [];
        foreach ($rows as $rowKey => $row) {
            if (! is_array($row) || str_starts_with((string) $rowKey, '_')) {
                continue;
            }
            $id = $row[self::ROW_ID] ?? null;
            if (! self::isRowId($id) || isset($seen[$id])) {
                do {
                    $id = self::newRowId();
                } while (isset($seen[$id]));
                $rows[$rowKey] = [self::ROW_ID => $id] + $row;
            }
            $seen[$id] = true;
        }

        return $rows;
    }

    /**
     * Read a dot path (`a.a1`, `stats.church_12.4a`, `k.2.name`, `k.~k3x9m2p7qa.name`) from an
     * answers-shaped array; a `~<id>` segment names the row holding that `_row` (L335).
     *
     * @return array{0: bool, 1: mixed} found flag and value
     */
    private static function readPath(array $data, string $path): array
    {
        $node = $data;
        foreach (explode('.', $path) as $segment) {
            $id = self::rowIdOf($segment);
            if ($id !== null) {
                $segment = self::rowKeyOf($node, $id);
                if ($segment === null) {
                    return [false, null];
                }
            }
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return [false, null];
            }
            $node = $node[$segment];
        }

        return [true, $node];
    }

    /**
     * L335: a whole-row path (`k.~<id>`) to an id the table does not hold adds the row at the end;
     * a path into such a row writes nothing (saveDraft answers `row_removed` for it).
     */
    private static function writePath(array &$data, string $path, mixed $value): void
    {
        $node = &$data;
        $segments = explode('.', $path);
        $last = count($segments) - 1;
        foreach ($segments as $i => $segment) {
            $id = self::rowIdOf($segment);
            if ($id !== null) {
                $key = self::rowKeyOf($node, $id);
                if ($key === null) {
                    if ($i !== $last) {
                        return;
                    }
                    $node = is_array($node) ? $node : [];
                    $ints = array_filter(array_keys($node), 'is_int');
                    $key = $ints === [] ? 0 : max($ints) + 1;
                }
                $segment = $key;
            }
            if ($i === $last) {
                $node[$segment] = $value;

                return;
            }
            if (! isset($node[$segment]) || ! is_array($node[$segment])) {
                $node[$segment] = [];
            }
            $node = &$node[$segment];
        }
    }

    private static function removePath(array &$data, string $path): void
    {
        $node = &$data;
        $segments = explode('.', $path);
        $leaf = array_pop($segments);
        foreach ($segments as $segment) {
            $id = self::rowIdOf($segment);
            if ($id !== null && ($segment = self::rowKeyOf($node, $id)) === null) {
                return; // L335: a row the table no longer holds
            }
            if (! isset($node[$segment]) || ! is_array($node[$segment])) {
                return;
            }
            $node = &$node[$segment];
        }
        $id = self::rowIdOf($leaf);
        if ($id !== null && ($leaf = self::rowKeyOf($node, $id)) === null) {
            return;
        }
        unset($node[$leaf]);
        if ($node === [] || count(array_filter(array_keys($node), 'is_int')) !== count($node)) {
            return;
        }
        // L327.2: the rows of a table (row maps) keep their keys until every changed path is
        // applied, so a later path still names the row it meant; applyPaths renumbers them after,
        // ignoring `_totals` (dropBlankRows). A list of plain values (a list-valued answer) is
        // reindexed now, so a gap doesn't JSON-encode as an object.
        foreach ($node as $value) {
            if (is_array($value)) {
                return;
            }
        }
        $node = array_values($node);
    }

    /**
     * L332 N2: each repeating table's rows renumbered 0..n-1 in their order, `_` keys (`_totals`)
     * kept last; tables inside blocks too. Nothing is dropped (a version move, D45).
     */
    public static function renumberRows(Definition $definition, array $answers): array
    {
        foreach ($definition->sections() as $section) {
            $key = $section['key'];
            if (! is_array($answers[$key] ?? null)) {
                continue;
            }
            if ($section['layout'] === 'blocks') {
                $inner = $definition->blockDefinition($section);
                foreach ($answers[$key] as $blockKey => $block) {
                    if (is_array($block) && ! in_array((string) $blockKey, ['_meta', '_totals'], true)) {
                        $answers[$key][$blockKey] = self::renumberRows($inner, $block);
                    }
                }

                continue;
            }
            if ($section['layout'] !== 'repeating_table') {
                continue;
            }
            $rows = [];
            $extra = [];
            foreach ($answers[$key] as $rowKey => $row) {
                if (is_string($rowKey) && str_starts_with($rowKey, '_')) {
                    $extra[$rowKey] = $row;
                } else {
                    $rows[] = $row;
                }
            }
            $answers[$key] = $extra === [] ? $rows : $rows + $extra;
        }

        return $answers;
    }

    /**
     * L327.2: once the changed paths are on the stored rows, a repeating table's fully blank rows
     * are dropped and the rest renumbered (spec 9.3), so a cleared middle row is removed and the
     * rows after it keep their own figures. A row is blank when none of its input cells holds a
     * value (calculated and read-only cells do not count). Seeded rows keep their places, and a
     * derived table's rows are renumbered but never dropped; `_totals` stays (the calculator writes
     * it again). L330.1: `$moved` gets the path of every row whose place changed or that was
     * dropped, from the first such row to the table's old end.
     *
     * L334, L335: `$dropped` gets, by table path, the `_row` id of each row dropped (a stored row
     * without one gets one first).
     *
     * @param  list<string>  $moved
     * @param  array<string, list<string>>  $dropped
     */
    private static function dropBlankRows(Definition $definition, array $answers, array &$moved = [], string $prefix = '', array &$dropped = []): array
    {
        foreach ($definition->sections() as $section) {
            $key = $section['key'];
            if (! is_array($answers[$key] ?? null)) {
                continue;
            }
            if ($section['layout'] === 'blocks') {
                // L330.4: every block is cleaned, `_district` included; only `_meta` and `_totals` are not blocks.
                $inner = $definition->blockDefinition($section);
                foreach ($answers[$key] as $blockKey => $block) {
                    if (is_array($block) && ! in_array((string) $blockKey, ['_meta', '_totals'], true)) {
                        $answers[$key][$blockKey] = self::dropBlankRows($inner, $block, $moved, "{$prefix}{$key}.{$blockKey}.", $dropped);
                    }
                }

                continue;
            }
            if ($section['layout'] !== 'repeating_table') {
                continue;
            }
            $derived = ! empty($section['derive_rows']);
            $inputs = [];
            foreach ($definition->columnsOf($section) as $column) {
                if (empty($column['calc']) && empty($column['read_only'])) {
                    $inputs[] = $column['key'];
                }
            }
            $seeds = is_array($section['seed_rows'] ?? null) ? count($section['seed_rows']) : 0;
            $rows = [];
            $extra = [];
            $index = -1;
            $shifted = false;
            $touched = [];
            // L335: a stored row without an id (or a repeated one) gets one before anything is dropped.
            foreach (self::rowsWithIds($answers[$key]) as $rowKey => $row) {
                if (is_string($rowKey) && str_starts_with($rowKey, '_')) {
                    $extra[$rowKey] = $row;

                    continue;
                }
                if (! is_array($row)) {
                    continue;
                }
                $index++;
                $filled = $derived || $index < $seeds;
                foreach ($inputs as $column) {
                    $value = $row[$column] ?? null;
                    if ($value !== null && $value !== '') {
                        $filled = true;
                        break;
                    }
                }
                // From the first row dropped or moved, every old and new place is a changed row.
                $shifted = $shifted || ! $filled || (string) $rowKey !== (string) count($rows);
                if ($shifted) {
                    $touched[(string) $rowKey] = true;
                    if ($filled) {
                        $touched[(string) count($rows)] = true;
                    }
                }
                if ($filled) {
                    $rows[] = $row;
                } else {
                    $dropped["{$prefix}{$key}"][] = (string) $row[self::ROW_ID];
                }
            }
            foreach (array_keys($touched) as $place) {
                $moved[] = "{$prefix}{$key}.{$place}";
            }
            $answers[$key] = $extra === [] ? $rows : $rows + $extra;
        }

        return $answers;
    }

    /**
     * Church register rows: "section.rowKey" → church id for church_table/blocks
     * sections — the same map metrics carry on their church_id column.
     *
     * @return array<string, int>
     */
    public static function rowChurchIds(Definition $definition, array $answers): array
    {
        $churchIds = [];
        foreach ($definition->sections() as $section) {
            if (! in_array($section['layout'], ['church_table', 'blocks'], true)) {
                continue;
            }
            foreach (($answers[$section['key']] ?? []) as $rowKey => $row) {
                if (is_array($row) && isset($row['_church_id'])) {
                    $churchIds[$section['key'].'.'.$rowKey] = (int) $row['_church_id'];
                }
            }
        }

        return $churchIds;
    }

    /**
     * Row-tracked forms (church_monthly): submitting is allowed only when every
     * active church of the district has a `filled` row.
     */
    public static function assertAllRowsFilled(Submission $submission): void
    {
        $churchIds = collect(StructureTimeline::churchIds((int) $submission->district_id,
            $submission->period->starts_on->toDateString(), (int) $submission->conference_id));
        $filled = SubmissionRow::query()
            ->where('submission_id', $submission->id)
            ->where('status', 'filled')
            ->whereIn('church_id', $churchIds)
            ->pluck('church_id');
        $missing = $churchIds->diff($filled);
        if ($missing->isNotEmpty()) {
            $names = Church::query()->whereIn('id', $missing->take(5))->pluck('name')->implode(', ');
            throw AppException::invalid(
                'rows_unfilled', 'answers',
                ['count' => $missing->count()],
                "Every church needs its figures first: {$missing->count()} still to fill ({$names}".($missing->count() > 5 ? '…' : '').')',
            );
        }
    }

    /**
     * Months of the submission's quarter whose monthly report (the policy's
     * send_gate_monthly_forms reporting policy) is neither submitted nor waived.
     * Returns [] for anything but a district-level quarterly submission, for the monthly
     * forms themselves, and for quarters that opened before the monthly form was first
     * published, so the rule only binds once the grid is live.
     *
     * @return array<int, array{month: int, label: string, period_id: int}>
     */
    public static function missingMonthlyMonths(Submission $submission): array
    {
        $keys = (array) ReportingRules::value($submission->form, $submission->period, 'send_gate_monthly_forms');
        if ($submission->period->cycle !== 'quarterly' || $submission->subject_type !== 'district'
            || ! $submission->district_id || in_array($submission->form->key, $keys, true)) {
            return [];
        }

        return self::missingMonthlyMonthsFor(
            (int) $submission->district_id,
            (int) $submission->period->year,
            (int) $submission->period->number,
            $submission->period->starts_on,
            $keys,
        );
    }

    /**
     * Months of a district's quarter whose monthly report is neither submitted nor waived.
     * A month counts only while the monthly form still has a monthly version for it (D70:
     * church_monthly becomes quarterly from 2027) and the quarter opened after the form was
     * first published.
     *
     * @param  list<string>  $monthlyFormKeys
     * @return array<int, array{month: int, label: string, period_id: int}>
     */
    public static function missingMonthlyMonthsFor(int $districtId, int $year, int $quarter, mixed $quarterStartsOn, array $monthlyFormKeys): array
    {
        $firstMonth = ($quarter - 1) * 3 + 1;
        $monthPeriods = Period::query()->where('cycle', 'monthly')->where('year', $year)
            ->whereBetween('number', [$firstMonth, $firstMonth + 2])->get()->keyBy('number');

        $missing = [];
        foreach (Form::query()->whereIn('key', $monthlyFormKeys)->get() as $monthlyForm) {
            $gridLive = FormVersion::query()->where('form_id', $monthlyForm->id)->whereNotNull('published_at')->min('published_at');
            if (! $gridLive || CarbonImmutable::parse($quarterStartsOn)->lt(CarbonImmutable::parse($gridLive)->startOfDay())) {
                continue;
            }
            foreach (range($firstMonth, $firstMonth + 2) as $m) {
                $p = $monthPeriods->get($m);
                // L215.2: a month before reporting started is not missing.
                if (! $p || ! $monthlyForm->appliesToPeriod($p) || isset($missing[$m]) || ! ReportingStart::expects($p)) {
                    continue;
                }
                $done = Submission::query()->where('form_id', $monthlyForm->id)->where('period_id', $p->id)
                    ->where('district_id', $districtId)->where('status', 'submitted')->exists()
                    || PeriodWaiver::query()->where('form_id', $monthlyForm->id)->where('period_id', $p->id)
                        ->where('subject_type', 'district')->where('district_id', $districtId)->exists();
                if (! $done) {
                    $missing[$m] = [
                        'month' => $m,
                        'label' => CarbonImmutable::create()->month($m)->format('F'),
                        'period_id' => $p->id,
                    ];
                }
            }
        }
        ksort($missing);

        return array_values($missing);
    }

    /**
     * L174: every church row's status from its cells, after a save and before a send, by
     * churchRowStatus(). The churches are those of the district on the period's start; only a row
     * whose status or share changed is written. A row a recipient sent back for correction keeps
     * `needs_correction` (L193).
     */
    public static function deriveRowStatuses(Submission $submission, Definition $definition, ?User $user): void
    {
        if (empty($definition->data['row_statuses']) || ! $submission->district_id) {
            return;
        }
        $section = collect($definition->sections())->firstWhere('layout', 'church_table');
        if (! $section) {
            return;
        }
        $columns = $definition->columnsOf($section);
        $hidden = Visibility::hidden($definition->sections(), $submission->answers ?? []);
        $answers = ($submission->answers ?? [])[$section['key']] ?? [];
        $churchIds = StructureTimeline::churchIds((int) $submission->district_id,
            $submission->period->starts_on->toDateString(), (int) $submission->conference_id);
        $rows = SubmissionRow::query()->where('submission_id', $submission->id)->get()->keyBy('church_id');
        foreach ($churchIds as $churchId) {
            $cells = $answers['church_'.$churchId] ?? [];
            ['status' => $status, 'pct' => $pct] = self::churchRowStatus($columns, is_array($cells) ? $cells : [], $section['key'], $hidden);
            $row = $rows->get((int) $churchId) ?? new SubmissionRow(['submission_id' => $submission->id, 'church_id' => (int) $churchId]);
            if ($row->exists && ($row->status === self::ROW_NEEDS_CORRECTION
                || ($row->status === $status && (float) $row->completeness_pct === (float) $pct))) {
                continue;
            }
            $row->status = $status;
            $row->completeness_pct = $pct;
            $row->updated_by = $user?->id ?? $row->updated_by;
            $row->row_updated_at = now();
            $row->conference_id = $submission->conference_id;
            $row->save();
        }
    }

    /** A row status set by a recipient's return, never replaced by deriving (L193). */
    public const ROW_NEEDS_CORRECTION = 'needs_correction';

    /**
     * L174, L186, L193: a church row's status from its cells. The cells that count are exactly the
     * ones completeness requires (Completeness::requiredColumns: required, not calculated,
     * read-only and carry-forward ones included, not hidden): `filled` when all hold a value (0
     * allowed), `in_progress` when some do, `not_started` when none do. A table with no such
     * column: `filled` once any writable (not calculated, not read-only) cell holds a value, else
     * `not_started`.
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, mixed>  $cells
     * @param  array<string, array<string, true>>  $hidden  from Visibility::hidden() on the report's answers
     * @return array{status: string, pct: float}
     */
    public static function churchRowStatus(array $columns, array $cells, string $sectionKey = '', array $hidden = []): array
    {
        return self::rowStatusFrom(self::churchRowCounts($columns, $cells, $sectionKey, $hidden));
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, mixed>  $cells
     * @param  array<string, array<string, true>>  $hidden
     * @return array{done: int, total: int, any: bool}
     */
    private static function churchRowCounts(array $columns, array $cells, string $sectionKey = '', array $hidden = []): array
    {
        $set = fn (array $c) => Completeness::isFilled($cells[$c['key']] ?? null);
        $required = Completeness::requiredColumns($columns, $sectionKey, $hidden);
        $writable = array_filter($columns, fn ($c) => isset($c['key']) && empty($c['calc']) && empty($c['read_only']));

        return [
            'done' => count(array_filter($required, $set)),
            'total' => count($required),
            'any' => array_filter($writable, $set) !== [],
        ];
    }

    /**
     * @param  array{done: int, total: int, any: bool}  $counts
     * @return array{status: string, pct: float}
     */
    private static function rowStatusFrom(array $counts): array
    {
        if ($counts['total'] === 0) {
            return $counts['any'] ? ['status' => 'filled', 'pct' => 100.0] : ['status' => 'not_started', 'pct' => 0.0];
        }
        $status = $counts['done'] === $counts['total'] ? 'filled' : ($counts['done'] === 0 ? 'not_started' : 'in_progress');

        return ['status' => $status, 'pct' => round($counts['done'] / $counts['total'] * 100, 2)];
    }

    /**
     * The church rows of a report with church rows (`church_table` or `blocks` sections), for the
     * sections in $visibleSections, in the report's church order, each with its status by
     * churchRowStatus() (L174, L186). A church in several sections is filled when all of them are.
     * L193: for a district report, only the churches of the district on the period's start (the
     * churches deriveRowStatuses() and the send count); a `row_statuses` form shows a row sent
     * back for correction as `needs_correction`.
     *
     * @param  list<string>  $visibleSections
     * @param  array<string, mixed>|null  $answers  the answers to count (L319.8: with the weekly figures filled), else the stored ones
     * @return list<array{church_id: int, name: ?string, status: string}>
     */
    public static function churchRows(Submission $submission, array $visibleSections, ?array $answers = null): array
    {
        $definition = new Definition($submission->formVersion->definition);
        $answers ??= $submission->answers ?? [];
        $hidden = Visibility::hidden($definition->sections(), $answers);
        $listed = $submission->district_id && $submission->period
            ? array_flip(array_map('intval', StructureTimeline::churchIds((int) $submission->district_id,
                $submission->period->starts_on->toDateString(), (int) $submission->conference_id)))
            : null;
        $counts = [];
        $names = [];
        foreach ($definition->sections() as $section) {
            $layout = $section['layout'] ?? null;
            if (! in_array($layout, ['church_table', 'blocks'], true) || ! in_array($section['key'], $visibleSections, true)) {
                continue;
            }
            $rows = is_array($answers[$section['key']] ?? null) ? $answers[$section['key']] : [];
            $keys = $layout === 'blocks' ? Blocks::activeKeys($section, $answers) : array_keys($rows);
            $inner = $layout === 'blocks' ? $definition->blockDefinition($section) : null;
            foreach ($keys as $rowKey) {
                $row = $rows[$rowKey] ?? null;
                if (! is_array($row) || ! isset($row['_church_id'])) {
                    continue;
                }
                $id = (int) $row['_church_id'];
                if ($listed !== null && ! isset($listed[$id])) {
                    continue;
                }
                $names[$id] ??= isset($row['_church_name']) ? (string) $row['_church_name'] : null;
                if ($inner !== null) {
                    // L190: the block's N/A marks count as filled, as at the send.
                    $m = Completeness::measure($inner, $row, NaFlags::forBlock($submission->na_flags ?? [], $section['key'], (string) $rowKey));
                    $c = ['done' => $m['filled'], 'total' => $m['total'], 'any' => self::anyValue($row)];
                } else {
                    $c = self::churchRowCounts($definition->columnsOf($section), $row, $section['key'], $hidden);
                }
                $counts[$id] = isset($counts[$id])
                    ? ['done' => $counts[$id]['done'] + $c['done'], 'total' => $counts[$id]['total'] + $c['total'], 'any' => $counts[$id]['any'] || $c['any']]
                    : $c;
            }
        }
        $unnamed = array_keys(array_filter($names, fn ($n) => $n === null));
        if ($unnamed !== []) {
            $names = array_replace($names, Church::withTrashed()->whereIn('id', $unnamed)->pluck('name', 'id')->all());
        }
        $corrections = $counts !== [] && ! empty($definition->data['row_statuses'])
            ? SubmissionRow::query()->where('submission_id', $submission->id)->where('status', self::ROW_NEEDS_CORRECTION)
                ->whereIn('church_id', array_keys($counts))->pluck('church_id')->flip()
            : collect();
        $out = [];
        foreach ($counts as $id => $c) {
            $out[] = ['church_id' => $id, 'name' => $names[$id] ?? null,
                'status' => isset($corrections[$id]) ? self::ROW_NEEDS_CORRECTION : self::rowStatusFrom($c)['status']];
        }

        return $out;
    }

    /** Does a block's answers hold any typed value (keys starting with `_` are structure)? */
    private static function anyValue(array $values): bool
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && str_starts_with($key, '_')) {
                continue;
            }
            if (is_array($value) ? self::anyValue($value) : ! self::isBlankCell($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sync a church's submission_row status after an answers save: fills the
     * required columns of the church's row decide `filled` vs `in_progress`.
     * Returns the row's status info for the district endpoints.
     */
    public static function syncRowStatus(Submission $submission, Church $church, User $user): ?SubmissionRow
    {
        $definition = new Definition($submission->formVersion->definition);
        if (empty($definition->data['row_statuses'])) {
            return null;
        }

        $section = collect($definition->sections())->firstWhere('layout', 'church_table');
        if (! $section) {
            return null;
        }
        $row = ($submission->answers ?? [])[$section['key']]['church_'.$church->id] ?? [];
        // L174, L186, L193: the status follows the cells, by the same rule as every save and as completeness.
        ['status' => $status, 'pct' => $pct] = self::churchRowStatus($definition->columnsOf($section), is_array($row) ? $row : [],
            $section['key'], Visibility::hidden($definition->sections(), $submission->answers ?? []));

        $rowModel = SubmissionRow::query()->firstOrNew([
            'submission_id' => $submission->id,
            'church_id' => $church->id,
        ]);
        $rowModel->status = $status;
        $rowModel->completeness_pct = $pct;
        $rowModel->updated_by = $user->id;
        $rowModel->row_updated_at = now();
        $rowModel->conference_id = $submission->conference_id;
        $rowModel->save();

        return $rowModel;
    }

    /** Replace all metrics rows for a submission — dashboards never read answers JSON. */
    public static function writeMetrics(Submission $submission, Definition $definition, array $answers): void
    {
        $submission->metrics()->delete();

        $churchIds = self::rowChurchIds($definition, $answers);

        $rows = MetricsFlattener::flatten($definition, $answers, $churchIds);
        // Running-total columns also emit "{field}_month" — this month's delta —
        // which is what dashboards and quarterly prefill actually consume.
        $rows = array_merge($rows, self::runningTotalMetrics($submission, $definition, $answers, $churchIds));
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
     * @return array{0: array<string, mixed>, 1: array<string, int>, 2: array<string, mixed>, 3: array<string, mixed>}
     */
    public static function contextData(Submission $submission): array
    {
        // The same subject (district:<id>, zone:<id>, church:<id>): a moved church or district keeps
        // its history (L17); while nothing moves this is the same as matching district and zone.
        $previous = Submission::withoutGlobalScope('conference')
            ->where('form_id', $submission->form_id)
            ->where('subject_key', self::subjectKey($submission))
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
            // Data-driven (D80, L82): a count for every church type of the conference (retired types
            // included, 0 when none is listed) and `congregations`, every church listed on the start.
            $ids = StructureTimeline::churchIds((int) $submission->district_id,
                $submission->period->starts_on->toDateString(), (int) $submission->conference_id);
            $rows = $ids === [] ? collect() : Church::withoutGlobalScope('conference')->whereIn('id', $ids)
                ->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type');
            $keys = StructureType::withoutGlobalScope('conference')->where('conference_id', $submission->conference_id)
                ->where('level', 'church')->pluck('key');
            foreach ($keys->merge($rows->keys())->unique() as $key) {
                $counts[(string) $key] = (int) ($rows[$key] ?? 0);
            }
            $counts['congregations'] = count($ids);
        }

        return [
            $previous?->answers ?? [],
            $counts,
            self::statsMetrics($submission),
            self::monthlySums($submission),
            self::formulaExtras($submission, $previous),
        ];
    }

    /**
     * The extra context bags church_monthly's running totals and system-count
     * columns read: same-year previous answers (running totals compare inside
     * the calendar year), row → church ids, and the year's submitted-form counts.
     *
     * @return array{prev_year_answers: array, row_church_ids: array, church_stats_counts: array, dept_reports_count: int}
     */
    private static function formulaExtras(Submission $submission, ?Submission $previous): array
    {
        $extras = [
            'prev_year_answers' => [],
            'row_church_ids' => [],
            'church_stats_counts' => [],
            'dept_reports_count' => 0,
        ];

        $definition = new Definition($submission->formVersion->definition);
        $extras['row_church_ids'] = self::rowChurchIds($definition, $submission->answers ?? []);

        // Same-year previous submission only when the previous period is inside
        // this calendar year — January's running totals reset to zero instead of
        // comparing against last December.
        if ($previous && $previous->period->year === $submission->period->year) {
            $extras['prev_year_answers'] = $previous->answers ?? [];
        }

        // The two system-counted columns only exist on the President's report (figure source
        // presidents_report, D81). From the quarterly version
        // (D70, D72: every column covers the reporting quarter) they count reports of periods inside
        // the report's quarter; the 2026 monthly version keeps counting the calendar year.
        if ($submission->form->key === FigureSources::form('presidents_report', (int) $submission->conference_id) && $submission->district_id) {
            $period = $submission->period;
            $year = $period->year;
            $quarterly = $period->cycle === 'quarterly';
            $inWindow = fn ($q, string $table) => $quarterly
                ? $q->where("{$table}.starts_on", '>=', $period->starts_on->toDateString())
                    ->where("{$table}.ends_on", '<=', $period->ends_on->toDateString())
                : $q->where("{$table}.year", $year);
            $statsForm = self::sourceForm($submission, 'statistics_report');
            if ($statsForm) {
                $extras['church_stats_counts'] = Metric::withoutGlobalScope('conference')
                    ->where('metrics.conference_id', $submission->conference_id)
                    ->where('metrics.form_id', $statsForm->id)
                    ->where('metrics.district_id', $submission->district_id)
                    ->whereNotNull('metrics.church_id')
                    ->join('submissions', 'submissions.id', '=', 'metrics.submission_id')
                    ->join('periods', 'periods.id', '=', 'metrics.period_id')
                    ->where('submissions.status', 'submitted')
                    ->whereNull('submissions.deleted_at')
                    ->where(fn ($q) => $inWindow($q, 'periods'))
                    ->selectRaw('metrics.church_id, count(distinct metrics.submission_id) as n')
                    ->groupBy('metrics.church_id')
                    ->pluck('n', 'metrics.church_id')
                    ->all();
            }
            $extras['dept_reports_count'] = Submission::withoutGlobalScope('conference')
                ->where('submissions.district_id', $submission->district_id)
                ->where('submissions.status', 'submitted')
                ->whereNull('submissions.deleted_at')
                // "Departmental" reports: forms owned by a department, never an officer's office
                // (DESIGN 2.1: counts filter kind = department), so the officers' own reports
                // (President's, district monthly, statistics) are not counted.
                ->whereHas('form', fn ($q) => $q->withoutGlobalScope('conference')
                    ->whereHas('department', fn ($d) => $d->withoutGlobalScopes()->departmentsOnly()))
                ->whereHas('period', fn ($q) => $inWindow($q->withoutGlobalScope('conference')
                    ->where('conference_id', $submission->conference_id), 'periods'))
                ->count();
        }

        return $extras;
    }

    /**
     * "{field}_month" metrics for `running_total` columns: this month's delta =
     * current value minus the latest earlier same-year value for the same church
     * (0 when there is none, per spec). Blank current values emit nothing.
     *
     * @return list<array{field_key: string, row_key: ?string, church_id: ?int, value_num: ?float, value_text: ?string}>
     */
    private static function runningTotalMetrics(Submission $submission, Definition $definition, array $answers, array $churchIds): array
    {
        $out = [];
        $prevYear = self::contextData($submission)[4]['prev_year_answers'] ?? [];

        foreach ($definition->sections() as $section) {
            if (($section['layout'] ?? null) !== 'church_table') {
                continue;
            }
            $running = array_filter($definition->columnsOf($section), fn ($c) => ! empty($c['running_total']));
            if ($running === []) {
                continue;
            }
            foreach (($answers[$section['key']] ?? []) as $rowKey => $row) {
                if ($rowKey === '_totals' || ! is_array($row)) {
                    continue;
                }
                $prevRow = $prevYear[$section['key']][$rowKey] ?? [];
                foreach ($running as $column) {
                    $current = $row[$column['key']] ?? null;
                    if ($current === null || $current === '') {
                        continue;
                    }
                    $previous = $prevRow[$column['key']] ?? 0;
                    $out[] = [
                        'field_key' => $section['key'].'.'.$column['key'].'_month',
                        'row_key' => (string) $rowKey,
                        'church_id' => $churchIds[$section['key'].'.'.$rowKey] ?? null,
                        'value_num' => is_numeric($current) ? $current - (is_numeric($previous) ? $previous : 0) : null,
                        'value_text' => null,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Totals-row and scalar metrics of the district's most recent submitted Secretary's
     * Statistical Report at or before this submission's period — what stats_metric() reads.
     *
     * @return array<string, mixed>
     */
    public static function statsMetrics(Submission $submission): array
    {
        $statsSubmission = self::latestStatsSubmission($submission);
        if (! $statsSubmission) {
            return [];
        }

        $map = [];
        foreach ($statsSubmission->metrics as $metric) {
            if ($metric->row_key === '_totals' || $metric->row_key === null) {
                $map[$metric->field_key] = self::metricValue($metric);
            }
        }

        return $map;
    }

    /** One church's metrics from the latest stats report (per-block prefills like total membership). */
    public static function statsMetricsForChurch(Submission $submission, int $churchId): array
    {
        $statsSubmission = self::latestStatsSubmission($submission);
        if (! $statsSubmission) {
            return [];
        }

        $map = [];
        foreach ($statsSubmission->metrics as $metric) {
            if ($metric->church_id === $churchId) {
                $map[$metric->field_key] = self::metricValue($metric);
            }
        }

        return $map;
    }

    /** Metric values come back as decimal strings; normalise numerics for formulas and JSON. */
    private static function metricValue(Metric $metric): mixed
    {
        $value = $metric->value_num ?? $metric->value_text;

        return is_numeric($value) ? $value + 0 : $value;
    }

    /** The district's most recent submitted Secretary's Statistical Report at or before this period. */
    private static function latestStatsSubmission(Submission $submission): ?Submission
    {
        $statsForm = self::sourceForm($submission, 'statistics_report');
        if (! $statsForm) {
            return null;
        }

        return Submission::withoutGlobalScope('conference')
            ->where('form_id', $statsForm->id)
            ->where('subject_key', self::subjectKey($submission))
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
    }

    /**
     * Sums of the subject's submitted district monthly report metrics (figure source
     * district_monthly_report, D81) inside this submission's
     * quarterly period — what monthly_sum() reads (e.g. 'e.e1' = Section E tithe received).
     *
     * @return array<string, mixed>
     */
    public static function monthlySums(Submission $submission): array
    {
        $monthlyForm = self::sourceForm($submission, 'district_monthly_report');
        if (! $monthlyForm || $submission->period->cycle !== 'quarterly') {
            return [];
        }

        $firstMonth = ($submission->period->number - 1) * 3 + 1;
        $rows = Metric::withoutGlobalScope('conference')
            ->where('metrics.conference_id', $submission->conference_id)
            ->where('metrics.form_id', $monthlyForm->id)
            // The subject, not its zone of the moment: a district that changed zone mid-quarter keeps its months (L17).
            ->when($submission->subject_type === 'zone',
                fn ($q) => $q->where('metrics.zone_id', $submission->zone_id)->whereNull('metrics.district_id'),
                fn ($q) => $q->where('metrics.district_id', $submission->district_id))
            ->join('submissions', 'submissions.id', '=', 'metrics.submission_id')
            ->join('periods', 'periods.id', '=', 'metrics.period_id')
            ->where('submissions.status', 'submitted')
            ->where('submissions.subject_type', $submission->subject_type)
            ->whereNull('submissions.deleted_at')
            ->where('periods.cycle', 'monthly')
            ->where('periods.year', $submission->period->year)
            ->whereBetween('periods.number', [$firstMonth, $firstMonth + 2])
            ->selectRaw('metrics.field_key, sum(metrics.value_num) as total')
            ->groupBy('metrics.field_key')
            ->pluck('total', 'metrics.field_key');

        return $rows->map(fn ($v) => $v === null ? null : $v + 0)->all();
    }

    /** The form a figure source names (D81), in the submission's conference; null without a source. */
    private static function sourceForm(Submission $submission, string $figure): ?Form
    {
        $key = FigureSources::form($figure, (int) $submission->conference_id);

        return $key === null ? null : Form::withoutGlobalScope('conference')
            ->where('conference_id', $submission->conference_id)->where('key', $key)->first();
    }

    /** PREFIX-2026-M11-BUSEGA-0001: prefix (setting org.reference_prefix), year, cycle+number, subject, sequence. */
    public static function referenceNo(Submission $submission): string
    {
        $period = $submission->period;
        $cycleCode = match ($period->cycle) {
            'monthly' => 'M'.str_pad((string) $period->number, 2, '0', STR_PAD_LEFT),
            'quarterly' => 'Q'.$period->number,
            'biannual' => 'H'.$period->number,
            'weekly' => 'W'.str_pad((string) $period->number, 2, '0', STR_PAD_LEFT),
            'annual' => 'A',
            default => 'X',
        };
        $subject = strtoupper(preg_replace('/[^A-Z0-9]/', '', strtoupper(
            $submission->church?->name ?? $submission->district?->name ?? $submission->zone?->code ?? 'GEN',
        )));
        // L112: per conference and year, under a row lock (two sends at once never collide).
        $seq = ReferenceSequence::next((int) $submission->conference_id, (int) $period->year);

        $prefix = Settings::instance()->referencePrefix((int) $submission->conference_id);

        return sprintf('%s-%d-%s-%s-%04d', $prefix, $period->year, $cycleCode, substr($subject, 0, 12), $seq);
    }

    /** The answers as a save keeps them for the definition (undeclared, calculated and read-only values dropped). */
    /** @param  bool  $asSent  the client's rows keep their keys and blank rows stay (a save with changed paths, L327.2) */
    public static function sanitiseAnswers(Definition $definition, array $clientAnswers, Submission $submission, bool $asSent = false, ?array &$dropped = null): array
    {
        return self::sanitise($definition, $clientAnswers, $submission, $asSent, $dropped);
    }

    /**
     * Drops anything the definition does not declare, coerces types, clamps lengths.
     * The structure rows (_church_id/_church_name) pass through untouched.
     *
     * @return array<string, mixed>
     */
    /** @param  array<string, list<int>>|null  $dropped  set to the rows dropped as blank, by table path (L334) */
    private static function sanitise(Definition $definition, array $clientAnswers, Submission $submission, bool $asSent = false, ?array &$dropped = null, string $prefix = ''): array
    {
        $out = [];
        $scalarTypes = [];
        foreach ($definition->fields() as $field) {
            $scalarTypes[$field['key']] = $field;
        }

        // The scope switch is a legitimate client input; carry flags stay server-owned.
        $scope = $clientAnswers['_meta']['scope'] ?? null;
        if (in_array($scope, ['per_church', 'district'], true)) {
            $out['_meta']['scope'] = $scope;
        }

        foreach ($definition->sections() as $section) {
            $sectionKey = $section['key'];
            $input = $clientAnswers[$sectionKey] ?? null;
            if (! is_array($input)) {
                continue;
            }
            if (! empty($section['review_panel'])) {
                continue; // office-use only — never writable through the fill endpoint
            }
            $layout = $section['layout'];

            if ($layout === 'blocks') {
                $inner = $definition->blockDefinition($section);
                foreach ($input as $blockKey => $block) {
                    if (! is_array($block) || $blockKey === '_totals') {
                        continue;
                    }
                    $sanitisedBlock = self::sanitise($inner, $block, $submission, $asSent, $dropped, "{$prefix}{$sectionKey}.{$blockKey}.");
                    // Block metadata is server-owned; the inner sanitise sees it as undeclared keys.
                    foreach ($block as $k => $v) {
                        if (str_starts_with((string) $k, '_') && $k !== '_meta') {
                            $sanitisedBlock[$k] = $v;
                        }
                    }
                    $out[$sectionKey][$blockKey] = $sanitisedBlock;
                }

                continue;
            }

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
                        if (! isset($columns[$colKey]) || ! empty($columns[$colKey]['calc']) || ! empty($columns[$colKey]['read_only'])) {
                            continue; // undeclared, calculated or read-only — never trusted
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
                // Phase 11 (B3): seeded rows keep their place and their server values.
                $seeds = is_array($section['seed_rows'] ?? null) ? array_values($section['seed_rows']) : [];
                $index = -1;
                foreach ($input as $inputKey => $row) {
                    // The stored totals row (`_totals`) is calculated, never an input row.
                    if (! is_array($row) || str_starts_with((string) $inputKey, '_')) {
                        continue;
                    }
                    $index++;
                    // L335: a valid id the client gave is kept (never an input, never a value); the
                    // rows without one get theirs below.
                    $rowId = self::isRowId($row[self::ROW_ID] ?? null) ? $row[self::ROW_ID] : null;
                    $rowOut = $rowId !== null ? [self::ROW_ID => $rowId] : [];
                    $anyValue = false;
                    foreach ($row as $colKey => $value) {
                        if (! isset($columns[$colKey]) || ! empty($columns[$colKey]['calc']) || ! empty($columns[$colKey]['read_only'])) {
                            continue;
                        }
                        $coerced = self::coerce($columns[$colKey]['type'] ?? 'text', $value);
                        $rowOut[$colKey] = $coerced;
                        if ($coerced !== null && $coerced !== '') {
                            $anyValue = true;
                        }
                    }
                    // L327.2: read for changed paths ($asSent), a row keeps the key the client gave it.
                    $at = $asSent ? $inputKey : count($rowsOut);
                    if (isset($seeds[$index]) && is_array($seeds[$index])) {
                        $rowsOut[$at] = [...$rowOut, ...$seeds[$index]];

                        continue;
                    }
                    if ($anyValue || ! empty($section['derive_rows']) || $asSent) {
                        $rowsOut[$at] = $rowOut;
                    } else {
                        // L334, L335: the row's id (a row sent without one is given one, as every row is).
                        $dropped["{$prefix}{$sectionKey}"][] = $rowId ?? self::newRowId();
                    }
                    // fully blank rows are dropped entirely (spec 9.3) — except on derived
                    // tables, where position in the list must stay aligned with the source,
                    // and while changed paths are applied (L327.2: dropped after, dropBlankRows).
                }
                for ($i = count($rowsOut); $i < count($seeds); $i++) {
                    if (is_array($seeds[$i])) {
                        $rowsOut[] = $seeds[$i];
                    }
                }
                // Phase 11 (L302.5, L303): giver cells are checked against the church's list.
                $out[$sectionKey] = GiverCells::resolve($section, self::rowsWithIds($rowsOut), $submission);

                continue;
            }

            // scalar layouts
            foreach ($input as $key => $value) {
                if (! isset($scalarTypes[$key]) || $scalarTypes[$key]['section_key'] !== $sectionKey) {
                    continue;
                }
                $field = $scalarTypes[$key];
                if (! empty($field['calc']) || ($field['read_only'] ?? false) && $field['type'] === 'auto' || $field['type'] === 'static_text' || self::serverPrefilled($field)) {
                    continue;
                }
                $out[$sectionKey][$key] = self::coerce($field['type'], $value);
            }
        }

        // Server-owned auto values (period label, district, …) and read-only prefilled values (the
        // register's church counts, R11) survive every save mode, including a full replace that
        // never echoes them back. A read-only prefilled value a save once dropped is filled again.
        $counts = null;
        foreach ($definition->fields() as $field) {
            $auto = ($field['type'] ?? null) === 'auto' && ($field['read_only'] ?? false);
            if (! $auto && ! self::serverPrefilled($field)) {
                continue;
            }
            $existing = $submission->answers[$field['section_key']][$field['key']] ?? null;
            if (($existing === null || $existing === '') && ! $auto && $submission->exists && $submission->period !== null) {
                $existing = self::prefillValue($submission, (string) $field['prefill'], null, $counts, []);
            }
            if ($existing !== null && $existing !== '') {
                $out[$field['section_key']][$field['key']] = $existing;
            }
        }

        return $out;
    }

    /**
     * L335: the text answers (`text`, `long_text`) trimmed, as a report is sent or edited: fields,
     * table cells and blocks; a text that is only spaces is then empty (null).
     */
    public static function trimText(Definition $definition, array $answers): array
    {
        $isText = fn (?string $type) => in_array($type, ['text', 'long_text'], true);
        $trim = function (mixed $value): mixed {
            if (! is_string($value)) {
                return $value;
            }
            $value = trim($value);

            return $value === '' ? null : $value;
        };
        foreach ($definition->fields() as $field) {
            $section = $field['section_key'];
            if ($isText($field['type'] ?? null) && is_array($answers[$section] ?? null) && array_key_exists($field['key'], $answers[$section])) {
                $answers[$section][$field['key']] = $trim($answers[$section][$field['key']]);
            }
        }
        foreach ($definition->sections() as $section) {
            $key = $section['key'];
            $layout = $section['layout'];
            if (! is_array($answers[$key] ?? null)) {
                continue;
            }
            if ($layout === 'blocks') {
                $inner = $definition->blockDefinition($section);
                foreach ($answers[$key] as $blockKey => $block) {
                    if (is_array($block) && ! in_array((string) $blockKey, ['_meta', '_totals'], true)) {
                        $answers[$key][$blockKey] = self::trimText($inner, $block);
                    }
                }

                continue;
            }
            if (! in_array($layout, ['matrix', 'church_table', 'repeating_table'], true)) {
                continue;
            }
            $default = $layout === 'repeating_table' ? 'text' : 'integer';
            $columns = array_values(array_filter(array_map(
                fn ($c) => is_array($c) && isset($c['key']) && $isText($c['type'] ?? $default) ? $c['key'] : null,
                $definition->columnsOf($section),
            )));
            if ($columns === []) {
                continue;
            }
            foreach ($answers[$key] as $rowKey => $row) {
                if (! is_array($row) || str_starts_with((string) $rowKey, '_')) {
                    continue;
                }
                foreach ($columns as $column) {
                    if (array_key_exists($column, $row)) {
                        $answers[$key][$rowKey][$column] = $trim($row[$column]);
                    }
                }
            }
        }

        return $answers;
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
            // L335: a draft keeps text as typed, spaces included; it is trimmed when sent (trimText).
            'text' => mb_substr((string) $value, 0, 500),
            'long_text' => mb_substr((string) $value, 0, 5000),
            'date' => self::coerceDate($value),
            'month' => self::coerceMonth($value),
            'rating' => is_numeric($value) ? $value + 0 : null,
            // Choices keep any text value on a draft (D45): an unknown option is refused at submit.
            'single_choice' => is_scalar($value) ? mb_substr(trim((string) $value), 0, 200) : null,
            'multi_choice', 'checkbox_group' => self::coerceChoices($value),
            'attachment', 'auto', 'calculated' => $value,
            // Phase 11 (L302.5): {giver_id, name, gender} or {loose: true}; GiverCells resolves it.
            'giver' => GiverCells::coerce($value),
            default => null, // static_text and unknown types carry no answer
        };
    }

    /** A month is stored `YYYY-MM`; a full date is cut to its month. Anything else is blank. */
    private static function coerceMonth(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(0[1-9]|1[0-2])(-\d{2})?$/', trim($value), $m)) {
            return null;
        }

        return $m[1].'-'.$m[2];
    }

    /** Several options: a list of distinct texts in the order given; blank when none. */
    private static function coerceChoices(mixed $value): ?array
    {
        $values = is_array($value) ? $value : [$value];
        $out = [];
        foreach ($values as $v) {
            if (! is_scalar($v) || is_bool($v)) {
                continue;
            }
            $text = mb_substr(trim((string) $v), 0, 200);
            if ($text !== '' && ! in_array($text, $out, true)) {
                $out[] = $text;
            }
        }

        return $out === [] ? null : $out;
    }

    private static function coerceDate(mixed $value): ?string
    {
        try {
            return CarbonImmutable::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Church rows and blocks come from the register — the client cannot invent or rename them. */
    private static function mergeStructure(Submission $submission, Definition $definition, array $sanitised): array
    {
        $existing = $submission->answers ?? [];
        // Server-owned meta (carry locks) survive; the client's _meta (scope) wins where valid.
        $sanitised['_meta'] = array_merge(
            is_array($existing['_meta'] ?? null) ? $existing['_meta'] : [],
            is_array($sanitised['_meta'] ?? null) ? $sanitised['_meta'] : [],
        );
        if ($sanitised['_meta'] === []) {
            unset($sanitised['_meta']);
        }
        $carry = $existing['_meta']['carry'] ?? [];

        foreach ($definition->sections() as $section) {
            if (! in_array($section['layout'], ['church_table', 'blocks'], true)) {
                continue;
            }
            $key = $section['key'];
            $lockable = [];
            if ($section['layout'] === 'church_table') {
                foreach ($definition->columnsOf($section) as $column) {
                    if (! empty($column['read_only']) || ! empty($column['carry_forward'])) {
                        $lockable[] = $column['key'];
                    }
                }
            }
            // L315.2: the client never names a church. A row or block the server did not store is
            // dropped, and the church of the others comes from the stored structure only.
            $stored = is_array($existing[$key] ?? null) ? $existing[$key] : [];
            if (is_array($sanitised[$key] ?? null)) {
                foreach ($sanitised[$key] as $rowKey => $row) {
                    if (! array_key_exists($rowKey, $stored)) {
                        unset($sanitised[$key][$rowKey]);
                    } elseif (is_array($row)) {
                        unset($sanitised[$key][$rowKey]['_church_id'], $sanitised[$key][$rowKey]['_church_name']);
                    }
                }
            }
            foreach (($existing[$key] ?? []) as $rowKey => $row) {
                if (! is_array($row)) {
                    continue;
                }
                foreach (['_church_id', '_church_name'] as $meta) {
                    if (array_key_exists($meta, $row)) {
                        $sanitised[$key][$rowKey][$meta] = $row[$meta];
                    }
                }
                // Server-set cells (carried or read-only) cannot be overwritten by a save.
                foreach ($lockable as $colKey) {
                    $locked = ! empty($carry["{$key}.{$rowKey}.{$colKey}"])
                        || self::columnIsReadOnly($section, $definition, $colKey);
                    if ($locked && ! self::isBlankCell($row[$colKey] ?? null)) {
                        $sanitised[$key][$rowKey][$colKey] = $row[$colKey];
                    }
                }
            }

            // Every church row carries all declared column keys (null = blank) so a
            // row-scope formula never falls through to another church's cell.
            if ($section['layout'] === 'church_table') {
                $columnKeys = array_filter(array_map(
                    fn ($c) => $c['key'] ?? null,
                    $definition->columnsOf($section),
                ));
                $rowKeys = array_unique(array_merge(
                    array_keys(is_array($sanitised[$key] ?? null) ? $sanitised[$key] : []),
                    array_keys(is_array($existing[$key] ?? null) ? $existing[$key] : []),
                ));
                foreach ($rowKeys as $rowKey) {
                    if ($rowKey === '_totals') {
                        continue;
                    }
                    $sanitised[$key][$rowKey] = is_array($sanitised[$key][$rowKey] ?? null) ? $sanitised[$key][$rowKey] : [];
                    foreach ($columnKeys as $colKey) {
                        if (! array_key_exists($colKey, $sanitised[$key][$rowKey])) {
                            $sanitised[$key][$rowKey][$colKey] = null;
                        }
                    }
                }
            }
        }

        return $sanitised;
    }

    private static function columnIsReadOnly(array $section, Definition $definition, string $colKey): bool
    {
        foreach ($definition->columnsOf($section) as $column) {
            if ($column['key'] === $colKey) {
                return ! empty($column['read_only']);
            }
        }

        return false;
    }

    /**
     * A section may declare "derive_rows": {"from": "a", "copy": {"location": "location"}}
     * — its rows mirror the source table's rows positionally: copied cells are
     * server-owned, the rest keep whatever the reporter typed on that row.
     */
    private static function deriveRepeatingRows(Definition $definition, array $answers): array
    {
        foreach ($definition->sections() as $section) {
            $spec = $section['derive_rows'] ?? null;
            if (! is_array($spec) || empty($spec['from'])) {
                continue;
            }
            $sourceRows = $answers[$spec['from']] ?? [];
            if (! is_array($sourceRows)) {
                continue;
            }
            $copy = $spec['copy'] ?? [];
            $existing = $answers[$section['key']] ?? [];
            $derived = [];
            $index = 0;
            foreach (array_values($sourceRows) as $sourceRow) {
                $row = is_array($existing[$index] ?? null) ? $existing[$index] : [];
                foreach ($copy as $targetCol => $sourceCol) {
                    $row[$targetCol] = is_array($sourceRow) ? ($sourceRow[$sourceCol] ?? null) : null;
                }
                $derived[] = $row;
                $index++;
            }
            $answers[$section['key']] = $derived;
        }

        return $answers;
    }
}
