<?php

use App\Forms\Calculator;
use App\Forms\Definition;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\District;
use App\Models\Form;
use App\Models\FormAudience;
use App\Models\FormVersion;
use App\Models\Intervention;
use App\Models\Period;
use App\Models\Posting;
use App\Models\ReportingPolicy;
use App\Models\Submission;
use App\Models\SubmissionRevision;
use App\Models\User;
use App\Services\ReportingRules;
use App\Services\SubmissionService;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
 * Phase 8 G1 (D2, L234.1): an answer that shows members' giving to the caller carries
 * `Cache-Control: no-store` and no ETag, and GET /submissions/{id} never answers 304 for it, so
 * every opening is a 200 with its own giving.view row. Every route of the contract is tested: the
 * report, its paper, files and preview, the autosave, the action answers, verify, attachments,
 * suggestions, edits and their dry run, the history, a draft conflict and the intervention report
 * (names masked). Officer assistants get the section cut, no row and the usual caching; a report
 * without giving keeps its ETag and 304.
 */

function p8gH(User $user): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();
    app()->forgetInstance(ReportingRules::class);

    return test()->tokenHeaders($user);
}

function p8gIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

/** A made-up definition on sabbath_school_q (no seeded form has giving before phase 11), with or without a giving section. */
function p8gDefinition(bool $giving): array
{
    $sections = [['key' => 'main', 'letter' => 'A', 'title' => ['en' => 'GENERAL'], 'layout' => 'fields', 'fields' => [
        ['key' => 'members', 'type' => 'integer', 'label' => ['en' => 'Members'], 'required' => true],
    ]]];
    if ($giving) {
        $sections[] = ['key' => 'gv', 'letter' => 'B', 'title' => ['en' => 'GIVING'], 'layout' => 'fields', 'personal_data' => 'giving', 'fields' => [
            ['key' => 'gv1', 'type' => 'integer', 'label' => ['en' => 'Gifts']],
        ]];
    }

    return ['schema_version' => 2, 'key' => 'sabbath_school_q', 'title' => ['en' => 'P8G TEST'], 'cycle' => 'quarterly',
        'subject_level' => 'district', 'entry_mode' => 'district', 'sections' => $sections, 'checks' => []];
}

/** A new, unpublished version of the form with the definition. */
function p8gVersion(array $definition, string $formKey = 'sabbath_school_q'): FormVersion
{
    return p8gIn(function () use ($definition, $formKey) {
        $form = Form::query()->where('key', $formKey)->firstOrFail();

        return FormVersion::query()->create([
            'form_id' => $form->id, 'version' => (int) FormVersion::query()->where('form_id', $form->id)->max('version') + 1,
            'definition' => $definition, 'checksum' => hash('sha256', (string) json_encode($definition)),
            'cycle' => 'quarterly', 'subject_level' => 'district',
        ]);
    });
}

function p8gQ4(): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();
}

/** A district's sent Q4 2026 report on a new version with the definition and answers. */
function p8gSentWith(District $district, array $definition, array $answers): Submission
{
    $version = p8gVersion($definition);

    return p8gIn(fn () => Submission::query()->create([
        'form_id' => $version->form_id, 'form_version_id' => $version->id, 'period_id' => p8gQ4()->id,
        'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
        'status' => 'submitted', 'submitted_at' => now(), 'first_submitted_at' => now(),
        'reference_no' => 'P8G-'.$district->id, 'answers_version' => 1,
        'answers' => Calculator::recalculate(new Definition($definition), $answers),
        'edit_window_ends_at' => now()->addDays(3),
    ]));
}

/** A district's sent Q4 2026 report on a new version with the definition. */
function p8gSent(District $district, bool $giving): Submission
{
    return p8gSentWith($district, p8gDefinition($giving), ['main' => ['members' => 40]] + ($giving ? ['gv' => ['gv1' => 12]] : []));
}

/** The pastor's Q4 2026 draft of the form, moved to a new version with the definition. */
function p8gDraft(User $pastor, array $definition, string $formKey = 'sabbath_school_q'): Submission
{
    $version = p8gVersion($definition, $formKey);

    return p8gIn(function () use ($pastor, $version, $formKey) {
        $draft = SubmissionService::draft($pastor, Form::query()->where('key', $formKey)->firstOrFail(), p8gQ4());
        $draft->forceFill(['form_version_id' => $version->id, 'answers' => []])->save();

        return $draft->fresh();
    });
}

/** The caller's giving.view rows on the report, by context. */
function p8gReads(User $user, Submission $submission, ?string $context = null): int
{
    return AuditLog::withoutGlobalScopes()->where('action', 'giving.view')->where('user_id', $user->id)
        ->where('subject_type', 'submission')->where('subject_id', (string) $submission->id)->get()
        ->filter(fn (AuditLog $a) => $context === null || ($a->meta['context'] ?? null) === $context)->count();
}

function p8gNoStore(TestResponse $response): void
{
    expect($response->headers->has('ETag'))->toBeFalse()
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private');
}

test('an officer opening a giving report gets 200, no ETag and no-store on every route, and each opening is audited (G1)', function () {
    /** @var TestCase $this */
    $district = $this->district('Makerere');
    $sent = p8gSent($district, true);
    $president = $this->makeUser('president');
    $base = "/api/v1/submissions/{$sent->id}";

    // GET /submissions/{id}: twice, the second time with any ETag the browser might hold: never a 304.
    $first = $this->getJson($base, p8gH($president))->assertOk();
    p8gNoStore($first);
    expect($first->json('submission.answers.gv.gv1'))->toBe(12);
    $again = $this->getJson($base, p8gH($president) + ['If-None-Match' => '"sub-'.$sent->id.'-v1-0-submitted-e0-r0"'])->assertOk();
    p8gNoStore($again);
    expect(p8gReads($president, $sent, 'submission.show'))->toBe(2);

    // The paper view, the PDF, the Excel file and the preview: each a 200 with no-store and one row.
    p8gNoStore($this->getJson("{$base}/paper", p8gH($president))->assertOk());
    expect(p8gReads($president, $sent, 'paper'))->toBe(1);
    $pdf = $this->get("{$base}/pdf", p8gH($president))->assertOk();
    p8gNoStore($pdf);
    $xlsx = $this->get("{$base}/xlsx", p8gH($president))->assertOk();
    p8gNoStore($xlsx);
    p8gNoStore($this->postJson("{$base}/preview", [], p8gH($president))->assertOk());
    expect(p8gReads($president, $sent, 'preview'))->toBe(1)
        ->and(p8gReads($president, $sent))->toBe(6);
});

test('an officer assistant gets the giving cut, writes no row and keeps the ETag and 304 (G1, D2)', function () {
    /** @var TestCase $this */
    $sent = p8gSent($this->district('Makerere'), true);
    $assistant = $this->makeUser('officer_assistant');
    $base = "/api/v1/submissions/{$sent->id}";

    $first = $this->getJson($base, p8gH($assistant))->assertOk();
    expect($first->json('submission.answers.gv'))->toBeNull()
        ->and($first->headers->get('ETag'))->not->toBeNull()
        ->and((string) $first->headers->get('Cache-Control'))->not->toContain('no-store');
    $this->getJson($base, p8gH($assistant) + ['If-None-Match' => $first->headers->get('ETag')])->assertStatus(304);
    $paper = $this->getJson("{$base}/paper", p8gH($assistant))->assertOk();
    expect((string) $paper->headers->get('Cache-Control'))->not->toContain('no-store')
        ->and(p8gReads($assistant, $sent))->toBe(0);
});

test('a report without a giving section keeps its ETag and 304 for an officer (G1)', function () {
    /** @var TestCase $this */
    $sent = p8gSent($this->district('Makerere'), false);
    $president = $this->makeUser('president');
    $base = "/api/v1/submissions/{$sent->id}";

    $first = $this->getJson($base, p8gH($president))->assertOk();
    $etag = $first->headers->get('ETag');
    expect($etag)->not->toBeNull()
        ->and((string) $first->headers->get('Cache-Control'))->not->toContain('no-store');
    $this->getJson($base, p8gH($president) + ['If-None-Match' => $etag])->assertStatus(304);
    expect(p8gReads($president, $sent))->toBe(0);
});

test('the autosave keeps its half-hour dedupe of the row but always answers no-store (G1, L193)', function () {
    /** @var TestCase $this */
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $draft = p8gDraft($pastor, p8gDefinition(true));

    $save = fn (int $n) => $this->putJson("/api/v1/submissions/{$draft->id}", [
        'answers' => ['main' => ['members' => $n]], 'changed_paths' => ['main.members'],
    ], p8gH($pastor))->assertOk();
    p8gNoStore($save(10));
    p8gNoStore($save(11));
    expect(p8gReads($pastor, $draft, 'save'))->toBe(1);
});

test('every action that answers with the report is no-store and writes one row: draft, submit, received, review, sign-off, return, and verify (G1, L234.1)', function () {
    /** @var TestCase $this */
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $president = $this->makeUser('president');
    // The President's office receives the form, so it marks, asks for a review and returns; as a
    // treasury form it is confirmed by the district's pastor (D3); it may be sent any time (D33).
    p8gIn(function () {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();
        $form->forceFill(['requires_sign_off' => true])->save();
        FormAudience::query()->create(['form_id' => $form->id, 'department_id' => Department::query()->where('key', 'president')->value('id'),
            'audience' => FormAudience::AUDIENCE_UNIT, 'relation' => FormAudience::RECIPIENT, 'section_key' => null]);
        ReportingPolicy::query()->create(['scope' => 'form', 'form_id' => $form->id, 'key' => 'send_gate', 'value' => 'any_time', 'effective_from' => '2026-01-01']);
    });
    $draft = p8gDraft($pastor, p8gDefinition(true));
    $base = "/api/v1/submissions/{$draft->id}";
    $once = function (TestResponse $response, User $user, string $context) use ($draft) {
        p8gNoStore($response);
        expect(p8gReads($user, $draft, $context))->toBe(1, "{$context}: one giving.view row");
    };

    $once($this->postJson('/api/v1/forms/sabbath_school_q/periods/'.p8gQ4()->id.'/draft', [], p8gH($pastor))->assertOk()
        ->assertJsonPath('submission.id', $draft->id), $pastor, 'draft');
    $this->putJson($base, ['answers' => ['main' => ['members' => 40], 'gv' => ['gv1' => 12]], 'changed_paths' => ['main.members', 'gv.gv1']], p8gH($pastor))->assertOk();
    $once($this->postJson("{$base}/submit", [], p8gH($pastor))->assertOk()->assertJsonPath('submission.answers.gv.gv1', 12), $pastor, 'submit');

    // The verification page of the sent version prints the giving too.
    $token = p8gIn(fn () => SubmissionRevision::query()->where('submission_id', $draft->id)->whereIn('action', SubmissionRevision::SENT_ACTIONS)->value('verify_token'));
    $once($this->getJson("/api/v1/verify/{$token}", p8gH($president))->assertOk(), $president, 'verify');

    $once($this->postJson("{$base}/received", [], p8gH($president))->assertOk(), $president, 'received');
    $once($this->postJson("{$base}/review", ['note' => 'Please check the gifts'], p8gH($president))->assertOk(), $president, 'review');
    $once($this->postJson("{$base}/sign-off", [], p8gH($pastor))->assertOk(), $pastor, 'sign_off');
    $once($this->postJson("{$base}/return", ['note' => 'Correct the gifts'], p8gH($president))->assertOk()
        ->assertJsonPath('submission.status', 'returned'), $president, 'return');
});

test('a file in a giving section and a suggestion read from one are no-store and write one row; a file elsewhere is not (G1, L234.1)', function () {
    /** @var TestCase $this */
    Storage::fake();
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $president = $this->makeUser('president');
    $sent = p8gSent($district, true);
    [$gift, $page] = p8gIn(fn () => collect(['gv.gv1' => 'gift.png', 'main.members' => 'page.png'])->map(function (string $name, string $field) use ($sent, $pastor) {
        Storage::put("attachments/{$sent->id}/{$name}", 'p8g');

        return Attachment::query()->create(['submission_id' => $sent->id, 'field_key' => $field, 'path' => "attachments/{$sent->id}/{$name}",
            'mime' => 'image/png', 'size' => 3, 'checksum' => hash('sha256', 'p8g'), 'uploaded_by' => $pastor->id]);
    })->values()->all());

    $file = $this->get("/api/v1/attachments/{$gift->id}", p8gH($president))->assertOk();
    p8gNoStore($file);
    expect(p8gReads($president, $sent, 'attachment'))->toBe(1);
    $other = $this->get("/api/v1/attachments/{$page->id}", p8gH($president))->assertOk();
    expect((string) $other->headers->get('Cache-Control'))->not->toContain('no-store')
        ->and(p8gReads($president, $sent, 'attachment'))->toBe(1);

    // "Fill from other reports" (D72): the youth report suggests the gifts the sabbath school report holds.
    $youth = p8gDraft($pastor, ['schema_version' => 2, 'key' => 'youth_q', 'title' => ['en' => 'P8G YOUTH'], 'cycle' => 'quarterly',
        'subject_level' => 'district', 'entry_mode' => 'district', 'checks' => [], 'sections' => [
            ['key' => 'main', 'letter' => 'A', 'title' => ['en' => 'GENERAL'], 'layout' => 'fields', 'fields' => [
                ['key' => 'gifts', 'type' => 'integer', 'label' => ['en' => 'Gifts'], 'suggest_from' => ['form' => 'sabbath_school_q', 'path' => 'gv.gv1']],
            ]],
        ]], 'youth_q');
    $cells = $this->getJson("/api/v1/submissions/{$youth->id}/suggestions", p8gH($pastor))->assertOk();
    p8gNoStore($cells);
    expect($cells->json('cells'))->toHaveCount(1)
        ->and($cells->json('cells.0'))->toMatchArray(['path' => 'main.gifts', 'value' => 12])
        // The read is of the source report's giving.
        ->and(p8gReads($pastor, $sent, 'suggestions'))->toBe(1);
});

test('an edit of the giving, its dry run and the history are no-store and write one row each (G1, L234.1)', function () {
    /** @var TestCase $this */
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $sent = p8gSent($district, true);
    $base = "/api/v1/submissions/{$sent->id}";
    $body = ['answers' => ['gv' => ['gv1' => 15]], 'changed_paths' => ['gv.gv1']];

    $dry = $this->postJson("{$base}/edits", $body + ['dry_run' => true], p8gH($pastor))->assertOk();
    p8gNoStore($dry);
    expect($dry->json('changes'))->toEqual([['path' => 'gv.gv1', 'old' => 12, 'new' => 15]])
        ->and(p8gReads($pastor, $sent, 'edit_preview'))->toBe(1);

    $edit = $this->postJson("{$base}/edits", $body, p8gH($pastor))->assertOk();
    p8gNoStore($edit);
    expect($edit->json('submission.answers.gv.gv1'))->toBe(15)
        ->and(p8gReads($pastor, $sent, 'edit'))->toBe(1);

    $history = $this->getJson("{$base}/changes", p8gH($pastor))->assertOk();
    p8gNoStore($history);
    expect(collect($history->json('data'))->pluck('field_path')->all())->toBe(['gv.gv1'])
        ->and(p8gReads($pastor, $sent, 'history'))->toBe(1);
});

test('a draft conflict that lists giving fields is no-store and writes one row (G1, L234.1, L196)', function () {
    /** @var TestCase $this */
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $associate = $this->makeUser('district_pastor', $district, Posting::ASSOCIATE_PASTOR);
    $draft = p8gDraft($pastor, p8gDefinition(true));
    $url = "/api/v1/submissions/{$draft->id}";
    $base = (int) $draft->answers_version;

    $this->putJson($url, ['answers' => ['gv' => ['gv1' => 80]], 'changed_paths' => ['gv.gv1'], 'base_version' => $base], p8gH($pastor))->assertOk();
    $conflict = $this->putJson($url, ['answers' => ['gv' => ['gv1' => 90]], 'changed_paths' => ['gv.gv1'], 'base_version' => $base], p8gH($associate))
        ->assertStatus(409)->assertJsonPath('error.code', 'draft_conflict');
    p8gNoStore($conflict);
    expect($conflict->json('error.details.paths.0'))->toMatchArray(['path' => 'gv.gv1', 'theirs' => 80, 'mine' => 90])
        ->and(p8gReads($associate, $draft, 'draft_conflict'))->toBe(1);
});

test('the intervention report shows a giving section\'s figures with the names masked, never cached (G1, L234.1, D69)', function () {
    /** @var TestCase $this */
    $definition = p8gDefinition(true);
    array_unshift($definition['sections'][1]['fields'], ['key' => 'giver', 'type' => 'text', 'label' => ['en' => 'Giver'], 'member_name' => true]);
    $sent = p8gSentWith($this->district('Makerere'), $definition, ['main' => ['members' => 40], 'gv' => ['giver' => 'Jane Nakato', 'gv1' => 12]]);
    $admin = $this->makeUser('it_admin');
    $made = $this->postJson('/api/v1/interventions', ['submission_id' => $sent->id, 'reason' => 'The totals do not add up'], p8gH($admin))
        ->assertCreated()->json('intervention');
    p8gIn(fn () => Intervention::query()->whereKey($made['id'])->update(['status' => 'approved', 'decided_at' => now(), 'expires_at' => now()->addHours(2)]));

    $report = $this->getJson("/api/v1/interventions/{$made['id']}/report", p8gH($admin))->assertOk();
    p8gNoStore($report);
    expect($report->json('submission.answers.gv'))->toMatchArray(['giver' => '•••', 'gv1' => 12])
        // The IT admin's look is an intervention view, never a giving read (D2).
        ->and(p8gReads($admin, $sent))->toBe(0);
});
