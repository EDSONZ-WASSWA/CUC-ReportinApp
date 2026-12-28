<?php

use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Support\CurrentConference;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;

/*
 * L213, after the phase 7 real-API check: lists name a form by its display name (beside the paper
 * title), the builder refuses a display name another form lists under, and the announcement edit
 * answers the full Sent row.
 */

function p7lIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p7lAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** @return array<string, string> form key => its listing name, read from the forms table */
function p7lNames(): array
{
    return p7lIn(fn () => Form::query()->get()->mapWithKeys(fn (Form $f) => [$f->key => $f->displayName()])->all());
}

function p7lQuarter(): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('starts_on', '<=', now()->toDateString())
        ->orderByDesc('starts_on')->firstOrFail();
}

function p7lDirector(): User
{
    $user = test()->makeUser('departmental_director');
    test()->postToUnit($user, 'youth_chaplaincy_music');

    return $user;
}

/** A sent youth quarterly report of Makerere this quarter. */
function p7lSent(): Submission
{
    $district = test()->district('Makerere');

    return p7lIn(function () use ($district) {
        $form = Form::query()->where('key', 'youth_q')->firstOrFail();

        return Submission::query()->create([
            'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => p7lQuarter()->id,
            'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
            'status' => 'submitted', 'is_late' => false, 'submitted_at' => now(), 'reference_no' => 'CUC-L213-0001',
        ]);
    });
}

test('the seeded forms list under distinct display names, and youth_m and youth_q share only their paper title', function () {
    $names = p7lNames();
    $forms = p7lIn(fn () => Form::query()->whereIn('key', ['youth_m', 'youth_q'])->get()->keyBy('key'));
    expect(collect($names)->map(fn ($n) => mb_strtolower($n))->duplicates()->all())->toBe([])
        ->and($forms['youth_m']->name)->toBe($forms['youth_q']->name)
        ->and($names['youth_m'])->not->toBe($names['youth_q']);
});

test('My Forms, the Home and the roster carry each form\'s display name beside its title (L213.1)', function () {
    $names = p7lNames();
    $titles = p7lIn(fn () => Form::query()->pluck('name', 'key')->all());
    $district = $this->district('Makerere');

    // GET /my/forms: form.display_name, title unchanged.
    $mine = collect($this->getJson('/api/v1/my/forms', p7lAs($this->makeUser('district_pastor', $district)))->assertOk()->json('data'));
    expect($mine)->not->toBeEmpty();
    foreach ($mine as $row) {
        expect($row['form']['display_name'])->toBe($names[$row['form']['key']])
            ->and($row['form']['title'])->toBe($titles[$row['form']['key']]);
    }

    // GET /dashboard, department view: the status rows, by form, and the latest reports.
    p7lSent();
    $director = p7lDirector();
    $home = $this->getJson('/api/v1/dashboard', p7lAs($director))->assertOk()->json();
    expect($home['role_view'])->toBe('department')
        ->and($home['submission_status']['display_name'])->toBe($home['submission_status']['form_title'])
        ->and($home['latest'])->not->toBeEmpty()
        ->and($home['latest'][0]['form'])->toBe(['key' => 'youth_q', 'title' => $titles['youth_q'], 'display_name' => $names['youth_q']]);
    expect($home['submission_status']['by_form'])->not->toBeEmpty();
    foreach ($home['submission_status']['by_form'] as $row) {
        expect($row['display_name'])->toBe($names[$row['form_key']])->and($row['form_title'])->toBe($titles[$row['form_key']]);
    }
    foreach ($home['period_summaries'] ?? [] as $row) {
        expect($row['display_name'])->toBe($names[$row['form_key']]);
    }

    // The zone view: each district's forms.
    $leader = $this->makeUser('zone_leader');
    $this->postToZone($leader, $district->zone_id);
    $zone = $this->getJson('/api/v1/dashboard', p7lAs($leader))->assertOk()->json();
    $zoneForms = collect($zone['district_status'])->flatMap(fn ($d) => $d['forms']);
    expect($zone['role_view'])->toBe('zone')->and($zoneForms)->not->toBeEmpty();
    foreach ($zoneForms as $f) {
        expect($f['display_name'])->toBe($names[$f['key']])->and($f['title'])->toBe($titles[$f['key']]);
    }

    // The officers' view: the one-form status row.
    $wide = $this->getJson('/api/v1/dashboard', p7lAs($this->makeUser('president')))->assertOk()->json('submission_status');
    expect($wide['display_name'])->toBe($names[$wide['form_key']]);

    // The roster across the department's forms: the form list and every entry.
    $q = p7lQuarter();
    $roster = $this->getJson("/api/v1/submissions/roster?unit=mine&quarter={$q->year}-Q{$q->number}", p7lAs($director))->assertOk()->json();
    $entries = collect($roster['zones'])->flatMap(fn ($z) => collect($z['districts'])->flatMap(fn ($d) => $d['forms']));
    expect($roster['forms'])->not->toBeEmpty()->and($entries)->not->toBeEmpty();
    foreach ($roster['forms'] as $f) {
        expect($f['display_name'])->toBe($names[$f['key']])->and($f['title'])->toBe($titles[$f['key']]);
    }
    foreach ($entries as $e) {
        expect($e['form']['display_name'])->toBe($names[$e['form']['key']])->and($e['form']['title'])->toBe($titles[$e['form']['key']]);
    }
});

test('search finds a report by its form\'s display name and names it (L213.1)', function () {
    $sent = p7lSent();
    $rows = collect($this->getJson('/api/v1/search?q=Youth%20Ministries%20Quarterly', p7lAs($this->makeUser('president')))->assertOk()->json('data'));
    $row = $rows->firstWhere('id', $sent->id);
    expect($row)->not->toBeNull()
        ->and($row['form_display_name'])->toBe(p7lNames()['youth_q'])
        ->and($row['form'])->toBe(p7lIn(fn () => Form::query()->where('key', 'youth_q')->value('name')));
});

test('the builder refuses a display name another form already lists under (L213.1)', function () {
    $admin = $this->makeUser('it_admin');
    $definition = $this->getJson('/api/v1/design/forms/youth_m', p7lAs($admin))->assertOk()->json('published.definition');
    $save = fn (?string $name) => $this->putJson('/api/v1/design/forms/youth_m/draft', ['definition' => ['display_name' => $name] + $definition], p7lAs($admin));

    // Another form's display name, whatever the case and spacing, or the title a form lists under.
    foreach (['Youth Ministries Quarterly Report' => 'youth_q', "  youth ministries \t QUARTERLY   report " => 'youth_q', 'monthly financial report' => 'monthly_financial'] as $name => $owner) {
        $save($name)->assertStatus(422)->assertJsonPath('error.code', 'display_name_taken')
            ->assertJsonPath('error.details.field', 'display_name')->assertJsonPath('error.details.form_key', $owner);
    }
    expect(p7lIn(fn () => Form::query()->where('key', 'youth_m')->firstOrFail()->draftVersion()))->toBeNull();

    // Its own name, none, and a free one save.
    $save('Youth Ministries Monthly Report')->assertOk();
    $save(null)->assertOk();
    $save('Youth Monthly Activities')->assertOk();

    // Another form takes the name meanwhile: submit for review checks it again.
    p7lIn(fn () => Form::query()->where('key', 'youth_q')->update(['display_name' => 'Youth monthly activities']));
    $this->postJson('/api/v1/design/forms/youth_m/submit-review', [], p7lAs($admin))
        ->assertStatus(422)->assertJsonPath('error.code', 'display_name_taken')->assertJsonPath('error.details.form_key', 'youth_q');
    expect(p7lIn(fn () => Form::query()->where('key', 'youth_m')->firstOrFail()->draftVersion()->state))->toBe('draft');
});

test('a duplicate and an import as a new form leave a taken display name out (L213.1)', function () {
    $admin = $this->makeUser('it_admin');
    $this->postJson('/api/v1/design/forms/youth_q/duplicate', ['key' => 'youth_q_l213', 'title' => 'YOUTH CAMP REPORT'], p7lAs($admin))->assertCreated();
    expect(p7lIn(fn () => Form::query()->where('key', 'youth_q_l213')->firstOrFail()->draftVersion()->definition))->not->toHaveKey('display_name');

    $file = $this->get('/api/v1/design/forms/youth_q/export', p7lAs($admin))->assertOk()->getContent();
    $result = $this->post('/api/v1/design/forms/import', [
        'mode' => 'new', 'key' => 'youth_q_l213b', 'file' => UploadedFile::fake()->createWithContent('youth_q.cucform.json', $file),
    ], p7lAs($admin))->assertCreated()->json();
    expect($result['warnings'])->toContain(['code' => 'display_name_taken', 'key' => 'youth_q'])
        ->and(p7lIn(fn () => Form::query()->where('key', 'youth_q_l213b')->firstOrFail()->draftVersion()->definition))->not->toHaveKey('display_name');
});

test('the announcement edit answers the full Sent row, edited included (L213.6)', function () {
    $author = p7lDirector();
    $row = fn (int $id) => collect($this->getJson('/api/v1/admin/announcements', p7lAs($author))->assertOk()->json('data'))->firstWhere('id', $id);
    $draft = $this->postJson('/api/v1/admin/announcements', ['title' => 'Camp', 'body' => 'Tents.', 'audience_kind' => 'everyone', 'publish' => false], p7lAs($author))
        ->assertCreated()->json('announcement');

    // A draft: changed, never marked edited.
    $put = $this->putJson("/api/v1/admin/announcements/{$draft['id']}", ['title' => 'Camp meeting'], p7lAs($author))->assertOk()->json('announcement');
    expect($put)->toBe($row($draft['id']))->and($put['edited_at'])->toBeNull()->and($put['title'])->toBe('Camp meeting');

    // Published, then edited: edited_at set, the same object as the row.
    $this->postJson("/api/v1/admin/announcements/{$draft['id']}/publish", [], p7lAs($author))->assertOk();
    $put = $this->putJson("/api/v1/admin/announcements/{$draft['id']}", ['body' => 'Bring tents.'], p7lAs($author))->assertOk()->json('announcement');
    expect($put)->toBe($row($draft['id']))
        ->and($put['edited_at'])->not->toBeNull()
        ->and(array_keys($put))->toBe(['id', 'title', 'body', 'audience_kind', 'status', 'published_at', 'edited_at', 'hidden_at', 'created_at', 'author', 'attachment', 'reads_count', 'can']);

    // With a file (multipart, _method=PUT): the attachment's details in the same row.
    $put = $this->post("/api/v1/admin/announcements/{$draft['id']}", [
        '_method' => 'PUT', 'attachment' => UploadedFile::fake()->create('programme.pdf', 20, 'application/pdf'),
    ], p7lAs($author))->assertOk()->json('announcement');
    expect($put)->toBe($row($draft['id']))->and($put['attachment']['name'])->toBe('programme.pdf');
});
