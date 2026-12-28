<?php

use App\Forms\Calculator;
use App\Forms\Definition;
use App\Models\AuditLog;
use App\Models\District;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Services\SubmissionService;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
 * Phase 8 G1 (D2): an answer that shows members' giving to the caller carries
 * `Cache-Control: no-store` and no ETag, and GET /submissions/{id} never answers 304 for it, so
 * every opening is a 200 with its own giving.view row. Officer assistants get the section cut, no
 * row and the usual caching; a report without giving keeps its ETag and 304.
 */

function p8gH(User $user): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();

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

/** A district's sent Q4 2026 report on a new version with the definition. */
function p8gSent(District $district, bool $giving): Submission
{
    $definition = p8gDefinition($giving);

    return p8gIn(function () use ($district, $definition) {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();
        $version = FormVersion::query()->create([
            'form_id' => $form->id, 'version' => (int) FormVersion::query()->where('form_id', $form->id)->max('version') + 1,
            'definition' => $definition, 'checksum' => hash('sha256', (string) json_encode($definition)),
            'cycle' => 'quarterly', 'subject_level' => 'district',
        ]);
        $period = Period::query()->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();
        $answers = ['main' => ['members' => 40]] + (isset($definition['sections'][1]) ? ['gv' => ['gv1' => 12]] : []);

        return Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $version->id, 'period_id' => $period->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => 'submitted', 'submitted_at' => now(), 'first_submitted_at' => now(),
            'reference_no' => 'P8G-'.$district->id, 'answers_version' => 1,
            'answers' => Calculator::recalculate(new Definition($definition), $answers),
            'edit_window_ends_at' => now()->addDays(3),
        ]);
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
    $definition = p8gDefinition(true);
    $draft = p8gIn(function () use ($pastor, $definition) {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();
        $version = FormVersion::query()->create([
            'form_id' => $form->id, 'version' => (int) FormVersion::query()->where('form_id', $form->id)->max('version') + 1,
            'definition' => $definition, 'checksum' => hash('sha256', (string) json_encode($definition)),
            'cycle' => 'quarterly', 'subject_level' => 'district',
        ]);
        $period = Period::query()->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();
        $draft = SubmissionService::draft($pastor, $form, $period);
        $draft->forceFill(['form_version_id' => $version->id, 'answers' => []])->save();

        return $draft->fresh();
    });

    $save = fn (int $n) => $this->putJson("/api/v1/submissions/{$draft->id}", [
        'answers' => ['main' => ['members' => $n]], 'changed_paths' => ['main.members'],
    ], p8gH($pastor))->assertOk();
    p8gNoStore($save(10));
    p8gNoStore($save(11));
    expect(p8gReads($pastor, $draft, 'save'))->toBe(1);
});
