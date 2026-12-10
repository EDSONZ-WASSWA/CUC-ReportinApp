<?php

use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;

it('returns an ETag and short-circuits with 304 on If-None-Match', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $form = Form::withoutGlobalScope('conference')->where('key', 'district_monthly')->firstOrFail();
    $period = Period::withoutGlobalScope('conference')->where('cycle', $form->cycle)->firstOrFail();

    $submission = Submission::withoutGlobalScope('conference')->create([
        'conference_id' => $form->conference_id,
        'form_id' => $form->id,
        'form_version_id' => $form->current_version_id,
        'period_id' => $period->id,
        'subject_type' => 'district',
        'district_id' => $district->id,
        'status' => 'draft',
        'answers' => ['a' => ['a1' => 1]],
        'answers_version' => 3,
    ]);

    $headers = $this->tokenHeaders($pastor);
    $first = $this->get("/api/v1/submissions/{$submission->id}", $headers);
    $first->assertOk();
    $etag = $first->headers->get('ETag');
    expect($etag)->not->toBeEmpty()->and($first->json('submission.last_edit'))->toBeNull();

    $this->get("/api/v1/submissions/{$submission->id}", [...$headers, 'If-None-Match' => $etag])->assertStatus(304);

    // A changed-path save bumps the version → the old ETag no longer matches.
    $this->put("/api/v1/submissions/{$submission->id}", [
        'answers' => ['a' => ['a1' => 42]],
        'changed_paths' => ['a.a1'],
        'base_version' => 3,
    ], $headers)->assertOk();

    $second = $this->get("/api/v1/submissions/{$submission->id}", [...$headers, 'If-None-Match' => $etag]);
    $second->assertOk();
    expect($second->headers->get('ETag'))->not->toBe($etag)
        ->and($second->json('submission.last_edit.user_name'))->toBe($pastor->name);
});
