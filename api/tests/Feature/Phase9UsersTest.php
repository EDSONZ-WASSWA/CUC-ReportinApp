<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Church;
use App\Models\Department;
use App\Models\District;
use App\Models\LoginChallenge;
use App\Models\Posting;
use App\Models\RevokedToken;
use App\Models\SignInLock;
use App\Models\User;
use App\Services\Auth\SignInLocks;
use App\Support\ConferenceClock;
use App\Support\CurrentConference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
 * Phase 9 part 5, accounts (L246, L259): the users list with its filters and row fields, the
 * cascade's steps, the account checks and confirmed warnings, suspension (sign-in, old tokens, the
 * hourly lift, the console), the person's security panel with unlock, sign-out and the
 * second-step reset, and the reason a rejected registration needs.
 */

function p9uH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** GET /me with a raw bearer token, the guard forgotten first. */
function p9uMe(string $token)
{
    Auth::forgetGuards();

    return test()->getJson('/api/v1/me', ['Authorization' => "Bearer {$token}"]);
}

function p9uDay(int $days): string
{
    return CarbonImmutable::parse(ConferenceClock::today())->addDays($days)->toDateString();
}

function p9uGrantPrivileged(User $user): void
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($user->conference_id);
    $user->givePermissionTo('accounts.privileged.manage');
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
}

function p9uNotices(User $user): array
{
    return AppNotification::withoutGlobalScope('conference')->where('user_id', $user->id)->where('type', 'account_changed_by_admin')
        ->orderBy('id')->get()->map(fn (AppNotification $n) => $n->data['change'] ?? null)->all();
}

/** Locks the account's email and its second step, as five and ten failures would. */
function p9uLock(User $user): void
{
    $now = now();
    foreach ([[SignInLock::IDENTIFIER, SignInLocks::identifierHash((string) $user->email)], [SignInLock::SECOND_STEP, SignInLocks::secondStepHash($user->id)]] as [$scope, $hash]) {
        SignInLock::query()->insert([
            'conference_id' => $user->conference_id, 'user_id' => $user->id, 'scope' => $scope, 'key_hash' => $hash,
            'level' => 1, 'locked_until' => $now->copy()->addMinutes(15), 'last_locked_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}

beforeEach(function () {
    /** @var TestCase $this */
    Notification::fake();
    $this->district = $this->district('Bunga Central');
    $this->admin = $this->makeUser('it_admin');
    $this->officer = $this->makeUser('executive_secretary');
    $this->pastor = $this->makeUser('district_pastor', $this->district, attributes: ['email' => 'p9u.pastor@example.test']);
});

// ---------------------------------------------------------------- the list (L246.1)

it('pages the users list in the paginator shape with the new row fields and filters', function () {
    $headers = p9uH($this->admin);
    $active = $this->makeUser('district_pastor', $this->district('Makerere'), attributes: ['name' => 'P9U Active Pastor']);
    $active->createToken('phone')->accessToken->forceFill(['last_used_at' => now()->addMinute()])->save();
    $unenrolled = $this->makeUser('associate_pastor', $this->district('Masaka'), 'associate_pastor', ['name' => 'P9U Unenrolled']);
    $suspended = $this->makeUser('district_pastor', attributes: ['name' => 'P9U Suspended']);
    $suspended->forceFill(['status' => 'suspended', 'suspended_until' => p9uDay(5), 'suspension_reason' => 'Under review'])->save();
    $locked = $this->makeUser('district_pastor', attributes: ['name' => 'P9U Locked']);
    p9uLock($locked);

    $page = $this->getJson('/api/v1/admin/users?per_page=10', $headers)->assertOk();
    expect(array_keys($page->json()))->toContain('data', 'current_page', 'last_page', 'per_page', 'total')
        ->and($page->json('per_page'))->toBe(10)
        ->and(array_keys($page->json('data.0')))->toContain('last_activity_at', 'suspended_until', 'second_step', 'locked', 'privileged', 'can');

    $find = fn (string $query, User $user) => collect($this->getJson("/api/v1/admin/users?per_page=100&{$query}", $headers)->assertOk()->json('data'))->firstWhere('id', $user->id);
    expect($find('status=suspended', $suspended))->toMatchArray(['status' => 'suspended', 'suspended_until' => p9uDay(5)])
        ->and($find('status=suspended', $active))->toBeNull()
        ->and($find('locked=1', $locked)['locked'])->toBeTrue()
        ->and($find('locked=1', $active))->toBeNull()
        ->and($find('second_step=missing', $unenrolled)['second_step'])->toBe(['required' => true, 'enabled' => false])
        ->and($find('second_step=missing', $this->admin))->toBeNull()
        ->and($find('second_step=enabled', $this->admin)['second_step']['enabled'])->toBeTrue();

    // The newest token use first; an officer is privileged and not the IT admin's to manage.
    $sorted = $this->getJson('/api/v1/admin/users?sort=last_activity&per_page=10', $headers)->assertOk()->json('data');
    expect($sorted[0]['id'])->toBe($active->id)->and($sorted[0]['last_activity_at'])->not->toBeNull();
    expect($find('search='.urlencode($this->officer->name), $this->officer))->toMatchArray(['privileged' => true, 'can' => ['manage' => false]])
        ->and($find('search=P9U', $active))->toMatchArray(['privileged' => false, 'can' => ['manage' => true], 'locked' => false]);
    expect(collect($this->getJson('/api/v1/admin/users?search=%25', $headers)->assertOk()->json('data')))->toBeEmpty();

    // Church and department: a current posting there.
    $church = app(CurrentConference::class)->within($this->district->conference_id, fn () => Church::query()->create(['district_id' => $this->district->id, 'name' => 'P9U List Church', 'type' => 'organised']));
    $treasurer = $this->makeUser('church_treasurer');
    app(CurrentConference::class)->within($treasurer->conference_id, fn () => Posting::query()->create([
        'user_id' => $treasurer->id, 'post_type' => Posting::TYPE_CHURCH, 'church_id' => $church->id, 'district_id' => $this->district->id,
        'position' => 'church_treasurer', 'status' => 'active', 'starts_on' => ConferenceClock::today(),
    ]));
    $unit = Department::withoutGlobalScope('conference')->where('conference_id', $this->admin->conference_id)->where('kind', 'department')->firstOrFail();
    $director = $this->makeUser('departmental_director');
    app(CurrentConference::class)->within($director->conference_id, fn () => Posting::query()->create([
        'user_id' => $director->id, 'post_type' => Posting::TYPE_UNIT, 'department_id' => $unit->id, 'position' => 'director', 'status' => 'active',
        'starts_on' => ConferenceClock::today(),
    ]));
    expect($find("church={$church->id}", $treasurer))->not->toBeNull()->and($find("church={$church->id}", $active))->toBeNull()
        ->and($find("department={$unit->id}", $director))->not->toBeNull()->and($find("department={$unit->id}", $treasurer))->toBeNull();

    // Zone (L262.4): posted to the zone, or to a district or a church in it. A treasurer posted to a
    // church only (no district on the posting) is found through the church's district.
    $zoneId = (int) $this->district->zone_id;
    $leader = $this->makeUser('zone_leader', attributes: ['name' => 'P9U Zone Leader']);
    $this->postToZone($leader, $zoneId);
    $churchOnly = $this->makeUser('church_treasurer', attributes: ['name' => 'P9U Church Only']);
    app(CurrentConference::class)->within($churchOnly->conference_id, fn () => Posting::query()->create([
        'user_id' => $churchOnly->id, 'post_type' => Posting::TYPE_CHURCH, 'church_id' => $church->id,
        'position' => 'church_treasurer', 'status' => 'active', 'starts_on' => ConferenceClock::today(),
    ]));
    $elsewhere = $this->makeUser('district_pastor', District::withoutGlobalScope('conference')->where('conference_id', $this->district->conference_id)
        ->where('zone_id', '!=', $zoneId)->firstOrFail(), attributes: ['name' => 'P9U Other Zone']);
    expect($find("zone={$zoneId}", $leader))->not->toBeNull()
        ->and($find("zone={$zoneId}", $this->pastor))->not->toBeNull()
        ->and($find("zone={$zoneId}", $treasurer))->not->toBeNull()
        ->and($find("zone={$zoneId}", $churchOnly))->not->toBeNull()
        ->and($find("zone={$zoneId}", $elsewhere))->toBeNull()
        ->and($find("zone={$zoneId}", $director))->toBeNull();

    $this->getJson('/api/v1/admin/users?per_page=5', $headers)->assertUnprocessable();
    $this->getJson('/api/v1/admin/users?sort=email', $headers)->assertUnprocessable();
    $this->getJson('/api/v1/admin/users?second_step=off', $headers)->assertUnprocessable();
});

it('lists the cascade\'s steps per role; officers are creatable by system-owner rights only (L246.2)', function () {
    $roles = $this->getJson('/api/v1/admin/users/form-options', p9uH($this->admin))->assertOk()->json('roles');
    expect(array_column($roles, 'role'))->toBe(['district_pastor', 'associate_pastor', 'church_treasurer', 'zone_leader', 'departmental_director', 'president', 'executive_secretary', 'executive_treasurer']);
    $by = collect($roles)->keyBy('role');
    expect($by['church_treasurer'])->toMatchArray(['steps' => ['zone', 'district', 'church'], 'positions' => ['church_treasurer', 'assistant_treasurer'], 'privileged' => false, 'can_create' => true])
        ->and($by['district_pastor']['optional'])->toBe(['church', 'zone_leader'])
        ->and($by['president'])->toMatchArray(['privileged' => true, 'can_create' => false, 'positions' => ['holder']]);

    p9uGrantPrivileged($this->admin);
    expect(collect($this->getJson('/api/v1/admin/users/form-options', p9uH($this->admin->fresh()))->json('roles'))->firstWhere('role', 'president')['can_create'])->toBeTrue();
    $this->getJson('/api/v1/admin/users/form-options', p9uH($this->pastor))->assertForbidden();
});

it('checks a new account\'s place and positions, and takes the positions the picker sends', function () {
    $headers = p9uH($this->admin);
    $base = fn (string $email) => ['name' => 'P9U New', 'email' => $email];
    $elsewhere = District::withoutGlobalScope('conference')->where('zone_id', '!=', $this->district->zone_id)->firstOrFail();

    $this->postJson('/api/v1/admin/users', $base('p9u.n1@example.test') + ['role' => 'district_pastor', 'zone_id' => $this->district->zone_id, 'district_id' => $elsewhere->id], $headers)
        ->assertUnprocessable()->assertJsonPath('error.code', 'district_not_in_zone');
    $this->postJson('/api/v1/admin/users', $base('p9u.n2@example.test') + ['role' => 'zone_leader', 'zone_id' => $this->district->zone_id, 'position' => 'director'], $headers)
        ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_position');
    $this->postJson('/api/v1/admin/users', $base('p9u.n3@example.test') + ['role' => 'district_pastor', 'district_id' => 99999999], $headers)
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');

    // A retired district takes no new posting (L83).
    $retired = $this->district('Masaka');
    $retired->forceFill(['retired_on' => ConferenceClock::today()])->save();
    $this->postJson('/api/v1/admin/users', $base('p9u.n4@example.test') + ['role' => 'associate_pastor', 'district_id' => $retired->id, 'acknowledge_warnings' => true], $headers)
        ->assertUnprocessable()->assertJsonPath('error.code', 'item_retired');
    expect(User::query()->where('email', 'like', 'p9u.n%')->count())->toBe(0);

    // What the app's picker sends: the role's own position (zone_leader, director, assistant_treasurer).
    $this->postJson('/api/v1/admin/users', $base('p9u.n5@example.test') + ['role' => 'zone_leader', 'position' => 'zone_leader', 'zone_id' => $this->district->zone_id, 'acknowledge_warnings' => true], $headers)
        ->assertCreated();
    $church = app(CurrentConference::class)->within($this->district->conference_id, fn () => Church::query()->create(['district_id' => $this->district->id, 'name' => 'P9U Store Church', 'type' => 'organised']));
    $assistant = $this->postJson('/api/v1/admin/users', $base('p9u.n6@example.test') + [
        'role' => 'church_treasurer', 'position' => 'assistant_treasurer', 'zone_id' => $this->district->zone_id, 'district_id' => $this->district->id,
        'church_id' => $church->id, 'acknowledge_warnings' => true,
    ], $headers)->assertCreated();
    expect(Posting::withoutGlobalScope('conference')->where('user_id', $assistant->json('user.id'))->sole()->only(['post_type', 'position', 'church_id']))
        ->toBe(['post_type' => 'church', 'position' => 'assistant_treasurer', 'church_id' => $church->id]);
});

// ---------------------------------------------------------------- suspension (L246.4)

it('suspends until a date: devices are told, sign-in names the date, and only unsuspend ends it', function () {
    $headers = p9uH($this->admin);
    [$phone, $laptop] = [$this->pastor->createToken('phone')->plainTextToken, $this->pastor->createToken('laptop')->plainTextToken];
    $url = "/api/v1/admin/users/{$this->pastor->id}";

    foreach ([['until' => ConferenceClock::today(), 'reason' => 'Under review'], ['until' => p9uDay(367), 'reason' => 'Under review'],
        ['until' => p9uDay(3), 'reason' => 'no'], ['until' => '2027-02-30', 'reason' => 'Under review'], ['reason' => 'Under review']] as $bad) {
        $this->postJson("{$url}/suspend", $bad, $headers)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    }
    $this->postJson("/api/v1/admin/users/{$this->officer->id}/suspend", ['until' => p9uDay(3), 'reason' => 'Under review'], $headers)
        ->assertForbidden()->assertJsonPath('error.code', 'privileged_account');

    $until = p9uDay(366);
    $this->postJson("{$url}/suspend", ['until' => $until, 'reason' => '  Under review  '], $headers)->assertOk()
        ->assertJsonPath('user.status', 'suspended')->assertJsonPath('user.suspended_until', $until);
    expect($this->pastor->fresh()->suspension_reason)->toBe('Under review')
        ->and(RevokedToken::withoutGlobalScope('conference')->where('user_id', $this->pastor->id)->pluck('reason')->unique()->all())->toBe(['suspended'])
        ->and(AuditLog::query()->where('action', 'user.suspend')->where('subject_id', (string) $this->pastor->id)->sole()->meta)
        ->toBe(['until' => $until, 'reason' => 'Under review']);
    foreach ([$phone, $laptop] as $token) {
        p9uMe($token)->assertUnauthorized()->assertJsonPath('error.code', 'account_suspended');
    }
    $this->getJson($url, $headers)->assertOk()->assertJsonPath('user.suspension_reason', 'Under review');

    // Sign-in: 403 with the last day, never the reason.
    Auth::forgetGuards();
    $login = $this->postJson('/api/v1/auth/login', ['identifier' => 'p9u.pastor@example.test', 'password' => 'password'])
        ->assertForbidden()->assertJsonPath('error.code', 'account_suspended')->assertJsonPath('error.details.until', $until);
    expect($login->json('error.message'))->toContain($until)->not->toContain('Under review')
        ->and(AuditLog::query()->where('action', 'auth.login_failed')->where('subject_id', (string) $this->pastor->id)->latest('id')->first()->meta)
        ->toBe(['reason' => 'account_suspended']);

    $this->postJson("{$url}/suspend", ['until' => p9uDay(3), 'reason' => 'Again'], p9uH($this->admin))->assertStatus(409)->assertJsonPath('error.details.status', 'suspended');
    $this->postJson("{$url}/reactivate", [], p9uH($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'invalid_status');

    $this->postJson("{$url}/unsuspend", [], p9uH($this->admin))->assertOk()->assertJsonPath('user.status', 'approved')->assertJsonPath('user.suspended_until', null);
    expect($this->pastor->fresh()->suspension_reason)->toBeNull()
        ->and(AuditLog::query()->where('action', 'user.unsuspend')->where('subject_id', (string) $this->pastor->id)->sole()->user_id)->toBe($this->admin->id);
    p9uMe($phone)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson("{$url}/unsuspend", [], p9uH($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'invalid_status');

    // One's own account: 422 self_action (with the right to manage privileged accounts, so the guard passes).
    p9uGrantPrivileged($this->admin);
    $this->postJson("/api/v1/admin/users/{$this->admin->id}/suspend", ['until' => p9uDay(3), 'reason' => 'Self'], p9uH($this->admin->fresh()))
        ->assertUnprocessable()->assertJsonPath('error.code', 'self_action');

    // A suspended account may be deactivated; the suspension ends with it.
    $this->postJson("{$url}/suspend", ['until' => p9uDay(3), 'reason' => 'Under review'], p9uH($this->admin))->assertOk();
    $this->postJson("{$url}/deactivate", [], p9uH($this->admin))->assertOk()->assertJsonPath('user.status', 'deactivated');
    expect($this->pastor->fresh()->only(['suspended_until', 'suspension_reason']))->toBe(['suspended_until' => null, 'suspension_reason' => null]);
});

it('lifts an ended suspension hourly, or at once at sign-in, audited as automatic', function () {
    $lifted = $this->makeUser('departmental_director', attributes: ['email' => 'p9u.lift@example.test']);
    $waiting = $this->makeUser('departmental_director');
    $lifted->forceFill(['status' => 'suspended', 'suspended_until' => p9uDay(-1), 'suspension_reason' => 'Done'])->save();
    $waiting->forceFill(['status' => 'suspended', 'suspended_until' => ConferenceClock::today(), 'suspension_reason' => 'Still'])->save();

    Artisan::call('users:lift-suspensions');
    expect($lifted->fresh()->only(['status', 'suspended_until', 'suspension_reason']))->toBe(['status' => 'approved', 'suspended_until' => null, 'suspension_reason' => null])
        ->and($waiting->fresh()->status)->toBe('suspended');
    $entry = AuditLog::query()->where('action', 'user.unsuspend')->where('subject_id', (string) $lifted->id)->sole();
    expect($entry->user_id)->toBeNull()->and($entry->meta)->toBe(['automatic' => true])->and($entry->conference_id)->toBe($lifted->conference_id);

    // At sign-in, a suspension whose last day has passed lifts at once.
    $lifted->refresh()->forceFill(['status' => 'suspended', 'suspended_until' => p9uDay(-2), 'suspension_reason' => 'Done'])->save();
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/login', ['identifier' => 'p9u.lift@example.test', 'password' => 'password'])->assertOk()->assertJsonStructure(['token']);
    expect($lifted->fresh()->status)->toBe('approved')
        ->and(AuditLog::query()->where('action', 'user.unsuspend')->where('subject_id', (string) $lifted->id)->count())->toBe(2);
});

it('suspends and unsuspends privileged accounts at the console only (users:privileged)', function () {
    $run = function (string $action, array $arguments) {
        Auth::forgetGuards();
        $code = Artisan::call('users:privileged', ['action' => $action, '--by' => 'Owner At Console', '--conference' => 'cuc', ...$arguments]);

        return [$code, Artisan::output()];
    };
    [$code, $output] = $run('suspend', ['target' => (string) $this->officer->id, '--until' => p9uDay(10), '--reason' => 'Leave of absence']);
    expect($code)->toBe(0)->and($output)->toContain(p9uDay(10))
        ->and($this->officer->fresh()->status)->toBe('suspended');
    $entry = AuditLog::query()->where('action', 'user.suspend')->where('subject_id', (string) $this->officer->id)->sole();
    expect($entry->user_id)->toBeNull()->and($entry->meta)->toMatchArray(['via' => 'console', 'operator' => 'Owner At Console', 'until' => p9uDay(10)]);

    expect($run('suspend', ['target' => (string) $this->officer->id, '--until' => p9uDay(10), '--reason' => 'Again'])[1])->toContain('invalid_status');
    expect($run('unsuspend', ['target' => (string) $this->officer->id])[0])->toBe(0)
        ->and($this->officer->fresh()->status)->toBe('approved');
    [$code, $output] = $run('suspend', ['target' => (string) $this->pastor->id, '--until' => p9uDay(10), '--reason' => 'Not mine']);
    expect($code)->toBe(1)->and($output)->toContain('not_privileged')->and($this->pastor->fresh()->status)->toBe('approved');
    [$code, $output] = $run('suspend', ['target' => (string) $this->officer->id, '--until' => ConferenceClock::today(), '--reason' => 'Too soon']);
    expect($code)->toBe(1)->and($this->officer->fresh()->status)->toBe('approved');
});

// ---------------------------------------------------------------- the security panel (L246.6)

it('shows the security panel with recent sign-ins, sessions and locks, without report content', function () {
    $director = $this->makeUser('departmental_director', attributes: ['email' => 'p9u.director@example.test']);
    Auth::forgetGuards();
    $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36')
        ->postJson('/api/v1/auth/login', ['identifier' => 'p9u.director@example.test', 'password' => 'password', 'client' => 'web'])->assertOk();
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/login', ['identifier' => 'p9u.director@example.test', 'password' => 'wrong-password'])->assertUnauthorized();
    p9uLock($director);

    $panel = $this->getJson("/api/v1/admin/users/{$director->id}/security", p9uH($this->admin))->assertOk()->json();
    expect($panel['status'])->toBe('approved')
        ->and($panel['lockout']['locked'])->toBeTrue()->and($panel['lockout']['second_step_locked_until'])->not->toBeNull()
        ->and($panel['second_step'])->toMatchArray(['required' => false, 'enabled' => false, 'recovery_codes_left' => 0])
        ->and($panel['sessions'])->toHaveCount(1)
        ->and(array_keys($panel['sessions'][0]))->toBe(['id', 'client', 'label', 'ip_hint', 'created_at', 'last_used_at', 'expires_at'])
        ->and($panel['last_activity_at'])->not->toBeNull();
    expect($panel['recent_sign_ins'][0])->toMatchArray(['result' => 'failed', 'method' => 'password', 'client' => null, 'new_device' => false])
        ->and($panel['recent_sign_ins'][1])->toMatchArray(['result' => 'success', 'method' => 'password', 'client' => 'web', 'new_device' => false]) // an account's first sign-in is never a new device
        ->and($panel['recent_sign_ins'][1]['label'])->toContain('Chrome');

    // Open on privileged accounts too (L256.6), and on no other conference's.
    $this->getJson("/api/v1/admin/users/{$this->officer->id}/security", p9uH($this->admin))->assertOk();
    $this->getJson("/api/v1/admin/users/{$director->id}/security", p9uH($this->pastor))->assertForbidden();
});

it('unlocks and signs out any account, telling the holder but not the officers\' feed (L256.6)', function () {
    $headers = p9uH($this->admin);
    p9uLock($this->pastor);
    $this->postJson("/api/v1/admin/users/{$this->pastor->id}/unlock", [], $headers)->assertOk()->assertJson(['ok' => true]);
    expect(SignInLock::query()->where('user_id', $this->pastor->id)->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'user.unlock')->where('subject_id', (string) $this->pastor->id)->sole()->meta)->toBe(['sign_in' => true, 'second_step' => true]);

    [$phone] = [$this->pastor->createToken('phone')->plainTextToken, $this->pastor->createToken('laptop')->plainTextToken];
    $challenge = LoginChallenge::query()->create([
        'conference_id' => $this->pastor->conference_id, 'user_id' => $this->pastor->id, 'token_hash' => hash('sha256', Str::random(64)),
        'client' => 'web', 'expires_at' => now()->addMinutes(5),
    ]);
    $this->postJson("/api/v1/admin/users/{$this->pastor->id}/sign-out", [], p9uH($this->admin))->assertOk()->assertJson(['revoked' => 2]);
    p9uMe($phone)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    expect($challenge->fresh()->used_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'user.sign_out_all')->where('subject_id', (string) $this->pastor->id)->sole()->meta)->toBe(['count' => 2])
        ->and(p9uNotices($this->pastor))->toBe(['unlocked', 'signed_out'])
        ->and(AuditLog::query()->where('action', 'account.changed_by_admin')->where('subject_id', (string) $this->pastor->id)->exists())->toBeFalse();

    // A privileged account: allowed, and told. One's own: refused.
    $this->postJson("/api/v1/admin/users/{$this->officer->id}/unlock", [], p9uH($this->admin))->assertOk();
    $this->postJson("/api/v1/admin/users/{$this->officer->id}/sign-out", [], p9uH($this->admin))->assertOk();
    expect(p9uNotices($this->officer))->toBe(['unlocked', 'signed_out']);
    $this->postJson("/api/v1/admin/users/{$this->admin->id}/sign-out", [], p9uH($this->admin))->assertUnprocessable()->assertJsonPath('error.code', 'self_action');
});

it('resets a content account\'s second step, clearing both locks, and lists it for the officers', function () {
    $this->enrolSecondStep($this->pastor);
    p9uLock($this->pastor);
    $url = "/api/v1/admin/users/{$this->pastor->id}/second-step/reset";

    $this->postJson($url, ['reason' => 'lost'], p9uH($this->admin))->assertUnprocessable();
    $this->postJson($url, ['reason' => 'Lost the phone'], p9uH($this->admin))->assertOk()
        ->assertJsonPath('user.id', $this->pastor->id)->assertJsonPath('user.second_step.enabled', false);
    $fresh = $this->pastor->fresh();
    expect($fresh->totp_confirmed_at)->toBeNull()->and($fresh->totp_secret)->toBeNull()
        ->and(SignInLock::query()->where('user_id', $this->pastor->id)->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'auth.second_step.reset')->where('subject_id', (string) $this->pastor->id)->sole()->only(['user_id', 'meta']))
        ->toBe(['user_id' => $this->admin->id, 'meta' => ['reason' => 'Lost the phone']])
        ->and(p9uNotices($this->pastor))->toBe(['second_step_reset']);
    $feed = collect($this->getJson('/api/v1/staff/account-changes', p9uH($this->officer))->assertOk()->json('data'));
    expect($feed->where('account.id', $this->pastor->id)->pluck('change')->all())->toBe(['second_step_reset']);

    $this->postJson($url, ['reason' => 'Lost the phone'], p9uH($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'second_step_not_enabled');
    $this->enrolSecondStep($this->officer);
    $this->postJson("/api/v1/admin/users/{$this->officer->id}/second-step/reset", ['reason' => 'Lost the phone'], p9uH($this->admin))
        ->assertForbidden()->assertJsonPath('error.code', 'privileged_account');
});

// ---------------------------------------------------------------- registrations (L246.7)

it('requires a reason to reject a registration', function () {
    $district = $this->district('Matugga');
    $pending = User::factory()->pending()->create(['conference_id' => $district->conference_id]);
    app(CurrentConference::class)->within($district->conference_id, fn () => Posting::query()->create([
        'user_id' => $pending->id, 'district_id' => $district->id, 'position' => 'district_pastor', 'status' => 'pending',
    ]));
    $this->postJson("/api/v1/registrations/{$pending->id}/reject", [], p9uH($this->admin))->assertUnprocessable()->assertJsonPath('error.details.0.field', 'reason');
    $this->postJson("/api/v1/registrations/{$pending->id}/reject", ['reason' => 'no'], p9uH($this->admin))->assertUnprocessable();
    $this->postJson("/api/v1/registrations/{$pending->id}/reject", ['reason' => 'Unknown to the office'], p9uH($this->admin))->assertOk();
    expect($pending->fresh()->status)->toBe('rejected');
    expect(DB::table('users')->where('id', $pending->id)->value('status'))->toBe('rejected');
});
