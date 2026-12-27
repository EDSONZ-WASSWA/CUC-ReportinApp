<?php

use App\Exceptions\AppException;
use App\Models\AppNotification;
use App\Models\Department;
use App\Models\Form;
use App\Models\FormHomeStat;
use App\Models\FormRequest;
use App\Models\FormVersion;
use App\Models\FormVersionApproval;
use App\Models\Period;
use App\Models\User;
use App\Services\Forms\FormRequests;
use App\Services\Forms\FormReviewFlow;
use App\Support\CurrentConference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 5, B3 and B4 (D45, L141-L143, L148, L152, L159): a draft saves on the structural checks,
 * goes to review, is approved by its owner bound to its checksum, and only then is published.
 */
beforeEach(function () {
    $this->admin = $this->makeUser('it_admin');
    // These tests start from forms with no Home statistics; the seeded proposal (L198) is tested in Phase7HomeTest.
    FormHomeStat::withoutGlobalScope('conference')->withTrashed()->forceDelete();
    $this->owner = $this->makeUser('departmental_director');
    $this->postToUnit($this->owner, 'youth_chaplaincy_music'); // owns youth_q and youth_m
});

/** Headers for the user, with the guards forgotten so each call signs in afresh. */
function p5lcAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p5lcIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p5lcDefinition(string $key = 'youth_q'): array
{
    return test()->getJson("/api/v1/design/forms/{$key}", p5lcAs(test()->admin))->assertOk()->json('published.definition');
}

/** Save an edited copy of the published definition as the draft. */
function p5lcSaveEdited(string $label = 'Edited in the builder', string $key = 'youth_q'): array
{
    $definition = p5lcDefinition($key);
    $definition['sections'][0]['rows'][0]['label']['en'] = $label;

    return test()->putJson("/api/v1/design/forms/{$key}/draft", ['definition' => $definition], p5lcAs(test()->admin))->assertOk()->json();
}

function p5lcVersion(string $key = 'youth_q'): FormVersion
{
    return p5lcIn(fn () => Form::query()->where('key', $key)->firstOrFail()->draftVersion());
}

function p5lcApprove(bool $currentPeriod = false, string $key = 'youth_q', ?User $by = null): array
{
    $version = p5lcVersion($key);

    return test()->postJson("/api/v1/form-reviews/{$version->id}/approve", [
        'checksum' => $version->checksum, 'applies_to_current_period' => $currentPeriod,
    ], p5lcAs($by ?? test()->owner))->assertCreated()->json('approval');
}

function p5lcCurrent(string $cycle): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', $cycle)
        ->where('starts_on', '<=', now()->toDateString())->orderByDesc('starts_on')->firstOrFail();
}

function p5lcNext(string $cycle): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', $cycle)
        ->where('starts_on', '>', now()->toDateString())->orderBy('starts_on')->firstOrFail();
}

test('draft, review, approval and publish: the whole way, with the requests and the owner told', function () {
    $saved = p5lcSaveEdited();
    expect($saved['state'])->toBe('draft')
        ->and($saved['issues'])->toBeArray()
        ->and(collect($saved['issues'])->where('severity', 'error')->all())->toBe([]);

    $submitted = $this->postJson('/api/v1/design/forms/youth_q/submit-review', ['note' => 'Label fix'], p5lcAs($this->admin))
        ->assertOk()->assertJsonPath('state', 'in_review')->json();
    expect($submitted['checksum'])->toBe($saved['checksum'])
        ->and(AppNotification::withoutGlobalScope('conference')->where('user_id', $this->owner->id)->where('type', 'form_review_requested')->exists())->toBeTrue();

    $list = $this->getJson('/api/v1/form-reviews', p5lcAs($this->owner))->assertOk()->json('data');
    expect(collect($list)->pluck('form.key')->all())->toContain('youth_q');
    $review = $this->getJson('/api/v1/form-reviews/'.p5lcVersion()->id, p5lcAs($this->owner))->assertOk()->json();
    expect(collect($review['diff'])->pluck('path')->all())->toContain('sections[a].rows[a1].label.en')
        ->and($review['previous_definition'])->not->toBeNull()
        ->and($review['impact']['first_version'])->toBeFalse();

    $approval = p5lcApprove();
    expect($approval['decision'])->toBe('approved')->and($approval['current'])->toBeTrue()
        ->and(AppNotification::withoutGlobalScope('conference')->where('user_id', $this->admin->id)->where('type', 'form_review_decided')->exists())->toBeTrue();
    $this->getJson('/api/v1/design/forms', p5lcAs($this->admin))->assertOk()
        ->assertJsonFragment(['key' => 'youth_q', 'state' => 'in_review', 'can_publish' => true]);

    $published = $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertOk()->json();
    $next = p5lcNext('quarterly');
    expect($published['applies_from'])->toBe($next->starts_on->toDateString())
        ->and($published['applies_to']['id'])->toBe($next->id)
        ->and($published['applies_to_current_period'])->toBeFalse()
        ->and($published['moved_drafts'])->toBe(0);
    $version = p5lcIn(fn () => Form::query()->where('key', 'youth_q')->firstOrFail()->currentVersion);
    expect($version->state)->toBe('published')->and($version->version)->toBe($published['version'])
        ->and(p5lcIn(fn () => Form::query()->where('key', 'youth_q')->firstOrFail()->draftVersion()))->toBeNull();
});

test('asking for changes sends the version back to draft, and a new approval is needed', function () {
    p5lcSaveEdited();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    $version = p5lcVersion();

    $this->postJson("/api/v1/form-reviews/{$version->id}/request-changes", [], p5lcAs($this->owner))->assertStatus(422);
    $this->postJson("/api/v1/form-reviews/{$version->id}/request-changes", ['note' => 'Use the paper wording'], p5lcAs($this->owner))
        ->assertCreated()->assertJsonPath('approval.decision', 'changes_requested');
    expect(p5lcVersion()->state)->toBe('draft');

    // Back in draft: the IT admin edits again; publishing without a new approval is refused.
    p5lcSaveEdited('Paper wording');
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'not_approved');
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'not_approved');
    p5lcApprove();
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertOk();

    expect(DB::table('form_version_approvals')->where('form_version_id', $version->id)->pluck('decision')->all())
        ->toBe([FormVersionApproval::CHANGES_REQUESTED, FormVersionApproval::APPROVED]);
});

test('withdraw, save in review, discard in review and the other refusals', function () {
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertStatus(422)->assertJsonPath('error.code', 'no_draft');
    $this->postJson('/api/v1/design/forms/youth_q/withdraw-review', [], p5lcAs($this->admin))->assertStatus(422)->assertJsonPath('error.code', 'no_draft');
    p5lcSaveEdited();
    $this->postJson('/api/v1/design/forms/youth_q/withdraw-review', [], p5lcAs($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'not_in_review');
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'draft_in_review');

    $definition = p5lcDefinition();
    $this->putJson('/api/v1/design/forms/youth_q/draft', ['definition' => $definition], p5lcAs($this->admin))
        ->assertStatus(409)->assertJsonPath('error.code', 'draft_in_review');
    $this->deleteJson('/api/v1/design/forms/youth_q/draft', [], p5lcAs($this->admin))
        ->assertStatus(409)->assertJsonPath('error.code', 'draft_in_review');

    $this->postJson('/api/v1/design/forms/youth_q/withdraw-review', [], p5lcAs($this->admin))->assertOk()->assertJsonPath('state', 'draft');
    $this->putJson('/api/v1/design/forms/youth_q/draft', ['definition' => $definition], p5lcAs($this->admin))->assertOk();
    $this->deleteJson('/api/v1/design/forms/youth_q/draft', [], p5lcAs($this->admin))->assertOk();
});

test('an approval binds the checksum: an old checksum is stale, and a change after approval needs a new one', function () {
    p5lcSaveEdited();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    $version = p5lcVersion();
    $this->postJson("/api/v1/form-reviews/{$version->id}/approve", [
        'checksum' => str_repeat('0', 64), 'applies_to_current_period' => false,
    ], p5lcAs($this->owner))->assertStatus(409)->assertJsonPath('error.code', 'approval_stale');
    p5lcApprove();

    // Withdrawn, changed and sent back: the approval on file no longer matches.
    $this->postJson('/api/v1/design/forms/youth_q/withdraw-review', [], p5lcAs($this->admin))->assertOk();
    p5lcSaveEdited('Changed after approval');
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    $this->getJson('/api/v1/design/forms', p5lcAs($this->admin))->assertJsonFragment(['key' => 'youth_q', 'can_publish' => false]);
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'approval_stale');
});

test('submit for review runs the strict and review checks; a save keeps a half-built draft (L143)', function () {
    $definition = p5lcDefinition();
    $definition['sections'][0]['rows'][0]['label'] = ['en' => ''];
    $definition['sections'][0]['rows'][0]['calc'] = '$nowhere + 1';
    $definition['owner_department'] = 'nobody';
    $saved = $this->putJson('/api/v1/design/forms/youth_q/draft', ['definition' => $definition], p5lcAs($this->admin))->assertOk()->json();
    expect(collect($saved['issues'])->pluck('code')->unique()->sort()->values()->all())
        ->toContain('missing_label', 'unknown_reference', 'unknown_owner')
        ->and(collect($saved['issues'])->firstWhere('code', 'unknown_reference')['meta'])->toBe(['ref' => 'nowhere']);

    $response = $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))
        ->assertStatus(422)->assertJsonPath('error.code', 'definition_invalid');
    expect(collect($response->json('error.details'))->pluck('code')->all())->toContain('missing_label', 'unknown_reference', 'unknown_owner')
        ->and(collect($response->json('error.details'))->pluck('severity')->unique()->all())->toBe(['error'])
        ->and(p5lcVersion()->state)->toBe('draft');

    // A structural problem still blocks the save itself.
    $definition['sections'][0]['rows'][0]['calc'] = 'sum(';
    $this->putJson('/api/v1/design/forms/youth_q/draft', ['definition' => $definition], p5lcAs($this->admin))
        ->assertStatus(422)->assertJsonPath('error.code', 'definition_invalid');
});

test('the owner may let a later version apply to the current period (D45)', function () {
    p5lcSaveEdited();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    p5lcApprove(true);
    $published = $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertOk()->json();
    $current = p5lcCurrent('quarterly');

    expect($published['applies_to_current_period'])->toBeTrue()
        ->and($published['applies_from'])->toBe($current->starts_on->toDateString())
        ->and($published['applies_to']['id'])->toBe($current->id)
        ->and(p5lcIn(fn () => Form::query()->where('key', 'youth_q')->firstOrFail()->versionForPeriod($current))->version)->toBe($published['version']);
});

test('the impact counts the current period\'s drafts, returned and sent reports of the version\'s cycle', function () {
    $current = p5lcCurrent('quarterly');
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $this->postJson("/api/v1/forms/youth_q/periods/{$current->id}/draft", [], p5lcAs($pastor))->assertOk();

    $this->getJson('/api/v1/design/forms/youth_q/impact', p5lcAs($this->admin))->assertStatus(422)->assertJsonPath('error.code', 'no_draft');
    p5lcSaveEdited();
    $impact = $this->getJson('/api/v1/design/forms/youth_q/impact', p5lcAs($this->admin))->assertOk()->json();

    expect($impact['first_version'])->toBeFalse()
        ->and($impact['current_period']['id'])->toBe($current->id)
        ->and($impact['next_period']['id'])->toBe(p5lcNext('quarterly')->id)
        ->and($impact['choices']['next_period'])->toBe(['drafts_moved' => 0, 'drafts_stay' => 1, 'reports_unchanged' => 0])
        ->and($impact['choices']['current_period'])->toBe(['drafts_moved' => 1, 'returned_stay' => 0, 'reports_unchanged' => 0]);
    $this->getJson('/api/v1/design/forms/youth_q/impact?version=999', p5lcAs($this->admin))->assertNotFound();
});

test('a new form needs a new-form request; its first version applies from the start (L142, L159)', function () {
    $unit = p5lcIn(fn () => Department::query()->where('key', 'youth_chaplaincy_music')->firstOrFail());
    $this->postJson('/api/v1/design/forms', [
        'key' => 'p5_new_q', 'title' => 'NEW QUARTERLY REPORT', 'cycle' => 'quarterly', 'subject_level' => 'district',
        'owner_department' => 'youth_chaplaincy_music', 'template' => 'starter_departmental_q',
    ], p5lcAs($this->admin))->assertCreated()->assertJsonPath('state', 'draft');
    $this->postJson('/api/v1/design/forms', [
        'key' => 'p5_new_q', 'title' => 'AGAIN', 'cycle' => 'quarterly', 'subject_level' => 'district',
    ], p5lcAs($this->admin))->assertStatus(422)->assertJsonPath('error.code', 'key_taken');

    $this->postJson('/api/v1/design/forms/p5_new_q/submit-review', [], p5lcAs($this->admin))
        ->assertStatus(422)->assertJsonPath('error.code', 'owner_request_required');
    $request = p5lcIn(fn () => FormRequest::query()->create([
        'kind' => 'new', 'unit_id' => $unit->id, 'title' => 'A new report', 'details' => 'From the paper', 'requested_by' => $this->owner->id,
    ]));
    $this->postJson('/api/v1/design/forms/p5_new_q/submit-review', ['request_id' => $request->id], p5lcAs($this->admin))->assertOk();
    expect($request->fresh()->status)->toBe('in_review')->and($request->fresh()->form_id)->not->toBeNull();

    p5lcApprove(false, 'p5_new_q');
    expect($request->fresh()->status)->toBe('approved');
    $published = $this->postJson('/api/v1/design/forms/p5_new_q/publish', [], p5lcAs($this->admin))->assertOk()->json();
    $current = p5lcCurrent('quarterly');
    expect($published['applies_from'])->toBe($current->starts_on->toDateString())
        ->and($published['applies_to']['id'])->toBe($current->id)
        ->and($request->fresh()->status)->toBe('published');

    // The pastor can fill it in the current period.
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $this->postJson("/api/v1/forms/p5_new_q/periods/{$current->id}/draft", [], p5lcAs($pastor))->assertOk();
});

test('a form created from a request takes the requesting unit as owner and links the request', function () {
    $unit = p5lcIn(fn () => Department::query()->where('key', 'women_children')->firstOrFail());
    $request = p5lcIn(fn () => FormRequest::query()->create([
        'kind' => 'new', 'unit_id' => $unit->id, 'title' => 'Camp report', 'details' => 'Paper attached', 'requested_by' => $this->owner->id,
    ]));
    $this->postJson('/api/v1/design/forms', [
        'key' => 'p5_camp_q', 'title' => 'CAMP REPORT', 'cycle' => 'quarterly', 'subject_level' => 'district',
        'owner_department' => 'youth_chaplaincy_music', 'request_id' => $request->id,
    ], p5lcAs($this->admin))->assertCreated()->assertJsonPath('department_key', 'women_children')
        ->assertJsonPath('draft.request_id', $request->id)->assertJsonPath('open_request_id', $request->id);
    expect($request->fresh()->status)->toBe('building');

    $this->postJson('/api/v1/design/forms', [
        'key' => 'p5_camp_two', 'title' => 'X', 'cycle' => 'quarterly', 'subject_level' => 'district', 'request_id' => $request->id,
    ], p5lcAs($this->admin))->assertStatus(422)->assertJsonPath('error.code', 'owner_request_required');
});

test('the builder detail lists versions, approvals, ticks and requests', function () {
    p5lcSaveEdited();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    p5lcApprove();
    $detail = $this->getJson('/api/v1/design/forms/youth_q', p5lcAs($this->admin))->assertOk()->json();

    expect($detail['draft']['state'])->toBe('in_review')
        ->and($detail['draft']['submitted_by']['id'])->toBe($this->admin->id)
        ->and($detail['versions'][0]['state'])->toBe('in_review')
        ->and(collect($detail['versions'])->skip(1)->pluck('state')->unique()->all())->toBe(['published'])
        ->and($detail['approvals'][0]['unit']['key'])->toBe('youth_chaplaincy_music')
        ->and($detail['approval']['current'])->toBeTrue()
        ->and($detail['audiences']['owner']['key'])->toBe('youth_chaplaincy_music')
        ->and($detail['retired'])->toBeNull()
        ->and($detail['home_stats'])->toBe([])
        ->and($detail['requests'])->toBe([])
        ->and($detail['applies_to']['id'])->toBe(p5lcNext('quarterly')->id);
});

test('a requested form handed to another unit no longer carries the request: submit is refused (D4)', function () {
    $youth = p5lcIn(fn () => Department::query()->where('key', 'youth_chaplaincy_music')->firstOrFail());
    $request = p5lcIn(fn () => FormRequest::query()->create([
        'kind' => 'new', 'unit_id' => $youth->id, 'title' => 'A youth report', 'details' => 'From the paper', 'requested_by' => $this->owner->id,
    ]));
    $this->postJson('/api/v1/design/forms', [
        'key' => 'p5_handed_q', 'title' => 'HANDED REPORT', 'cycle' => 'quarterly', 'subject_level' => 'district',
        'template' => 'starter_departmental_q', 'request_id' => $request->id,
    ], p5lcAs($this->admin))->assertCreated()->assertJsonPath('department_key', 'youth_chaplaincy_music');

    // The draft is handed to another department and submitted with no request named.
    $definition = $this->getJson('/api/v1/design/forms/p5_handed_q', p5lcAs($this->admin))->assertOk()->json('draft.definition');
    $definition['owner_department'] = 'women_children';
    $this->putJson('/api/v1/design/forms/p5_handed_q/draft', ['definition' => $definition], p5lcAs($this->admin))->assertOk();
    $this->postJson('/api/v1/design/forms/p5_handed_q/submit-review', [], p5lcAs($this->admin))
        ->assertStatus(422)->assertJsonPath('error.code', 'owner_request_required');
    $form = p5lcIn(fn () => Form::query()->where('key', 'p5_handed_q')->firstOrFail());
    expect($request->fresh()->status)->toBe('building')
        ->and($form->department_id)->toBe($youth->id)
        ->and(p5lcVersion('p5_handed_q')->state)->toBe('draft');

    // Nobody of the other department can approve it: nothing is in review.
    $women = $this->makeUser('departmental_director');
    $this->postToUnit($women, 'women_children');
    $this->getJson('/api/v1/form-reviews', p5lcAs($women))->assertOk()->assertJsonPath('data', []);

    // Back with its requesting unit, the request carries it.
    $definition['owner_department'] = 'youth_chaplaincy_music';
    $this->putJson('/api/v1/design/forms/p5_handed_q/draft', ['definition' => $definition], p5lcAs($this->admin))->assertOk();
    $this->postJson('/api/v1/design/forms/p5_handed_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    expect($request->fresh()->status)->toBe('in_review');
});

test('an approval does not survive a withdrawal: the same version sent again needs a fresh one (L148)', function () {
    p5lcSaveEdited();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    p5lcApprove(true);

    // Withdrawn and sent back unchanged: the checksum is the same, the approval is of the last round.
    $this->postJson('/api/v1/design/forms/youth_q/withdraw-review', [], p5lcAs($this->admin))->assertOk();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    $this->getJson('/api/v1/design/forms', p5lcAs($this->admin))->assertOk()
        ->assertJsonFragment(['key' => 'youth_q', 'state' => 'in_review', 'can_publish' => false]);
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'not_approved');
    $review = $this->getJson('/api/v1/form-reviews/'.p5lcVersion()->id, p5lcAs($this->owner))->assertOk()->json('approvals');
    expect(collect($review)->pluck('current')->all())->toBe([false]);

    p5lcApprove(false);
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertOk()->assertJsonPath('applies_to_current_period', false);
});

test('a change request the unit withdraws takes its approval with it, also when the version is sent again', function () {
    $request = $this->postJson('/api/v1/form-requests', [
        'kind' => 'change', 'unit_key' => 'youth_chaplaincy_music', 'form_key' => 'youth_q', 'title' => 'Fix a label', 'details' => 'Row a1',
    ], p5lcAs($this->owner))->assertCreated()->json('request.id');
    p5lcSaveEdited();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', ['request_id' => $request], p5lcAs($this->admin))->assertOk();
    p5lcApprove(true);
    $this->postJson("/api/v1/form-requests/{$request}/withdraw", [], p5lcAs($this->owner))->assertOk()->assertJsonPath('request.status', 'withdrawn');
    expect(p5lcVersion()->state)->toBe('draft');

    // A later version needs no request: it goes back in review, but not approved.
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'not_approved');
});

test('a current-period approval given in an earlier period is stale (D45)', function () {
    p5lcSaveEdited();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5lcAs($this->admin))->assertOk();
    p5lcApprove(true);

    // The next quarter has begun: the owner saw the impact on the quarter that ended.
    $next = p5lcNext('quarterly');
    $this->travelTo(CarbonImmutable::parse($next->starts_on->toDateString().' 12:00', TestCase::SUITE_TIMEZONE)->utc());
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'approval_stale');

    p5lcApprove(true);
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertOk()
        ->assertJsonPath('applies_from', $next->starts_on->toDateString())->assertJsonPath('applies_to_current_period', true);
});

test('each step reads the version again under a lock: a stale copy cannot decide on or withdraw a published version', function () {
    $request = $this->postJson('/api/v1/form-requests', [
        'kind' => 'change', 'unit_key' => 'youth_chaplaincy_music', 'form_key' => 'youth_q', 'title' => 'Fix a label', 'details' => 'Row a1',
    ], p5lcAs($this->owner))->assertCreated()->json('request.id');
    p5lcSaveEdited();
    $this->postJson('/api/v1/design/forms/youth_q/submit-review', ['request_id' => $request], p5lcAs($this->admin))->assertOk();
    p5lcApprove();
    // Copies read before the publish, as a second request running at the same time holds them.
    $version = p5lcVersion();
    $staleRequest = p5lcIn(fn () => FormRequest::query()->findOrFail($request));
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertOk();
    $approvals = DB::table('form_version_approvals')->where('form_version_id', $version->id)->count();

    $decide = fn () => p5lcIn(fn () => FormReviewFlow::decide($version->form, $version, $this->owner, FormVersionApproval::APPROVED, true, null, $version->checksum));
    expect($decide)->toThrow(fn (AppException $e) => expect($e->errorCode)->toBe('not_in_review'));
    $withdraw = fn () => p5lcIn(fn () => FormRequests::withdraw($staleRequest, $this->owner));
    expect($withdraw)->toThrow(fn (AppException $e) => expect($e->errorCode)->toBe('request_closed'));

    $published = p5lcIn(fn () => FormVersion::query()->findOrFail($version->id));
    expect($published->state)->toBe('published')
        ->and(DB::table('form_version_approvals')->where('form_version_id', $version->id)->count())->toBe($approvals)
        ->and($staleRequest->fresh()->status)->toBe('published');

    // A second publish finds nothing to publish and changes nothing.
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p5lcAs($this->admin))->assertStatus(422)->assertJsonPath('error.code', 'no_draft');
    expect(p5lcIn(fn () => FormVersion::query()->findOrFail($version->id))->published_at->equalTo($published->published_at))->toBeTrue();
});

test('the builder list and the review list read in a fixed number of queries, whatever the drafts, approvals and requests', function () {
    $count = function (string $uri, User $user) {
        $headers = p5lcAs($user);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($uri, $headers)->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    $inReview = function (string $key) {
        $request = $this->postJson('/api/v1/form-requests', [
            'kind' => 'change', 'unit_key' => 'youth_chaplaincy_music', 'form_key' => $key, 'title' => 'Fix a label', 'details' => 'Row 1',
        ], p5lcAs($this->owner))->assertCreated()->json('request.id');
        p5lcSaveEdited('Edited', $key);
        $this->postJson("/api/v1/design/forms/{$key}/submit-review", ['request_id' => $request], p5lcAs($this->admin))->assertOk();
        p5lcApprove(false, $key);
    };
    $inReview('youth_q');
    $count('/api/v1/design/forms', $this->admin);
    $before = [$count('/api/v1/design/forms', $this->admin), $count('/api/v1/form-reviews', $this->owner)];

    $inReview('youth_m');
    expect([$count('/api/v1/design/forms', $this->admin), $count('/api/v1/form-reviews', $this->owner)])->toBe($before)
        ->and(collect($this->getJson('/api/v1/form-reviews', p5lcAs($this->owner))->json('data'))->pluck('approval.current')->all())->toBe([true, true]);
});
