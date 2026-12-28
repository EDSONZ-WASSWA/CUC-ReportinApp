<?php

use App\Exceptions\AppException;
use App\Models\AppNotification;
use App\Models\Conference;
use App\Models\Department;
use App\Models\District;
use App\Models\Form;
use App\Models\FormAudience;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Services\Notifier;
use App\Services\SubmissionService;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
 * Phase 7 API review fixes (L211, L212.4): a save re-checked once the report is locked (L211.2), a
 * department Home empty only with no owned or received form (L211.3), one meaning of "open"
 * (L211.4), attachments in any state for the author and moderators (L211.8), the announcement's
 * state (L212.4), the upload limit (L211.7), church figures with no sources (L211.9),
 * notifications scoped by conference (L211.10) and /me reading the postings once.
 */

function p7vIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p7vAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p7vDirector(string $unit): User
{
    $user = test()->makeUser('departmental_director');
    test()->postToUnit($user, $unit);

    return $user;
}

/** A draft announcement to the pastors, with a small PDF attached. */
function p7vDraft(User $author): array
{
    $file = UploadedFile::fake()->create('notice.pdf', 20, 'application/pdf');

    return test()->post('/api/v1/admin/announcements', ['title' => 'Notice', 'body' => 'Read it.', 'audience_kind' => 'pastors',
        'publish' => '0', 'attachment' => $file], p7vAs($author))->assertCreated()->json('announcement');
}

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

test('a department Home is empty only when the department neither owns nor receives a form (L211.3)', function () {
    // Health owns no published form and receives none on the seed: empty.
    $health = p7vDirector('health_ministries');
    expect($this->getJson('/api/v1/dashboard', p7vAs($health))->assertOk()->json('empty'))->toBeTrue();

    // Ministerial owns none either, but receives sections of the district monthly report: not empty.
    $ministerial = p7vDirector('ministerial_family');
    $home = $this->getJson('/api/v1/dashboard', p7vAs($ministerial))->assertOk()->json();
    expect($home['role_view'])->toBe('department')->and($home['empty'])->toBeFalse()
        ->and(collect($home['submission_status']['by_form'] ?? [])->pluck('form_key')->all())->toContain('district_monthly');

    // Once Health receives a form (Sent to), its Home is not empty.
    p7vIn(fn () => FormAudience::query()->create([
        'form_id' => Form::query()->where('key', 'youth_q')->value('id'), 'department_id' => Department::query()->where('key', 'health_ministries')->value('id'),
        'audience' => FormAudience::AUDIENCE_UNIT, 'relation' => FormAudience::RECIPIENT, 'section_key' => null,
    ]));
    $home = $this->getJson('/api/v1/dashboard', p7vAs($health))->assertOk()->json();
    expect($home['empty'])->toBeFalse()
        ->and(collect($home['submission_status']['by_form'] ?? [])->pluck('form_key')->all())->toContain('youth_q');
});

test('the roster and the Home use one meaning of open: a version with no applies_from has always applied (L211.4)', function () {
    $youth = p7vDirector('youth_chaplaincy_music');
    $q = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 3)->firstOrFail();
    $form = p7vIn(fn () => Form::query()->with('versions')->where('key', 'youth_q')->firstOrFail());
    expect($form->firstAppliesOn())->toBeNull()->and($form->countsAsOpen($q))->toBeTrue();

    $roster = $this->getJson('/api/v1/submissions/roster?unit=mine&quarter=2026-Q3', p7vAs($youth))->assertOk()->json();
    $entries = collect($roster['zones'])->flatMap(fn ($z) => collect($z['districts'])->flatMap(fn ($d) => $d['forms']))
        ->filter(fn ($f) => $f['form']['key'] === 'youth_q');
    $home = collect($this->getJson("/api/v1/dashboard?period={$q->id}", p7vAs($youth))->assertOk()->json('submission_status.by_form'))
        ->firstWhere('form_key', 'youth_q');
    expect($entries->count())->toBeGreaterThan(0)
        ->and($home['expected'])->toBe($entries->count())
        ->and($home['missing'])->toBe($entries->where('status', 'not_submitted')->count())
        ->and($home['not_due'])->toBe($entries->where('status', 'not_due')->count());

    // A first version applying from a later day: the earlier period is not open, the later one is.
    $later = p7vIn(function () use ($form) {
        $copy = $form->versions->first()->replicate();
        $copy->applies_from = '2026-10-01';

        return $form->setRelation('versions', collect([$copy]));
    });
    expect($later->firstAppliesOn())->toBe('2026-10-01')->and($later->countsAsOpen($q))->toBeFalse()
        ->and($later->countsAsOpen(Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail()))->toBeTrue();
});

test('the author and a moderator download the attachment in any state; the audience only while published and not hidden (L211.8)', function () {
    Storage::fake('local');
    $author = p7vDirector('youth_chaplaincy_music');
    $admin = $this->makeUser('it_admin');
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $sender = p7vDirector('women_children');
    $a = p7vDraft($author);
    $url = "/api/v1/announcements/{$a['id']}/attachment";
    $check = function (array $ok, array $missing) use ($url) {
        foreach ($ok as $user) {
            $this->get($url, p7vAs($user))->assertOk();
        }
        foreach ($missing as $user) {
            $this->get($url, p7vAs($user))->assertNotFound();
        }
    };

    $check([$author, $admin], [$pastor, $sender]); // a draft
    $this->postJson("/api/v1/admin/announcements/{$a['id']}/publish", [], p7vAs($author))->assertOk();
    $check([$author, $admin, $pastor], [$sender]); // published to the pastors
    $this->postJson("/api/v1/admin/announcements/{$a['id']}/hide", [], p7vAs($author))->assertOk();
    $check([$author, $admin], [$pastor, $sender]); // hidden
});

test('one announcement carries its state; its audience only ever reads published (L212.4)', function (string $state) {
    $author = p7vDirector('youth_chaplaincy_music');
    $admin = $this->makeUser('it_admin');
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $a = test()->postJson('/api/v1/admin/announcements', ['title' => 'Notice', 'body' => 'Read it.', 'audience_kind' => 'pastors', 'publish' => $state !== 'draft'],
        p7vAs($author))->assertCreated()->json('announcement');
    if ($state === 'hidden') {
        $this->postJson("/api/v1/admin/announcements/{$a['id']}/hide", [], p7vAs($author))->assertOk();
    }
    $url = "/api/v1/announcements/{$a['id']}";

    $this->getJson($url, p7vAs($author))->assertOk()->assertJsonPath('state', $state);
    $this->getJson($url, p7vAs($admin))->assertOk()->assertJsonPath('state', $state);
    if ($state === 'published') {
        $item = $this->getJson($url, p7vAs($pastor))->assertOk()->assertJsonPath('state', 'published')->json();
        $row = collect($this->getJson('/api/v1/announcements', p7vAs($pastor))->assertOk()->json('data'))->firstWhere('id', $a['id']);
        expect($item)->toBe([...$row, 'state' => 'published'])->and($row)->not->toHaveKey('state');
    } else {
        $this->getJson($url, p7vAs($pastor))->assertNotFound();
    }
})->with(['draft', 'published', 'hidden']);

test('announcement uploads have a per-user limit of 10 a minute; a save without a file is not counted (L211.7)', function () {
    Storage::fake('local');
    $author = p7vDirector('youth_chaplaincy_music');
    $drafts = collect(range(1, 10))->map(fn () => p7vDraft($author));
    $file = UploadedFile::fake()->create('one-more.pdf', 20, 'application/pdf');
    $this->post('/api/v1/admin/announcements', ['title' => 'Eleventh', 'body' => 'b', 'audience_kind' => 'pastors', 'publish' => '0', 'attachment' => $file], p7vAs($author))
        ->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
    $this->put("/api/v1/admin/announcements/{$drafts[0]['id']}", ['attachment' => UploadedFile::fake()->create('swap.pdf', 20, 'application/pdf')], p7vAs($author))
        ->assertStatus(429);
    // Without a file: not counted.
    $this->postJson('/api/v1/admin/announcements', ['title' => 'Plain', 'body' => 'b', 'audience_kind' => 'pastors', 'publish' => false], p7vAs($author))->assertCreated();
    $this->putJson("/api/v1/admin/announcements/{$drafts[0]['id']}", ['title' => 'Renamed'], p7vAs($author))->assertOk();
    // Another sender has their own count.
    p7vDraft(p7vDirector('women_children'));
});

test('with no figure source configured, church figures answer an empty list, not 403 (L211.9)', function () {
    $makerere = $this->district('Makerere');
    $q = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 3)->firstOrFail();
    Settings::instance()->write($this->cuc()->id, 'dashboard.figures', []);
    $pastor = $this->makeUser('district_pastor', $makerere);
    $president = $this->makeUser('president');
    $empty = ['data' => [], 'totals' => ['members' => null, 'baptisms' => null, 'seventh_sabbath' => null, 'tithe_received' => null, 'tithe_remitted' => null], 'hidden' => []];

    $this->getJson("/api/v1/reports/church-figures?district_id={$makerere->id}&period_id={$q->id}", p7vAs($pastor))->assertOk()->assertExactJson($empty);
    $this->getJson("/api/v1/reports/church-figures?district_id={$makerere->id}&period_id={$q->id}", p7vAs($president))->assertOk()->assertExactJson($empty);
    // A district outside the caller's view is still refused.
    $other = p7vIn(fn () => District::query()->where('id', '!=', $makerere->id)->orderBy('id')->firstOrFail());
    $this->getJson("/api/v1/reports/church-figures?district_id={$other->id}&period_id={$q->id}", p7vAs($pastor))->assertForbidden();
});

test('notifications are scoped to the conference like every tenant table (L211.10)', function () {
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $other = Conference::query()->create(['name' => 'Other Conference P7R', 'slug' => 'other-p7r']);
    Notifier::send([$pastor->id], $other->id, 'account_approved');
    Notifier::send([$pastor->id], $this->cuc()->id, 'account_approved');

    $list = $this->getJson('/api/v1/notifications', p7vAs($pastor))->assertOk()->json();
    expect($list['data'])->toHaveCount(1)->and($list['meta']['total'])->toBe(1);
    $this->getJson('/api/v1/notifications/unread-count', p7vAs($pastor))->assertOk()->assertJsonPath('unread', 1);
    $foreign = AppNotification::withoutGlobalScope('conference')->where('conference_id', $other->id)->firstOrFail();
    $this->postJson("/api/v1/notifications/{$foreign->id}/read", [], p7vAs($pastor))->assertNotFound();
    $this->postJson('/api/v1/notifications/read-all', [], p7vAs($pastor))->assertOk();
    expect($foreign->fresh()->read_at)->toBeNull();

    // Outside a conference nothing is read; inside one, only its rows.
    expect(app(CurrentConference::class)->within(null, fn () => AppNotification::query()->count()))->toBe(0)
        ->and(app(CurrentConference::class)->within($other->id, fn () => AppNotification::query()->where('user_id', $pastor->id)->count()))->toBe(1);
});

test('/me reads the user\'s postings once for the postings, the received forms and the views', function () {
    $user = $this->makeUser('district_pastor', $this->district('Makerere'));
    $this->postToUnit($user, 'youth_chaplaincy_music');
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($this->cuc()->id);
    $user->assignRole('departmental_director');
    $registrar->setPermissionsTeamId(null);
    $headers = p7vAs($user);
    $this->getJson('/api/v1/me', $headers)->assertOk(); // warm-up

    DB::flushQueryLog();
    DB::enableQueryLog();
    $me = $this->getJson('/api/v1/me', $headers)->assertOk()->json('user');
    $postings = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/\bfrom\s+[`"]?postings[`"]?/i', $q['query']) === 1)->count();
    DB::disableQueryLog();

    expect($postings)->toBe(1)
        ->and($me['views'])->toBe(['district', 'department'])
        ->and(collect($me['all_postings'])->pluck('post_type')->sort()->values()->all())->toBe(['district', 'unit'])
        ->and($me['postings'][0]['district']['name'])->toBe('Makerere')
        ->and($me['recipient_forms'])->toContain('youth_q');
});
