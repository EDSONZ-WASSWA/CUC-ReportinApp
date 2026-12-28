<?php

use App\Models\Announcement;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Conference;
use App\Models\Department;
use App\Models\Posting;
use App\Models\User;
use App\Support\Access;
use App\Support\CurrentConference;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Phase 7, L200 and G1 to G5: announcements by policy (the author or a moderator), the own Sent
 * list, the four audiences in delivery and in the inbox, the inbox's page counts with legacy rows,
 * attachments, edit, hide, unhide and delete, and notifications that follow the announcement.
 */

function p7aIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p7aAs(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p7aDirector(string $unit = 'youth_chaplaincy_music'): User
{
    $user = test()->makeUser('departmental_director');
    test()->postToUnit($user, $unit);

    return $user;
}

function p7aPost(User $author, array $body): array
{
    return test()->postJson('/api/v1/admin/announcements', ['title' => 'Camp meeting', 'body' => 'Bring your tents.'] + $body, p7aAs($author))
        ->assertCreated()->json('announcement');
}

/** The users an audience should reach, read straight from postings and roles (not through AnnouncementAudience). */
function p7aExpected(string $kind): array
{
    return p7aIn(function () use ($kind) {
        $approved = User::query()->where('conference_id', test()->cuc()->id)->where('status', 'approved');
        $current = fn ($q) => $q->where('status', 'active')->where(fn ($s) => $s->whereNull('starts_on')->orWhere('starts_on', '<=', now()->toDateString()))
            ->where(fn ($e) => $e->whereNull('ends_on')->orWhere('ends_on', '>=', now()->toDateString()));
        $unitsOf = fn (string $kindOfUnit) => Department::query()->where('kind', $kindOfUnit)->pluck('id');

        return match ($kind) {
            'everyone' => $approved->pluck('id'),
            'pastors' => $approved->whereHas('postings', fn ($q) => $current($q)->where('post_type', Posting::TYPE_DISTRICT)->whereIn('position', Posting::PASTOR_POSITIONS))->pluck('id'),
            'departmentals' => $approved->whereHas('postings', fn ($q) => $current($q)->where('post_type', Posting::TYPE_UNIT)->whereIn('department_id', $unitsOf('department')))->pluck('id'),
            'officers' => $approved->where(fn ($q) => $q->whereHas('postings', fn ($p) => $current($p)->where('post_type', Posting::TYPE_UNIT)->whereIn('department_id', $unitsOf('office')))
                ->orWhereHas('roles', fn ($r) => $r->whereIn('name', Access::OFFICERS)))->pluck('id'),
        };
    })->map(fn ($id) => (int) $id)->sort()->values()->all();
}

beforeEach(function () {
    $this->author = p7aDirector();
    $this->pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $this->president = $this->makeUser('president');
    $this->treasurer = $this->makeUser('church_treasurer');
    $this->admin = $this->makeUser('it_admin');
});

test('each of the four audiences reaches exactly its users, in delivery and in the inbox', function (string $kind) {
    $a = p7aPost($this->author, ['audience_kind' => $kind]);
    $delivered = AppNotification::withoutGlobalScope('conference')->where('announcement_id', $a['id'])->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    expect($delivered)->toBe(p7aExpected($kind))
        ->and(AppNotification::withoutGlobalScope('conference')->where('announcement_id', $a['id'])->get()->every(fn ($n) => $n->type === 'announcement' && $n->data['announcement_id'] === $a['id']))->toBeTrue();

    $reaches = ['everyone' => ['pastor', 'president', 'treasurer', 'admin'], 'pastors' => ['pastor'], 'departmentals' => [], 'officers' => ['president']][$kind];
    foreach (['pastor', 'president', 'treasurer', 'admin'] as $who) {
        $inbox = collect($this->getJson('/api/v1/announcements', p7aAs($this->{$who}))->assertOk()->json('data'))->pluck('id');
        expect($inbox->contains($a['id']))->toBe(in_array($who, $reaches, true), "{$kind} → {$who}");
    }
    // The author's own unit is a department: departmentals reach the author too.
    expect(in_array($this->author->id, $delivered, true))->toBe(in_array($kind, ['everyone', 'departmentals'], true));
})->with(['everyone', 'departmentals', 'pastors', 'officers']);

test('G1, G2, G3: a sender lists and manages only their own; the moderator lists and manages all, never the raw audience or path', function () {
    $mine = p7aPost($this->author, ['audience_kind' => 'pastors', 'publish' => false]);
    $other = p7aDirector('women_children');
    $theirs = p7aPost($other, ['audience_kind' => 'everyone']);

    $list = $this->getJson('/api/v1/admin/announcements', p7aAs($this->author))->assertOk()->json();
    expect(collect($list['data'])->pluck('id')->all())->toBe([$mine['id']])
        ->and($list['meta'])->toMatchArray(['current_page' => 1, 'total' => 1])
        ->and($list['data'][0])->not->toHaveKey('audience')->not->toHaveKey('attachment_path')
        ->and($list['data'][0])->toMatchArray(['status' => 'draft', 'audience_kind' => 'pastors', 'author' => ['id' => $this->author->id, 'name' => $this->author->name]])
        ->and($list['data'][0]['can'])->toBe(['edit' => true, 'publish' => true, 'hide' => true, 'unhide' => false, 'delete' => true]);
    $all = collect($this->getJson('/api/v1/admin/announcements', p7aAs($this->admin))->assertOk()->json('data'));
    expect($all->pluck('id'))->toContain($mine['id'])->toContain($theirs['id'])
        ->and($all->firstWhere('id', $theirs['id'])['author']['id'])->toBe($other->id);

    foreach ([['post', "{$mine['id']}/publish"], ['put', "{$mine['id']}"], ['post', "{$mine['id']}/hide"], ['post', "{$mine['id']}/unhide"], ['delete', "{$mine['id']}"]] as [$method, $path]) {
        // L211.5: another author's announcement does not exist for a sender without moderate.
        $this->json(strtoupper($method), "/api/v1/admin/announcements/{$path}", ['title' => 'Taken over'], p7aAs($other))
            ->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }
    $this->postJson("/api/v1/admin/announcements/{$mine['id']}/publish", [], p7aAs($this->admin))->assertOk()->assertJsonPath('announcement.status', 'published');
    $this->putJson("/api/v1/admin/announcements/{$theirs['id']}", ['title' => 'Moderated'], p7aAs($this->admin))->assertOk();

    // Zone leaders do not send (G11); the old JSON audience is no longer written.
    $leader = $this->makeUser('zone_leader');
    $this->postJson('/api/v1/admin/announcements', ['title' => 't', 'body' => 'b', 'audience_kind' => 'everyone'], p7aAs($leader))->assertForbidden();
    $this->postJson('/api/v1/admin/announcements', ['title' => 't', 'body' => 'b', 'audience' => ['roles' => ['president']]], p7aAs($this->author))->assertUnprocessable();
});

test('G5: notifications follow the announcement: hide withdraws, unhide restores, edit rewrites, delete withdraws', function () {
    $a = p7aPost($this->author, ['audience_kind' => 'pastors']);
    $inbox = fn () => collect($this->getJson('/api/v1/notifications', p7aAs($this->pastor))->assertOk()->json('data'))->where('data.announcement_id', $a['id']);
    $unread = fn () => $this->getJson('/api/v1/notifications/unread-count', p7aAs($this->pastor))->assertOk()->json('unread');
    expect($inbox())->toHaveCount(1);
    $note = $inbox()->first();
    $this->postJson("/api/v1/notifications/{$note['id']}/read", [], p7aAs($this->pastor))->assertOk();
    $before = $unread();

    $this->postJson("/api/v1/admin/announcements/{$a['id']}/hide", [], p7aAs($this->author))->assertOk()->assertJsonPath('announcement.status', 'hidden');
    expect($inbox())->toHaveCount(0)
        ->and(collect($this->getJson('/api/v1/announcements', p7aAs($this->pastor))->json('data'))->pluck('id'))->not->toContain($a['id']);
    $this->putJson("/api/v1/admin/announcements/{$a['id']}", ['title' => 'Camp meeting moved', 'body' => 'Now in March.'], p7aAs($this->author))
        ->assertOk()->assertJsonPath('announcement.title', 'Camp meeting moved');
    $this->postJson("/api/v1/admin/announcements/{$a['id']}/unhide", [], p7aAs($this->author))->assertOk()->assertJsonPath('announcement.status', 'published');
    $back = $inbox()->first();
    expect($back['id'])->toBe($note['id'])->and($back['title'])->toBe('Camp meeting moved')->and($back['body'])->toBe('Now in March.')
        ->and($back['read_at'])->not->toBeNull()->and($unread())->toBe($before);
    $row = collect($this->getJson('/api/v1/announcements', p7aAs($this->pastor))->json('data'))->firstWhere('id', $a['id']);
    expect($row['edited_at'])->not->toBeNull();

    $this->deleteJson("/api/v1/admin/announcements/{$a['id']}", [], p7aAs($this->author))->assertOk();
    expect($inbox())->toHaveCount(0)
        ->and(p7aIn(fn () => Announcement::withTrashed()->find($a['id'])->trashed()))->toBeTrue()
        ->and(AppNotification::withoutGlobalScope('conference')->withTrashed()->where('announcement_id', $a['id'])->count())->toBe(count(p7aExpected('pastors')));
});

test('drafts, attachments and the rules of a published announcement', function () {
    Storage::fake('local');
    $file = UploadedFile::fake()->create('programme.pdf', 120, 'application/pdf');
    $draft = $this->post('/api/v1/admin/announcements', ['title' => 'Draft', 'body' => 'Later.', 'audience_kind' => 'officers', 'publish' => '0', 'attachment' => $file], p7aAs($this->author))
        ->assertCreated()->json('announcement');
    expect($draft['attachment'])->toMatchArray(['name' => 'programme.pdf', 'mime' => 'application/pdf'])
        ->and(AppNotification::withoutGlobalScope('conference')->where('announcement_id', $draft['id'])->count())->toBe(0);
    // A draft may change its audience and is never marked edited.
    $this->putJson("/api/v1/admin/announcements/{$draft['id']}", ['audience_kind' => 'pastors'], p7aAs($this->author))
        ->assertOk()->assertJsonPath('announcement.audience_kind', 'pastors')->assertJsonPath('announcement.edited_at', null);
    $this->postJson("/api/v1/admin/announcements/{$draft['id']}/publish", [], p7aAs($this->author))->assertOk();
    $this->postJson("/api/v1/admin/announcements/{$draft['id']}/publish", [], p7aAs($this->author))->assertUnprocessable()->assertJsonPath('error.code', 'already_published');
    $this->putJson("/api/v1/admin/announcements/{$draft['id']}", ['audience_kind' => 'everyone'], p7aAs($this->author))->assertUnprocessable()->assertJsonPath('error.code', 'audience_locked');

    $row = collect($this->getJson('/api/v1/announcements', p7aAs($this->pastor))->assertOk()->json('data'))->firstWhere('id', $draft['id']);
    expect($row['has_attachment'])->toBeTrue()->and($row['attachment']['name'])->toBe('programme.pdf')->and($row['audience_kind'])->toBe('pastors');
    $this->get("/api/v1/announcements/{$draft['id']}/attachment", p7aAs($this->pastor))->assertOk();
    $this->get("/api/v1/announcements/{$draft['id']}/attachment", p7aAs($this->treasurer))->assertNotFound();
    // Removing the attachment.
    $this->putJson("/api/v1/admin/announcements/{$draft['id']}", ['remove_attachment' => true], p7aAs($this->author))
        ->assertOk()->assertJsonPath('announcement.attachment', null);

    // A hidden draft cannot be published.
    $hidden = p7aPost($this->author, ['audience_kind' => 'everyone', 'publish' => false]);
    $this->postJson("/api/v1/admin/announcements/{$hidden['id']}/hide", [], p7aAs($this->author))->assertOk();
    $this->postJson("/api/v1/admin/announcements/{$hidden['id']}/publish", [], p7aAs($this->author))->assertUnprocessable()->assertJsonPath('error.code', 'announcement_hidden');
});

test('G4: the inbox is filtered in SQL, legacy rows included, so the page counts are right', function () {
    $conferenceId = $this->cuc()->id;
    $make = fn (array $attrs) => p7aIn(fn () => Announcement::query()->create([
        'conference_id' => $conferenceId, 'author_id' => $this->author->id, 'title' => 'x', 'body' => 'y', 'published_at' => now(),
    ] + $attrs));
    foreach (range(1, 20) as $i) {
        $make(['audience_kind' => 'officers', 'audience' => []]); // not for the pastor
    }
    foreach (range(1, 24) as $i) {
        $make(['audience_kind' => 'pastors', 'audience' => []]);
    }
    $make(['audience_kind' => 'legacy', 'audience' => ['district_ids' => [$this->district('Makerere')->id]]]);      // the pastor's district
    $make(['audience_kind' => 'legacy', 'audience' => ['roles' => ['president']]]);                                // not the pastor
    $make(['audience_kind' => 'legacy', 'audience' => ['zone_ids' => [$this->district('Makerere')->zone_id]]]);    // the pastor's zone
    $first = $this->getJson('/api/v1/announcements', p7aAs($this->pastor))->assertOk()->json();
    $expected = 24 + 2 + p7aIn(fn () => Announcement::query()->whereNotNull('published_at')->whereNull('hidden_at')->where('audience_kind', 'everyone')->count());
    expect($first['total'])->toBe($expected)
        ->and($first['data'])->toHaveCount(min(25, $expected))
        ->and($first['last_page'])->toBe((int) ceil($expected / 25));
    $second = $this->getJson('/api/v1/announcements?page=2', p7aAs($this->pastor))->assertOk()->json('data');
    expect(count($first['data']) + count($second))->toBe(min(50, $expected));
});

test('L203.5: one announcement by id: its audience while published, its author and the IT admin in any state, 404 for anyone else', function () {
    $a = p7aPost($this->author, ['audience_kind' => 'pastors']);
    $url = "/api/v1/announcements/{$a['id']}";
    $audits = fn () => AuditLog::withoutGlobalScope('conference')->count();

    // The audience reads exactly the inbox item; reading marks nothing read and audits nothing.
    $row = collect($this->getJson('/api/v1/announcements', p7aAs($this->pastor))->assertOk()->json('data'))->firstWhere('id', $a['id']);
    $before = $audits();
    expect($this->getJson($url, p7aAs($this->pastor))->assertOk()->json())->toBe([...$row, 'state' => 'published'])
        ->and($row['read'])->toBeFalse()
        ->and(DB::table('announcement_reads')->where('announcement_id', $a['id'])->count())->toBe(0)
        ->and($audits())->toBe($before);
    $this->postJson("{$url}/read", [], p7aAs($this->pastor))->assertOk();
    expect($this->getJson($url, p7aAs($this->pastor))->assertOk()->json('read'))->toBeTrue();

    // Not in the audience: 404, the same answer as for an id that does not exist.
    $this->getJson($url, p7aAs($this->treasurer))->assertNotFound()->assertJsonPath('error.code', 'not_found');
    $this->getJson($url, p7aAs($this->president))->assertNotFound();
    $this->getJson('/api/v1/announcements/99999999', p7aAs($this->pastor))->assertNotFound()->assertJsonPath('error.code', 'not_found');

    // Hidden: gone for the audience; the author and the IT admin still read it.
    $this->postJson("/api/v1/admin/announcements/{$a['id']}/hide", [], p7aAs($this->author))->assertOk();
    $this->getJson($url, p7aAs($this->pastor))->assertNotFound();
    $this->getJson($url, p7aAs($this->author))->assertOk()->assertJsonPath('id', $a['id'])->assertJsonPath('title', 'Camp meeting');
    $this->getJson($url, p7aAs($this->admin))->assertOk()->assertJsonPath('id', $a['id']);

    // An unpublished draft: 404 for its audience, readable by its author and the IT admin.
    $draft = p7aPost($this->author, ['audience_kind' => 'pastors', 'publish' => false]);
    $this->getJson("/api/v1/announcements/{$draft['id']}", p7aAs($this->pastor))->assertNotFound();
    $this->getJson("/api/v1/announcements/{$draft['id']}", p7aAs($this->author))->assertOk()->assertJsonPath('published_at', null);
    $this->getJson("/api/v1/announcements/{$draft['id']}", p7aAs($this->admin))->assertOk();
    // Another sender is neither author nor moderator.
    $this->getJson("/api/v1/announcements/{$draft['id']}", p7aAs(p7aDirector('women_children')))->assertNotFound();

    // Another conference's announcement is not found, even for a moderator who wrote it.
    $other = Conference::query()->create(['name' => 'Other Conference P7A', 'slug' => 'other-p7a']);
    $foreign = app(CurrentConference::class)->within($other->id, fn () => Announcement::query()->create([
        'conference_id' => $other->id, 'author_id' => $this->admin->id, 'title' => 'Elsewhere', 'body' => 'Not yours.',
        'audience_kind' => 'everyone', 'audience' => [], 'published_at' => now(),
    ]));
    $this->getJson("/api/v1/announcements/{$foreign->id}", p7aAs($this->admin))->assertNotFound();
    $this->getJson("/api/v1/announcements/{$foreign->id}", p7aAs($this->pastor))->assertNotFound();
});
