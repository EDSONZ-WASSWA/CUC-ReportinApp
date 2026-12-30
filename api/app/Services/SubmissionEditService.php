<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Forms\Calculator;
use App\Forms\Checks;
use App\Forms\Completeness;
use App\Forms\Definition;
use App\Forms\NaFlags;
use App\Models\AuditedPeriod;
use App\Models\Church;
use App\Models\DraftFieldEdit;
use App\Models\EditRequest;
use App\Models\Period;
use App\Models\Submission;
use App\Models\SubmissionChange;
use App\Models\SubmissionRevision;
use App\Models\User;
use App\Services\Treasury\GiverRows;
use App\Services\Treasury\RollupFill;
use App\Services\Treasury\SignOffRequirements;
use App\Services\Treasury\TreasuryRollups;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Editing a sent report (D26, D35, D50): within the edit window, or while an IT admin's edit grant
 * is live. The report keeps its reference, status, lateness and receipt; every changed field is
 * recorded (who, when, old and new value) and the recipients are told.
 */
final class SubmissionEditService
{
    /** The live edit grant of a report, if any. */
    public static function liveGrant(Submission $submission): ?EditRequest
    {
        return EditRequest::query()->where('submission_id', $submission->id)->where('status', 'granted')
            ->where('grant_ends_at', '>', now())->latest('grant_ends_at')->first();
    }

    public static function canEdit(User $user, Submission $submission): bool
    {
        return $submission->status === 'submitted'
            && $user->hasPermissionTo('reports.edit_submitted')
            && ReportScope::canFillSubmission($user, $submission)
            && ($submission->editWindowOpen() || self::liveGrant($submission) !== null);
    }

    /**
     * @param  list<string>  $changedPaths
     * @param  list<string>  $acknowledgedWarnings
     * @param  array<mixed>|null  $naFlags  L190, L193: the N/A marks sent; only `na_flags.<key>` paths of $changedPaths are read
     * @param  array<string, mixed>  $warningNotes  L191: notes per acknowledged warning, kept with the edit
     * @param  int|null  $baseVersion  L193: the `answers_version` the editor saw; another one answers 409 edit_conflict
     */
    public static function edit(Submission $submission, User $user, array $answers, array $changedPaths, ?string $note = null, array $acknowledgedWarnings = [], ?array $naFlags = null, array $warningNotes = [], ?int $baseVersion = null): Submission
    {
        if (! $user->hasPermissionTo('reports.edit_submitted') || ! ReportScope::canFillSubmission($user, $submission)) {
            throw AppException::forbidden();
        }

        return DB::transaction(function () use ($submission, $user, $answers, $changedPaths, $note, $acknowledgedWarnings, $naFlags, $warningNotes, $baseVersion) {
            // L315.5.8: the church row first, as the mark and the findings take it.
            self::lockTreasuryChurch($submission);
            $submission = Submission::withoutGlobalScope('conference')->lockForUpdate()->findOrFail($submission->id);
            $grant = self::liveGrant($submission);
            if ($submission->status !== 'submitted' || (! $submission->editWindowOpen() && $grant === null)) {
                throw AppException::invalid('edit_window_closed', 'submission');
            }
            // Phase 11 (L310.5): an audited period changes only through a finding.
            self::assertNotAudited($submission);
            // L193: never an edit made on figures the editor did not see.
            self::assertBaseVersion($submission, $user, $baseVersion);
            // Phase 11 (L307.4, B7): a field filled from the weekly totals is never typed.
            RollupFill::assertNotLocked($submission, (array) $submission->formVersion->definition, $changedPaths);
            $reason = $submission->editWindowOpen() ? 'edit_window' : 'edit_grant';

            ['definition' => $definition, 'before' => $before, 'after' => $after, 'completeness' => $completeness, 'violations' => $violations,
                'flags_before' => $flagsBefore, 'flags_after' => $flagsAfter, 'named' => $named]
                = self::evaluateEdit($submission, $answers, $changedPaths, $naFlags);

            // The edited report must still be one that could be sent (no incomplete or failing sent report).
            if ($completeness['missing'] !== []) {
                throw AppException::invalid('incomplete_submission', 'answers', ['fields' => implode(', ', array_slice($completeness['missing'], 0, 8))]);
            }
            $errors = array_values(array_filter($violations, fn ($v) => $v['severity'] === 'error'));
            if ($errors !== []) {
                throw AppException::invalid('check_failed', 'answers', [], $errors[0]['message']);
            }
            // L196: a warning in a section the editor may not see carries over when the latest
            // version already had it (its note kept); a new one refuses the edit, whatever is ticked.
            $split = self::splitWarnings($submission, $user, $definition, $violations);
            if ($split['hidden'] !== []) {
                throw new AppException(422, 'hidden_problems', details: [
                    'field' => 'answers', 'hidden' => ['missing' => 0, 'errors' => 0, 'warnings' => count($split['hidden'])],
                ]);
            }
            // L182: every unacknowledged warning the editor sees is listed, as at the first send.
            $unacknowledged = array_values(array_filter($split['visible'],
                fn ($v) => ! in_array($v['id'], $acknowledgedWarnings, true)));
            if ($unacknowledged !== []) {
                throw AppException::warningsUnacknowledged($unacknowledged);
            }
            // A carried warning keeps the note it had; the editor never saw it, so sends none for it.
            $warningNotes = array_replace(array_diff_key($warningNotes, array_flip($split['carried_ids'])), $split['notes']);

            // L190: a mark set or lifted is a change of its own (`na_flags.<key>`), recorded like a field.
            $changes = self::changesOf($before, $after, $named, $flagsBefore, $flagsAfter);
            if ($changes === []) {
                // None of the named fields differs: no revision, no Edited badge, no sign-off cleared,
                // nobody notified (DESIGN 6.2: one history row per changed path).
                throw AppException::invalid('no_changes', 'answers');
            }

            $revision = SubmissionRevision::create([
                'conference_id' => $submission->conference_id,
                'submission_id' => $submission->id,
                'version' => ($submission->revisions()->max('version') ?? 0) + 1,
                'snapshot' => [
                    'answers' => $after, 'na_flags' => $flagsAfter, 'status' => 'submitted',
                    'previous_answers' => $before, 'previous_na_flags' => $flagsBefore,
                    // L193: the version this edit made, for the paths a later edit_conflict names.
                    'answers_version' => (int) $submission->answers_version + 1,
                    // L191: the warnings acknowledged for this edit, with the editor's notes.
                    'warnings' => array_values(array_map(
                        fn ($v) => ['id' => (string) $v['id'], 'message' => (string) $v['message'], 'severity' => 'warning'],
                        array_filter($violations, fn ($v) => $v['severity'] === 'warning'),
                    )),
                    'warning_notes' => SubmissionService::notesFor($warningNotes, $violations),
                ],
                'action' => 'edit',
                'actor_id' => $user->id,
                'note' => $note,
            ]);
            foreach ($changes as $c) {
                SubmissionChange::query()->create([
                    'conference_id' => $submission->conference_id, 'submission_id' => $submission->id,
                    'revision_id' => $revision->id, 'field_path' => $c['path'],
                    'old_value' => $c['old'], 'new_value' => $c['new'], 'user_id' => $user->id, 'reason' => $reason,
                ]);
            }

            // D50: status, lateness and receipt are kept; only the Edited badge and history change.
            $submission->answers = $after;
            $submission->na_flags = $flagsAfter === [] ? null : $flagsAfter;
            $submission->answers_version = $submission->answers_version + 1;
            $submission->completeness_pct = $completeness['pct'];
            $submission->edit_count = $submission->edit_count + 1;
            $submission->last_edited_at = now();
            $submission->last_edited_by = $user->id;
            $submission->save();
            SubmissionService::writeMetrics($submission, $definition, $after);
            if ($submission->form->requires_sign_off) {
                SignOffService::clear($submission, 'edited', [SignOffService::PASTOR]);
                // L175: the edited report waits for the pastor's confirmation again.
                SignOffService::notifyWaiting($submission, $user);
            }

            AuditLogger::record('submission.edit', $submission->conference_id, $user->id, 'submission', $submission->id, [
                'reference_no' => $submission->reference_no, 'reason' => $reason, 'paths' => array_column($changes, 'path'),
            ]);
            NotificationService::notify(
                RecipientResolver::recipientUsers($submission->form)->reject(fn (User $u) => $u->id === $user->id),
                $submission->conference_id, 'report_edited',
                ['form' => $submission->form->displayName(), 'subject' => SubmissionService::subjectName($submission), 'reference' => $submission->reference_no, 'name' => $user->name],
                ['submission_id' => $submission->id],
            );

            return $submission->refresh();
        });
    }

    /**
     * L182: what an edit would do, with nothing done: the same merge, recalculation, completeness and
     * checks as edit(), the same permission and window checks, but nothing saved, no history or edit
     * row, nobody told. `changes` lists the named and derived changes in the sections the caller may
     * see; one that shows members' giving is a read of it (D2) and is audited as `giving.view`.
     *
     * @param  list<string>  $changedPaths
     * @param  array<mixed>|null  $naFlags  L190, L193: the N/A marks sent; only `na_flags.<key>` paths of $changedPaths are read
     * @return array{missing: list<string>, errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>, changes: list<array{path: string, old: mixed, new: mixed, derived?: bool}>, hidden: array{missing: int, errors: int, warnings: int}}
     */
    /**
     * Phase 11 (L310.4): an accepted finding's correction, applied as an audit adjustment: a new
     * revision under the same reference with the old and new values, the Edited badge (D50) and
     * the week's totals written again. The status and the confirmations are not changed. Called
     * inside the caller's transaction, after the stale check.
     *
     * @return int the revision's version
     */
    public static function auditAdjustment(Submission $submission, User $confirmer, int $findingId, string $path, mixed $value): int
    {
        $submission = Submission::withoutGlobalScope('conference')->lockForUpdate()->findOrFail($submission->id);
        // L313.3: an audited period is closed to audit adjustments too.
        self::assertNotAudited($submission);
        $answers = $submission->answers ?? [];
        // L336.8: a row named by its id is found at its place now; a row gone takes no correction.
        $path = SubmissionService::resolvePath($answers, $path) ?? throw AppException::conflict('finding_row_removed');
        data_set($answers, $path, $value);
        ['definition' => $definition, 'before' => $before, 'after' => $after, 'completeness' => $completeness,
            'flags_before' => $flagsBefore, 'flags_after' => $flagsAfter, 'named' => $named] = self::evaluateEdit($submission, $answers, [$path]);
        $changes = self::changesOf($before, $after, $named, $flagsBefore, $flagsAfter);
        $version = ($submission->revisions()->max('version') ?? 0) + 1;
        $revision = SubmissionRevision::create([
            'conference_id' => $submission->conference_id,
            'submission_id' => $submission->id,
            'version' => $version,
            'snapshot' => [
                'answers' => $after, 'na_flags' => $flagsAfter, 'status' => $submission->status,
                'previous_answers' => $before, 'previous_na_flags' => $flagsBefore,
                'answers_version' => (int) $submission->answers_version + 1,
                'finding_id' => $findingId,
            ],
            'action' => 'audit_adjustment',
            'actor_id' => $confirmer->id,
            'note' => null,
        ]);
        foreach ($changes as $c) {
            SubmissionChange::query()->create([
                'conference_id' => $submission->conference_id, 'submission_id' => $submission->id,
                'revision_id' => $revision->id, 'field_path' => $c['path'],
                'old_value' => $c['old'], 'new_value' => $c['new'], 'user_id' => $confirmer->id, 'reason' => 'audit_adjustment',
            ]);
        }
        $submission->answers = $after;
        $submission->answers_version = $submission->answers_version + 1;
        $submission->completeness_pct = $completeness['pct'];
        $submission->edit_count = $submission->edit_count + 1;
        $submission->last_edited_at = now();
        $submission->last_edited_by = $confirmer->id;
        $submission->save();
        SubmissionService::writeMetrics($submission, $definition, $after);
        if ($submission->finalised_at !== null) {
            TreasuryRollups::writeFinal($submission->refresh());
        }
        AuditLogger::record('submission.audit_adjustment', $submission->conference_id, $confirmer->id, 'submission', $submission->id, [
            'reference_no' => $submission->reference_no, 'finding_id' => $findingId, 'paths' => array_column($changes, 'path'),
        ]);

        return $version;
    }

    /** Phase 11 (L310.5): `409 period_audited {by, at}` when the report's Sabbath is in an audited period. */
    public static function assertNotAudited(Submission $submission): void
    {
        self::refuseIfMarked(SignOffRequirements::auditedPeriod($submission));
    }

    /** L315.4 (B20): the same for a week not started yet: the church and the weekly period. */
    public static function assertDayNotAudited(int $churchId, Period $period): void
    {
        self::refuseIfMarked(SignOffRequirements::auditedOn($churchId, GiverRows::sabbathOf($period)));
    }

    /**
     * L315.5.8: a church's treasury report takes its church row before its own, as the mark and
     * the findings do, so an edit, a return, a save or a send never crosses a mark.
     */
    public static function lockTreasuryChurch(Submission $submission): void
    {
        if ($submission->church_id !== null && SignOffRequirements::isTreasury($submission)) {
            Church::withTrashed()->whereKey($submission->church_id)->lockForUpdate()->first(['id']);
        }
    }

    private static function refuseIfMarked(?AuditedPeriod $mark): void
    {
        if ($mark !== null) {
            throw new AppException(409, 'period_audited', ['name' => (string) $mark->auditor?->name, 'date' => (string) $mark->audited_at?->format('j M Y')],
                details: ['by' => $mark->auditor?->name, 'at' => $mark->audited_at?->toIso8601String()]);
        }
    }

    public static function preview(Submission $submission, User $user, array $answers, array $changedPaths, ?array $naFlags = null, ?int $baseVersion = null): array
    {
        if (! $user->hasPermissionTo('reports.edit_submitted') || ! ReportScope::canFillSubmission($user, $submission)) {
            throw AppException::forbidden();
        }
        if ($submission->status !== 'submitted' || (! $submission->editWindowOpen() && self::liveGrant($submission) === null)) {
            throw AppException::invalid('edit_window_closed', 'submission');
        }
        RollupFill::assertNotLocked($submission, (array) $submission->formVersion->definition, $changedPaths);
        // L193: the dry run follows the edit's version rule.
        self::assertBaseVersion($submission, $user, $baseVersion);

        ['definition' => $parsed, 'before' => $before, 'after' => $after, 'completeness' => $completeness, 'violations' => $violations,
            'flags_before' => $flagsBefore, 'flags_after' => $flagsAfter, 'named' => $named]
            = self::evaluateEdit($submission, $answers, $changedPaths, $naFlags);
        $definition = $submission->formVersion->definition;
        $visible = self::visibleSections($submission, $user);
        $seen = fn (array $sections) => array_diff($sections, $visible) === [];
        $sectionOf = fn (array $c) => self::sectionOfPath($parsed, $c['path']);
        $changes = array_values(array_filter(self::changesOf($before, $after, $named, $flagsBefore, $flagsAfter),
            fn (array $c) => in_array($sectionOf($c), $visible, true)));
        $giving = GivingAccess::givingSections($definition);
        $givingRows = count(array_filter($changes, fn (array $c) => in_array($sectionOf($c), $giving, true)));
        if ($givingRows > 0) {
            GivingAccess::record($user, $submission, 'edit_preview', $givingRows);
        }
        // L193: only what belongs to the sections the editor may see. L194: each finding in the
        // shape of POST /preview's violations.
        $of = fn (string $severity) => array_values(array_map(
            fn ($v) => self::violationShape($v),
            array_filter($violations, fn ($v) => $v['severity'] === $severity && $seen(self::violationSections($parsed, $v))),
        ));
        $missingSeen = fn ($m) => $seen(array_filter([self::sectionOfMissing($parsed, (string) $m)]));
        $split = self::splitWarnings($submission, $user, $parsed, $violations, $visible);

        return [
            'missing' => array_values(array_filter($completeness['missing'], $missingSeen)),
            'errors' => $of('error'),
            'warnings' => $of('warning'),
            'changes' => $changes,
            // L196: what blocks the edit in sections the caller may not see, as counts only. A hidden
            // warning the latest version already had carries over and is not counted.
            'hidden' => [
                'missing' => count(array_filter($completeness['missing'], fn ($m) => ! $missingSeen($m))),
                'errors' => count(array_filter($violations,
                    fn ($v) => $v['severity'] === 'error' && ! $seen(self::violationSections($parsed, $v)))),
                'warnings' => count($split['hidden']),
            ],
        ];
    }

    /** L193: the keys of the sections the caller may see on this report. @return list<string> */
    private static function visibleSections(Submission $submission, User $user): array
    {
        [$visibleDefinition] = SectionVisibility::filter($submission->formVersion->definition, [], $user, $submission);

        return array_column($visibleDefinition['sections'] ?? [], 'key');
    }

    /**
     * L196: an edit's warnings by what the caller may see. `visible` lie wholly in sections the caller
     * sees and need the caller's tick. A warning in a section the caller may not see is `carried` when
     * the latest version already had its id (no tick needed, its note kept in `notes`) and `hidden`
     * otherwise: a new hidden warning blocks the edit.
     *
     * @param  list<array<string, mixed>>  $violations
     * @param  list<string>|null  $visible  the caller's sections, when already known
     * @return array{visible: list<array<string, mixed>>, hidden: list<array<string, mixed>>, carried_ids: list<string>, notes: array<string, string>}
     */
    private static function splitWarnings(Submission $submission, User $user, Definition $definition, array $violations, ?array $visible = null): array
    {
        $out = ['visible' => [], 'hidden' => [], 'carried_ids' => [], 'notes' => []];
        $warnings = array_values(array_filter($violations, fn ($v) => $v['severity'] === 'warning'));
        if ($warnings === []) {
            return $out;
        }
        $visible ??= self::visibleSections($submission, $user);
        $latest = null;
        foreach ($warnings as $w) {
            if (array_diff(self::violationSections($definition, $w), $visible) === []) {
                $out['visible'][] = $w;

                continue;
            }
            $latest ??= self::latestWarnings($submission);
            $id = (string) $w['id'];
            if (in_array($id, $latest['ids'], true)) {
                $out['carried_ids'][] = $id;
                if (isset($latest['notes'][$id])) {
                    $out['notes'][$id] = $latest['notes'][$id];
                }
            } else {
                $out['hidden'][] = $w;
            }
        }
        $out['carried_ids'] = array_values(array_unique($out['carried_ids']));

        return $out;
    }

    /**
     * L196: the warnings the report's latest version already had, by id, with their notes: those
     * kept by its latest send or edit. When that revision kept no warnings on record (an edit saved
     * before L191), none is known and none carries over.
     *
     * @return array{ids: list<string>, notes: array<string, string>}
     */
    private static function latestWarnings(Submission $submission): array
    {
        $snapshot = SubmissionRevision::query()->select(['id', 'snapshot'])->where('submission_id', $submission->id)
            ->whereIn('action', ['submit', 'resubmit', 'edit'])->orderByDesc('version')->first()?->snapshot;
        if (! is_array($snapshot) || ! is_array($snapshot['warnings'] ?? null)) {
            return ['ids' => [], 'notes' => []];
        }
        $ids = [];
        foreach ($snapshot['warnings'] as $w) {
            if (is_array($w) && isset($w['id']) && ($w['severity'] ?? 'warning') === 'warning') {
                $ids[] = (string) $w['id'];
            }
        }
        $notes = [];
        foreach (is_array($snapshot['warning_notes'] ?? null) ? $snapshot['warning_notes'] : [] as $id => $note) {
            if (is_string($note) && trim($note) !== '') {
                $notes[(string) $id] = $note;
            }
        }

        return ['ids' => array_values(array_unique($ids)), 'notes' => $notes];
    }

    /**
     * L193: an edit or dry run made from an `answers_version` that is no longer the report's answers
     * 409 `edit_conflict`, naming the paths changed since that version in the sections the editor
     * sees (no values: the app reloads the report).
     */
    private static function assertBaseVersion(Submission $submission, User $user, ?int $baseVersion): void
    {
        $current = (int) $submission->answers_version;
        if ($baseVersion === null || $baseVersion === $current) {
            return;
        }
        $definition = new Definition($submission->formVersion->definition);
        $visible = self::visibleSections($submission, $user);
        $who = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name] : null;
        $paths = [];
        foreach (DraftFieldEdit::query()->with('user:id,name')->where('submission_id', $submission->id)
            ->where('answers_version', '>', $baseVersion)->orderBy('id')->get() as $e) {
            $paths[$e->field_path] = ['path' => $e->field_path, 'by' => $who($e->user), 'at' => $e->edited_at?->toIso8601String()];
        }
        $edits = self::editsAfter($submission, $current, $baseVersion);
        if ($edits !== []) {
            foreach (SubmissionChange::query()->with('user:id,name')->whereIn('revision_id', $edits)->orderBy('id')->get() as $c) {
                $paths[$c->field_path] = ['path' => $c->field_path, 'by' => $who($c->user), 'at' => $c->created_at?->toIso8601String()];
            }
        }
        $paths = array_values(array_filter($paths, fn (array $p) => in_array(self::sectionOfPath($definition, $p['path']), $visible, true)));
        usort($paths, fn (array $a, array $b) => strcmp($a['path'], $b['path']));

        throw AppException::conflict('edit_conflict', ['paths' => $paths, 'answers_version' => $current, 'base_version' => $baseVersion]);
    }

    /**
     * L196: the edits that made an `answers_version` above $baseVersion, read from the revision rows
     * (id, version, action), never from the snapshots. On a sent report only an edit moves
     * `answers_version`, by one, so the edits since the latest send made current, current - 1, and
     * so on; that holds for edits saved before their snapshot kept the version. An edit from an
     * earlier round (before a return and a new send) matters only when the base is older than the
     * latest send; draft saves in between moved the version by an unknown count, so such an edit is
     * judged by the version its snapshot keeps, and listed when it keeps none.
     *
     * @return list<int> revision ids
     */
    private static function editsAfter(Submission $submission, int $current, int $baseVersion): array
    {
        $rows = SubmissionRevision::query()->select(['id', 'version', 'action'])
            ->where('submission_id', $submission->id)->whereIn('action', ['edit', 'submit', 'resubmit'])
            ->orderByDesc('version')->get()->values();
        $ids = [];
        $made = $current;
        foreach ($rows as $i => $revision) {
            if ($made <= $baseVersion) {
                return $ids;
            }
            if ($revision->action !== 'edit') {
                // The latest send, at version $made, which is above the base: an earlier round may count.
                $older = $rows->slice($i + 1)->where('action', 'edit')->pluck('id');
                if ($older->isNotEmpty()) {
                    foreach (SubmissionRevision::query()->select(['id', 'snapshot'])->whereIn('id', $older)->get() as $edit) {
                        $version = $edit->snapshot['answers_version'] ?? null;
                        if ($version === null || (int) $version > $baseVersion) {
                            $ids[] = (int) $edit->id;
                        }
                    }
                }

                return $ids;
            }
            $ids[] = (int) $revision->id;
            $made--;
        }

        return $ids;
    }

    /**
     * L194: a finding in the shape of POST /preview's violations, every key present:
     * `{id, severity, message, code, path, row}`, null where the check names none.
     *
     * @return array{id: string, severity: string, message: string, code: ?string, path: ?string, row: ?string}
     */
    private static function violationShape(array $v): array
    {
        return [
            'id' => (string) $v['id'],
            'severity' => (string) $v['severity'],
            'message' => (string) $v['message'],
            'code' => isset($v['code']) ? (string) $v['code'] : null,
            'path' => isset($v['path']) ? (string) $v['path'] : null,
            'row' => isset($v['row']) && $v['row'] !== '' ? (string) $v['row'] : null,
        ];
    }

    /**
     * The sections a finding is about (L193): its path's section; a row or block check's section;
     * for a form check, the sections of the fields its expression reads. Empty when it names none.
     *
     * @return list<string>
     */
    private static function violationSections(Definition $definition, array $v): array
    {
        if (isset($v['path']) && is_string($v['path']) && $v['path'] !== '') {
            return [explode('.', $v['path'])[0]];
        }
        $id = (string) $v['id'];
        foreach ($definition->sections() as $section) {
            if ($id === $section['key'].'-no-churches' || $id === $section['key'].'-row-incomplete') {
                return [$section['key']];
            }
        }
        foreach ([...$definition->rowChecks(), ...$definition->blockChecks()] as $check) {
            if (($check['id'] ?? null) === $id) {
                return [(string) $check['section']];
            }
        }
        foreach ($definition->checks() as $check) {
            if (($check['id'] ?? null) === $id) {
                preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)/', (string) ($check['expr'] ?? ''), $m);
                $sections = [];
                foreach ($definition->fields() as $field) {
                    if (in_array($field['key'], $m[1], true)) {
                        $sections[$field['section_key']] = true;
                    }
                }

                return array_keys($sections);
            }
        }

        return [];
    }

    /** The section of a `missing` entry: a dotted entry's first part, else its field's section. */
    private static function sectionOfMissing(Definition $definition, string $missing): ?string
    {
        if (str_contains($missing, '.')) {
            return explode('.', $missing)[0];
        }
        foreach ($definition->fields() as $field) {
            if ($field['key'] === $missing) {
                return $field['section_key'];
            }
        }

        return null;
    }

    /**
     * The edit applied in memory: the merged and recalculated answers, their completeness and the
     * checks' findings.
     *
     * @param  list<string>  $changedPaths
     * @param  array<mixed>|null  $naFlags  the marks sent; only the `na_flags.<key>` paths of $changedPaths are read (L193)
     * @return array{definition: Definition, before: array, after: array, completeness: array, violations: list<array<string, mixed>>, flags_before: array<string, true>, flags_after: array<string, true>, named: list<string>}
     */
    private static function evaluateEdit(Submission $submission, array $answers, array $changedPaths, ?array $naFlags = null): array
    {
        $before = $submission->answers ?? [];
        $definition = new Definition($submission->formVersion->definition);
        // L190: the stored marks, read through the definition so a mark it no longer allows is dropped.
        $flagsBefore = NaFlags::sanitise($definition, $submission->na_flags ?? []);
        // L193: a mark changes only where the edit names its path; a marked field has no value.
        $flagsAfter = NaFlags::applyPaths($definition, $submission->na_flags ?? [], $naFlags ?? [], $changedPaths);
        // L335: an edit of a sent report trims its text, as the send did.
        $merged = NaFlags::clearMarked($definition, SubmissionService::applyPaths($submission, $answers, $changedPaths, trim: true), $flagsAfter);
        [$prev, $counts, $stats, $monthly, $extras] = SubmissionService::contextData($submission);
        $after = SubmissionService::withRowIds($definition, Calculator::recalculate($definition, $merged, $prev, $counts, $stats, $monthly, $extras));
        // The answer paths the edit names, and the values a newly set mark cleared: typed changes.
        $named = array_values(array_unique([
            ...array_values(array_filter(array_map('strval', $changedPaths), fn (string $p) => ! NaFlags::isPath($p))),
            ...NaFlags::answerPaths($definition, $before, array_diff_key($flagsAfter, $flagsBefore)),
        ]));

        return [
            'definition' => $definition,
            'before' => $before,
            'after' => $after,
            'completeness' => Completeness::measure($definition, $after, $flagsAfter),
            'violations' => array_merge(
                Checks::evaluate($definition, $after, $prev, $counts, $stats, $monthly, $extras),
                Checks::incompleteRepeatingRows($definition, $after),
                Checks::emptyChurchTables($definition, $after),
            ),
            'flags_before' => $flagsBefore,
            'flags_after' => $flagsAfter,
            'named' => $named,
        ];
    }

    /**
     * The section a change belongs to: the first part of an answer path, or, for an N/A mark
     * (`na_flags.<key>`), the section of the marked field (L190).
     */
    private static function sectionOfPath(Definition $definition, string $path): ?string
    {
        if (str_starts_with($path, 'na_flags.')) {
            return NaFlags::sectionOf($definition, substr($path, strlen('na_flags.')));
        }

        return explode('.', $path)[0];
    }

    /**
     * One change per named path whose value differs, one per mark set or lifted (`na_flags.<key>`,
     * L190) and, when there is one, every value the server derived from them (calculated totals,
     * defaults, derived rows; DESIGN 6.2), marked `derived: true` (L194).
     *
     * @param  list<string>  $named
     * @param  array<string, true>  $flagsBefore
     * @param  array<string, true>  $flagsAfter
     * @return list<array{path: string, old: mixed, new: mixed, derived?: bool}>
     */
    private static function changesOf(array $before, array $after, array $named, array $flagsBefore = [], array $flagsAfter = []): array
    {
        $changes = [];
        $covered = [];
        foreach ($named as $path) {
            // L335: a row named by its id is read by it on each side; the history keeps the row's
            // place (as the report now has it, else as it had it), never the id.
            $old = self::withoutRowIds(self::read($before, $path));
            $new = self::withoutRowIds(self::read($after, $path));
            $inAfter = SubmissionService::resolvePath($after, $path);
            $inBefore = SubmissionService::resolvePath($before, $path);
            array_push($covered, ...array_filter([$inAfter, $inBefore, $path]));
            if (! self::same($old, $new)) {
                $changes[] = ['path' => $inAfter ?? $inBefore ?? $path, 'old' => $old, 'new' => $new];
            }
        }
        $changes = [...$changes, ...NaFlags::changes($flagsBefore, $flagsAfter)];
        if ($changes !== []) {
            foreach (self::derivedChanges($before, $after, array_values(array_unique($covered))) as $c) {
                $changes[] = $c + ['derived' => true];
            }
        }

        return $changes;
    }

    /**
     * History of field changes, trimmed to the sections this viewer may see. SectionVisibility already
     * drops giving sections for anyone outside D2 (and routing-hidden sections), so their rows are
     * absent, not masked; masking stays only as a second guard. A history that shows giving rows is a
     * read of giving by name: one `giving.view` audit entry (context `history`, D2).
     */
    public static function changes(Submission $submission, User $viewer): Collection
    {
        $definition = $submission->formVersion->definition;
        $parsed = new Definition($definition);
        $giving = GivingAccess::givingSections($definition);
        $mayViewGiving = $giving === [] || GivingAccess::canViewSubmission($viewer, $submission);
        [$visibleDefinition] = SectionVisibility::filter($definition, [], $viewer, $submission);
        $visible = array_column($visibleDefinition['sections'] ?? [], 'key');
        $sectionOf = fn (SubmissionChange $c) => self::sectionOfPath($parsed, (string) $c->field_path);

        $rows = SubmissionChange::query()->with(['user:id,name', 'revision:id,version'])->where('submission_id', $submission->id)->orderBy('id')->get()
            ->filter(fn (SubmissionChange $c) => in_array($sectionOf($c), $visible, true))
            ->values();

        $givingRows = $rows->filter(fn (SubmissionChange $c) => in_array($sectionOf($c), $giving, true));
        if ($givingRows->isNotEmpty() && $mayViewGiving) {
            GivingAccess::record($viewer, $submission, 'history', $givingRows->count());
        }

        return $rows->map(function (SubmissionChange $c) use ($giving, $mayViewGiving, $sectionOf) {
            $hide = ! $mayViewGiving && in_array($sectionOf($c), $giving, true);

            return [
                // L194: the edit this change belongs to, as `version` on GET /submissions/{id}/revisions.
                'version' => $c->revision?->version,
                'field_path' => $c->field_path,
                'old_value' => $hide ? GivingAccess::MASK : $c->old_value,
                'new_value' => $hide ? GivingAccess::MASK : $c->new_value,
                'user' => $c->user ? ['id' => $c->user->id, 'name' => $c->user->name] : null,
                'reason' => $c->reason,
                'at' => $c->created_at?->toIso8601String(),
            ];
        })->values();
    }

    public static function requestEdit(Submission $submission, User $user, string $reason): EditRequest
    {
        if (! $user->hasPermissionTo('reports.request_edit') || ! ReportScope::canFillSubmission($user, $submission)) {
            throw AppException::forbidden();
        }
        if ($submission->status !== 'submitted') {
            throw AppException::invalid('not_submitted', 'submission');
        }
        // L319.1: nothing reopens an audited period, so no edit is asked for.
        self::assertNotAudited($submission);
        if ($submission->editWindowOpen() || self::liveGrant($submission)) {
            throw AppException::invalid('edit_request_not_needed', 'submission');
        }
        if (EditRequest::query()->where('submission_id', $submission->id)->where('status', 'pending')->exists()) {
            throw AppException::conflict('edit_request_pending');
        }
        $request = EditRequest::query()->create([
            'conference_id' => $submission->conference_id, 'submission_id' => $submission->id,
            'requested_by' => $user->id, 'reason' => $reason, 'status' => 'pending',
        ]);
        AuditLogger::record('edit_request.create', $submission->conference_id, $user->id, 'edit_request', $request->id, [
            'submission_id' => $submission->id, 'reference_no' => $submission->reference_no,
        ]);
        // L247.2: the IT admins are told. Metadata only (D35), and no `submission_id`: the IT admin
        // cannot open the report.
        NotificationService::notify(PermissionHolders::ids($submission->conference_id, 'edit_requests.decide'), $submission->conference_id, 'edit_request_made',
            self::requestWords($submission) + ['name' => $user->name], ['edit_request_id' => $request->id]);

        return $request;
    }

    /** Ends a live grant now (L247.2): editing closes at once and the requester is told. */
    public static function endGrant(EditRequest $request, User $admin): EditRequest
    {
        if (! $request->isLiveGrant()) {
            throw AppException::conflict('grant_not_live');
        }

        return DB::transaction(function () use ($request, $admin) {
            $now = now();
            $request->forceFill(['grant_ends_at' => $now, 'ended_at' => $now, 'ended_by' => $admin->id])->save();
            $submission = $request->submission;
            AuditLogger::record('edit_request.end', $request->conference_id, $admin->id, 'edit_request', $request->id, [
                'submission_id' => $submission->id,
            ]);
            NotificationService::notify([$request->requested_by], $request->conference_id, 'edit_grant_ended',
                self::requestWords($submission), ['submission_id' => $submission->id]);

            return $request->refresh();
        });
    }

    /** @return array{form: string, subject: string, period: string} */
    private static function requestWords(Submission $submission): array
    {
        return [
            'form' => (string) $submission->form?->displayName(),
            'subject' => (string) SubmissionService::subjectName($submission),
            'period' => (string) $submission->period?->label,
        ];
    }

    public static function grant(EditRequest $request, User $admin, int $hours): EditRequest
    {
        return self::decide($request, $admin, 'granted', null, $hours);
    }

    public static function refuse(EditRequest $request, User $admin, ?string $note): EditRequest
    {
        return self::decide($request, $admin, 'refused', $note, null);
    }

    private static function decide(EditRequest $request, User $admin, string $status, ?string $note, ?int $hours): EditRequest
    {
        if ($request->status !== 'pending') {
            throw AppException::conflict('not_pending');
        }

        return DB::transaction(function () use ($request, $admin, $status, $note, $hours) {
            $request->update([
                'status' => $status, 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $note,
                'grant_hours' => $hours, 'grant_ends_at' => $hours ? now()->addHours($hours) : null,
            ]);
            $submission = $request->submission;
            AuditLogger::record('edit_request.'.($status === 'granted' ? 'grant' : 'refuse'), $request->conference_id, $admin->id, 'edit_request', $request->id, [
                'submission_id' => $submission->id, 'hours' => $hours,
            ]);
            $replace = ['form' => $submission->form->displayName(), 'subject' => SubmissionService::subjectName($submission), 'reference' => $submission->reference_no];
            NotificationService::notify([$request->requested_by], $request->conference_id, 'edit_request_decided',
                $replace + ['decision' => $status, 'note' => (string) $note], ['submission_id' => $submission->id, 'edit_request_id' => $request->id]);
            if ($status === 'granted') {
                NotificationService::notify(RecipientResolver::recipientUsers($submission->form), $request->conference_id, 'report_reopened',
                    $replace + ['until' => $request->grant_ends_at->toDayDateTimeString()], ['submission_id' => $submission->id]);
            }

            return $request->refresh();
        });
    }

    /**
     * Leaf paths whose value differs between before and after and that no named path covers: the
     * values the server recalculated or derived. Their rows keep the section prefix, so the
     * per-member giving rules of changes() apply to them as to named paths.
     *
     * @param  list<string>  $changedPaths
     * @return list<array{path: string, old: mixed, new: mixed}>
     */
    private static function derivedChanges(array $before, array $after, array $changedPaths): array
    {
        $covered = function (string $leaf) use ($changedPaths): bool {
            foreach ($changedPaths as $p) {
                $p = (string) $p;
                if ($leaf === $p || str_starts_with($leaf, $p.'.') || str_starts_with($p, $leaf.'.')) {
                    return true;
                }
            }

            return false;
        };
        $leaves = array_unique([...self::leafPaths($before), ...self::leafPaths($after)]);
        $out = [];
        foreach ($leaves as $leaf) {
            // L335: a row's id is not a figure (a row of a report sent before it gains one).
            if ($covered($leaf) || str_ends_with($leaf, '.'.SubmissionService::ROW_ID)) {
                continue;
            }
            $old = self::read($before, $leaf);
            $new = self::read($after, $leaf);
            if (! self::same($old, $new)) {
                $out[] = ['path' => $leaf, 'old' => $old, 'new' => $new];
            }
        }

        return $out;
    }

    /** @return list<string> dot paths of every non-array value (and empty array) in the tree */
    private static function leafPaths(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value) && $value !== []) {
                array_push($out, ...self::leafPaths($value, $path));
            } else {
                $out[] = $path;
            }
        }

        return $out;
    }

    /** Equal values, with numbers compared by value (5, 5.0 and "5" are the same answer). */
    private static function same(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b) && ! is_bool($a) && ! is_bool($b)) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }

    /** L335: a value without the row ids inside it (a whole row, a table). */
    private static function withoutRowIds(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        unset($value[SubmissionService::ROW_ID]);

        return array_map(fn ($v) => self::withoutRowIds($v), $value);
    }

    /** A dot path's value, null when absent; a `~<id>` segment names the row holding that id (L335). */
    private static function read(array $data, string $path): mixed
    {
        $path = SubmissionService::resolvePath($data, $path);
        if ($path === null) {
            return null;
        }
        $node = $data;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }
}
