<?php

use App\Models\Form;
use App\Models\FormVersion;
use App\Models\User;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Phase 5, L164 (R4, D2): once a published version marks a section `personal_data: "giving"`, a
 * later version that keeps the section's key, or the key of one of its fields, in a section without
 * the marker cannot go to review or be published (`giving_marker_removed`, at the section's path).
 * Removing the elements, or moving a field into another giving section, is allowed.
 */
beforeEach(function () {
    $this->admin = $this->makeUser('it_admin');
    $this->owner = $this->makeUser('departmental_director');
    $this->postToUnit($this->owner, 'youth_chaplaincy_music'); // owns youth_m
});

function p5gmAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p5gmIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p5gmDraft(): FormVersion
{
    return p5gmIn(fn () => Form::query()->where('key', 'youth_m')->firstOrFail()->draftVersion());
}

/** youth_m with a giving section `gv` (fields g1, g2) appended. */
function p5gmWithGiving(): array
{
    $definition = test()->getJson('/api/v1/design/forms/youth_m', p5gmAs(test()->admin))->assertOk()->json('published.definition');
    $definition['sections'][] = ['key' => 'gv', 'title' => ['en' => 'MEMBERS GIVING'], 'layout' => 'fields', 'personal_data' => 'giving', 'fields' => [
        ['key' => 'g1', 'type' => 'integer', 'label' => ['en' => 'Pledged']], ['key' => 'g2', 'type' => 'integer', 'label' => ['en' => 'Given']]]];

    return $definition;
}

function p5gmSave(array $definition): array
{
    return test()->putJson('/api/v1/design/forms/youth_m/draft', ['definition' => $definition], p5gmAs(test()->admin))->assertOk()->json();
}

function p5gmApprove(): void
{
    $version = p5gmDraft();
    test()->postJson("/api/v1/form-reviews/{$version->id}/approve", [
        'checksum' => $version->checksum, 'applies_to_current_period' => false,
    ], p5gmAs(test()->owner))->assertCreated();
}

/** Publish a youth_m version with the giving section, the whole review way. */
function p5gmPublishGiving(): array
{
    $definition = p5gmWithGiving();
    p5gmSave($definition);
    test()->postJson('/api/v1/design/forms/youth_m/submit-review', [], p5gmAs(test()->admin))->assertOk();
    p5gmApprove();
    test()->postJson('/api/v1/design/forms/youth_m/publish', [], p5gmAs(test()->admin))->assertOk();

    return $definition;
}

test('a draft that keeps giving elements in a section without the marker is refused at review, with the issue at the section (L164)', function () {
    $definition = p5gmPublishGiving();
    $gv = array_key_last($definition['sections']);

    // 1. The marker is turned off; the section keeps its key and its fields.
    $unmarked = $definition;
    unset($unmarked['sections'][$gv]['personal_data']);
    $saved = p5gmSave($unmarked);
    $issue = collect($saved['issues'])->firstWhere('code', 'giving_marker_removed');
    expect($issue)->toBe([
        'path' => "sections[{$gv}].personal_data", 'code' => 'giving_marker_removed',
        'message' => 'this section must keep personal_data "giving": it keeps elements of a giving section of a published version (gv, g1, g2)',
        'severity' => 'error', 'meta' => ['keys' => ['gv', 'g1', 'g2']],
    ]);
    $refused = $this->postJson('/api/v1/design/forms/youth_m/submit-review', [], p5gmAs($this->admin))
        ->assertStatus(422)->assertJsonPath('error.code', 'definition_invalid')->json('error.details');
    expect($refused)->toBe([$issue])
        ->and(p5gmDraft()->state)->toBe('draft');

    // 2. The section gets a new key and loses the marker; its fields keep theirs.
    $renamed = $definition;
    $renamed['sections'][$gv]['key'] = 'gx';
    unset($renamed['sections'][$gv]['personal_data']);
    p5gmSave($renamed);
    $this->postJson('/api/v1/design/forms/youth_m/submit-review', [], p5gmAs($this->admin))->assertStatus(422)
        ->assertJsonPath('error.details.0.code', 'giving_marker_removed')
        ->assertJsonPath('error.details.0.path', "sections[{$gv}].personal_data")
        ->assertJsonPath('error.details.0.meta.keys', ['g1', 'g2']);

    // 3. One giving field moves into a section that has no marker; the giving section stays.
    $moved = $definition;
    $moved['sections'][$gv]['fields'] = [$definition['sections'][$gv]['fields'][1]];
    $moved['sections'][] = ['key' => 'f', 'title' => ['en' => 'OTHER'], 'layout' => 'fields', 'fields' => [$definition['sections'][$gv]['fields'][0]]];
    p5gmSave($moved);
    $details = $this->postJson('/api/v1/design/forms/youth_m/submit-review', [], p5gmAs($this->admin))->assertStatus(422)->json('error.details');
    expect($details)->toHaveCount(1)
        ->and($details[0])->toMatchArray(['path' => 'sections['.($gv + 1).'].personal_data', 'code' => 'giving_marker_removed', 'meta' => ['keys' => ['g1']]]);
});

test('removing the giving elements, or moving a field into another giving section, goes to review', function () {
    $definition = p5gmPublishGiving();
    $gv = array_key_last($definition['sections']);

    // The giving section and its fields are gone.
    $removed = $definition;
    array_pop($removed['sections']);
    expect(collect(p5gmSave($removed)['issues'])->where('code', 'giving_marker_removed')->all())->toBe([]);
    $this->postJson('/api/v1/design/forms/youth_m/submit-review', [], p5gmAs($this->admin))->assertOk();
    $this->postJson('/api/v1/design/forms/youth_m/withdraw-review', [], p5gmAs($this->admin))->assertOk();

    // g1 moves into a new giving section, under another key; the marker stays on gv.
    $regrouped = $definition;
    $regrouped['sections'][$gv]['fields'] = [$definition['sections'][$gv]['fields'][1]];
    $regrouped['sections'][] = ['key' => 'gw', 'title' => ['en' => 'PLEDGES'], 'layout' => 'fields', 'personal_data' => 'giving',
        'fields' => [$definition['sections'][$gv]['fields'][0]]];
    p5gmSave($regrouped);
    $this->postJson('/api/v1/design/forms/youth_m/submit-review', [], p5gmAs($this->admin))->assertOk();
});

test('publish refuses a version in review that lost the marker, even with the owner\'s approval', function () {
    $definition = p5gmPublishGiving();
    $current = p5gmIn(fn () => Form::query()->where('key', 'youth_m')->firstOrFail()->current_version_id);
    $unmarked = $definition;
    unset($unmarked['sections'][array_key_last($unmarked['sections'])]['personal_data']);
    p5gmSave($unmarked);

    // As if it had been sent for review before this check: in review, approved by the owner.
    $draft = p5gmDraft();
    DB::table('form_versions')->where('id', $draft->id)->update([
        'state' => FormVersion::STATE_IN_REVIEW, 'review_round' => (int) $draft->review_round + 1,
        'submitted_at' => now(), 'submitted_by' => $this->admin->id, 'submitted_checksum' => $draft->checksum,
    ]);
    p5gmApprove();

    $this->postJson('/api/v1/design/forms/youth_m/publish', [], p5gmAs($this->admin))->assertStatus(422)
        ->assertJsonPath('error.code', 'definition_invalid')
        ->assertJsonPath('error.details.0.code', 'giving_marker_removed');
    expect(p5gmDraft()->state)->toBe('in_review')
        ->and(p5gmIn(fn () => Form::query()->where('key', 'youth_m')->firstOrFail()->current_version_id))->toBe($current);
});
