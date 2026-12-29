<?php

use App\Models\AuditLog;
use App\Models\Conference;
use App\Models\SupportIssue;
use App\Models\User;
use App\Notifications\SupportEscalationNotification;
use App\Support\CurrentConference;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/*
 * Phase 9 part 7, the support log (L253, `support.manage`): issues with a reporter, the account
 * concerned, a category and a state; the resolution a resolved issue needs; escalation to the
 * system owners by email with the title, the category and a link only; audit entries with no free
 * text; the console's queue.
 */

function p9sH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

beforeEach(function () {
    /** @var TestCase $this */
    Notification::fake();
    config(['backup.owner_alert_emails' => 'owner.one@example.test, owner.two@example.test']);
    $this->admin = $this->makeUser('it_admin');
    $this->pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'), attributes: ['name' => 'P9S Pastor']);
});

it('logs an issue, lists it with its filters, and opens it, for support.manage only', function () {
    $headers = p9sH($this->admin);
    $made = $this->postJson('/api/v1/admin/support-issues', [
        'title' => 'Cannot sign in on the phone', 'category' => 'sign_in', 'description' => 'Says the code is wrong every time.',
        'reporter_user_id' => $this->pastor->id, 'account_id' => $this->pastor->id, 'reference_no' => 'SS-2026-Q4-0042',
    ], $headers)->assertCreated()->json('issue');
    expect(array_keys($made))->toBe(['id', 'title', 'category', 'status', 'description', 'resolution', 'reporter', 'account', 'reference_no',
        'created_by', 'created_at', 'updated_at', 'escalated_at', 'resolved_at', 'resolved_by'])
        ->and($made)->toMatchArray([
            'status' => 'open', 'resolution' => null, 'reporter' => ['user' => ['id' => $this->pastor->id, 'name' => 'P9S Pastor'], 'name' => null],
            'account' => ['id' => $this->pastor->id, 'name' => 'P9S Pastor'], 'created_by' => ['id' => $this->admin->id, 'name' => $this->admin->name],
            'escalated_at' => null, 'resolved_at' => null, 'resolved_by' => null,
        ]);
    $walkIn = $this->postJson('/api/v1/admin/support-issues', ['title' => 'Upload stuck', 'category' => 'upload', 'reporter_name' => 'A church clerk'], $headers)
        ->assertCreated()->json('issue');
    expect($walkIn['reporter'])->toBe(['user' => null, 'name' => 'A church clerk']);

    $ids = fn (string $q) => collect($this->getJson("/api/v1/admin/support-issues?{$q}", $headers)->assertOk()->json('data'))->pluck('id')->all();
    expect($ids(''))->toBe([$walkIn['id'], $made['id']])
        ->and($ids('status=open,in_progress'))->toBe([$walkIn['id'], $made['id']])
        ->and($ids('status=resolved'))->toBe([])
        ->and($ids('category=sign_in'))->toBe([$made['id']])
        ->and($ids("account_id={$this->pastor->id}"))->toBe([$made['id']])
        ->and($ids('search=clerk'))->toBe([$walkIn['id']])
        ->and($ids('search=SS-2026'))->toBe([$made['id']])
        ->and($ids('search=%25'))->toBe([]);
    expect($this->getJson('/api/v1/admin/support-issues?per_page=1', $headers)->json('meta'))->toMatchArray(['per_page' => 1, 'total' => 2, 'last_page' => 2]);
    $this->getJson("/api/v1/admin/support-issues/{$made['id']}", $headers)->assertOk()->assertJsonPath('issue.id', $made['id']);

    // Checks: the title, the category, the status list, one way of naming the reporter, ids of this conference.
    foreach ([['title' => 'ab', 'category' => 'other'], ['title' => 'Fine title', 'category' => 'billing'],
        ['title' => 'Fine title', 'category' => 'other', 'reporter_user_id' => $this->pastor->id, 'reporter_name' => 'Both'],
        ['title' => 'Fine title', 'category' => 'other', 'description' => str_repeat('x', 5001)]] as $bad) {
        $this->postJson('/api/v1/admin/support-issues', $bad, $headers)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    }
    $this->getJson('/api/v1/admin/support-issues?status=open,closed', $headers)->assertUnprocessable();
    $other = Conference::query()->create(['name' => 'Other Conference P9S', 'slug' => 'other-p9s']);
    $stranger = User::factory()->create(['conference_id' => $other->id]);
    $this->postJson('/api/v1/admin/support-issues', ['title' => 'Fine title', 'category' => 'other', 'account_id' => $stranger->id], $headers)->assertUnprocessable();
    $theirs = app(CurrentConference::class)->within($other->id, fn () => SupportIssue::query()->create([
        'title' => 'Theirs', 'category' => 'other', 'created_by' => $stranger->id,
    ]));
    $this->getJson("/api/v1/admin/support-issues/{$theirs->id}", $headers)->assertNotFound();
    expect($ids(''))->not->toContain($theirs->id);

    // Neither the officers nor the pastors keep the log.
    foreach ([$this->pastor, $this->makeUser('executive_secretary')] as $nobody) {
        $this->getJson('/api/v1/admin/support-issues', p9sH($nobody))->assertForbidden();
        $this->postJson('/api/v1/admin/support-issues', ['title' => 'Fine title', 'category' => 'other'], p9sH($nobody))->assertForbidden();
    }
});

it('moves an issue through its states: escalation emails the owners the title, category and link; resolving needs a resolution', function () {
    $headers = p9sH($this->admin);
    $id = $this->postJson('/api/v1/admin/support-issues', ['title' => 'Offline queue stuck', 'category' => 'offline_sync', 'description' => 'Private details here.'], $headers)
        ->json('issue.id');

    $up = $this->putJson("/api/v1/admin/support-issues/{$id}", ['status' => 'escalated'], $headers)->assertOk()->json('issue');
    expect($up['status'])->toBe('escalated')->and($up['escalated_at'])->not->toBeNull();
    Notification::assertSentOnDemand(SupportEscalationNotification::class, function (SupportEscalationNotification $n, array $channels, AnonymousNotifiable $to) use ($id) {
        $mail = $n->toMail($to);
        $text = implode("\n", [$mail->subject, ...$mail->introLines, $mail->actionUrl]);

        return $to->routes['mail'] === ['owner.one@example.test', 'owner.two@example.test'] && $n->issueId === $id
            && str_contains($text, 'Offline queue stuck') && str_contains($text, 'Offline sync') && str_ends_with((string) $mail->actionUrl, "/admin/support/{$id}")
            && ! str_contains($text, 'Private details');
    });

    $this->putJson("/api/v1/admin/support-issues/{$id}", ['status' => 'resolved'], $headers)
        ->assertUnprocessable()->assertJsonPath('error.code', 'resolution_required')->assertJsonPath('error.details.field', 'resolution');
    $done = $this->putJson("/api/v1/admin/support-issues/{$id}", ['status' => 'resolved', 'resolution' => 'Cleared the queue; synced.'], $headers)
        ->assertOk()->json('issue');
    expect($done)->toMatchArray(['status' => 'resolved', 'resolution' => 'Cleared the queue; synced.', 'resolved_by' => ['id' => $this->admin->id, 'name' => $this->admin->name]])
        ->and($done['resolved_at'])->not->toBeNull();
    // Clearing the resolution of a resolved issue is refused; a title, category or status cannot be null.
    $this->putJson("/api/v1/admin/support-issues/{$id}", ['resolution' => null], $headers)->assertUnprocessable()->assertJsonPath('error.code', 'resolution_required');
    foreach (['title', 'category', 'status'] as $field) {
        $this->putJson("/api/v1/admin/support-issues/{$id}", [$field => null], $headers)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    }

    // Reopening clears the resolved marks and keeps the text; null clears an optional field; one way of naming the reporter.
    $again = $this->putJson("/api/v1/admin/support-issues/{$id}", ['status' => 'in_progress', 'description' => null, 'reporter_name' => 'Walk-in'], $headers)
        ->assertOk()->json('issue');
    expect($again)->toMatchArray(['status' => 'in_progress', 'resolved_at' => null, 'resolved_by' => null, 'resolution' => 'Cleared the queue; synced.', 'description' => null])
        ->and($again['reporter'])->toBe(['user' => null, 'name' => 'Walk-in']);
    $byUser = $this->putJson("/api/v1/admin/support-issues/{$id}", ['reporter_user_id' => $this->pastor->id], $headers)->assertOk()->json('issue');
    expect($byUser['reporter'])->toBe(['user' => ['id' => $this->pastor->id, 'name' => 'P9S Pastor'], 'name' => null]);

    // The audit holds field names and states, never the free text; a PUT that changes nothing writes nothing.
    $entries = AuditLog::query()->whereIn('action', ['support.create', 'support.update'])->orderBy('id')->get();
    expect($entries->first()->meta)->toBe(['category' => 'offline_sync'])
        ->and($entries[1]->meta)->toBe(['changed' => ['status'], 'status' => ['from' => 'open', 'to' => 'escalated']])
        ->and($entries[2]->meta)->toBe(['changed' => ['status', 'resolution'], 'status' => ['from' => 'escalated', 'to' => 'resolved']]);
    $count = AuditLog::query()->where('action', 'support.update')->count();
    $this->putJson("/api/v1/admin/support-issues/{$id}", ['title' => 'Offline queue stuck'], $headers)->assertOk();
    expect(AuditLog::query()->where('action', 'support.update')->count())->toBe($count);
    $all = AuditLog::query()->whereIn('action', ['support.create', 'support.update'])->pluck('meta')->map(fn ($m) => json_encode($m))->implode(' ');
    foreach (['Offline queue stuck', 'Private details', 'Cleared the queue', 'Walk-in'] as $text) {
        expect($all)->not->toContain($text);
    }
});

it('counts the unresolved issues on the console\'s queue for support.manage', function () {
    $headers = p9sH($this->admin);
    foreach (['open', 'in_progress', 'escalated', 'resolved'] as $i => $status) {
        app(CurrentConference::class)->within($this->admin->conference_id, fn () => SupportIssue::query()->create([
            'title' => "Issue {$i}", 'category' => 'other', 'status' => $status, 'created_by' => $this->admin->id,
            'resolution' => $status === 'resolved' ? 'Done' : null,
        ]));
    }
    expect($this->getJson('/api/v1/admin/overview', $headers)->assertOk()->json('queues.support_issues'))->toBe(3);
    expect($this->getJson('/api/v1/admin/overview', p9sH($this->makeUser('president')))->assertOk()->json('queues.support_issues'))->toBeNull();
});
