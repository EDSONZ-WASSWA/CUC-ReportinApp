<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Forms\Calculator;
use App\Forms\Checks;
use App\Forms\Completeness;
use App\Forms\Definition;
use App\Forms\NaFlags;
use App\Models\EditRequest;
use App\Models\Submission;
use App\Models\SubmissionChange;
use App\Models\SubmissionRevision;
use App\Models\User;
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
     * @param  array<mixed>|null  $naFlags  L190: the N/A marks after the edit; null keeps the stored ones
     * @param  array<string, mixed>  $warningNotes  L191: notes per acknowledged warning, kept with the edit
     */
    public static function edit(Submission $submission, User $user, array $answers, array $changedPaths, ?string $note = null, array $acknowledgedWarnings = [], ?array $naFlags = null, array $warningNotes = []): Submission
    {
        if (! $user->hasPermissionTo('reports.edit_submitted') || ! ReportScope::canFillSubmission($user, $submission)) {
            throw AppException::forbidden();
        }

        return DB::transaction(function () use ($submission, $user, $answers, $changedPaths, $note, $acknowledgedWarnings, $naFlags, $warningNotes) {
            $submission = Submission::withoutGlobalScope('conference')->lockForUpdate()->findOrFail($submission->id);
            $grant = self::liveGrant($submission);
            if ($submission->status !== 'submitted' || (! $submission->editWindowOpen() && $grant === null)) {
                throw AppException::invalid('edit_window_closed', 'submission');
            }
            $reason = $submission->editWindowOpen() ? 'edit_window' : 'edit_grant';

            ['definition' => $definition, 'before' => $before, 'after' => $after, 'completeness' => $completeness, 'violations' => $violations,
                'flags_before' => $flagsBefore, 'flags_after' => $flagsAfter]
                = self::evaluateEdit($submission, $answers, $changedPaths, $naFlags);

            // The edited report must still be one that could be sent (no incomplete or failing sent report).
            if ($completeness['missing'] !== []) {
                throw AppException::invalid('incomplete_submission', 'answers', ['fields' => implode(', ', array_slice($completeness['missing'], 0, 8))]);
            }
            $errors = array_values(array_filter($violations, fn ($v) => $v['severity'] === 'error'));
            if ($errors !== []) {
                throw AppException::invalid('check_failed', 'answers', [], $errors[0]['message']);
            }
            // L182: every unacknowledged warning is listed, as at the first send.
            $unacknowledged = array_values(array_filter($violations,
                fn ($v) => $v['severity'] === 'warning' && ! in_array($v['id'], $acknowledgedWarnings, true)));
            if ($unacknowledged !== []) {
                throw AppException::warningsUnacknowledged($unacknowledged);
            }

            // L190: a mark set or lifted is a change of its own (`na_flags.<key>`), recorded like a field.
            $changes = [...self::changesOf($before, $after, $changedPaths), ...NaFlags::changes($flagsBefore, $flagsAfter)];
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
                    // L191: the warnings acknowledged for this edit, with the editor's notes.
                    'warnings' => array_values(array_map(
                        fn ($v) => ['id' => (string) $v['id'], 'message' => (string) $v['message'], 'severity' => 'warning'],
                        array_filter($violations, fn ($v) => $v['severity'] === 'warning'),
                    )),
                    'warning_notes' => self::notesFor($warningNotes, $violations),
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
                ['form' => $submission->form->name, 'subject' => SubmissionService::subjectName($submission), 'reference' => $submission->reference_no, 'name' => $user->name],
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
     * @param  array<mixed>|null  $naFlags  L190: the N/A marks after the edit; null keeps the stored ones
     * @return array{missing: list<string>, errors: list<array{id: string, message: string}>, warnings: list<array{id: string, message: string}>, changes: list<array{path: string, old: mixed, new: mixed}>}
     */
    public static function preview(Submission $submission, User $user, array $answers, array $changedPaths, ?array $naFlags = null): array
    {
        if (! $user->hasPermissionTo('reports.edit_submitted') || ! ReportScope::canFillSubmission($user, $submission)) {
            throw AppException::forbidden();
        }
        if ($submission->status !== 'submitted' || (! $submission->editWindowOpen() && self::liveGrant($submission) === null)) {
            throw AppException::invalid('edit_window_closed', 'submission');
        }

        ['definition' => $parsed, 'before' => $before, 'after' => $after, 'completeness' => $completeness, 'violations' => $violations,
            'flags_before' => $flagsBefore, 'flags_after' => $flagsAfter]
            = self::evaluateEdit($submission, $answers, $changedPaths, $naFlags);
        $definition = $submission->formVersion->definition;
        [$visibleDefinition] = SectionVisibility::filter($definition, [], $user, $submission);
        $visible = array_column($visibleDefinition['sections'] ?? [], 'key');
        $sectionOf = fn (array $c) => self::sectionOfPath($parsed, $c['path']);
        $changes = array_values(array_filter(
            [...self::changesOf($before, $after, $changedPaths), ...NaFlags::changes($flagsBefore, $flagsAfter)],
            fn (array $c) => in_array($sectionOf($c), $visible, true)));
        $giving = GivingAccess::givingSections($definition);
        $givingRows = count(array_filter($changes, fn (array $c) => in_array($sectionOf($c), $giving, true)));
        if ($givingRows > 0) {
            GivingAccess::record($user, $submission, 'edit_preview', $givingRows);
        }
        $of = fn (string $severity) => array_values(array_map(
            fn ($v) => ['id' => (string) $v['id'], 'message' => (string) $v['message']],
            array_filter($violations, fn ($v) => $v['severity'] === $severity),
        ));

        return [
            'missing' => array_values($completeness['missing']),
            'errors' => $of('error'),
            'warnings' => $of('warning'),
            'changes' => $changes,
        ];
    }

    /**
     * The edit applied in memory: the merged and recalculated answers, their completeness and the
     * checks' findings.
     *
     * @param  list<string>  $changedPaths
     * @param  array<mixed>|null  $naFlags  the marks after the edit; null keeps the stored ones
     * @return array{definition: Definition, before: array, after: array, completeness: array, violations: list<array<string, mixed>>, flags_before: array<string, true>, flags_after: array<string, true>}
     */
    private static function evaluateEdit(Submission $submission, array $answers, array $changedPaths, ?array $naFlags = null): array
    {
        $before = $submission->answers ?? [];
        $definition = new Definition($submission->formVersion->definition);
        // L190: the stored marks, read through the definition so a mark it no longer allows is dropped.
        $flagsBefore = NaFlags::sanitise($definition, $submission->na_flags ?? []);
        $flagsAfter = $naFlags === null ? $flagsBefore : NaFlags::sanitise($definition, $naFlags);
        $merged = SubmissionService::applyPaths($submission, $answers, $changedPaths);
        [$prev, $counts, $stats, $monthly, $extras] = SubmissionService::contextData($submission);
        $after = Calculator::recalculate($definition, $merged, $prev, $counts, $stats, $monthly, $extras);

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
     * The notes kept with an edit: only those for a warning the edit raised, as strings (L191).
     *
     * @param  array<string, mixed>  $notes
     * @param  list<array<string, mixed>>  $violations
     * @return array<string, string>
     */
    private static function notesFor(array $notes, array $violations): array
    {
        $ids = array_map(fn ($v) => (string) $v['id'], array_filter($violations, fn ($v) => $v['severity'] === 'warning'));
        $out = [];
        foreach ($notes as $id => $note) {
            if (in_array((string) $id, $ids, true) && is_string($note) && trim($note) !== '') {
                $out[(string) $id] = trim($note);
            }
        }

        return $out;
    }

    /**
     * One change per named path whose value differs and, when there is one, every value the server
     * derived from them (calculated totals, defaults, derived rows; DESIGN 6.2).
     *
     * @param  list<string>  $changedPaths
     * @return list<array{path: string, old: mixed, new: mixed}>
     */
    private static function changesOf(array $before, array $after, array $changedPaths): array
    {
        $changes = [];
        foreach ($changedPaths as $path) {
            $old = self::read($before, $path);
            $new = self::read($after, $path);
            if (! self::same($old, $new)) {
                $changes[] = ['path' => $path, 'old' => $old, 'new' => $new];
            }
        }
        if ($changes !== []) {
            foreach (self::derivedChanges($before, $after, $changedPaths) as $c) {
                $changes[] = $c;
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

        $rows = SubmissionChange::query()->with('user:id,name')->where('submission_id', $submission->id)->orderBy('id')->get()
            ->filter(fn (SubmissionChange $c) => in_array($sectionOf($c), $visible, true))
            ->values();

        $givingRows = $rows->filter(fn (SubmissionChange $c) => in_array($sectionOf($c), $giving, true));
        if ($givingRows->isNotEmpty() && $mayViewGiving) {
            GivingAccess::record($viewer, $submission, 'history', $givingRows->count());
        }

        return $rows->map(function (SubmissionChange $c) use ($giving, $mayViewGiving, $sectionOf) {
            $hide = ! $mayViewGiving && in_array($sectionOf($c), $giving, true);

            return [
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

        return $request;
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
            $replace = ['form' => $submission->form->name, 'subject' => SubmissionService::subjectName($submission), 'reference' => $submission->reference_no];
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
            if ($covered($leaf)) {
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

    private static function read(array $data, string $path): mixed
    {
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
