<?php

use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;

function periodFor(Form $form): Period
{
    return Period::withoutGlobalScope('conference')
        ->where('cycle', $form->cycle)
        ->where('starts_on', '<=', now())
        ->orderByDesc('starts_on')
        ->firstOrFail();
}

/** A submitted submission with a recognisable marker value in the first fillable field. */
function exportSubmission(Form $form, User $user, int $districtId, int $zoneId): Submission
{
    $definition = $form->versions()->withoutGlobalScope('conference')
        ->where('id', $form->current_version_id)->firstOrFail()->definition;
    $answers = [];
    foreach ($definition['sections'] ?? [] as $section) {
        foreach (($section['fields'] ?? $section['items'] ?? $section['rows'] ?? []) as $f) {
            if (($f['type'] ?? null) === 'text' && empty($f['calc']) && empty($f['read_only'])) {
                $answers[$section['key']][$f['key']] = 'MARKER-7';
                break 2;
            }
            if (($f['type'] ?? null) === 'integer' && empty($f['calc']) && empty($f['read_only'])) {
                $answers[$section['key']][$f['key']] = 4242;
                break 2;
            }
        }
    }
    // For grid layouts plant a value in the first row of the first grid section.
    foreach ($definition['sections'] ?? [] as $section) {
        if (in_array($section['layout'], ['matrix', 'table'], true) && isset($section['rows'][0], $section['columns'][0])) {
            $rowKey = $section['rows'][0]['key'];
            if (! is_array($answers[$section['key']][$rowKey] ?? null)) {
                $answers[$section['key']][$rowKey] = [];
            }
            $answers[$section['key']][$rowKey][$section['columns'][0]['key']] = 4242;
            break;
        }
        if ($section['layout'] === 'repeating_table' && ! isset($answers[$section['key']])) {
            $answers[$section['key']] = [[$section['columns'][0]['key'] ?? 'x' => 'MARKER-7']];
            break;
        }
    }

    $subjectLevel = $definition['subject_level'] ?? 'district';

    return Submission::withoutGlobalScope('conference')->create([
        'conference_id' => $form->conference_id,
        'form_id' => $form->id,
        'form_version_id' => $form->current_version_id,
        'period_id' => periodFor($form)->id,
        'subject_type' => $subjectLevel,
        'district_id' => $subjectLevel === 'district' ? $districtId : null,
        'zone_id' => $subjectLevel === 'zone' ? $zoneId : $user->postings->first()?->district->zone_id ?? $zoneId,
        'status' => 'submitted',
        'answers' => $answers,
        'reference_no' => 'TEST-'.$form->key,
        'submitted_by' => $user->id,
        'submitted_at' => now(),
    ]);
}

it('produces a non-trivial PDF for every published form', function () {
    $officer = $this->makeUser('executive_secretary');
    $district = $this->district('Makerere');
    $zoneId = $district->zone_id;

    foreach (Form::withoutGlobalScope('conference')->whereNotNull('current_version_id')->get() as $form) {
        $submission = exportSubmission($form, $officer, $district->id, $zoneId);
        $response = $this->get("/api/v1/submissions/{$submission->id}/pdf", $this->tokenHeaders($officer));
        expect($response->status())->toBe(200, "form {$form->key}")
            ->and($response->headers->get('content-type'))->toContain('application/pdf')
            ->and(strlen($response->getContent()))->toBeGreaterThan(2000, "form {$form->key} pdf too small");
        $submission->forceDelete();
    }
})->group('slow');

it('exports xlsx containing the reference number and a known value', function () {
    $officer = $this->makeUser('executive_secretary');
    $district = $this->district('Makerere');
    $form = Form::withoutGlobalScope('conference')->where('key', 'district_monthly')->firstOrFail();
    $submission = exportSubmission($form, $officer, $district->id, $district->zone_id);

    $response = $this->get("/api/v1/submissions/{$submission->id}/xlsx", $this->tokenHeaders($officer));
    $response->assertOk();
    $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();
    $text = '';
    foreach ($sheet->toArray() as $row) {
        $text .= implode('|', array_filter($row)).' ';
    }
    expect($text)->toContain('TEST-district_monthly')->and($text)->toContain('4242');
});

it('refuses export for an out-of-scope district pastor', function () {
    $officer = $this->makeUser('executive_secretary');
    $district = $this->district('Makerere');
    $form = Form::withoutGlobalScope('conference')->where('key', 'district_monthly')->firstOrFail();
    $submission = exportSubmission($form, $officer, $district->id, $district->zone_id);

    $outsider = $this->makeUser('district_pastor', $this->district('Wakiso'));
    $this->get("/api/v1/submissions/{$submission->id}/pdf", $this->tokenHeaders($outsider))->assertForbidden();
    $this->get("/api/v1/submissions/{$submission->id}/xlsx", $this->tokenHeaders($outsider))->assertForbidden();
});

it('exports the scoped submissions list as xlsx', function () {
    $officer = $this->makeUser('executive_secretary');
    $district = $this->district('Makerere');
    $form = Form::withoutGlobalScope('conference')->where('key', 'district_monthly')->firstOrFail();
    exportSubmission($form, $officer, $district->id, $district->zone_id);

    $response = $this->get('/api/v1/submissions/export.xlsx', $this->tokenHeaders($officer));
    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('spreadsheetml');
});

it('assembles the womens ministries zone rows into one sheet', function () {
    $officer = $this->makeUser('executive_secretary');
    $form = Form::withoutGlobalScope('conference')->where('key', 'womens_ministries_q')->firstOrFail();
    $period = periodFor($form);

    $response = $this->get("/api/v1/forms/womens_ministries_q/periods/{$period->id}/assembled.pdf", $this->tokenHeaders($officer));
    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');

    $xlsx = $this->get("/api/v1/forms/womens_ministries_q/periods/{$period->id}/assembled.xlsx", $this->tokenHeaders($officer));
    $xlsx->assertOk();
});
