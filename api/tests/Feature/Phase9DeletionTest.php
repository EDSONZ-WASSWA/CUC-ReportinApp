<?php

use App\Models\AccountDeletionRequest;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Conference;
use App\Models\Posting;
use App\Models\RevokedToken;
use App\Models\SignInDevice;
use App\Models\User;
use App\Notifications\AccountDeletionNotification;
use App\Notifications\SystemAlertNotification;
use App\Services\OwnerAlerts;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/*
 * Phase 9 part 6, account deletion (L254.2): the person asks with their password and a reason,
 * may withdraw; the IT admin closes (the account kept, anonymised, signed out, its postings ended)
 * or refuses with a note; a privileged account's request is closed by a system owner at the console.
 */

function p9dH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p9dAsk(User $user, string $password = 'password', string $reason = 'I have moved to another conference.')
{
    return test()->postJson('/api/v1/me/deletion-request', ['password' => $password, 'reason' => $reason], p9dH($user));
}

beforeEach(function () {
    /** @var TestCase $this */
    Notification::fake();
    $this->admin = $this->makeUser('it_admin');
    $this->district = $this->district('Bunga Central');
    $this->pastor = $this->makeUser('district_pastor', $this->district, attributes: ['email' => 'p9d.pastor@example.test', 'phone' => '+256700000123', 'name' => 'P9D Pastor Name']);
});

it('lets a person ask to close their account with their password, see it and withdraw it', function () {
    p9dAsk($this->pastor, 'wrong-password')->assertUnprocessable()->assertJsonPath('error.code', 'current_password_wrong')->assertJsonPath('error.details.field', 'password');
    p9dAsk($this->pastor, reason: 'Hi')->assertUnprocessable()->assertJsonPath('error.details.0.field', 'reason');
    $made = p9dAsk($this->pastor)->assertCreated()->json('deletion_request');
    expect($made)->toMatchArray(['status' => 'pending', 'decided_at' => null, 'note' => null])->and($made['requested_at'])->not->toBeNull();
    p9dAsk($this->pastor)->assertStatus(409)->assertJsonPath('error.code', 'deletion_request_pending');
    $this->getJson('/api/v1/me/deletion-request', p9dH($this->pastor))->assertOk()->assertJsonPath('deletion_request.id', $made['id']);

    // The IT admins are told, never the reason; the log holds the id only.
    $notice = AppNotification::withoutGlobalScope('conference')->where('user_id', $this->admin->id)->where('type', 'account_deletion_requested')->sole();
    expect($notice->data)->toMatchArray(['deletion_request_id' => $made['id']])->and($notice->body)->toContain('P9D Pastor Name')
        ->and($notice->body)->not->toContain('moved');
    $entry = AuditLog::query()->where('action', 'account.deletion_requested')->sole();
    expect($entry->meta)->toBe(['deletion_request_id' => $made['id']]);

    $this->deleteJson('/api/v1/me/deletion-request', [], p9dH($this->pastor))->assertOk()->assertExactJson(['ok' => true]);
    expect(AccountDeletionRequest::withoutGlobalScope('conference')->find($made['id'])->status)->toBe('withdrawn');
    $this->deleteJson('/api/v1/me/deletion-request', [], p9dH($this->pastor))->assertStatus(409)->assertJsonPath('error.code', 'not_pending');
    expect(AuditLog::query()->where('action', 'account.deletion_withdrawn')->count())->toBe(1);
    $this->getJson('/api/v1/me/deletion-request', p9dH($this->pastor))->assertOk()->assertJsonPath('deletion_request.status', 'withdrawn');
    p9dAsk($this->pastor)->assertCreated();
});

it('closes an account: anonymised, deactivated, signed out, postings ended, the person emailed at the old address', function () {
    $token = $this->pastor->createToken('phone')->plainTextToken;
    SignInDevice::query()->create(['conference_id' => $this->pastor->conference_id, 'user_id' => $this->pastor->id, 'device_id_hash' => str_repeat('a', 64),
        'client' => 'android', 'label' => 'Phone', 'first_seen_at' => now(), 'last_seen_at' => now()]);
    $id = p9dAsk($this->pastor)->json('deletion_request.id');

    $list = $this->getJson('/api/v1/admin/deletion-requests', p9dH($this->admin))->assertOk()->json();
    expect($list['meta'])->toMatchArray(['current_page' => 1, 'total' => 1])
        ->and($list['data'][0])->toMatchArray(['id' => $id, 'status' => 'pending', 'reason' => 'I have moved to another conference.', 'decided_by' => null])
        ->and($list['data'][0]['account'])->toMatchArray(['id' => $this->pastor->id, 'name' => 'P9D Pastor Name'])
        ->and($list['data'][0]['account']['roles'])->toContain('district_pastor');

    $this->postJson("/api/v1/admin/deletion-requests/{$id}/close", ['note' => 'Handed over to the new pastor.'], p9dH($this->admin))->assertOk()->assertExactJson(['ok' => true]);
    $closed = $this->pastor->fresh();
    expect($closed->only(['name', 'email', 'phone', 'status', 'totp_confirmed_at']))->toBe([
        'name' => "Former user #{$closed->id}", 'email' => "former-user-{$closed->id}@invalid", 'phone' => null, 'status' => 'deactivated', 'totp_confirmed_at' => null,
    ]);
    expect(Posting::withoutGlobalScope('conference')->where('user_id', $closed->id)->where('status', 'active')->count())->toBe(0)
        ->and(Posting::withoutGlobalScope('conference')->where('user_id', $closed->id)->value('end_reason'))->toBe('account_closed')
        ->and($closed->tokens()->count())->toBe(0)
        ->and(RevokedToken::withoutGlobalScope('conference')->where('user_id', $closed->id)->value('reason'))->toBe('deactivated')
        ->and(SignInDevice::query()->where('user_id', $closed->id)->count())->toBe(0);
    // L265.6: the cascade's entries and the ended postings name who closed the account.
    $postingIds = Posting::withoutGlobalScope('conference')->where('user_id', $closed->id)->pluck('id')->map(fn ($i) => (string) $i);
    $ends = AuditLog::query()->where('action', 'posting.end')->whereIn('subject_id', $postingIds)->get();
    $revokes = AuditLog::query()->where('action', 'role.revoke')->where('subject_id', (string) $closed->id)->get();
    expect($ends)->not->toBeEmpty()->and($ends->pluck('user_id')->unique()->all())->toBe([$this->admin->id])
        ->and($revokes)->not->toBeEmpty()->and($revokes->pluck('user_id')->unique()->all())->toBe([$this->admin->id])
        ->and(Posting::withoutGlobalScope('conference')->where('user_id', $closed->id)->pluck('ended_by')->unique()->all())->toBe([$this->admin->id]);
    Auth::forgetGuards();
    $this->getJson('/api/v1/me', ['Authorization' => "Bearer {$token}"])->assertUnauthorized()->assertJsonPath('error.code', 'account_deactivated');

    Notification::assertSentOnDemand(AccountDeletionNotification::class, function (AccountDeletionNotification $n, array $channels, AnonymousNotifiable $to) {
        return $n->decision === 'closed' && $to->routes['mail'] === 'p9d.pastor@example.test' && $n->name === 'P9D Pastor Name';
    });
    $entry = AuditLog::query()->where('action', 'account.closed')->sole();
    expect($entry->meta)->toBe(['deletion_request_id' => $id])->and($entry->subject_id)->toBe((string) $closed->id);
    expect(AuditLog::query()->where('meta', 'like', '%p9d.pastor%')->orWhere('meta', 'like', '%P9D Pastor Name%')->orWhere('meta', 'like', '%moved to another%')->count())->toBe(0);

    $row = $this->getJson('/api/v1/admin/deletion-requests?status=closed', p9dH($this->admin))->json('data.0');
    expect($row)->toMatchArray(['status' => 'closed', 'note' => 'Handed over to the new pastor.', 'decided_by' => ['id' => $this->admin->id, 'name' => $this->admin->name]])
        ->and($row['account']['name'])->toBe("Former user #{$closed->id}");
    $this->postJson("/api/v1/admin/deletion-requests/{$id}/close", [], p9dH($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'not_pending');

    // A soft-deleted account is still named: the queue never answers `account: null`.
    $closed->delete();
    $again = $this->getJson('/api/v1/admin/deletion-requests?status=closed', p9dH($this->admin))->json('data.0');
    expect($again['account'])->toMatchArray(['id' => $closed->id, 'name' => "Former user #{$closed->id}"])
        ->and($again['account_id'])->toBe($closed->id);
});

it('refuses with a note, tells the person, and keeps privileged accounts for the console', function () {
    $id = p9dAsk($this->pastor)->json('deletion_request.id');
    $this->postJson("/api/v1/admin/deletion-requests/{$id}/refuse", ['note' => 'x'], p9dH($this->admin))->assertUnprocessable();
    $this->postJson("/api/v1/admin/deletion-requests/{$id}/refuse", ['note' => 'Hand over the church records first.'], p9dH($this->admin))->assertOk();
    expect(AccountDeletionRequest::withoutGlobalScope('conference')->find($id)->only(['status', 'note', 'decided_by']))
        ->toBe(['status' => 'refused', 'note' => 'Hand over the church records first.', 'decided_by' => $this->admin->id])
        ->and($this->pastor->fresh()->status)->toBe('approved');
    $told = AppNotification::withoutGlobalScope('conference')->where('user_id', $this->pastor->id)->where('type', 'account_deletion_decided')->sole();
    expect($told->data)->toMatchArray(['deletion_request_id' => $id]);
    Notification::assertSentTo($this->pastor, AccountDeletionNotification::class, fn (AccountDeletionNotification $n) => $n->decision === 'refused');
    expect(AuditLog::query()->where('action', 'account.deletion_refused')->sole()->meta)->toBe(['deletion_request_id' => $id]);

    // An officer: the system owners are emailed, the IT admins are not told, and only the console closes it.
    config(['backup.owner_alert_emails' => 'owner.one@example.org']);
    $officer = $this->makeUser('executive_secretary', attributes: ['email' => 'p9d.officer@example.test']);
    $officerRequest = p9dAsk($officer)->assertCreated()->json('deletion_request.id');
    Notification::assertSentOnDemand(SystemAlertNotification::class, fn (SystemAlertNotification $n, array $c, AnonymousNotifiable $to) => $n->type === 'account_deletion_requested' && $to->routes['mail'] === ['owner.one@example.org']);
    expect(AppNotification::withoutGlobalScope('conference')->where('type', 'account_deletion_requested')->where('data->deletion_request_id', $officerRequest)->count())->toBe(0);
    $this->postJson("/api/v1/admin/deletion-requests/{$officerRequest}/close", [], p9dH($this->admin))->assertForbidden()->assertJsonPath('error.code', 'privileged_account');

    $run = function (string $target) {
        Auth::forgetGuards();
        $code = Artisan::call('users:privileged', ['action' => 'close', 'target' => $target, '--by' => 'Owner At Console', '--conference' => 'cuc']);

        return [$code, Artisan::output()];
    };
    $pastorRequest = p9dAsk($this->makeUser('district_pastor', $this->district('Makerere')))->json('deletion_request.id');
    [$code, $output] = $run((string) $pastorRequest);
    expect($code)->toBe(1)->and($output)->toContain('not_privileged');
    [$code, $output] = $run((string) $officerRequest);
    expect($code)->toBe(0)->and($output)->toContain("Former user #{$officer->id}")
        ->and($officer->fresh()->status)->toBe('deactivated');
    $entry = AuditLog::query()->where('action', 'account.closed')->where('subject_id', (string) $officer->id)->sole();
    expect($entry->user_id)->toBeNull()->and($entry->meta)->toMatchArray(['deletion_request_id' => $officerRequest, 'via' => 'console', 'operator' => 'Owner At Console']);
    expect(Posting::withoutGlobalScope('conference')->where('user_id', $officer->id)->where('status', 'active')->count())->toBe(0);
});

it('keeps each conference\'s requests to itself and refuses the IT admin\'s own', function () {
    $id = p9dAsk($this->pastor)->json('deletion_request.id');
    $other = Conference::query()->create(['name' => 'P9D Other', 'slug' => 'p9d-other']);
    $outsider = User::factory()->create(['conference_id' => $other->id]);
    $outsiderRequest = AccountDeletionRequest::withoutGlobalScope('conference')->create(['conference_id' => $other->id, 'user_id' => $outsider->id, 'reason' => 'Not here at all.']);
    $this->postJson("/api/v1/admin/deletion-requests/{$outsiderRequest->id}/close", [], p9dH($this->admin))->assertNotFound();
    expect(collect($this->getJson('/api/v1/admin/deletion-requests', p9dH($this->admin))->json('data'))->pluck('id')->all())->toBe([$id]);

    $mine = p9dAsk($this->admin)->assertCreated()->json('deletion_request.id');
    $this->postJson("/api/v1/admin/deletion-requests/{$mine}/close", [], p9dH($this->admin))->assertUnprocessable()->assertJsonPath('error.code', 'self_action');
    expect($this->getJson('/api/v1/admin/overview', p9dH($this->admin))->json('queues.deletion_requests'))->toBe(2);
    $this->getJson('/api/v1/admin/deletion-requests', p9dH($this->pastor))->assertForbidden();
});

it('emails the system owners\' own accounts for a privileged account\'s request when OWNER_ALERT_EMAILS is empty, but not the owner who asked, and never the IT admins', function () {
    /** @var TestCase $this */
    config(['backup.owner_alert_emails' => '']);
    $owner = $this->makeUser('system_owner');
    p9dAsk($this->makeUser('executive_treasurer', attributes: ['email' => 'p9d.treasurer@example.test']))->assertCreated();
    $owners = OwnerAlerts::systemOwners();
    expect($owners->pluck('id'))->toContain($owner->id);
    foreach ($owners as $each) {
        Notification::assertSentToTimes($each, SystemAlertNotification::class, 1);
    }
    Notification::assertSentTo($owner, SystemAlertNotification::class, fn (SystemAlertNotification $n) => $n->type === 'account_deletion_requested');
    Notification::assertSentOnDemandTimes(SystemAlertNotification::class, 0);
    Notification::assertNotSentTo($this->admin, SystemAlertNotification::class);

    // A system owner asks: the other owners are emailed, the one who asked is not.
    $asker = $this->makeUser('system_owner', attributes: ['email' => 'p9d.asker@example.test']);
    p9dAsk($asker)->assertCreated();
    Notification::assertNotSentTo($asker, SystemAlertNotification::class);
    foreach ($owners as $each) {
        Notification::assertSentToTimes($each, SystemAlertNotification::class, 2);
    }

    // With no system owner, or none but the one who asked, nobody is emailed: the IT admins are never the fallback here.
    User::query()->whereIn('id', OwnerAlerts::systemOwners()->pluck('id'))->update(['status' => 'deactivated']);
    expect(OwnerAlerts::systemOwners())->toHaveCount(0);
    p9dAsk($this->makeUser('president', attributes: ['email' => 'p9d.president@example.test']))->assertCreated();
    $alone = $this->makeUser('system_owner', attributes: ['email' => 'p9d.alone@example.test']);
    p9dAsk($alone)->assertCreated();
    Notification::assertNotSentTo($alone, SystemAlertNotification::class);
    Notification::assertSentToTimes($owner, SystemAlertNotification::class, 2);
    Notification::assertSentOnDemandTimes(SystemAlertNotification::class, 0);
    Notification::assertNotSentTo($this->admin, SystemAlertNotification::class);
    expect(AppNotification::withoutGlobalScope('conference')->where('type', 'account_deletion_requested')->count())->toBe(0)
        ->and(AccountDeletionRequest::withoutGlobalScope('conference')->where('user_id', $alone->id)->value('status'))->toBe('pending');

    // OWNER_ALERT_EMAILS is sent as it is, even when it lists the address of the owner who asked.
    config(['backup.owner_alert_emails' => 'p9d.listed@example.test']);
    p9dAsk($this->makeUser('system_owner', attributes: ['email' => 'p9d.listed@example.test']))->assertCreated();
    Notification::assertSentOnDemand(SystemAlertNotification::class,
        fn (SystemAlertNotification $n, array $c, AnonymousNotifiable $to) => $n->type === 'account_deletion_requested' && $to->routes['mail'] === ['p9d.listed@example.test']);
});
