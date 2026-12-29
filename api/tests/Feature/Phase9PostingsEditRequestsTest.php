<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Church;
use App\Models\Department;
use App\Models\EditRequest;
use App\Models\Form;
use App\Models\Period;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\User;
use App\Services\Postings\PostingService;
use App\Services\SubmissionService;
use App\Support\Access;
use App\Support\ConferenceClock;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
 * Phase 9 part 5, postings and edit requests (L247, L259.3): "All postings" filtered and paged,
 * "To fix" counting approved holders only with every row's postings, the officers' feed naming the
 * place, roles following a transfer, and the edit-request queue with its statuses, the early end
 * and the IT admin's notice.
 */

function p9eH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p9eWithin(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

/** A sent Sabbath School quarterly report of the pastor's district, its edit window closed. */
function p9eSent(User $pastor): Submission
{
    $submission = p9eWithin(function () use ($pastor) {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();
        $period = Period::query()->where('cycle', 'quarterly')->where('starts_on', '<=', now()->toDateString())->orderByDesc('starts_on')->firstOrFail();
        $submission = SubmissionService::draft($pastor, $form, $period);
        $answers = [
            'head' => ['coordinator_name' => 'Jane Nansubuga', 'coordinator_contact' => '0772000111'],
            'a' => ['a1' => 2, 'a2' => 1, 'a3' => 5, 'a5' => 3, 'a6' => 4, 'a7' => 5],
            'j' => ['j1' => 8, 'j2' => 5, 'j3' => 10, 'j4' => 6],
            'h' => ['h1' => 0, 'h2' => 0, 'h3' => 0, 'h4' => 0],
            'l' => ['l_declaration' => true, 'l_leader_name' => 'Test Pastor'],
        ];
        foreach (['b' => 9, 'c' => 9, 'd' => 7, 'e' => 8, 'f' => 6, 'g' => 7, 'i' => 6] as $section => $count) {
            for ($n = 1; $n <= $count; $n++) {
                $answers[$section]["{$section}{$n}"] = 0;
            }
        }
        SubmissionService::saveDraft($submission, $answers);

        return SubmissionService::submit($submission->refresh(), $pastor);
    });
    $submission->forceFill(['edit_window_ends_at' => now()->subMinute()])->save();

    return $submission;
}

beforeEach(function () {
    /** @var TestCase $this */
    $this->district = $this->district('Bunga Central');
    $this->admin = $this->makeUser('it_admin');
    $this->officer = $this->makeUser('executive_secretary');
    $this->pastor = $this->makeUser('district_pastor', $this->district, attributes: ['name' => 'P9E Bunga Pastor']);
});

// ---------------------------------------------------------------- postings (L247.1)

it('pages "All postings" with filters in {data, meta}, keeping the row shape', function () {
    $headers = p9eH($this->admin);
    $page = $this->getJson('/api/v1/admin/postings?per_page=5', $headers)->assertOk()->json();
    expect(array_keys($page))->toBe(['data', 'meta'])
        ->and(array_keys($page['meta']))->toBe(['current_page', 'last_page', 'per_page', 'total'])
        ->and($page['meta']['per_page'])->toBe(5)->and(count($page['data']))->toBeLessThanOrEqual(5)
        ->and(array_keys($page['data'][0]))->toBe(['id', 'user', 'post_type', 'position', 'district', 'church', 'zone', 'unit', 'status', 'starts_on', 'ends_on', 'handover_from_id', 'end_reason', 'can']);

    $ids = fn (string $query) => collect($this->getJson("/api/v1/admin/postings?per_page=200&{$query}", $headers)->assertOk()->json('data'))->pluck('id');
    $mine = Posting::withoutGlobalScope('conference')->where('user_id', $this->pastor->id)->sole();
    expect($ids("district={$this->district->id}"))->toContain($mine->id)
        ->and($ids("zone={$this->district->zone_id}"))->toContain($mine->id)
        ->and($ids('search=P9E+Bunga')->all())->toBe([$mine->id])
        ->and($ids('search=%25'))->toBeEmpty()
        ->and($ids('position=district_pastor&status=active'))->toContain($mine->id)
        ->and($ids('status=ended'))->not->toContain($mine->id)
        ->and($ids('position=associate_pastor'))->not->toContain($mine->id);
    $this->getJson('/api/v1/admin/postings?per_page=201', $headers)->assertUnprocessable();
    $this->getJson('/api/v1/admin/postings?status=gone', $headers)->assertUnprocessable();
});

it('says on each posting row whether the caller may end or transfer it (L262.5)', function () {
    /** @var TestCase $this */
    $office = Posting::withoutGlobalScope('conference')->where('user_id', $this->officer->id)->sole();
    $mine = Posting::withoutGlobalScope('conference')->where('user_id', $this->pastor->id)->sole();
    // A privileged holder's other posting is refused too (an IT admin posted to a district).
    $otherAdmin = $this->makeUser('it_admin');
    $adminsPost = p9eWithin(fn () => Posting::query()->create([
        'user_id' => $otherAdmin->id, 'post_type' => Posting::TYPE_DISTRICT, 'district_id' => $this->district('Makerere')->id,
        'position' => 'district_pastor', 'status' => 'active', 'starts_on' => now()->subDay()->toDateString(),
    ]));
    $can = fn (User $caller, Posting $posting) => collect($this->getJson("/api/v1/admin/postings?user_id={$posting->user_id}", p9eH($caller))
        ->assertOk()->json('data'))->firstWhere('id', $posting->id)['can'] ?? null;

    expect($can($this->admin, $office))->toBe(['end' => false, 'transfer' => false])
        ->and($can($this->admin, $adminsPost))->toBe(['end' => false, 'transfer' => false])
        ->and($can($this->admin, $mine))->toBe(['end' => true, 'transfer' => true]);
    // The flag matches the server: the refused end answers 403 privileged_account.
    $this->postJson("/api/v1/admin/postings/{$office->id}/end", [], p9eH($this->admin))->assertForbidden()
        ->assertJsonPath('error.code', 'privileged_account');

    // "To fix" gives each of a row's postings the same flags: a second secretary over-fills the office.
    $second = $this->makeUser('executive_secretary');
    $suspended = $this->makeUser('district_pastor', $this->district('Masaka'));
    $suspended->forceFill(['status' => 'suspended', 'suspended_until' => now()->addDays(5)->toDateString(), 'suspension_reason' => 'Review'])->save();
    $fix = collect($this->getJson('/api/v1/admin/postings/to-fix', p9eH($this->admin))->assertOk()->json('data'));
    expect($fix->every(fn (array $r) => collect($r['postings'])->every(fn (array $p) => is_bool($p['can']['end'] ?? null) && is_bool($p['can']['transfer'] ?? null))))->toBeTrue();
    $flags = $fix->flatMap(fn (array $r) => $r['postings'])->keyBy(fn (array $p) => $p['user']['id'] ?? 0);
    expect($flags[$this->officer->id]['can'])->toBe(['end' => false, 'transfer' => false])
        ->and($flags[$second->id]['can'])->toBe(['end' => false, 'transfer' => false])
        ->and($flags[$suspended->id]['can'])->toBe(['end' => true, 'transfer' => true]);

    $owner = $this->makeUser('system_owner');
    app(PermissionRegistrar::class)->setPermissionsTeamId($owner->conference_id);
    $owner->givePermissionTo('postings.manage');
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    expect($can($owner, $office))->toBe(['end' => true, 'transfer' => true]);
});

it('counts approved holders only on "To fix", and gives every row its postings (G10, L259.3)', function () {
    $district = $this->district('Masaka');
    $holder = $this->makeUser('district_pastor', $district, attributes: ['name' => 'P9E Suspended Holder']);
    $holder->forceFill(['status' => 'suspended', 'suspended_until' => now()->addDays(5)->toDateString(), 'suspension_reason' => 'Review'])->save();

    $rows = collect($this->getJson('/api/v1/admin/postings/to-fix', p9eH($this->admin))->assertOk()->json('data'));
    expect($rows->every(fn (array $r) => array_key_exists('postings', $r) && is_array($r['postings'])))->toBeTrue();
    $vacant = $rows->first(fn (array $r) => $r['post_type'] === 'district' && $r['target']['id'] === $district->id && $r['code'] === 'post_vacant');
    expect($vacant)->not->toBeNull()
        ->and($vacant['holders'])->toBe(0)
        ->and($vacant['postings'])->toHaveCount(1)
        ->and($vacant['postings'][0]['user'])->toBe(['id' => $holder->id, 'name' => 'P9E Suspended Holder', 'status' => 'suspended']);
    // An approved holder fills the post.
    expect($rows->first(fn (array $r) => $r['post_type'] === 'district' && $r['target']['id'] === $this->district->id && $r['code'] === 'post_vacant'))->toBeNull();

    $holder->forceFill(['status' => 'approved', 'suspended_until' => null, 'suspension_reason' => null])->save();
    $again = collect($this->getJson('/api/v1/admin/postings/to-fix', p9eH($this->admin))->assertOk()->json('data'));
    expect($again->first(fn (array $r) => $r['post_type'] === 'district' && $r['target']['id'] === $district->id && $r['code'] === 'post_vacant'))->toBeNull();
});

it('names the place of a posting change on the officers\' feed as {type, id, name} (L259.3)', function () {
    $other = $this->district('Makerere');
    $this->postJson("/api/v1/admin/users/{$this->pastor->id}/posting", ['district_id' => $other->id, 'position' => 'district_pastor', 'acknowledge_warnings' => true], p9eH($this->admin))->assertOk();
    $church = p9eWithin(fn () => Church::query()->create(['district_id' => $other->id, 'name' => 'P9E Feed Church', 'type' => 'organised']));
    $treasurer = $this->makeUser('church_treasurer');
    $this->postJson('/api/v1/admin/postings', [
        'user_id' => $treasurer->id, 'post_type' => 'church', 'position' => 'church_treasurer', 'church_id' => $church->id, 'acknowledge_warnings' => true,
    ], p9eH($this->admin))->assertCreated();

    $feed = collect($this->getJson('/api/v1/staff/account-changes', p9eH($this->officer))->assertOk()->json('data'));
    expect($feed->firstWhere('account.id', $this->pastor->id)['posting'])
        ->toBe(['post_type' => 'district', 'position' => 'district_pastor', 'target' => ['type' => 'district', 'id' => $other->id, 'name' => $other->name]])
        ->and($feed->firstWhere('account.id', $treasurer->id)['posting']['target'])->toBe(['type' => 'church', 'id' => $church->id, 'name' => $church->name]);
});

it('moves the role with the post on a transfer, each change audited (L246.5)', function () {
    $next = $this->makeUser('associate_pastor', $this->district('Masaka'), 'associate_pastor');
    $from = Posting::withoutGlobalScope('conference')->where('user_id', $this->pastor->id)->sole();
    $today = ConferenceClock::today();
    $this->postJson('/api/v1/admin/postings/transfer', [
        'posting_id' => $from->id, 'ends_on' => $today, 'to_user_id' => $next->id, 'starts_on' => $today, 'acknowledge_warnings' => true,
    ], p9eH($this->admin))->assertCreated();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($this->cuc()->id);
    expect($this->pastor->fresh()->hasRole(Access::DISTRICT_PASTOR))->toBeFalse()
        ->and($next->fresh()->hasRole(Access::DISTRICT_PASTOR))->toBeTrue();
    $registrar->setPermissionsTeamId(null);
    expect(AuditLog::query()->where('action', 'role.revoke')->where('subject_id', (string) $this->pastor->id)->sole()->meta)->toMatchArray(['role' => Access::DISTRICT_PASTOR, 'via' => 'posting'])
        ->and(AuditLog::query()->where('action', 'role.grant')->where('subject_id', (string) $next->id)->where('meta->role', Access::DISTRICT_PASTOR)->sole()->meta)->toMatchArray(['via' => 'posting']);
});

it('answers create (the "To fix" Assign), end and transfer with the posting\'s can, by the list\'s rule (L263.2)', function () {
    /** @var TestCase $this */
    $today = ConferenceClock::today();
    $masaka = $this->district('Masaka');
    $person = $this->makeUser('district_pastor', attributes: ['name' => 'P9E New Holder']);
    $made = $this->postJson('/api/v1/admin/postings', [
        'user_id' => $person->id, 'post_type' => 'district', 'position' => 'district_pastor', 'district_id' => $masaka->id,
        'starts_on' => $today, 'acknowledge_warnings' => true,
    ], p9eH($this->admin))->assertCreated();
    expect($made->json('posting.can'))->toBe(['end' => true, 'transfer' => true]);

    $next = $this->makeUser('district_pastor', attributes: ['name' => 'P9E Next Holder']);
    $moved = $this->postJson('/api/v1/admin/postings/transfer', [
        'posting_id' => $made->json('posting.id'), 'ends_on' => $today, 'to_user_id' => $next->id, 'starts_on' => $today, 'acknowledge_warnings' => true,
    ], p9eH($this->admin))->assertCreated();
    expect($moved->json('posting.can'))->toBe(['end' => true, 'transfer' => true])
        ->and($moved->json('posting.user.id'))->toBe($next->id);

    $ended = $this->postJson('/api/v1/admin/postings/'.$moved->json('posting.id').'/end', [], p9eH($this->admin))->assertOk();
    expect($ended->json('posting.can'))->toBe(['end' => true, 'transfer' => true]);

    // The same rule as the list: the answer's flags match the row's.
    $row = collect($this->getJson('/api/v1/admin/postings?user_id='.$next->id, p9eH($this->admin))->assertOk()->json('data'))
        ->firstWhere('id', $ended->json('posting.id'));
    expect($row['can'])->toBe($ended->json('posting.can'));

    // A system owner with postings.manage opens an office posting: theirs to end and transfer.
    $owner = $this->makeUser('system_owner');
    app(PermissionRegistrar::class)->setPermissionsTeamId($owner->conference_id);
    $owner->givePermissionTo('postings.manage');
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    $treasurerOffice = p9eWithin(fn () => Department::query()->where('key', 'executive_treasurer')->value('id'));
    $officer = $this->makeUser('district_pastor', attributes: ['name' => 'P9E Office Holder']);
    $office = $this->postJson('/api/v1/admin/postings', [
        'user_id' => $officer->id, 'post_type' => 'unit', 'position' => 'holder', 'department_id' => $treasurerOffice,
        'starts_on' => $today, 'acknowledge_warnings' => true,
    ], p9eH($owner))->assertCreated();
    expect($office->json('posting.can'))->toBe(['end' => true, 'transfer' => true]);
    // ... which the IT admin's list marks as not theirs.
    $asAdmin = collect($this->getJson('/api/v1/admin/postings?user_id='.$officer->id, p9eH($this->admin))->assertOk()->json('data'))
        ->firstWhere('id', $office->json('posting.id'));
    expect($asAdmin['can'])->toBe(['end' => false, 'transfer' => false]);
});

// ---------------------------------------------------------------- edit requests (L247.2)

it('queues edit requests by status, paged, with who decided, and tells the IT admins of a new one', function () {
    $submission = p9eSent($this->pastor);
    $requested = $this->postJson("/api/v1/submissions/{$submission->id}/edit-requests", ['reason' => 'Wrong figure in A1'], p9eH($this->pastor))->assertCreated();
    $id = $requested->json('edit_request.id');

    $notice = AppNotification::withoutGlobalScope('conference')->where('user_id', $this->admin->id)->where('type', 'edit_request_made')->sole();
    expect($notice->data)->toBe(['edit_request_id' => $id])
        ->and($notice->title)->toContain('Sabbath')
        ->and(AppNotification::withoutGlobalScope('conference')->where('user_id', $this->officer->id)->where('type', 'edit_request_made')->exists())->toBeFalse();

    $list = $this->getJson('/api/v1/admin/edit-requests?status=pending', p9eH($this->admin))->assertOk()->json();
    expect(array_keys($list))->toBe(['data', 'meta'])
        ->and($list['meta']['per_page'])->toBe(25)
        ->and($list['data'][0])->toMatchArray(['id' => $id, 'status' => 'pending', 'decided_by' => null, 'decision_note' => null, 'grant_hours' => null, 'ended_early' => false])
        ->and($list['data'][0])->not->toHaveKey('answers');

    $this->postJson("/api/v1/admin/edit-requests/{$id}/end", [], p9eH($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'grant_not_live');
    $this->postJson("/api/v1/admin/edit-requests/{$id}/grant", ['hours' => 169], p9eH($this->admin))->assertUnprocessable();
    $this->postJson("/api/v1/admin/edit-requests/{$id}/grant", ['hours' => 3], p9eH($this->admin))->assertOk()->assertJsonPath('edit_request.status', 'granted');
    $granted = $this->getJson('/api/v1/admin/edit-requests?status=granted', p9eH($this->admin))->assertOk()->json('data');
    expect(collect($granted)->pluck('id')->all())->toBe([$id])
        ->and($granted[0]['decided_by'])->toBe(['id' => $this->admin->id, 'name' => $this->admin->name])
        ->and($granted[0]['grant_hours'])->toBe(3);
    expect($this->getJson('/api/v1/admin/edit-requests?status=expired', p9eH($this->admin))->json('data'))->toBe([]);
    $this->getJson('/api/v1/admin/edit-requests?status=cancelled', p9eH($this->admin))->assertUnprocessable();
});

it('ends a live grant early: editing closes, the requester is told, and it reads expired', function () {
    $submission = p9eSent($this->pastor);
    $id = $this->postJson("/api/v1/submissions/{$submission->id}/edit-requests", ['reason' => 'Wrong figure in A1'], p9eH($this->pastor))->assertCreated()->json('edit_request.id');
    $this->postJson("/api/v1/admin/edit-requests/{$id}/grant", ['hours' => 24], p9eH($this->admin))->assertOk();
    $edit = ['answers' => ['a' => ['a1' => 6]], 'changed_paths' => ['a.a1'], 'reason' => 'Corrected'];

    $ended = $this->postJson("/api/v1/admin/edit-requests/{$id}/end", [], p9eH($this->admin))->assertOk()->json('edit_request');
    expect($ended)->toMatchArray(['status' => 'expired', 'ended_early' => true]);
    $row = EditRequest::withoutGlobalScope('conference')->findOrFail($id);
    expect($row->ended_by)->toBe($this->admin->id)->and($row->isLiveGrant())->toBeFalse()->and($row->status)->toBe('granted');
    $this->postJson("/api/v1/submissions/{$submission->id}/edits", $edit, p9eH($this->pastor))->assertStatus(422);

    $told = AppNotification::withoutGlobalScope('conference')->where('user_id', $this->pastor->id)->where('type', 'edit_grant_ended')->sole();
    expect($told->data)->toBe(['submission_id' => $submission->id])
        ->and(AuditLog::query()->where('action', 'edit_request.end')->where('subject_id', (string) $id)->sole()->meta)->toBe(['submission_id' => $submission->id]);
    expect(collect($this->getJson('/api/v1/admin/edit-requests?status=expired', p9eH($this->admin))->json('data'))->pluck('id')->all())->toBe([$id])
        ->and($this->getJson('/api/v1/admin/edit-requests?status=granted', p9eH($this->admin))->json('data'))->toBe([]);
    $this->postJson("/api/v1/admin/edit-requests/{$id}/end", [], p9eH($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'grant_not_live');
    $this->postJson("/api/v1/admin/edit-requests/{$id}/end", [], p9eH($this->officer))->assertForbidden();
});

it('keeps PostingService::expire ending postings past their date with their roles', function () {
    $posting = Posting::withoutGlobalScope('conference')->where('user_id', $this->pastor->id)->sole();
    $posting->forceFill(['ends_on' => now()->subDays(2)->toDateString()])->save();
    expect(p9eWithin(fn () => PostingService::expire()))->toBeGreaterThanOrEqual(1)
        ->and($posting->fresh()->status)->toBe('ended');
});
