<?php

use App\Forms\Calculator;
use App\Forms\Definition;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Church;
use App\Models\District;
use App\Models\EditRequest;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\SubmissionChange;
use App\Models\SubmissionRevision;
use App\Models\User;
use App\Services\SubmissionService;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;

/*
 * L182: "Save changes" on a sent report first asks what the edit would do (`dry_run`): the same
 * merge, recalculation, completeness and checks, with nothing saved. A send or an edit refused for
 * warnings lists every warning not ticked. The Sabbath School membership check (ss-b-total) warns
 * when section B differs from the district's statistics by more than a quarter.
 */

function p6eH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p6eIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p6eQ4(): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();
}

function p6eAnswers(): array
{
    $answers = [
        'head' => ['coordinator_name' => 'Jane Nansubuga', 'coordinator_contact' => '0772000111'],
        'a' => ['a1' => 2, 'a2' => 1, 'a3' => 5, 'a5' => 3, 'a6' => 4, 'a7' => 5],
        'j' => ['j1' => 8, 'j2' => 5, 'j3' => 10, 'j4' => 6],
        'h' => ['h1' => 0, 'h2' => 0, 'h3' => 0, 'h4' => 0],
        'l' => ['l_declaration' => true, 'l_leader_name' => 'Test Pastor'],
    ];
    foreach (['b' => 9, 'c' => 9, 'd' => 7, 'e' => 8, 'f' => 6, 'g' => 7, 'i' => 6] as $section => $count) {
        for ($n = 1; $n <= $count; $n++) {
            $answers[$section]["{$section}{$n}"] = 0;
        }
    }

    return $answers;
}

/** The pastor's Sabbath School report of Q4 2026, saved (and sent unless $send is false). */
function p6eReport(User $pastor, bool $send = true): Submission
{
    return p6eIn(function () use ($pastor, $send) {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();
        $draft = SubmissionService::draft($pastor, $form, p6eQ4());
        SubmissionService::saveDraft($draft, p6eAnswers(), [], $pastor);

        return $send ? SubmissionService::submit($draft->refresh(), $pastor) : $draft->refresh();
    });
}

/** The district's statistics of Q4 2026: 100 members, so a section B of 0 to 75 warns. */
function p6eStats(District $district): void
{
    p6eIn(function () use ($district) {
        $church = Church::query()->create(['district_id' => $district->id, 'name' => 'Dry Run Church', 'type' => 'organised']);
        $form = Form::query()->where('key', 'secretary_stats_q')->firstOrFail();
        $definition = new Definition($form->currentVersion->definition);
        $answers = Calculator::recalculate($definition, ['stats' => ['church_'.$church->id => ['_church_id' => $church->id,
            '3a' => 0, '3b' => 0, '3c' => 100, '4a' => 0, '4b' => 0, '4c' => 0, '4d' => 0,
            '5a' => 0, '5b' => 0, '5c' => 0, '5d' => 0, '5e' => 0, '16a' => 0, '16b' => 0]], 'decl' => ['declaration' => true]]);
        $stats = Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => p6eQ4()->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => 'submitted', 'submitted_at' => now(), 'reference_no' => 'P6E-STATS', 'answers' => $answers,
        ]);
        SubmissionService::writeMetrics($stats, $definition, $answers);
    });
}

test('a dry run answers what an edit would change and find, and saves nothing (L182)', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $sent = p6eReport($pastor);
    p6eStats($district);
    $counts = fn () => p6eIn(fn () => [
        'revisions' => SubmissionRevision::query()->where('submission_id', $sent->id)->count(),
        'changes' => SubmissionChange::query()->where('submission_id', $sent->id)->count(),
        'audit' => AuditLog::withoutGlobalScopes()->where('action', 'submission.edit')->count(),
        'notices' => AppNotification::withoutGlobalScope('conference')->where('type', 'report_edited')->count(),
    ]);
    $before = $counts();
    $stored = $sent->fresh();
    $url = "/api/v1/submissions/{$sent->id}/edits";

    $res = $this->postJson($url, ['answers' => ['b' => ['b1' => 5]], 'changed_paths' => ['b.b1'], 'dry_run' => true], p6eH($pastor))->assertOk();
    $changes = collect($res->json('changes'))->keyBy('path');
    expect(array_keys($res->json()))->toBe(['missing', 'errors', 'warnings', 'changes', 'hidden'])
        // L196: the pastor sees every section, so nothing is hidden.
        ->and($res->json('hidden'))->toBe(['missing' => 0, 'errors' => 0, 'warnings' => 0])
        ->and($res->json('missing'))->toBe([])
        ->and($res->json('errors'))->toBe([])
        ->and(collect($res->json('warnings'))->pluck('id')->all())->toBe(['ss-b-total'])
        ->and($res->json('warnings.0.message'))->toBeString()->not->toBe('')
        // The named change and the total the server derives from it.
        ->and($changes['b.b1'])->toMatchArray(['old' => 0, 'new' => 5])
        ->and($changes['b.b_total'])->toMatchArray(['old' => 0, 'new' => 5]);

    // Nothing saved, recorded or told.
    $after = $sent->fresh();
    expect($after->answers)->toEqual($stored->answers)
        ->and($after->answers_version)->toBe($stored->answers_version)
        ->and($after->edit_count)->toBe(0)
        ->and($after->last_edited_at)->toBeNull()
        ->and($counts())->toBe($before);

    // A required answer emptied is named, not refused.
    $missing = $this->postJson($url, ['answers' => ['a' => ['a1' => null]], 'changed_paths' => ['a.a1'], 'dry_run' => true], p6eH($pastor))
        ->assertOk()->json('missing');
    expect($missing)->toContain('a1');

    // The real edit: refused while the warning is not ticked, with every warning listed; saved once it is.
    $edit = ['answers' => ['b' => ['b1' => 5]], 'changed_paths' => ['b.b1']];
    $refused = $this->postJson($url, $edit, p6eH($pastor))->assertStatus(422)
        ->assertJsonPath('error.code', 'warnings_unacknowledged')
        ->assertJsonPath('error.details.warnings.0.id', 'ss-b-total')
        ->json('error');
    expect($refused['details']['warnings'])->toHaveCount(1)
        ->and($refused['details']['warning'])->toBe($refused['details']['warnings'][0]['message'])
        ->and($refused['message'])->toContain($refused['details']['warning']);
    $this->postJson($url, $edit + ['acknowledged_warnings' => ['ss-b-total']], p6eH($pastor))->assertOk();
    expect($sent->fresh()->edit_count)->toBe(1);
});

test('a dry run keeps the edit rights and the window, and a live grant opens it (L182, L184)', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $other = $this->makeUser('district_pastor', $this->district('Masaka'));
    $sent = p6eReport($pastor);
    $url = "/api/v1/submissions/{$sent->id}/edits";
    $dry = ['answers' => ['a' => ['a1' => 7]], 'changed_paths' => ['a.a1'], 'dry_run' => true];

    $this->postJson($url, $dry, p6eH($other))->assertForbidden();
    $sent->forceFill(['edit_window_ends_at' => now()->subMinute()])->save();
    $this->postJson($url, $dry, p6eH($pastor))->assertStatus(422)->assertJsonPath('error.code', 'edit_window_closed');

    p6eIn(fn () => EditRequest::query()->create(['submission_id' => $sent->id, 'requested_by' => $pastor->id, 'reason' => 'A1 is wrong',
        'status' => 'granted', 'decided_at' => now(), 'grant_ends_at' => now()->addHour()]));
    $this->postJson($url, $dry, p6eH($pastor))->assertOk()->assertJsonPath('changes.0', ['path' => 'a.a1', 'old' => 2, 'new' => 7]);
    $row = collect($this->getJson('/api/v1/submissions', p6eH($pastor))->assertOk()->json('data'))->firstWhere('id', $sent->id);
    expect($row['can']['edit'])->toBeTrue()
        ->and($row['edit_request']['status'])->toBe('granted');
});

test('a send refused for warnings lists every warning not ticked (L182)', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    p6eStats($district);
    $draft = p6eReport($pastor, send: false);

    $error = $this->postJson("/api/v1/submissions/{$draft->id}/submit", [], p6eH($pastor))->assertStatus(422)->json('error');
    expect($error['code'])->toBe('warnings_unacknowledged')
        ->and(collect($error['details']['warnings'])->pluck('id')->all())->toBe(['ss-b-total'])
        ->and($error['details']['warning'])->toBe($error['details']['warnings'][0]['message'])
        ->and($error['details']['field'])->toBe('answers');
    $this->postJson("/api/v1/submissions/{$draft->id}/submit", ['acknowledged_warnings' => ['ss-b-total']], p6eH($pastor))
        ->assertOk()->assertJsonPath('submission.status', 'submitted');
});
