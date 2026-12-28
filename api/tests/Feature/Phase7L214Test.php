<?php

use App\Models\AppNotification;
use App\Models\EditRequest;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Intervention;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;

/*
 * L214.3: the remaining lists name a form by its display name beside its title (the review queue,
 * the builder's requests, the intervention and edit-request lists), and notification texts name it
 * by its display name. youth_q is the case: its paper title is youth_m's too.
 */

beforeEach(function () {
    $this->admin = $this->makeUser('it_admin');
    $this->director = $this->makeUser('departmental_director');
    $this->postToUnit($this->director, 'youth_chaplaincy_music'); // owns youth_q
    $this->youth = p7mIn(fn () => Form::query()->where('key', 'youth_q')->firstOrFail());
});

function p7mIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p7mAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** A sent youth quarterly report of Makerere this quarter. */
function p7mSent(): Submission
{
    $district = test()->district('Makerere');

    return p7mIn(function () use ($district) {
        $form = Form::query()->where('key', 'youth_q')->firstOrFail();
        $quarter = Period::query()->where('cycle', 'quarterly')->where('starts_on', '<=', now()->toDateString())->orderByDesc('starts_on')->firstOrFail();

        return Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => $quarter->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => 'submitted', 'is_late' => false, 'submitted_at' => now(), 'reference_no' => 'CUC-L214-0001',
        ]);
    });
}

test('youth_q lists under a display name that is not its paper title', function () {
    expect($this->youth->display_name)->not->toBeNull()
        ->and($this->youth->displayName())->not->toBe($this->youth->name);
});

test('the review queue, the review and the request lists carry the display name beside the name; the review request names it in its notification (L214.3)', function () {
    $form = $this->youth;
    $request = $this->postJson('/api/v1/form-requests', [
        'kind' => 'change', 'unit_key' => 'youth_chaplaincy_music', 'form_key' => 'youth_q', 'title' => 'One more row', 'details' => 'See the paper.',
    ], p7mAs($this->director))->assertCreated()->json('request');
    expect($request['form'])->toBe(['key' => 'youth_q', 'name' => $form->name, 'display_name' => $form->displayName()]);

    // GET /form-requests (the unit) and GET /design/requests (the IT admin): Request.form.
    $mine = collect($this->getJson('/api/v1/form-requests', p7mAs($this->director))->assertOk()->json('data'))->firstWhere('id', $request['id']);
    $theirs = collect($this->getJson('/api/v1/design/requests', p7mAs($this->admin))->assertOk()->json('data'))->firstWhere('id', $request['id']);
    expect($mine['form'])->toBe($request['form'])->and($theirs['form'])->toBe($request['form']);

    // A draft in review, as the builder sends it.
    $definition = $this->getJson('/api/v1/design/forms/youth_q', p7mAs($this->admin))->assertOk()
        ->assertJsonPath('name', $form->name)->assertJsonPath('display_name', $form->displayName())->json('published.definition');
    $definition['sections'][0]['rows'][0]['label']['en'] = 'In review (L214)';
    $this->putJson('/api/v1/design/forms/youth_q/draft', ['definition' => $definition], p7mAs($this->admin))->assertOk();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p7mAs($this->admin))->assertOk();
    $version = p7mIn(fn () => Form::query()->where('key', 'youth_q')->firstOrFail()->draftVersion());
    expect($version->state)->toBe(FormVersion::STATE_IN_REVIEW);

    // GET /form-reviews: form {key, name, display_name}.
    $row = collect($this->getJson('/api/v1/form-reviews', p7mAs($this->director))->assertOk()->json('data'))->firstWhere('version_id', $version->id);
    expect($row['form'])->toBe(['key' => 'youth_q', 'name' => $form->name, 'display_name' => $form->displayName()]);

    // GET /form-reviews/{id}: the Summary carries it beside name.
    $review = $this->getJson("/api/v1/form-reviews/{$version->id}", p7mAs($this->director))->assertOk();
    expect($review->json('form.name'))->toBe($form->name)->and($review->json('form.display_name'))->toBe($form->displayName());

    // The notification text: the display name fills :form, never the shared paper title alone.
    $note = AppNotification::withoutGlobalScope('conference')->where('type', 'form_review_requested')->where('user_id', $this->director->id)->sole();
    expect($note->title)->toBe('Please review '.$form->displayName())
        ->and($note->body)->toBe("Version {$version->version} of {$form->displayName()} is ready for your approval.")
        ->and($note->title)->toBe(__('cuc.notifications.form_review_requested.title', ['form' => $form->displayName()]));
});

test('the report index, the intervention answers and the edit-request list carry the display name beside the title (L214.3)', function () {
    $form = $this->youth;
    $sent = p7mSent();

    // GET /admin/report-index: form {key, name, display_name}.
    $index = collect($this->getJson('/api/v1/admin/report-index?reference=CUC-L214-0001', p7mAs($this->admin))->assertOk()->json('data'));
    expect($index->sole()['form'])->toBe(['key' => 'youth_q', 'name' => $form->name, 'display_name' => $form->displayName()]);

    // POST /interventions and GET /interventions: submission.form (the title) and submission.form_display_name.
    $made = $this->postJson('/api/v1/interventions', ['submission_id' => $sent->id, 'reason' => 'Totals look wrong (L214)'], p7mAs($this->admin))
        ->assertCreated()->json('intervention');
    expect($made['submission']['form'])->toBe($form->name)->and($made['submission']['form_display_name'])->toBe($form->displayName());
    $listed = collect($this->getJson('/api/v1/interventions', p7mAs($this->admin))->assertOk()->json('data'))->firstWhere('id', $made['id']);
    expect($listed['submission']['form_display_name'])->toBe($form->displayName());
    // Its notification names the form by the display name too.
    $notes = AppNotification::withoutGlobalScope('conference')->where('type', 'intervention_requested')->where('data->intervention_id', $made['id'])->get();
    expect($notes->every(fn (AppNotification $n) => $n->title === 'Technical access requested: '.$form->displayName()))->toBeTrue();

    // GET /interventions/{id}/report, once approved: submission.form {id, key, name, display_name}.
    p7mIn(fn () => Intervention::query()->whereKey($made['id'])->update(['status' => 'approved', 'decided_at' => now(), 'expires_at' => now()->addHours(2)]));
    $report = $this->getJson("/api/v1/interventions/{$made['id']}/report", p7mAs($this->admin))->assertOk()->json('submission.form');
    expect($report)->toBe(['id' => $form->id, 'key' => 'youth_q', 'name' => $form->name, 'display_name' => $form->displayName()]);

    // GET /admin/edit-requests: form (the title) and form_display_name.
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    p7mIn(fn () => EditRequest::query()->create([
        'conference_id' => $sent->conference_id, 'submission_id' => $sent->id, 'requested_by' => $pastor->id, 'reason' => 'A wrong figure', 'status' => 'pending',
    ]));
    $edit = collect($this->getJson('/api/v1/admin/edit-requests?status=pending', p7mAs($this->admin))->assertOk()->json('data'))->sole();
    expect($edit['form'])->toBe($form->name)->and($edit['form_display_name'])->toBe($form->displayName());
});
