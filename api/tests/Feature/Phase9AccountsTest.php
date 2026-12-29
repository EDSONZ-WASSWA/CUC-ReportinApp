<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Posting;
use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Notifications\SecurityNotification;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
 * Account control must not open report content (L241, G2, G3, G4, G14): privileged accounts are
 * the system owners' (`accounts.privileged.manage`, and `users:privileged` at the console); the IT
 * admin's changes to content accounts tell the holder and are listed for the officers; role
 * changes are audited (L243.2).
 */

function p9aH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p9aRoles(User $user): array
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($user->conference_id ?? 0);
    $roles = $user->fresh()->getRoleNames()->sort()->values()->all();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    return $roles;
}

/** Runs users:privileged; returns [exit code, output]. */
function p9aConsole(string $action, array $arguments = []): array
{
    Auth::forgetGuards();
    $code = Artisan::call('users:privileged', ['action' => $action, '--by' => 'Owner At Console', '--conference' => 'cuc', ...$arguments]);

    return [$code, Artisan::output()];
}

beforeEach(function () {
    /** @var TestCase $this */
    $this->district = $this->district('Bunga Central');
    $this->admin = $this->makeUser('it_admin');
    $this->owner = $this->makeUser('system_owner');
    $this->officer = $this->makeUser('executive_secretary');
    $this->pastor = $this->makeUser('district_pastor', $this->district, attributes: ['email' => 'p9a.pastor@example.test']);
});

it('keeps the officers\', IT admins\' and system owners\' accounts from the IT admin: 403 privileged_account (L241.1, G3)', function () {
    /** @var TestCase $this */
    $otherAdmin = $this->makeUser('it_admin');
    $headers = p9aH($this->admin);
    foreach ([$this->officer, $otherAdmin, $this->owner] as $target) {
        foreach ([
            ['put', "/api/v1/admin/users/{$target->id}", ['name' => 'Taken Over']],
            ['post', "/api/v1/admin/users/{$target->id}/reset-password", []],
            ['post', "/api/v1/admin/users/{$target->id}/deactivate", []],
            ['post', "/api/v1/admin/users/{$target->id}/reactivate", []],
            ['post', "/api/v1/admin/users/{$target->id}/posting", ['district_id' => $this->district->id, 'position' => 'district_pastor']],
        ] as [$method, $uri, $body]) {
            Auth::forgetGuards();
            $this->json($method, $uri, $body, $headers)->assertForbidden()->assertJsonPath('error.code', 'privileged_account');
        }
    }
    expect($this->officer->fresh()->name)->not->toBe('Taken Over')->and($otherAdmin->fresh()->status)->toBe('approved');

    // An office posting is privileged, whoever holds it; so is any posting of a privileged account.
    $office = Department::withoutGlobalScope('conference')->where('conference_id', $this->cuc()->id)->where('key', 'president')->value('id');
    Auth::forgetGuards();
    $this->postJson('/api/v1/admin/postings', [
        'user_id' => $this->pastor->id, 'post_type' => 'unit', 'department_id' => $office, 'position' => 'holder', 'acknowledge_warnings' => true,
    ], $headers)->assertForbidden()->assertJsonPath('error.code', 'privileged_account');
    $officerPosting = Posting::withoutGlobalScope('conference')->where('user_id', $this->officer->id)->firstOrFail();
    Auth::forgetGuards();
    $this->postJson("/api/v1/admin/postings/{$officerPosting->id}/end", [], $headers)->assertForbidden();
    expect($officerPosting->fresh()->status)->toBe('active');

    // The holder of accounts.privileged.manage may. (System owners hold no users.manage: until the
    // owner portal they use users:privileged; here an account is given both for the test.)
    $trusted = $this->makeUser('it_admin');
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->cuc()->id);
    $trusted->givePermissionTo('accounts.privileged.manage');
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    $this->postJson("/api/v1/admin/users/{$this->officer->id}/reset-password", [], p9aH($trusted->fresh()))->assertOk();
    $this->postJson('/api/v1/admin/users', ['name' => 'New Treasurer', 'email' => 'p9a.treasurer@example.test', 'role' => 'executive_treasurer', 'acknowledge_warnings' => true], p9aH($trusted->fresh()))
        ->assertCreated();
});

it('lets the IT admin manage a content account, and tells the holder and the officers (L241.2)', function () {
    /** @var TestCase $this */
    Notification::fake();
    $this->postJson("/api/v1/admin/users/{$this->pastor->id}/reset-password", [], p9aH($this->admin))->assertOk();

    $notice = AppNotification::withoutGlobalScope('conference')->where('user_id', $this->pastor->id)->where('type', 'account_changed_by_admin')->sole();
    expect($notice->data)->toBe(['change' => 'password_reset']);
    Notification::assertSentTo($this->pastor, SecurityNotification::class);
    $entry = AuditLog::query()->where('action', 'account.changed_by_admin')->where('subject_id', (string) $this->pastor->id)->sole();
    expect($entry->user_id)->toBe($this->admin->id)->and($entry->meta)->toBe(['change' => 'password_reset']);

    // A posting change carries the posting (one notice, not one per posting ended and opened).
    $other = $this->district('Makerere');
    $this->postJson("/api/v1/admin/users/{$this->pastor->id}/posting", ['district_id' => $other->id, 'position' => 'district_pastor', 'acknowledge_warnings' => true], p9aH($this->admin))->assertOk();

    $feed = $this->getJson('/api/v1/staff/account-changes', p9aH($this->officer))->assertOk()->json();
    $mine = collect($feed['data'])->where('account.id', $this->pastor->id)->values();
    expect($mine->pluck('change')->all())->toBe(['posting_changed', 'password_reset'])
        ->and($mine[0]['posting'])->toBe(['post_type' => 'district', 'position' => 'district_pastor', 'target' => ['type' => 'district', 'id' => $other->id, 'name' => $other->name]])
        ->and($mine[1]['by'])->toBe(['id' => $this->admin->id, 'name' => $this->admin->name])
        ->and($mine[1]['account']['roles'])->toContain('district_pastor')
        ->and(array_keys($feed['meta']))->toBe(['current_page', 'last_page', 'per_page', 'total']);
    $this->getJson('/api/v1/staff/account-changes?days=91', p9aH($this->officer))->assertUnprocessable();
    $this->getJson('/api/v1/staff/account-changes', p9aH($this->pastor))->assertForbidden();
    $this->getJson('/api/v1/staff/account-changes', p9aH($this->admin))->assertForbidden();
});

it('records name, email and phone as changed only, tells the old address, and lists the email change (L256.8, G14)', function () {
    /** @var TestCase $this */
    Notification::fake();
    $this->putJson("/api/v1/admin/users/{$this->pastor->id}", [
        'name' => 'Pastor Renamed', 'email' => 'P9A.New@Example.test', 'phone' => '+256700123456', 'language' => 'lg',
    ], p9aH($this->admin))->assertOk();

    $entry = AuditLog::query()->where('action', 'user.update')->where('subject_id', (string) $this->pastor->id)->sole();
    expect($entry->meta['changed'])->toBe(['name', 'email', 'phone', 'language'])
        ->and($entry->meta['before'])->toBe(['language' => 'en'])
        ->and($entry->meta['after'])->toBe(['language' => 'lg'])
        ->and(json_encode($entry->meta))->not->toContain('p9a.pastor')->not->toContain('Renamed')->not->toContain('123456')
        ->and($this->pastor->fresh()->email)->toBe('p9a.new@example.test');
    Notification::assertSentOnDemand(EmailChangedNotification::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'p9a.pastor@example.test');
    expect(AuditLog::query()->where('action', 'account.changed_by_admin')->where('subject_id', (string) $this->pastor->id)->sole()->meta)
        ->toBe(['change' => 'email_changed']);
});

it('reactivates only a deactivated account (G4)', function () {
    /** @var TestCase $this */
    $pending = $this->makeUser('district_pastor', attributes: ['status' => 'pending']);
    $this->postJson("/api/v1/admin/users/{$pending->id}/reactivate", [], p9aH($this->admin))
        ->assertStatus(409)->assertJsonPath('error.code', 'invalid_status')->assertJsonPath('error.details.status', 'pending');
    expect($pending->fresh()->status)->toBe('pending');

    $this->postJson("/api/v1/admin/users/{$this->pastor->id}/deactivate", [], p9aH($this->admin))->assertOk();
    $this->postJson("/api/v1/admin/users/{$this->pastor->id}/reactivate", [], p9aH($this->admin))->assertOk();
    expect($this->pastor->fresh()->status)->toBe('approved');
});

it('audits every role grant and removal with how it came (L243.2)', function () {
    /** @var TestCase $this */
    $created = $this->postJson('/api/v1/admin/users', [
        'name' => 'P9A Associate', 'email' => 'p9a.assoc@example.test', 'role' => 'associate_pastor', 'district_id' => $this->district->id, 'acknowledge_warnings' => true,
    ], p9aH($this->admin))->assertCreated();
    $id = $created->json('user.id');
    $grants = AuditLog::query()->where('action', 'role.grant')->where('subject_id', (string) $id)->get();
    expect($grants->pluck('meta')->all())->toBe([['role' => 'associate_pastor', 'via' => 'admin']])
        ->and($grants->first()->user_id)->toBe($this->admin->id);

    $posting = Posting::withoutGlobalScope('conference')->where('user_id', $id)->where('status', 'active')->sole();
    $this->postJson("/api/v1/admin/postings/{$posting->id}/end", [], p9aH($this->admin))->assertOk();
    $revoke = AuditLog::query()->where('action', 'role.revoke')->where('subject_id', (string) $id)->sole();
    expect($revoke->meta)->toBe(['role' => 'associate_pastor', 'via' => 'posting', 'posting_id' => $posting->id])
        ->and(p9aRoles(User::query()->findOrFail($id)))->toBe([]);
});

it('makes a privileged account at the console, audited with the operator, the password printed once (L241.1)', function () {
    /** @var TestCase $this */
    Notification::fake();
    [$code, $output] = p9aConsole('create', ['--role' => 'executive_treasurer', '--name' => 'Console Treasurer', '--email' => 'P9A.Console@Example.test']);
    expect($code)->toBe(0)->and($output)->toContain('Temporary password');

    $user = User::query()->where('email', 'p9a.console@example.test')->sole();
    preg_match('/^  (\S+)\r?$/m', $output, $m);
    expect($user->must_change_password)->toBeTrue()->and(Hash::check($m[1], $user->password))->toBeTrue()
        ->and(p9aRoles($user))->toBe(['executive_treasurer'])
        ->and(Posting::withoutGlobalScope('conference')->where('user_id', $user->id)->where('post_type', 'unit')->where('position', 'holder')->where('status', 'active')->exists())->toBeTrue();

    $entries = AuditLog::query()->where('subject_id', (string) $user->id)->whereIn('action', ['user.create', 'role.grant', 'auth.temporary_password_set'])->get()->keyBy('action');
    expect($entries)->toHaveCount(3)
        ->and($entries->pluck('user_id')->unique()->all())->toBe([null])
        ->and($entries['user.create']->meta)->toMatchArray(['role' => 'executive_treasurer', 'via' => 'console', 'operator' => 'Owner At Console'])
        ->and($entries['role.grant']->meta)->toMatchArray(['role' => 'executive_treasurer', 'via' => 'console', 'operator' => 'Owner At Console'])
        ->and(json_encode(AuditLog::query()->where('subject_id', (string) $user->id)->pluck('meta')))->not->toContain($m[1]);

    // A global system owner has no conference.
    [$code] = p9aConsole('create', ['--role' => 'system_owner', '--name' => 'Second Owner', '--email' => 'p9a.owner2@example.test']);
    $owner = User::query()->where('email', 'p9a.owner2@example.test')->sole();
    expect($code)->toBe(0)->and($owner->conference_id)->toBeNull()->and(p9aRoles($owner))->toBe(['system_owner']);

    // Wrong or missing input changes nothing.
    expect(p9aConsole('create', ['--role' => 'district_pastor', '--name' => 'X Y', '--email' => 'p9a.x@example.test'])[0])->toBe(1)
        ->and(p9aConsole('create', ['--role' => 'executive_treasurer', '--name' => 'Again', '--email' => 'p9a.console@example.test'])[0])->toBe(1)
        ->and(Artisan::call('users:privileged', ['action' => 'create', '--conference' => 'cuc', '--role' => 'it_admin', '--name' => 'No By', '--email' => 'p9a.noby@example.test']))->toBe(1)
        ->and(Artisan::call('users:privileged', ['action' => 'create', '--by' => 'Owner', '--conference' => 'nowhere', '--role' => 'it_admin', '--name' => 'N C', '--email' => 'p9a.noconf@example.test']))->toBe(1)
        ->and(User::query()->whereIn('email', ['p9a.x@example.test', 'p9a.noby@example.test', 'p9a.noconf@example.test'])->exists())->toBeFalse();
});

it('resets, deactivates and reactivates privileged accounts at the console, and refuses the rest (L241.1, G4)', function () {
    /** @var TestCase $this */
    Notification::fake();
    $this->tokenHeaders($this->admin);
    [$code, $output] = p9aConsole('reset-password', ['target' => (string) $this->admin->id]);
    expect($code)->toBe(0)->and($output)->toContain('Temporary password')
        ->and($this->admin->fresh()->must_change_password)->toBeTrue()
        ->and($this->admin->tokens()->count())->toBe(0);
    expect(AuditLog::query()->where('action', 'user.reset_password')->where('subject_id', (string) $this->admin->id)->sole()->meta)
        ->toBe(['via' => 'console', 'operator' => 'Owner At Console']);
    // No IT admin made it, so it is not on the officers' feed.
    expect(AuditLog::query()->where('action', 'account.changed_by_admin')->exists())->toBeFalse();

    // A content account is managed in the app.
    [$code, $output] = p9aConsole('reset-password', ['target' => $this->pastor->email]);
    expect($code)->toBe(1)->and($output)->toContain('not_privileged')->and($this->pastor->fresh()->must_change_password)->toBeFalse();

    expect(p9aConsole('reactivate', ['target' => (string) $this->officer->id])[0])->toBe(1);
    expect(p9aConsole('deactivate', ['target' => (string) $this->officer->id])[0])->toBe(0)
        ->and($this->officer->fresh()->status)->toBe('deactivated');
    expect(p9aConsole('reactivate', ['target' => (string) $this->officer->id])[0])->toBe(0)
        ->and($this->officer->fresh()->status)->toBe('approved');

    // Never the last system owner who can sign in.
    p9aConsole('create', ['--role' => 'system_owner', '--name' => 'Only Owner', '--email' => 'p9a.only@example.test']);
    $only = User::query()->where('email', 'p9a.only@example.test')->sole();
    DB::table('users')->whereIn('id', DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->where('roles.name', 'system_owner')->where('model_has_roles.model_id', '!=', $only->id)->pluck('model_id'))->update(['status' => 'deactivated']);
    [$code, $output] = p9aConsole('deactivate', ['target' => 'p9a.only@example.test']);
    expect($code)->toBe(1)->and($output)->toContain('last_system_owner')->and($only->fresh()->status)->toBe('approved');
});

it('resets a privileged account\'s second step at the console, with a reason, signing it out (L241.1)', function () {
    /** @var TestCase $this */
    Notification::fake();
    $this->tokenHeaders($this->officer);
    expect($this->officer->fresh()->totp_confirmed_at)->not->toBeNull();

    expect(p9aConsole('reset-second-step', ['target' => (string) $this->officer->id, '--reason' => 'no'])[0])->toBe(1);
    [$code] = p9aConsole('reset-second-step', ['target' => (string) $this->officer->id, '--reason' => 'Lost the phone']);
    $officer = $this->officer->fresh();
    expect($code)->toBe(0)->and($officer->totp_confirmed_at)->toBeNull()->and($officer->totp_secret)->toBeNull()
        ->and($officer->tokens()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'auth.second_step.reset')->where('subject_id', (string) $officer->id)->sole()->meta)
        ->toBe(['reason' => 'Lost the phone', 'via' => 'console', 'operator' => 'Owner At Console'])
        ->and(AppNotification::withoutGlobalScope('conference')->where('user_id', $officer->id)->where('type', 'security_second_step_changed')->sole()->data)->toBe(['change' => 'reset']);
    [$code, $output] = p9aConsole('reset-second-step', ['target' => (string) $officer->id, '--reason' => 'Lost the phone']);
    expect($code)->toBe(1)->and($output)->toContain('second_step_not_enabled');
});

it('posts an account to an office and ends the posting at the console, the roles following (L241.1, D31)', function () {
    /** @var TestCase $this */
    Notification::fake();
    [$code] = p9aConsole('post', ['target' => (string) $this->pastor->id, '--office' => 'president']);
    expect($code)->toBe(0)->and(p9aRoles($this->pastor))->toContain('president');
    $posting = app(CurrentConference::class)->within($this->cuc()->id, fn () => Posting::query()->where('user_id', $this->pastor->id)
        ->where('post_type', 'unit')->where('status', 'active')->sole());
    expect(AuditLog::query()->where('action', 'posting.open')->where('subject_id', (string) $posting->id)->sole()->meta)
        ->toMatchArray(['via' => 'console', 'operator' => 'Owner At Console']);

    expect(p9aConsole('end-posting', ['target' => (string) $posting->id])[0])->toBe(0)
        ->and($posting->fresh()->status)->toBe('ended')
        ->and(p9aRoles($this->pastor))->not->toContain('president');
    // A content posting is ended in the app.
    $pastorate = Posting::withoutGlobalScope('conference')->where('user_id', $this->pastor->id)->where('post_type', 'district')->sole();
    expect(p9aConsole('end-posting', ['target' => (string) $pastorate->id])[0])->toBe(1)->and($pastorate->fresh()->status)->toBe('active');
    expect(p9aConsole('promote', ['target' => '1'])[0])->toBe(1);
});
