<?php

use App\Models\Department;
use App\Models\DepartmentUser;
use App\Models\Submission;
use Illuminate\Support\Facades\Auth;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/**
 * Spec §10: departmentals see only the district_monthly sections their department is named in;
 * officers/admin and the filler see everything.
 */
beforeEach(function () {
    $this->district = $this->district('Bunga Central');
    $this->pastor = $this->makeUser('district_pastor', $this->district);
    $this->form = \App\Models\Form::withoutGlobalScope('conference')->where('key', 'district_monthly')->firstOrFail();
    $this->period = \App\Models\Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('starts_on', '<=', now())->orderByDesc('starts_on')->firstOrFail();

    // Draft a real submission via the API so it exists in scope.
    postJson("/api/v1/forms/district_monthly/periods/{$this->period->id}/draft", [], $this->tokenHeaders($this->pastor))->assertOk();
    $this->submission = Submission::where('district_id', $this->district->id)->where('form_id', $this->form->id)->firstOrFail();
    Auth::forgetGuards();
});

function sectionKeys(array $payload): array
{
    return array_column($payload['submission']['definition']['sections'] ?? [], 'key');
}

it('shows fillers and officers every section but narrows a departmental viewer', function () {
    // Filler sees everything.
    $all = sectionKeys(getJson("/api/v1/submissions/{$this->submission->id}", $this->tokenHeaders($this->pastor))->json());
    expect(count($all))->toBeGreaterThan(10);

    // Departmental member of ministerial_family sees only sections named for it (+ everyone).
    Auth::forgetGuards();
    $dept = $this->makeUser('departmental_director');
    DepartmentUser::create([
        'conference_id' => $this->cuc()->id,
        'department_id' => Department::withoutGlobalScope('conference')->where('key', 'ministerial_family')->value('id'),
        'user_id' => $dept->id,
    ]);
    Auth::forgetGuards();
    $payload = getJson("/api/v1/submissions/{$this->submission->id}", $this->tokenHeaders($dept))->assertOk()->json();
    $keys = sectionKeys($payload);
    // a (everyone) + b (ministerial_family) + f (every_departmental)
    expect($keys)->toBe(['a', 'b', 'f']);
    expect(array_keys($payload['submission']['answers']))->each->toBeIn($keys);

    // Officer sees everything.
    Auth::forgetGuards();
    $officer = $this->makeUser('president');
    $full = sectionKeys(getJson("/api/v1/submissions/{$this->submission->id}", $this->tokenHeaders($officer))->json());
    expect($full)->toBe($all);
});

it('filters the preview payload for departmental viewers', function () {
    $dept = $this->makeUser('departmental_director');
    DepartmentUser::create([
        'conference_id' => $this->cuc()->id,
        'department_id' => Department::withoutGlobalScope('conference')->where('key', 'ministerial_family')->value('id'),
        'user_id' => $dept->id,
    ]);
    Auth::forgetGuards();
    $payload = postJson("/api/v1/submissions/{$this->submission->id}/preview", [], $this->tokenHeaders($dept))->assertOk()->json();
    expect(array_keys($payload['answers']))->each->not->toBe('n'); // officers-only section
});

it('limits the PDF export to the viewer sections', function () {
    $dept = $this->makeUser('departmental_director');
    DepartmentUser::create([
        'conference_id' => $this->cuc()->id,
        'department_id' => Department::withoutGlobalScope('conference')->where('key', 'health_ministries')->value('id'),
        'user_id' => $dept->id,
    ]);
    Auth::forgetGuards();
    $res = $this->get("/api/v1/submissions/{$this->submission->id}/pdf", $this->tokenHeaders($dept))->assertOk();
    $pdf = $res->getContent();
    expect($pdf)->toContain('%PDF')
        ->and($pdf)->not->toContain('DECLARATION AND APPROVAL'); // officers-only section N

});
