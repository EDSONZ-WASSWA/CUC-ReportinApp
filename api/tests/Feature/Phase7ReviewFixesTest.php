<?php

use App\Exceptions\AppException;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Services\SubmissionService;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * Phase 7 API review fixes (L211): a save re-checked once the report is locked (L211.2).
 */

test('a save whose report was sent while it waited for the lock answers report_sent and writes nothing (L211.2)', function () {
    $this->onDate(TestCase::BEFORE_2027);
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $headers = $this->tokenHeaders($pastor);
    $form = Form::withoutGlobalScope('conference')->where('key', 'sabbath_school_q')->firstOrFail();
    $period = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('starts_on', '<=', now()->toDateString())
        ->orderByDesc('starts_on')->firstOrFail();

    $id = $this->postJson("/api/v1/forms/{$form->key}/periods/{$period->id}/draft", [], $headers)->assertOk()->json('submission.id');
    $this->putJson("/api/v1/submissions/{$id}", ['answers' => ['a' => ['a1' => 2]], 'changed_paths' => ['a.a1']], $headers)->assertOk();

    // The save read the report as a draft; it is sent before the save gets the row.
    $stale = Submission::withoutGlobalScope('conference')->findOrFail($id);
    expect($stale->status)->toBe('draft');
    DB::table('submissions')->where('id', $id)->update(['status' => 'submitted']);
    $before = DB::table('submissions')->where('id', $id)->first(['answers', 'answers_version', 'updated_at']);
    $edits = DB::table('draft_field_edits')->where('submission_id', $id)->count();

    $caught = null;
    try {
        app(CurrentConference::class)->within($this->cuc()->id,
            fn () => SubmissionService::saveDraft($stale, ['a' => ['a1' => 9]], null, $pastor, ['a.a1'], (int) $before->answers_version));
    } catch (AppException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull()
        ->and($caught->status)->toBe(422)
        ->and($caught->errorCode)->toBe('report_sent')
        ->and($caught->getMessage())->toBe(__('cuc.errors.report_sent'));
    $after = DB::table('submissions')->where('id', $id)->first(['answers', 'answers_version', 'updated_at', 'status']);
    expect($after->answers)->toBe($before->answers)
        ->and((int) $after->answers_version)->toBe((int) $before->answers_version)
        ->and($after->updated_at)->toBe($before->updated_at)
        ->and($after->status)->toBe('submitted')
        ->and(DB::table('draft_field_edits')->where('submission_id', $id)->count())->toBe($edits);

    // The same save through the API (the PUT and the queue) answers the same code.
    $this->putJson("/api/v1/submissions/{$id}", ['answers' => ['a' => ['a1' => 9]], 'changed_paths' => ['a.a1']], $headers)
        ->assertStatus(422)->assertJsonPath('error.code', 'report_sent');
});
