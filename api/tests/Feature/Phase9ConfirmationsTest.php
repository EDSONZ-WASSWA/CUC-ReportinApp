<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Delegation;
use App\Models\OfficerAssistant;
use App\Models\User;
use App\Notifications\SecurityNotification;
use App\Services\ReportScope;
use App\Support\Access;
use App\Support\CurrentConference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
 * L265.2: the IT admin prepares an officer assistant's seat or a delegation; it is pending and
 * grants nothing until the officer named in it confirms. The officer confirms or declines; a pending
 * one lapses after 7 days. Each step is audited, and a confirmed one reaches the officers' feed.
 */

function p9kH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** A seat the IT admin prepares for $officer; the answer's assistant row. */
function p9kSeat(User $admin, User $holder, User $officer, ?array $permissions = null): array
{
    return test()->postJson('/api/v1/admin/assistants', array_filter([
        'user_id' => $holder->id, 'officer_user_id' => $officer->id, 'permissions' => $permissions,
    ], fn ($v) => $v !== null), p9kH($admin))->assertCreated()->json('assistant');
}

/** A delegation of Makerere the IT admin prepares at $officer's request; the answer's row. */
function p9kDelegation(User $admin, User $holder, User $officer, int $days = 10): array
{
    return test()->postJson('/api/v1/admin/delegations', [
        'user_id' => $holder->id, 'requested_by' => $officer->id, 'scope_type' => 'district',
        'scope_id' => test()->district('Makerere')->id, 'expires_on' => now()->addDays($days)->toDateString(),
    ], p9kH($admin))->assertCreated()->json('delegation');
}

function p9kHasRole(User $user, string $role): bool
{
    return DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
        ->where('model_has_roles.model_type', User::class)->where('model_has_roles.model_id', $user->id)
        ->where('roles.name', $role)->exists();
}

/** A permission as the account holds it in its conference (the seat narrowing applies). */
function p9kCan(User $user, string $permission): bool
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId(test()->cuc()->id);
    try {
        return $user->fresh()->hasPermissionTo($permission);
    } finally {
        $registrar->setPermissionsTeamId(null);
    }
}

function p9kDelegations(User $user): Collection
{
    return app(CurrentConference::class)->within(test()->cuc()->id, fn () => ReportScope::activeDelegations($user->fresh()));
}

function p9kNotes(User $user, string $type): Collection
{
    return AppNotification::withoutGlobalScope('conference')->where('user_id', $user->id)->where('type', $type)->get();
}

beforeEach(function () {
    /** @var TestCase $this */
    Notification::fake();
    $this->admin = $this->makeUser('it_admin');
    $this->president = $this->makeUser(Access::PRESIDENT);
    $this->secretary = $this->makeUser(Access::EXECUTIVE_SECRETARY);
    $this->holder = $this->makeUser('district_pastor', $this->district('Masaka'));
});

it('prepares a seat as pending: no role, no seat, the officer asked; confirming seats it and tells the holder (L265.2)', function () {
    /** @var TestCase $this */
    $seat = p9kSeat($this->admin, $this->holder, $this->president);
    expect($seat)->toMatchArray(['user_id' => $this->holder->id, 'confirmation' => 'pending'])
        ->and($seat['lapses_at'])->toBe(now()->addDays(7)->toIso8601String());
    expect(p9kHasRole($this->holder, Access::OFFICER_ASSISTANT))->toBeFalse()
        ->and(p9kCan($this->holder, 'reports.view.all'))->toBeFalse();
    $asked = p9kNotes($this->president, 'assistant_seat_requested')->sole();
    expect($asked->data)->toBe(['assistant_seat_id' => $seat['id']])->and($asked->body)->toContain($this->holder->name);
    expect(AuditLog::query()->where('action', 'assistant.add')->where('subject_id', (string) $this->holder->id)->sole()->meta)
        ->toMatchArray(['officer_user_id' => $this->president->id, 'confirmation' => 'pending', 'notified' => [$this->president->id]]);
    // Nothing on the officers' feed, nothing told to the holder, until the officer confirms.
    $this->getJson('/api/v1/staff/account-changes', p9kH($this->secretary))->assertOk()->assertJsonCount(0, 'data');
    expect(p9kNotes($this->holder, 'account_changed_by_admin'))->toHaveCount(0);

    // The IT admin's list shows it pending.
    $row = collect($this->getJson('/api/v1/admin/assistants', p9kH($this->admin))->assertOk()->json('data'))->firstWhere('id', $seat['id']);
    expect($row)->toMatchArray(['confirmation' => 'pending', 'lapses_at' => $seat['lapses_at'], 'decided_at' => null]);

    // Another officer, or the holder, cannot answer it.
    $this->postJson("/api/v1/assistant-seats/{$seat['id']}/confirm", [], p9kH($this->secretary))->assertNotFound();
    $this->postJson("/api/v1/assistant-seats/{$seat['id']}/confirm", [], p9kH($this->holder))->assertNotFound();

    $answer = $this->postJson("/api/v1/assistant-seats/{$seat['id']}/confirm", [], p9kH($this->president))->assertOk()->json('confirmation');
    expect($answer)->toMatchArray([
        'kind' => 'assistant_seat', 'id' => $seat['id'], 'status' => 'confirmed',
        'holder' => ['id' => $this->holder->id, 'name' => $this->holder->name],
        'prepared_by' => ['id' => $this->admin->id, 'name' => $this->admin->name],
        'decided_at' => now()->toIso8601String(), 'delegation' => null,
    ])->and($answer['seat']['permissions'])->toBe(Access::grants()[Access::OFFICER_ASSISTANT]);
    expect(p9kHasRole($this->holder, Access::OFFICER_ASSISTANT))->toBeTrue()
        ->and(p9kCan($this->holder, 'reports.view.all'))->toBeTrue();

    $grant = AuditLog::query()->where('action', 'role.grant')->where('subject_id', (string) $this->holder->id)
        ->get()->first(fn (AuditLog $a) => ($a->meta['role'] ?? null) === Access::OFFICER_ASSISTANT);
    expect($grant->user_id)->toBe($this->president->id)->and($grant->meta['via'])->toBe('confirmation');
    $confirm = AuditLog::query()->where('action', 'assistant.confirm')->sole();
    expect([$confirm->user_id, $confirm->subject_id, $confirm->meta])->toBe([$this->president->id, (string) $this->holder->id, ['assistant_seat_id' => $seat['id']]]);

    // The holder is told, in the app and by email; the officers' feed lists it, by the IT admin.
    expect(p9kNotes($this->holder, 'account_changed_by_admin')->sole()->data)->toBe(['change' => 'assistant_seated']);
    Notification::assertSentTo($this->holder, SecurityNotification::class);
    $feed = $this->getJson('/api/v1/staff/account-changes', p9kH($this->secretary))->assertOk()->json('data');
    expect($feed)->toHaveCount(1)
        ->and($feed[0])->toMatchArray(['change' => 'assistant_seated', 'by' => ['id' => $this->admin->id, 'name' => $this->admin->name], 'posting' => null,
            'confirmed_by' => ['id' => $this->president->id, 'name' => $this->president->name]])
        ->and($feed[0]['account']['id'])->toBe($this->holder->id);
    expect(AuditLog::query()->where('action', 'account.changed_by_admin')->sole()->meta)
        ->toBe(['change' => 'assistant_seated', 'confirmed_by' => $this->president->id]);

    // Answered once: a second answer is 409 not_pending, with the status.
    $this->postJson("/api/v1/assistant-seats/{$seat['id']}/decline", [], p9kH($this->president))->assertConflict()
        ->assertJsonPath('error.code', 'not_pending')->assertJsonPath('error.details.status', 'confirmed');
    $row = collect($this->getJson('/api/v1/admin/assistants', p9kH($this->admin))->json('data'))->firstWhere('id', $seat['id']);
    expect($row['confirmation'])->toBe('confirmed')->and($row['decided_at'])->toBe(now()->toIso8601String());
});

it('keeps a pending seat from widening an assistant who already holds a narrower one', function () {
    /** @var TestCase $this */
    $first = p9kSeat($this->admin, $this->holder, $this->president, ['reports.export']);
    $this->postJson("/api/v1/assistant-seats/{$first['id']}/confirm", [], p9kH($this->president))->assertOk();
    expect(p9kCan($this->holder, 'reports.export'))->toBeTrue()
        ->and(p9kCan($this->holder, 'reports.view.all'))->toBeFalse();

    $second = p9kSeat($this->admin, $this->holder, $this->secretary);
    expect(p9kCan($this->holder, 'reports.view.all'))->toBeFalse();
    $this->postJson("/api/v1/assistant-seats/{$second['id']}/confirm", [], p9kH($this->secretary))->assertOk();
    expect(p9kCan($this->holder, 'reports.view.all'))->toBeTrue();
});

it('lets the officer decline a seat: nothing granted, whoever prepared it told (L265.2)', function () {
    /** @var TestCase $this */
    $seat = p9kSeat($this->admin, $this->holder, $this->president);
    $answer = $this->postJson("/api/v1/assistant-seats/{$seat['id']}/decline", [], p9kH($this->president))->assertOk()->json('confirmation');
    expect($answer['status'])->toBe('declined')->and($answer['decided_at'])->toBe(now()->toIso8601String());
    expect(p9kHasRole($this->holder, Access::OFFICER_ASSISTANT))->toBeFalse();
    $entry = AuditLog::query()->where('action', 'assistant.decline')->sole();
    expect([$entry->user_id, $entry->meta])->toBe([$this->president->id, ['assistant_seat_id' => $seat['id']]]);
    $told = p9kNotes($this->admin, 'confirmation_declined')->sole();
    expect($told->data)->toBe(['kind' => 'assistant_seat', 'id' => $seat['id']])
        ->and($told->body)->toContain($this->president->name)->toContain($this->holder->name)->toContain('officer assistant');
    $this->postJson("/api/v1/assistant-seats/{$seat['id']}/confirm", [], p9kH($this->president))->assertConflict()
        ->assertJsonPath('error.details.status', 'declined');
    $this->getJson('/api/v1/staff/account-changes', p9kH($this->secretary))->assertOk()->assertJsonCount(0, 'data');
});

it('prepares a delegation as pending; the officer who asked confirms it and the delegate may fill (L265.2)', function () {
    /** @var TestCase $this */
    $delegation = p9kDelegation($this->admin, $this->holder, $this->president);
    expect($delegation)->toMatchArray(['confirmation' => 'pending', 'lapses_at' => now()->addDays(7)->toIso8601String()]);
    expect(p9kHasRole($this->holder, Access::DELEGATED_USER))->toBeFalse()
        ->and(p9kDelegations($this->holder))->toHaveCount(0);
    expect(p9kNotes($this->president, 'delegation_requested')->sole()->data)->toBe(['delegation_id' => $delegation['id']])
        ->and(p9kNotes($this->holder, 'delegation_granted'))->toHaveCount(0);
    expect(AuditLog::query()->where('action', 'delegation.create')->sole()->meta['confirmation'])->toBe('pending');
    $row = collect($this->getJson('/api/v1/admin/delegations', p9kH($this->admin))->assertOk()->json('data'))->firstWhere('id', $delegation['id']);
    expect($row)->toMatchArray(['confirmation' => 'pending', 'live' => false, 'decided_at' => null]);

    // Only the officer who asked: another officer's answer is 404.
    $this->postJson("/api/v1/delegations/{$delegation['id']}/confirm", [], p9kH($this->secretary))->assertNotFound();

    $answer = $this->postJson("/api/v1/delegations/{$delegation['id']}/confirm", [], p9kH($this->president))->assertOk()->json('confirmation');
    expect($answer)->toMatchArray(['kind' => 'delegation', 'id' => $delegation['id'], 'status' => 'confirmed', 'seat' => null])
        ->and($answer['delegation'])->toBe([
            'district' => ['id' => $this->district('Makerere')->id, 'name' => 'Makerere'],
            'form' => null, 'expires_on' => now()->addDays(10)->toDateString(),
        ]);
    expect(p9kHasRole($this->holder, Access::DELEGATED_USER))->toBeTrue()
        ->and(p9kDelegations($this->holder))->toHaveCount(1);
    $confirm = AuditLog::query()->where('action', 'delegation.confirm')->sole();
    expect([$confirm->user_id, $confirm->meta])->toBe([$this->president->id, ['delegation_id' => $delegation['id']]]);
    expect(p9kNotes($this->holder, 'account_changed_by_admin')->sole()->data)->toBe(['change' => 'delegation_granted']);
    $feed = $this->getJson('/api/v1/staff/account-changes', p9kH($this->secretary))->assertOk()->json('data');
    expect($feed)->toHaveCount(1)->and($feed[0]['change'])->toBe('delegation_granted')->and($feed[0]['by']['id'])->toBe($this->admin->id);
    $row = collect($this->getJson('/api/v1/admin/delegations', p9kH($this->admin))->json('data'))->firstWhere('id', $delegation['id']);
    expect($row)->toMatchArray(['confirmation' => 'confirmed', 'live' => true]);

    // A revoked one is gone for the officer: 404.
    $this->postJson("/api/v1/admin/delegations/{$delegation['id']}/revoke", [], p9kH($this->admin))->assertOk();
    $this->postJson("/api/v1/delegations/{$delegation['id']}/decline", [], p9kH($this->president))->assertNotFound();
});

it('lets the officer decline a delegation, and withdraws a pending one when the IT admin revokes it', function () {
    /** @var TestCase $this */
    $delegation = p9kDelegation($this->admin, $this->holder, $this->president);
    $this->postJson("/api/v1/delegations/{$delegation['id']}/decline", [], p9kH($this->president))->assertOk()
        ->assertJsonPath('confirmation.status', 'declined');
    expect(p9kHasRole($this->holder, Access::DELEGATED_USER))->toBeFalse();
    expect(AuditLog::query()->where('action', 'delegation.decline')->sole()->user_id)->toBe($this->president->id);
    expect(p9kNotes($this->admin, 'confirmation_declined')->sole()->data)->toBe(['kind' => 'delegation', 'id' => $delegation['id']]);

    $withdrawn = p9kDelegation($this->admin, $this->holder, $this->president);
    $this->postJson("/api/v1/admin/delegations/{$withdrawn['id']}/revoke", [], p9kH($this->admin))->assertOk();
    $this->getJson('/api/v1/me/confirmations', p9kH($this->president))->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/api/v1/delegations/{$withdrawn['id']}/confirm", [], p9kH($this->president))->assertNotFound();
});

it('lists what waits for the caller, newest first, and nothing for anyone not named (L265.2)', function () {
    /** @var TestCase $this */
    $seat = p9kSeat($this->admin, $this->holder, $this->president, ['reports.export']);
    $this->travel(1)->minutes();
    $delegation = p9kDelegation($this->admin, $this->makeUser('district_pastor', $this->district('Bunga Central')), $this->president);

    $data = $this->getJson('/api/v1/me/confirmations', p9kH($this->president))->assertOk()->json('data');
    expect(array_map(fn ($r) => [$r['kind'], $r['id']], $data))->toBe([['delegation', $delegation['id']], ['assistant_seat', $seat['id']]]);
    expect(array_keys($data[1]))->toBe(['kind', 'id', 'status', 'holder', 'prepared_by', 'requested_at', 'lapses_at', 'decided_at', 'seat', 'delegation'])
        ->and($data[1])->toMatchArray(['status' => 'pending', 'seat' => ['permissions' => ['reports.export']], 'delegation' => null, 'decided_at' => null])
        ->and($data[1]['prepared_by'])->toBe(['id' => $this->admin->id, 'name' => $this->admin->name])
        ->and($data[0]['delegation']['district']['name'])->toBe('Makerere');
    foreach ([$this->secretary, $this->holder, $this->admin] as $other) {
        $this->getJson('/api/v1/me/confirmations', p9kH($other))->assertOk()->assertJsonCount(0, 'data');
    }
    // Once answered it leaves the list.
    $this->postJson("/api/v1/assistant-seats/{$seat['id']}/confirm", [], p9kH($this->president))->assertOk();
    $this->getJson('/api/v1/me/confirmations', p9kH($this->president))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.kind', 'delegation');
});

it('lapses a pending seat and delegation after 7 days, hourly or when answered, and tells whoever prepared them (L265.2)', function () {
    /** @var TestCase $this */
    $seat = p9kSeat($this->admin, $this->holder, $this->president);
    $delegation = p9kDelegation($this->admin, $this->holder, $this->secretary, 20);
    $third = p9kSeat($this->admin, $this->makeUser('district_pastor', $this->district('Bunga Central')), $this->secretary);

    $this->travel(6)->days();
    expect(Artisan::call('confirmations:lapse'))->toBe(0);
    expect(OfficerAssistant::withoutGlobalScope('conference')->find($seat['id'])->confirmation)->toBe('pending');

    $this->travel(1)->days();
    $this->travel(1)->minutes();
    expect(Artisan::call('confirmations:lapse'))->toBe(0);
    expect(OfficerAssistant::withoutGlobalScope('conference')->find($seat['id'])->confirmation)->toBe('lapsed')
        ->and(Delegation::withoutGlobalScope('conference')->find($delegation['id'])->confirmation)->toBe('lapsed');
    $lapse = AuditLog::query()->where('action', 'assistant.lapse')->where('subject_id', (string) $this->holder->id)->sole();
    expect([$lapse->user_id, $lapse->meta])->toBe([null, ['assistant_seat_id' => $seat['id']]]);
    expect(AuditLog::query()->where('action', 'delegation.lapse')->sole()->user_id)->toBeNull();
    $told = p9kNotes($this->admin, 'confirmation_lapsed');
    expect($told)->toHaveCount(3)
        ->and($told->pluck('data')->all())->toContain(['kind' => 'assistant_seat', 'id' => $seat['id']], ['kind' => 'delegation', 'id' => $delegation['id']]);
    expect(p9kHasRole($this->holder, Access::OFFICER_ASSISTANT))->toBeFalse()->and(p9kHasRole($this->holder, Access::DELEGATED_USER))->toBeFalse();

    // A late answer: 409 not_pending, lapsed; the run again lapses nothing twice.
    $this->postJson("/api/v1/assistant-seats/{$seat['id']}/confirm", [], p9kH($this->president))->assertConflict()
        ->assertJsonPath('error.code', 'not_pending')->assertJsonPath('error.details.status', 'lapsed');
    $this->postJson("/api/v1/delegations/{$delegation['id']}/confirm", [], p9kH($this->secretary))->assertConflict()
        ->assertJsonPath('error.details.status', 'lapsed');
    Artisan::call('confirmations:lapse');
    expect(AuditLog::query()->where('action', 'like', '%.lapse')->count())->toBe(3);
    expect(OfficerAssistant::withoutGlobalScope('conference')->find($third['id'])->confirmation)->toBe('lapsed');
});

it('lapses a seat when the officer answers after 7 days, with no hourly run in between', function () {
    /** @var TestCase $this */
    $seat = p9kSeat($this->admin, $this->holder, $this->president);
    $this->travel(8)->days();
    $this->postJson("/api/v1/assistant-seats/{$seat['id']}/confirm", [], p9kH($this->president))->assertConflict()
        ->assertJsonPath('error.details.status', 'lapsed');
    expect(OfficerAssistant::withoutGlobalScope('conference')->find($seat['id'])->confirmation)->toBe('lapsed')
        ->and(AuditLog::query()->where('action', 'assistant.lapse')->count())->toBe(1)
        ->and(p9kHasRole($this->holder, Access::OFFICER_ASSISTANT))->toBeFalse();
});

it('lapses a pending delegation whose last day has passed; the list leaves it out and writes nothing (L265.9)', function () {
    /** @var TestCase $this */
    $delegation = p9kDelegation($this->admin, $this->holder, $this->president, 2);
    $this->travel(3)->days();
    $this->getJson('/api/v1/me/confirmations', p9kH($this->president))->assertOk()->assertJsonCount(0, 'data');
    expect(Delegation::withoutGlobalScope('conference')->find($delegation['id'])->confirmation)->toBe('pending')
        ->and(AuditLog::query()->where('action', 'delegation.lapse')->exists())->toBeFalse();
    Artisan::call('confirmations:lapse');
    expect(Delegation::withoutGlobalScope('conference')->find($delegation['id'])->confirmation)->toBe('lapsed');
});

it('leaves a seat past its 7 days out of the list without lapsing it there (L265.9)', function () {
    /** @var TestCase $this */
    $seat = p9kSeat($this->admin, $this->holder, $this->president);
    $this->travel(8)->days();
    $this->getJson('/api/v1/me/confirmations', p9kH($this->president))->assertOk()->assertJsonCount(0, 'data');
    expect(OfficerAssistant::withoutGlobalScope('conference')->find($seat['id'])->confirmation)->toBe('pending')
        ->and(AuditLog::query()->where('action', 'assistant.lapse')->exists())->toBeFalse()
        ->and(p9kNotes($this->admin, 'confirmation_lapsed'))->toHaveCount(0);
});

it('reads a delegation\'s last day by the conference\'s date, not UTC\'s (L265.9)', function () {
    /** @var TestCase $this */
    // 01:30 in Kampala is 22:30 the day before in UTC: by the conference's date the last day has passed.
    $local = CarbonImmutable::now(TestCase::SUITE_TIMEZONE)->addDays(6)->setTime(1, 30);
    $lastDay = $local->subDay()->toDateString();
    $delegation = app(CurrentConference::class)->within($this->cuc()->id, fn () => Delegation::query()->create([
        'user_id' => $this->holder->id, 'scope_type' => 'district', 'scope_id' => $this->district('Makerere')->id, 'expires_on' => $lastDay,
        'granted_by' => $this->admin->id, 'requested_by' => $this->president->id, 'confirmation' => 'pending', 'lapses_at' => $local->addDays(5)->utc(),
    ]));
    $this->travelTo($local->utc());
    expect(now()->toDateString())->toBe($lastDay);
    $this->getJson('/api/v1/me/confirmations', p9kH($this->president))->assertOk()->assertJsonCount(0, 'data');
    Artisan::call('confirmations:lapse');
    expect($delegation->fresh()->confirmation)->toBe('lapsed');
});

it('checks the officer and the holder again when the officer confirms (L265.2)', function () {
    /** @var TestCase $this */
    $seat = p9kSeat($this->admin, $this->holder, $this->president);
    $delegation = p9kDelegation($this->admin, $this->holder, $this->president);

    // The holder is no longer approved: 422 user_not_approved, nothing granted.
    DB::table('users')->where('id', $this->holder->id)->update(['status' => 'deactivated']);
    $this->postJson("/api/v1/assistant-seats/{$seat['id']}/confirm", [], p9kH($this->president))->assertUnprocessable()
        ->assertJsonPath('error.code', 'user_not_approved');
    $this->postJson("/api/v1/delegations/{$delegation['id']}/confirm", [], p9kH($this->president))->assertUnprocessable()
        ->assertJsonPath('error.code', 'user_not_approved');
    expect(OfficerAssistant::withoutGlobalScope('conference')->find($seat['id'])->confirmation)->toBe('pending')
        ->and(p9kHasRole($this->holder, Access::OFFICER_ASSISTANT))->toBeFalse();
    DB::table('users')->where('id', $this->holder->id)->update(['status' => 'approved']);

    // The officer no longer holds an officer's role: 403.
    DB::table('model_has_roles')->where('model_type', User::class)->where('model_id', $this->president->id)->delete();
    $this->postJson("/api/v1/assistant-seats/{$seat['id']}/confirm", [], p9kH($this->president))->assertForbidden();
    $this->postJson("/api/v1/delegations/{$delegation['id']}/decline", [], p9kH($this->president))->assertForbidden();
    expect(Delegation::withoutGlobalScope('conference')->find($delegation['id'])->confirmation)->toBe('pending');
});

it('refuses to prepare a seat for an account not approved, or with an officer who is not one (L265.2)', function () {
    /** @var TestCase $this */
    $pending = $this->makeUser('district_pastor', $this->district('Bunga Central'), attributes: ['status' => 'pending']);
    $this->postJson('/api/v1/admin/assistants', ['user_id' => $pending->id, 'officer_user_id' => $this->president->id], p9kH($this->admin))
        ->assertUnprocessable()->assertJsonPath('error.code', 'user_not_approved');
    $this->postJson('/api/v1/admin/assistants', ['user_id' => $this->holder->id, 'officer_user_id' => $pending->id], p9kH($this->admin))
        ->assertUnprocessable();
    expect(OfficerAssistant::withoutGlobalScope('conference')->whereIn('assistant_user_id', [$pending->id, $this->holder->id])->exists())->toBeFalse()
        ->and(p9kNotes($this->president, 'assistant_seat_requested'))->toHaveCount(0);
});

it('leaves the seats and delegations made before L265 live', function () {
    /** @var TestCase $this */
    $cuc = $this->cuc()->id;
    [$seat, $delegation] = app(CurrentConference::class)->within($cuc, fn () => [
        OfficerAssistant::query()->create(['assistant_user_id' => $this->holder->id, 'officer_user_id' => $this->president->id, 'confirmation' => 'confirmed']),
        Delegation::query()->create(['user_id' => $this->holder->id, 'scope_type' => 'district', 'scope_id' => $this->district('Makerere')->id,
            'expires_on' => now()->addDays(5)->toDateString(), 'granted_by' => $this->admin->id, 'requested_by' => $this->president->id, 'confirmation' => 'confirmed']),
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($cuc);
    $this->holder->assignRole([Access::OFFICER_ASSISTANT, Access::DELEGATED_USER]);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    expect(p9kCan($this->holder, 'reports.view.all'))->toBeTrue()
        ->and(p9kDelegations($this->holder))->toHaveCount(1);
    $this->getJson('/api/v1/me/confirmations', p9kH($this->president))->assertOk()->assertJsonCount(0, 'data');
    expect(Artisan::call('confirmations:lapse'))->toBe(0);
    expect($seat->fresh()->confirmation)->toBe('confirmed')->and($delegation->fresh()->confirmation)->toBe('confirmed');
});
