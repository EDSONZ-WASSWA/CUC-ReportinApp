<?php

use App\Models\Form;
use App\Models\Metric;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;

/** Fresh token headers after resetting the memoised sanctum guard (same quirk as WorkflowScopeTest). */
function prefsHeaders(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

it('persists language, theme and lite-look preferences on the account', function () {
    $user = $this->makeUser('district_pastor', $this->district('Makerere'));
    $headers = prefsHeaders($user);

    $this->patchJson('/api/v1/me/preferences', [
        'language' => 'lg', 'theme' => 'dark', 'lite_look' => true,
    ], $headers)->assertOk()
        ->assertJsonPath('user.language', 'lg')
        ->assertJsonPath('user.theme', 'dark')
        ->assertJsonPath('user.lite_look', true);

    // A partial patch touches only the named keys.
    $this->patchJson('/api/v1/me/preferences', ['theme' => 'system'], $headers)
        ->assertOk()
        ->assertJsonPath('user.language', 'lg')
        ->assertJsonPath('user.theme', 'system')
        ->assertJsonPath('user.lite_look', true);
});

it('rejects out-of-range preference values and anonymous callers', function () {
    $user = $this->makeUser('district_pastor', $this->district('Makerere'));
    $headers = prefsHeaders($user);

    $this->patchJson('/api/v1/me/preferences', ['language' => 'fr'], $headers)->assertStatus(422);
    $this->patchJson('/api/v1/me/preferences', ['theme' => 'neon'], $headers)->assertStatus(422);
    // Reset the memoised sanctum guard so this request really is anonymous.
    Auth::forgetGuards();
    $this->patchJson('/api/v1/me/preferences', ['language' => 'en'])->assertStatus(401);
});

it('searches submissions by reference, district and form name inside the caller scope', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $outsider = $this->makeUser('district_pastor', $this->district('Masaka'));

    $form = Form::withoutGlobalScope('conference')->where('key', 'district_monthly')->firstOrFail();
    $period = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')
        ->orderByDesc('year')->orderByDesc('number')->get()
        ->first(fn (Period $p) => $p->starts_on->isPast())
        ?? Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->firstOrFail();

    $headers = prefsHeaders($pastor);
    $id = $this->postJson("/api/v1/forms/{$form->key}/periods/{$period->id}/draft", [], $headers)->json('submission.id');
    Submission::withoutGlobalScope('conference')->findOrFail($id)->update(['reference_no' => 'CUC-DM-2026-0007']);

    // Reference number match.
    $hit = $this->getJson('/api/v1/search?q=CUC-DM-2026', $headers)->assertOk();
    expect(collect($hit->json('data'))->pluck('id')->all())->toContain($id);

    // District name match.
    $hit = $this->getJson('/api/v1/search?q=Makerere', $headers)->assertOk();
    expect(collect($hit->json('data'))->pluck('id')->all())->toContain($id);

    // Two characters is the floor; one is a validation error.
    $this->getJson('/api/v1/search?q=M', $headers)->assertStatus(422);

    // A pastor posted elsewhere sees nothing of Makerere's reports.
    $miss = $this->getJson('/api/v1/search?q=CUC-DM-2026', prefsHeaders($outsider))->assertOk();
    expect(collect($miss->json('data'))->pluck('id')->all())->not->toContain($id);
});

it('feeds the dashboard membership trend from metrics, oldest period first', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $cuc = $this->cuc();

    $form = Form::withoutGlobalScope('conference')->where('key', 'secretary_stats_q')->firstOrFail();
    $periods = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')
        ->orderByDesc('year')->orderByDesc('number')->limit(2)->get();
    expect($periods)->toHaveCount(2);

    // Metric rows hang off a submission (FK); a draft shell is enough for the figures.
    $submission = app(CurrentConference::class)->within($cuc->id, fn () => Submission::query()->create([
        'form_id' => $form->id,
        'form_version_id' => $form->current_version_id,
        'period_id' => $periods->first()->id,
        'subject_type' => 'district',
        'district_id' => $district->id,
        'status' => 'submitted',
    ]));

    app(CurrentConference::class)->within($cuc->id, function () use ($submission, $form, $periods, $district) {
        foreach ([$periods->last()->id => 100, $periods->first()->id => 170] as $periodId => $value) {
            Metric::query()->create([
                'submission_id' => $submission->id,
                'form_id' => $form->id,
                'period_id' => $periodId,
                'district_id' => $district->id,
                'field_key' => 'stats.6',
                'row_key' => '_totals',
                'value_num' => $value,
            ]);
        }
    });

    $trend = collect($this->getJson('/api/v1/dashboard', prefsHeaders($pastor))->assertOk()->json('membership_trend'));
    expect($trend->pluck('period_id')->all())->toBe([$periods->last()->id, $periods->first()->id])
        ->and($trend->pluck('value')->map(fn ($v) => (float) $v)->all())->toBe([100.0, 170.0]);
});
