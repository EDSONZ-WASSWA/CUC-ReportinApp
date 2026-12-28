<?php

use App\Forms\Completeness;
use App\Forms\Definition;
use App\Forms\NaFlags;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Submission;
use App\Models\SubmissionChange;
use App\Models\SubmissionRevision;
use App\Models\User;
use App\Services\SubmissionService;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;

/*
 * L190: "not applicable" marks are stored with the report (`na_flags`), kept only for fields whose
 * definition allows them (`na: true`, inside blocks too), count as filled at the send and at an
 * edit, and print "N/A". An edit may set or lift a mark; the change is recorded like a field's.
 * L191: an edit keeps the notes on its acknowledged warnings, as a send does.
 * L193: a mark changes only through its path `na_flags.<key>` in `changed_paths`.
 */

function p6nH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p6nIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

/** A builder-style definition: one required field that may be marked N/A, one that may not. */
function p6nDefinition(): array
{
    return [
        'schema_version' => 2,
        'key' => 'sabbath_school_q',
        'title' => ['en' => 'NA MARKS TEST'],
        'cycle' => 'quarterly',
        'subject_level' => 'district',
        'entry_mode' => 'district',
        'sections' => [
            ['key' => 'main', 'letter' => 'A', 'title' => ['en' => 'GENERAL'], 'layout' => 'fields', 'fields' => [
                ['key' => 'members', 'type' => 'integer', 'label' => ['en' => 'Members'], 'required' => true],
                ['key' => 'school_name', 'type' => 'text', 'label' => ['en' => 'Church school name'], 'required' => true, 'na' => true],
                ['key' => 'remarks', 'type' => 'text', 'label' => ['en' => 'Remarks']],
            ]],
        ],
        'checks' => [
            ['id' => 'na-few', 'severity' => 'warning', 'expr' => '$members < 5', 'message' => ['en' => 'Very few members.']],
        ],
    ];
}

/** A draft of sabbath_school_q in the current quarter, on a version with the test definition. */
function p6nDraft(User $pastor): Submission
{
    return p6nIn(function () use ($pastor) {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();
        $period = Period::query()->where('cycle', 'quarterly')->where('starts_on', '<=', now()->toDateString())
            ->orderByDesc('starts_on')->firstOrFail();
        $submission = SubmissionService::draft($pastor, $form, $period);
        $definition = p6nDefinition();
        $version = FormVersion::query()->create([
            'form_id' => $form->id,
            'version' => (int) FormVersion::query()->where('form_id', $form->id)->max('version') + 1,
            'definition' => $definition, 'checksum' => hash('sha256', json_encode($definition)),
            'cycle' => 'quarterly', 'subject_level' => 'district',
        ]);
        $submission->forceFill(['form_version_id' => $version->id, 'answers' => []])->save();

        return $submission->fresh();
    });
}

function p6nPaper(Submission $submission, User $viewer): string
{
    return (string) json_encode(test()->getJson("/api/v1/submissions/{$submission->id}/paper", p6nH($viewer))->assertOk()->json('paper'), JSON_UNESCAPED_SLASHES);
}

test('a required field marked not applicable counts as filled at the send, and the mark is stored and printed (L190)', function () {
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $draft = p6nDraft($pastor);
    $url = "/api/v1/submissions/{$draft->id}";

    // Without the mark the field is missing and the send is refused.
    $saved = $this->putJson($url, ['answers' => ['main' => ['members' => 12]]], p6nH($pastor))->assertOk();
    expect($saved->json('submission.na_flags'))->toBe([])
        ->and((float) $saved->json('submission.completeness_pct'))->toBe(50.0);
    $this->postJson("{$url}/submit", [], p6nH($pastor))->assertStatus(422)->assertJsonPath('error.code', 'incomplete_submission');
    expect(p6nPaper($draft, $pastor))->not->toContain('"N/A"');

    // The mark is kept only for a field that allows it; anything else is dropped (L193: by path).
    $saved = $this->putJson($url, ['answers' => ['main' => ['members' => 12]],
        'changed_paths' => ['main.members', 'na_flags.school_name', 'na_flags.members', 'na_flags.remarks', 'na_flags.bogus', 'na_flags.main.x.school_name'],
        'na_flags' => ['school_name' => true, 'members' => true, 'remarks' => true, 'bogus' => true, 'main.x.school_name' => true]], p6nH($pastor))->assertOk();
    expect($saved->json('submission.na_flags'))->toBe(['school_name' => true])
        ->and((float) $saved->json('submission.completeness_pct'))->toBe(100.0);

    // It survives a reload, and a save without `na_flags` keeps it.
    expect($this->getJson($url, p6nH($pastor))->assertOk()->json('submission.na_flags'))->toBe(['school_name' => true]);
    $this->putJson($url, ['answers' => ['main' => ['members' => 12, 'remarks' => 'All well']]], p6nH($pastor))->assertOk()
        ->assertJsonPath('submission.na_flags', ['school_name' => true]);
    expect(p6nIn(fn () => Submission::query()->findOrFail($draft->id)->na_flags))->toBe(['school_name' => true]);

    // The send passes; the sent revision keeps the mark, and the paper prints N/A in its place.
    $this->postJson("{$url}/submit", [], p6nH($pastor))->assertOk()->assertJsonPath('submission.status', 'submitted');
    $revision = p6nIn(fn () => SubmissionRevision::query()->where('submission_id', $draft->id)->where('action', 'submit')->firstOrFail());
    expect($revision->snapshot['na_flags'])->toBe(['school_name' => true])
        ->and(p6nPaper($draft, $pastor))->toContain('"N/A"');
});

test('only a named mark path lifts a mark on a draft; a stale empty object lifts nothing (L190, L193)', function () {
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $draft = p6nDraft($pastor);
    $url = "/api/v1/submissions/{$draft->id}";

    $this->putJson($url, ['answers' => ['main' => ['members' => 12]], 'changed_paths' => ['main.members', 'na_flags.school_name'],
        'na_flags' => ['school_name' => true]], p6nH($pastor))->assertOk()->assertJsonPath('submission.na_flags', ['school_name' => true]);
    // `{}` with no mark path (another tab's stale state) and a save with no paths at all keep it.
    $this->putJson($url, ['answers' => ['main' => ['members' => 13]], 'changed_paths' => ['main.members'], 'na_flags' => (object) []], p6nH($pastor))
        ->assertOk()->assertJsonPath('submission.na_flags', ['school_name' => true]);
    $this->putJson($url, ['answers' => ['main' => ['members' => 13]], 'na_flags' => (object) []], p6nH($pastor))
        ->assertOk()->assertJsonPath('submission.na_flags', ['school_name' => true]);
    // The mark's path with false (or absent) lifts it.
    $lifted = $this->putJson($url, ['answers' => [], 'changed_paths' => ['na_flags.school_name'], 'na_flags' => (object) []], p6nH($pastor))->assertOk();
    expect($lifted->json('submission.na_flags'))->toBe([])
        ->and(p6nIn(fn () => Submission::query()->findOrFail($draft->id)->na_flags))->toBeNull();
    $this->postJson("{$url}/submit", [], p6nH($pastor))->assertStatus(422)->assertJsonPath('error.code', 'incomplete_submission');
});

test('an edit sets or lifts a mark as a change of its own, checked and recorded like a field (L190)', function () {
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $draft = p6nDraft($pastor);
    $url = "/api/v1/submissions/{$draft->id}";
    $this->putJson($url, ['answers' => ['main' => ['members' => 12]], 'changed_paths' => ['main.members', 'na_flags.school_name'],
        'na_flags' => ['school_name' => true]], p6nH($pastor))->assertOk();
    $this->postJson("{$url}/submit", [], p6nH($pastor))->assertOk();
    $edits = "{$url}/edits";
    $lift = ['answers' => [], 'changed_paths' => ['na_flags.school_name'], 'na_flags' => (object) []];

    // Lifting the mark without a value: the dry run finds the field missing; the edit is refused.
    $dry = $this->postJson($edits, $lift + ['dry_run' => true], p6nH($pastor))->assertOk();
    expect($dry->json('missing'))->toBe(['school_name'])
        ->and($dry->json('changes'))->toBe([['path' => 'na_flags.school_name', 'old' => true, 'new' => false]]);
    $this->postJson($edits, $lift, p6nH($pastor))->assertStatus(422)->assertJsonPath('error.code', 'incomplete_submission');

    // Lifting it with a value: both changes are listed, then stored with the edit.
    $body = ['answers' => ['main' => ['school_name' => 'Kireka SDA School']], 'changed_paths' => ['main.school_name', 'na_flags.school_name'], 'na_flags' => (object) []];
    $dry = $this->postJson($edits, $body + ['dry_run' => true], p6nH($pastor))->assertOk();
    expect($dry->json('missing'))->toBe([])
        ->and(collect($dry->json('changes'))->pluck('path')->all())->toBe(['main.school_name', 'na_flags.school_name']);
    $edited = $this->postJson($edits, $body, p6nH($pastor))->assertOk();
    expect($edited->json('submission.na_flags'))->toBe([])
        ->and($edited->json('submission.answers.main.school_name'))->toBe('Kireka SDA School');
    $row = p6nIn(fn () => SubmissionChange::query()->where('submission_id', $draft->id)->where('field_path', 'na_flags.school_name')->firstOrFail());
    expect($row->old_value)->toBeTrue()->and($row->new_value)->toBeFalse();
    $history = collect($this->getJson("{$url}/changes", p6nH($pastor))->assertOk()->json('data'))->pluck('field_path')->all();
    expect($history)->toBe(['main.school_name', 'na_flags.school_name']);
    $snapshot = p6nIn(fn () => SubmissionRevision::query()->where('submission_id', $draft->id)->where('action', 'edit')->latest('version')->firstOrFail()->snapshot);
    expect($snapshot['na_flags'])->toBe([])->and($snapshot['previous_na_flags'])->toBe(['school_name' => true]);
    expect(p6nPaper($draft, $pastor))->not->toContain('"N/A"')->toContain('Kireka SDA School');

    // A mark set again with only its path is an edit of its own; it clears the value (L193), which
    // is a typed change of that field, and prints N/A again.
    $mark = ['answers' => [], 'changed_paths' => ['na_flags.school_name'], 'na_flags' => ['school_name' => true]];
    $dry = $this->postJson($edits, $mark + ['dry_run' => true], p6nH($pastor))->assertOk();
    expect($dry->json('changes'))->toBe([
        ['path' => 'main.school_name', 'old' => 'Kireka SDA School', 'new' => null],
        ['path' => 'na_flags.school_name', 'old' => false, 'new' => true],
    ]);
    $marked = $this->postJson($edits, $mark, p6nH($pastor))->assertOk()->assertJsonPath('submission.na_flags', ['school_name' => true]);
    expect($marked->json('submission.answers.main'))->not->toHaveKey('school_name');
    expect(p6nPaper($draft, $pastor))->toContain('"N/A"')->not->toContain('Kireka SDA School');

    // The same marks again change nothing; no path at all is not an edit.
    $this->postJson($edits, $mark, p6nH($pastor))->assertStatus(422)->assertJsonPath('error.code', 'no_changes');
    $this->postJson($edits, ['answers' => [], 'changed_paths' => [], 'na_flags' => ['school_name' => false]], p6nH($pastor))->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')->assertJsonPath('error.details.0.field', 'changed_paths');
    // An edit that names no mark path keeps the stored ones, whatever `na_flags` it sends.
    $this->postJson($edits, ['answers' => ['main' => ['remarks' => 'Checked']], 'changed_paths' => ['main.remarks'], 'na_flags' => (object) []], p6nH($pastor))
        ->assertOk()->assertJsonPath('submission.na_flags', ['school_name' => true]);
});

test('an edit keeps the notes on the warnings it acknowledges, as a send does (L191)', function () {
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $draft = p6nDraft($pastor);
    $url = "/api/v1/submissions/{$draft->id}";
    $this->putJson($url, ['answers' => ['main' => ['members' => 12, 'school_name' => 'Kireka']]], p6nH($pastor))->assertOk();
    $this->postJson("{$url}/submit", [], p6nH($pastor))->assertOk();
    $edits = "{$url}/edits";
    $body = ['answers' => ['main' => ['members' => 3]], 'changed_paths' => ['main.members'],
        'warning_notes' => ['na-few' => '  Two families moved away.  ', 'not-raised' => 'Dropped']];

    // The dry run takes the notes too, and lists the warning in the Preview violation shape (L194).
    $dry = $this->postJson($edits, $body + ['dry_run' => true], p6nH($pastor))->assertOk();
    expect($dry->json('warnings'))->toBe([['id' => 'na-few', 'severity' => 'warning', 'message' => 'Very few members.', 'code' => null, 'path' => null, 'row' => null]]);
    $this->postJson($edits, $body, p6nH($pastor))->assertStatus(422)->assertJsonPath('error.code', 'warnings_unacknowledged');
    $this->postJson($edits, ['warning_notes' => ['na-few' => str_repeat('x', 2001)]] + $body, p6nH($pastor))
        ->assertStatus(422)->assertJsonPath('error.details.0.field', 'warning_notes.na-few');

    $this->postJson($edits, $body + ['acknowledged_warnings' => ['na-few']], p6nH($pastor))->assertOk();
    $snapshot = p6nIn(fn () => SubmissionRevision::query()->where('submission_id', $draft->id)->where('action', 'edit')->latest('version')->firstOrFail()->snapshot);
    expect($snapshot['warnings'])->toBe([['id' => 'na-few', 'message' => 'Very few members.', 'severity' => 'warning']])
        ->and($snapshot['warning_notes'])->toBe(['na-few' => 'Two families moved away.']);
});

test('marks inside blocks are kept by block path only and count for that block only (L190, L196)', function () {
    $definition = new Definition([
        'schema_version' => 2, 'key' => 'na_blocks_test', 'cycle' => 'quarterly', 'subject_level' => 'district', 'entry_mode' => 'both',
        'sections' => [
            ['key' => 'main', 'layout' => 'fields', 'fields' => [
                ['key' => 'a', 'type' => 'text', 'label' => ['en' => 'A'], 'na' => true],
                ['key' => 'b', 'type' => 'text', 'label' => ['en' => 'B']],
            ]],
            ['key' => 'church', 'layout' => 'blocks', 'block_sections' => [
                ['key' => 'head', 'layout' => 'fields', 'fields' => [
                    ['key' => 'c', 'type' => 'integer', 'label' => ['en' => 'C'], 'required' => true, 'na' => true],
                ]],
            ]],
        ],
    ]);

    expect(NaFlags::sanitise($definition, [
        'a' => true, 'b' => true, 'c' => '1', 'church.church_12.c' => true, 'church.church_12.a' => true,
        'main.x.c' => true, 'church.bad-key.c' => true, 'zzz' => true, 'church.church_13.c' => false,
    ]))->toBe(['a' => true, 'church.church_12.c' => true]) // L196: a bare key of a field inside blocks is no mark
        ->and(NaFlags::sectionOf($definition, 'a'))->toBe('main')
        ->and(NaFlags::sectionOf($definition, 'c'))->toBe('church')
        ->and(NaFlags::sectionOf($definition, 'church.church_12.c'))->toBe('church')
        ->and(NaFlags::sectionOf($definition, 'gone'))->toBeNull()
        ->and(NaFlags::changes(['a' => true], ['church.church_12.c' => true]))->toBe([
            ['path' => 'na_flags.a', 'old' => true, 'new' => false],
            ['path' => 'na_flags.church.church_12.c', 'old' => false, 'new' => true],
        ]);

    $answers = ['church' => ['church_12' => ['head' => ['c' => null]], 'church_13' => ['head' => ['c' => null]]]];
    expect(Completeness::measure($definition, $answers, ['church.church_12.c' => true])['missing'])->toBe(['church.church_13.c'])
        // L196: a mark by the field's key alone covers no block.
        ->and(Completeness::measure($definition, $answers, ['c' => true])['missing'])->toBe(['church.church_12.c', 'church.church_13.c'])
        ->and(NaFlags::answerPaths($definition, $answers, ['c' => true]))->toBe([])
        ->and(NaFlags::answerPaths($definition, $answers, ['church.church_12.c' => true]))->toBe(['church.church_12.head.c'])
        ->and(NaFlags::allows($definition, 'c'))->toBeFalse()
        ->and(NaFlags::allows($definition, 'a'))->toBeTrue()
        ->and(NaFlags::allows($definition, 'church.church_12.c'))->toBeTrue();
});
