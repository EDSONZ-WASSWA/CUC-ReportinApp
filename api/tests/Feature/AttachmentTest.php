<?php

use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->makeDraft = function (string $districtName): array {
        $district = $this->district($districtName);
        $user = $this->makeUser('district_pastor', $district);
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
            'answers' => [],
        ]);

        return [$user, $submission];
    };
});

it('uploads, downloads and deletes an attachment within scope', function () {
    Storage::fake('local');
    [$pastor, $submission] = ($this->makeDraft)('Makerere');

    $upload = $this->post("/api/v1/submissions/{$submission->id}/attachments", [
        'file' => UploadedFile::fake()->image('page.jpg', 800, 600),
        'field_key' => 'stamped_page',
    ], $this->tokenHeaders($pastor));
    $upload->assertCreated();
    $id = $upload->json('attachment.id');
    expect($upload->json('attachment.checksum'))->toHaveLength(64);

    $this->get("/api/v1/attachments/{$id}", $this->tokenHeaders($pastor))->assertOk();
    $this->delete("/api/v1/attachments/{$id}", [], $this->tokenHeaders($pastor))->assertOk();
    $this->get("/api/v1/attachments/{$id}", $this->tokenHeaders($pastor))->assertNotFound();
});

it('rejects disallowed types and oversize files', function () {
    Storage::fake('local');
    [$pastor, $submission] = ($this->makeDraft)('Makerere');

    $this->post("/api/v1/submissions/{$submission->id}/attachments", [
        'file' => UploadedFile::fake()->create('evil.php', 10, 'application/x-php'),
        'field_key' => 'x',
    ], $this->tokenHeaders($pastor))->assertUnprocessable();

    $this->post("/api/v1/submissions/{$submission->id}/attachments", [
        'file' => UploadedFile::fake()->create('big.jpg', 6000, 'image/jpeg'),
        'field_key' => 'x',
    ], $this->tokenHeaders($pastor))->assertUnprocessable();
});

it('denies upload and download outside the data scope', function () {
    Storage::fake('local');
    [$pastor, $submission] = ($this->makeDraft)('Makerere');
    $outsider = $this->makeUser('district_pastor', $this->district('Wakiso'));

    $this->post("/api/v1/submissions/{$submission->id}/attachments", [
        'file' => UploadedFile::fake()->image('page.jpg'),
        'field_key' => 'x',
    ], $this->tokenHeaders($outsider))->assertForbidden();

    \Illuminate\Support\Facades\Auth::forgetGuards();
    $id = $this->post("/api/v1/submissions/{$submission->id}/attachments", [
        'file' => UploadedFile::fake()->image('page.jpg'),
        'field_key' => 'x',
    ], $this->tokenHeaders($pastor))->assertCreated()->json('attachment.id');

    \Illuminate\Support\Facades\Auth::forgetGuards();
    $this->get("/api/v1/attachments/{$id}", $this->tokenHeaders($outsider))->assertForbidden();
});

it('blocks attachments once the report is submitted', function () {
    Storage::fake('local');
    [$pastor, $submission] = ($this->makeDraft)('Makerere');
    $submission->update(['status' => 'submitted']);

    $this->post("/api/v1/submissions/{$submission->id}/attachments", [
        'file' => UploadedFile::fake()->image('page.jpg'),
        'field_key' => 'x',
    ], $this->tokenHeaders($pastor))->assertUnprocessable();
});
