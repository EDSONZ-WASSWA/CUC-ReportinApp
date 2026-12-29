<?php

use App\Models\Conference;
use App\Models\SupportIssue;
use App\Models\User;
use App\Notifications\SupportEscalationNotification;
use App\Notifications\SystemAlertNotification;
use App\Services\OwnerAlerts;
use App\Support\Security\BackupCipher;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/*
 * L264.1: the owners' alerts (a support escalation, a failed backup) go to OWNER_ALERT_EMAILS;
 * when it is empty, to the system owners' own accounts (approved, with an address); when there are
 * none, to the IT admins. The issue is escalated whoever is told, and System status warns.
 */

function p9oaH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** The issue, escalated through the API by the IT admin. */
function p9oaEscalate(User $admin): int
{
    $headers = p9oaH($admin);
    $id = test()->postJson('/api/v1/admin/support-issues', ['title' => 'P9A escalated issue', 'category' => 'security'], $headers)
        ->assertCreated()->json('issue.id');
    test()->putJson("/api/v1/admin/support-issues/{$id}", ['status' => 'escalated'], $headers)
        ->assertOk()->assertJsonPath('issue.status', 'escalated');

    return $id;
}

function p9oaBackupFails(): void
{
    BackupCipher::$availableOverride = false;
    try {
        expect(Artisan::call('backup:run'))->toBe(1);
    } finally {
        BackupCipher::$availableOverride = null;
    }
}

/** No approved system owner left: every one is deactivated (rolled back with the test). */
function p9oaNoOwners(): void
{
    User::query()->whereIn('id', OwnerAlerts::systemOwners()->pluck('id'))->update(['status' => 'deactivated']);
    expect(OwnerAlerts::systemOwners())->toHaveCount(0);
}

beforeEach(function () {
    /** @var TestCase $this */
    Notification::fake();
    config(['backup.owner_alert_emails' => null]);
    $this->admin = $this->makeUser('it_admin');
});

it('emails OWNER_ALERT_EMAILS when it is set, and no owner account (level 1)', function () {
    /** @var TestCase $this */
    config(['backup.owner_alert_emails' => 'not-an-address, owner.alerts@example.org']);
    $owner = $this->makeUser('system_owner');
    p9oaEscalate($this->admin);

    Notification::assertSentOnDemand(SupportEscalationNotification::class,
        fn ($n, array $channels, AnonymousNotifiable $to) => $to->routes['mail'] === ['owner.alerts@example.org']);
    Notification::assertNotSentTo($owner, SupportEscalationNotification::class);
    Notification::assertNotSentTo($this->admin, SupportEscalationNotification::class);
    expect(OwnerAlerts::send(new SystemAlertNotification('backup_failed'), collect()))->toBe(OwnerAlerts::CONFIGURED);
});

it('emails the approved system owners\' own accounts when OWNER_ALERT_EMAILS is empty, for an escalation and a failed backup (level 2)', function () {
    /** @var TestCase $this */
    $owner = $this->makeUser('system_owner');
    $gone = $this->makeUser('system_owner', attributes: ['status' => 'deactivated']);
    $owners = OwnerAlerts::systemOwners();
    expect($owners->pluck('id'))->toContain($owner->id)->not->toContain($gone->id);

    $id = p9oaEscalate($this->admin);
    expect(SupportIssue::withoutGlobalScope('conference')->findOrFail($id)->escalated_at)->not->toBeNull();
    foreach ($owners as $each) {
        Notification::assertSentTo($each, SupportEscalationNotification::class, fn (SupportEscalationNotification $n) => $n->issueId === $id);
    }
    Notification::assertNotSentTo($gone, SupportEscalationNotification::class);
    Notification::assertNotSentTo($this->admin, SupportEscalationNotification::class);
    Notification::assertSentOnDemandTimes(SupportEscalationNotification::class, 0);

    p9oaBackupFails();
    Notification::assertSentTo($owner, SystemAlertNotification::class, fn (SystemAlertNotification $n) => $n->type === 'backup_failed');
    Notification::assertNotSentTo($gone, SystemAlertNotification::class);
    Notification::assertSentToTimes($this->admin, SystemAlertNotification::class, 1);
    Notification::assertSentOnDemandTimes(SystemAlertNotification::class, 0);
});

it('emails the IT admins when there is no system owner account either; the issue is still escalated (level 3)', function () {
    /** @var TestCase $this */
    p9oaNoOwners();
    $colleague = $this->makeUser('it_admin');
    $other = Conference::query()->create(['name' => 'Other Conference P9A', 'slug' => 'other-p9a']);
    $elsewhere = $this->makeUser('it_admin', attributes: ['conference_id' => $other->id]);

    $id = p9oaEscalate($this->admin);
    expect(SupportIssue::withoutGlobalScope('conference')->findOrFail($id)->status)->toBe('escalated');
    foreach ([$this->admin, $colleague] as $admin) {
        Notification::assertSentTo($admin, SupportEscalationNotification::class, fn (SupportEscalationNotification $n) => $n->issueId === $id);
    }
    Notification::assertNotSentTo($elsewhere, SupportEscalationNotification::class);
    Notification::assertSentOnDemandTimes(SupportEscalationNotification::class, 0);

    // A failed backup emails the IT admins once, as always: the fallback adds no second email.
    p9oaBackupFails();
    Notification::assertSentToTimes($this->admin, SystemAlertNotification::class, 1);
    Notification::assertSentToTimes($colleague, SystemAlertNotification::class, 1);
    Notification::assertSentOnDemandTimes(SystemAlertNotification::class, 0);
});

it('sends nothing when no one is left, and the issue stays escalated', function () {
    /** @var TestCase $this */
    p9oaNoOwners();
    expect(OwnerAlerts::send(new SystemAlertNotification('backup_failed'), null))->toBe(OwnerAlerts::NONE)
        ->and(OwnerAlerts::send(new SystemAlertNotification('backup_failed'), collect([User::factory()->make(['email' => ''])])))->toBe(OwnerAlerts::NONE);
    Notification::assertNothingSent();
});

it('warns on System status while OWNER_ALERT_EMAILS holds no valid address (L264.1)', function () {
    /** @var TestCase $this */
    $warnings = fn () => $this->getJson('/api/v1/admin/system/status', p9oaH($this->admin))->assertOk()->json('warnings');
    expect($warnings())->toBe(['owner_alert_emails_missing']);
    config(['backup.owner_alert_emails' => 'not-an-address']);
    expect($warnings())->toBe(['owner_alert_emails_missing']);
    config(['backup.owner_alert_emails' => 'owner.alerts@example.org']);
    expect($warnings())->toBe([]);
});
