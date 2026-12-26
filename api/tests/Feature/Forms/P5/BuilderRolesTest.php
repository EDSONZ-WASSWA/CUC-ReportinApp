<?php

use App\Models\Conference;
use App\Models\Department;
use App\Models\Form;
use App\Models\FormDraftSave;
use App\Models\FormHomeStat;
use App\Models\FormRequest;
use App\Models\FormRequestFile;
use App\Models\FormVersion;
use App\Models\FormVersionApproval;
use App\Models\Posting;
use App\Models\User;
use App\Support\CurrentConference;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase 5, B4 (D19, L141): every builder endpoint is the IT admin's; every review decision is an
 * owner member's, never the IT admin's or another unit's.
 */
function p5brAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** youth_q with an edited draft submitted for review by the IT admin. */
function p5brInReview(User $admin): FormVersion
{
    $definition = test()->getJson('/api/v1/design/forms/youth_q', p5brAs($admin))->json('published.definition');
    $definition['sections'][0]['rows'][0]['label']['en'] = 'In review';
    test()->putJson('/api/v1/design/forms/youth_q/draft', ['definition' => $definition], p5brAs($admin))->assertOk();
    test()->postJson('/api/v1/design/forms/youth_q/submit-review', [], p5brAs($admin))->assertOk();

    return app(CurrentConference::class)->within(test()->cuc()->id, fn () => Form::query()->where('key', 'youth_q')->firstOrFail()->draftVersion());
}

test('every design endpoint answers 403 to officers, directors, pastors and treasurers', function () {
    $endpoints = [
        ['get', '/api/v1/design/forms'],
        ['post', '/api/v1/design/forms'],
        ['get', '/api/v1/design/forms/youth_q'],
        ['put', '/api/v1/design/forms/youth_q/draft'],
        ['delete', '/api/v1/design/forms/youth_q/draft'],
        ['post', '/api/v1/design/forms/youth_q/submit-review'],
        ['post', '/api/v1/design/forms/youth_q/withdraw-review'],
        ['get', '/api/v1/design/forms/youth_q/impact'],
        ['post', '/api/v1/design/forms/youth_q/publish'],
        ['post', '/api/v1/design/forms/youth_q/retire'],
        ['post', '/api/v1/design/forms/youth_q/unretire'],
        ['post', '/api/v1/design/forms/youth_q/duplicate'],
        ['get', '/api/v1/design/forms/youth_q/export'],
        ['post', '/api/v1/design/forms/import'],
        ['post', '/api/v1/design/forms/youth_q/paper-preview'],
        ['put', '/api/v1/design/forms/youth_q/home-stats'],
        ['post', '/api/v1/design/forms/youth_q/home-preview'],
        ['get', '/api/v1/design/requests'],
        ['post', '/api/v1/design/requests/1/accept'],
        ['post', '/api/v1/design/requests/1/decline'],
        ['get', '/api/v1/design/templates'],
        ['post', '/api/v1/design/formula/test'],
    ];
    $director = $this->makeUser('departmental_director');
    $this->postToUnit($director, 'youth_chaplaincy_music');
    $users = [
        $this->makeUser('president'), $this->makeUser('executive_secretary'), $director,
        $this->makeUser('district_pastor', $this->district('Makerere')),
        $this->makeUser('church_treasurer'),
    ];
    foreach ($users as $user) {
        foreach ($endpoints as [$method, $uri]) {
            $this->json(strtoupper($method), $uri, [], p5brAs($user))->assertForbidden();
        }
    }
});

test('the IT admin, another department\'s director and another office never approve; the owner does', function () {
    $admin = $this->makeUser('it_admin');
    $version = p5brInReview($admin);
    $body = ['checksum' => $version->checksum, 'applies_to_current_period' => false];
    $other = $this->makeUser('departmental_director');
    $this->postToUnit($other, 'women_children');
    $owner = $this->makeUser('departmental_director');
    $this->postToUnit($owner, 'youth_chaplaincy_music');
    // A member of the owning unit without forms.request (a pastor posted there as a member).
    $member = $this->makeUser('district_pastor', $this->district('Kawempe'));
    $this->postToUnit($member, 'youth_chaplaincy_music', 'member');

    foreach ([$admin, $other, $this->makeUser('president'), $member] as $user) {
        $this->postJson("/api/v1/form-reviews/{$version->id}/approve", $body, p5brAs($user))->assertForbidden();
        $this->postJson("/api/v1/form-reviews/{$version->id}/request-changes", ['note' => 'No'], p5brAs($user))->assertForbidden();
        $this->getJson("/api/v1/form-reviews/{$version->id}", p5brAs($user))->assertForbidden();
    }
    $this->getJson('/api/v1/form-reviews', p5brAs($other))->assertOk()->assertJsonPath('data', []);

    $this->postJson("/api/v1/form-reviews/{$version->id}/approve", $body, p5brAs($owner))->assertCreated();
    $this->postJson("/api/v1/form-reviews/{$version->id}/approve", $body, p5brAs($owner))->assertCreated(); // approving again appends
    expect($version->approvals()->count())->toBe(2);
});

test('the owner does not see a version being built, and a version not in review takes no decision (L148)', function () {
    $admin = $this->makeUser('it_admin');
    $owner = $this->makeUser('departmental_director');
    $this->postToUnit($owner, 'youth_chaplaincy_music');
    $definition = $this->getJson('/api/v1/design/forms/youth_q', p5brAs($admin))->json('published.definition');
    $this->putJson('/api/v1/design/forms/youth_q/draft', ['definition' => $definition], p5brAs($admin))->assertOk();
    $draft = app(CurrentConference::class)->within($this->cuc()->id, fn () => Form::query()->where('key', 'youth_q')->firstOrFail()->draftVersion());

    $this->getJson("/api/v1/form-reviews/{$draft->id}", p5brAs($owner))->assertNotFound();
    $this->postJson("/api/v1/form-reviews/{$draft->id}/approve", ['checksum' => $draft->checksum, 'applies_to_current_period' => false], p5brAs($owner))
        ->assertStatus(409)->assertJsonPath('error.code', 'not_in_review');
    $this->getJson('/api/v1/form-reviews', p5brAs($owner))->assertOk()->assertJsonPath('data', []);
    $this->getJson('/api/v1/form-reviews/999999', p5brAs($owner))->assertNotFound();
});

test('the owner\'s paper preview is for owner members only: the IT admin uses the builder\'s', function () {
    $admin = $this->makeUser('it_admin');
    $version = p5brInReview($admin);
    $other = $this->makeUser('departmental_director');
    $this->postToUnit($other, 'women_children');
    $owner = $this->makeUser('departmental_director');
    $this->postToUnit($owner, 'youth_chaplaincy_music');

    foreach ([$admin, $other, $this->makeUser('president'), $this->makeUser('district_pastor', $this->district('Makerere'))] as $user) {
        $this->postJson("/api/v1/form-reviews/{$version->id}/paper-preview", [], p5brAs($user))->assertForbidden();
    }
    $this->postJson("/api/v1/form-reviews/{$version->id}/paper-preview", [], p5brAs($owner))->assertOk()->assertJsonPath('paper.sample', true);
    $this->postJson('/api/v1/form-reviews/999999/paper-preview', [], p5brAs($owner))->assertNotFound();
    $this->postJson('/api/v1/design/forms/youth_q/paper-preview', [], p5brAs($admin))->assertOk();
});

test('another conference\'s IT admin and director reach nothing of CUC\'s requests, reviews and scans (tenancy)', function () {
    Storage::fake();
    $cucAdmin = $this->makeUser('it_admin');
    $cucOwner = $this->makeUser('departmental_director');
    $this->postToUnit($cucOwner, 'youth_chaplaincy_music');
    $requestId = $this->postJson('/api/v1/form-requests', [
        'kind' => 'change', 'unit_key' => 'youth_chaplaincy_music', 'form_key' => 'youth_q', 'title' => 'Fix a label', 'details' => 'Row a1',
    ], p5brAs($cucOwner))->assertCreated()->json('request.id');
    $fileId = $this->post("/api/v1/form-requests/{$requestId}/files", ['file' => UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf')],
        p5brAs($cucOwner))->assertCreated()->json('file.id');
    $version = p5brInReview($cucAdmin);
    $this->putJson('/api/v1/design/forms/youth_q/home-stats', ['stats' => [
        ['field_key' => 'a.a1', 'kind' => 'kpi', 'label' => ['en' => 'Clubs'], 'total' => 'sum'],
    ]], p5brAs($cucAdmin))->assertOk();

    // A second conference with its own roles, its own youth department, an IT admin and a director.
    $other = Conference::query()->create(['name' => 'Other Conference P5', 'slug' => 'other-p5']);
    DatabaseSeeder::seedRoles($other->id);
    $unit = app(CurrentConference::class)->within($other->id, fn () => Department::query()->create([
        'key' => 'youth_chaplaincy_music', 'name' => 'Youth (other)', 'kind' => Department::KIND_DEPARTMENT,
    ]));
    $make = function (string $role) use ($other) {
        $user = User::factory()->create(['conference_id' => $other->id, 'status' => 'approved']);
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($other->id);
        $user->assignRole($role);
        $registrar->setPermissionsTeamId(null);

        return $user;
    };
    $otherAdmin = $make('it_admin');
    $otherDirector = $make('departmental_director');
    app(CurrentConference::class)->within($other->id, fn () => Posting::query()->create([
        'user_id' => $otherDirector->id, 'post_type' => Posting::TYPE_UNIT, 'position' => 'director',
        'department_id' => $unit->id, 'status' => 'active', 'starts_on' => now()->subDay()->toDateString(),
    ]));

    // The other IT admin: no CUC request listed, accepted, declined or read.
    $this->getJson('/api/v1/design/requests', p5brAs($otherAdmin))->assertOk()->assertJsonPath('data', []);
    $this->postJson("/api/v1/design/requests/{$requestId}/accept", [], p5brAs($otherAdmin))->assertNotFound();
    $this->postJson("/api/v1/design/requests/{$requestId}/decline", ['note' => 'No'], p5brAs($otherAdmin))->assertNotFound();
    $this->get("/api/v1/form-requests/{$requestId}/files/{$fileId}", p5brAs($otherAdmin))->assertNotFound();
    $this->getJson('/api/v1/design/forms/youth_q', p5brAs($otherAdmin))->assertNotFound();

    // The other director, posted to a unit with the same key: no CUC review, scan or request.
    $this->getJson('/api/v1/form-reviews', p5brAs($otherDirector))->assertOk()->assertJsonPath('data', []);
    $this->getJson("/api/v1/form-reviews/{$version->id}", p5brAs($otherDirector))->assertNotFound();
    $this->postJson("/api/v1/form-reviews/{$version->id}/paper-preview", [], p5brAs($otherDirector))->assertNotFound();
    $this->postJson("/api/v1/form-reviews/{$version->id}/approve", ['checksum' => $version->checksum, 'applies_to_current_period' => false], p5brAs($otherDirector))->assertNotFound();
    $this->get("/api/v1/form-requests/{$requestId}/files/{$fileId}", p5brAs($otherDirector))->assertNotFound();
    $this->postJson("/api/v1/form-requests/{$requestId}/withdraw", [], p5brAs($otherDirector))->assertNotFound();
    $this->getJson('/api/v1/form-requests', p5brAs($otherDirector))->assertOk()->assertJsonPath('data', []);

    // Inside the other conference the new tables hold nothing of CUC's.
    app(CurrentConference::class)->within($other->id, function () {
        expect(FormRequest::query()->count())->toBe(0)
            ->and(FormRequestFile::query()->count())->toBe(0)
            ->and(FormVersionApproval::query()->count())->toBe(0)
            ->and(FormDraftSave::query()->count())->toBe(0)
            ->and(FormHomeStat::query()->count())->toBe(0);
    });
    // Nothing changed at CUC.
    app(CurrentConference::class)->within($this->cuc()->id, function () use ($requestId) {
        expect(FormRequest::query()->findOrFail($requestId)->status)->toBe('open')
            ->and(Form::query()->where('key', 'youth_q')->firstOrFail()->draftVersion()->state)->toBe('in_review');
    });
});
