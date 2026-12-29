<?php

use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Conference;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Notifications\MailTestNotification;
use App\Services\Auth\SecondStep;
use App\Services\SystemHealth;
use App\Support\Access;
use App\Support\ConferenceClock;
use App\Support\ScheduledTasks;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Phase 9 part 7, operations (L251, L252): the security page (counts, the two warnings, the events
 * and the roles), the system status from SystemHealth with the scheduler's run records, the release
 * history and the mail test. No answer holds a secret, a host or a user name.
 */

function p9oH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** One audit entry, written as the sign-in code writes them, at a time and from an address. */
function p9oEntry(string $action, ?int $userId, CarbonImmutable $at, ?string $ip = '203.0.113.9', ?int $conferenceId = null): void
{
    DB::table('audit_logs')->insert([
        'conference_id' => $conferenceId ?? test()->cuc()->id, 'user_id' => $userId, 'action' => $action,
        'subject_type' => $userId ? 'user' : null, 'subject_id' => $userId ? (string) $userId : null,
        'ip' => $ip, 'user_agent' => 'p9o', 'meta' => json_encode(['reason' => 'invalid_credentials']), 'created_at' => $at,
    ]);
}

/** Release files in the scratch folder of this run, never the real ones. */
function p9oReleasePaths(): array
{
    $dir = storage_path('framework/testing/p9o-releases-'.bin2hex(random_bytes(4)));
    mkdir($dir, 0755, true);
    config(['cuc.release.file' => $dir.'/release.json', 'cuc.release.history' => $dir.'/history/releases.json']);

    return [$dir.'/release.json', $dir.'/history/releases.json', $dir];
}

function p9oRemove(string $dir): void
{
    foreach (['/history/releases.json', '/release.json'] as $file) {
        @unlink($dir.$file);
    }
    @rmdir($dir.'/history');
    @rmdir($dir);
}

beforeEach(function () {
    /** @var TestCase $this */
    $this->admin = $this->makeUser('it_admin');
    $this->pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'), attributes: ['name' => 'P9O Pastor']);
});

// ---------------------------------------------------------------- the security page (L251)

it('counts sign-in events and warns of one address failing 20 times within an hour (L251.2)', function () {
    $now = CarbonImmutable::now();
    // 21 failures from one address inside 50 minutes, 19 from another spread over a day.
    for ($i = 0; $i < 21; $i++) {
        p9oEntry('auth.login_failed', null, $now->subMinutes(50)->addSeconds($i * 140), '198.51.100.7');
    }
    for ($i = 0; $i < 19; $i++) {
        p9oEntry('auth.login_failed', $this->pastor->id, $now->subHours(20)->addMinutes($i * 30), '198.51.100.8');
    }
    p9oEntry('auth.lockout', $this->pastor->id, $now->subMinutes(5));
    p9oEntry('auth.second_step.locked', $this->pastor->id, $now->subMinutes(4));
    p9oEntry('auth.second_step.failed', $this->pastor->id, $now->subMinutes(3));
    p9oEntry('auth.new_device', $this->pastor->id, $now->subMinutes(2));
    // Outside the 7 days, and another conference: neither counts.
    p9oEntry('auth.login_failed', null, $now->subDays(8), '198.51.100.7');
    $other = Conference::query()->create(['name' => 'Other Conference P9O', 'slug' => 'other-p9o']);
    p9oEntry('auth.login_failed', null, $now->subMinutes(1), '198.51.100.7', $other->id);

    $summary = $this->getJson('/api/v1/admin/security/summary', p9oH($this->admin))->assertOk()->json();
    expect($summary['counts'])->toBe(['failed_sign_ins' => 40, 'lockouts' => 2, 'new_devices' => 1, 'second_step_failures' => 1])
        ->and($summary['warnings'])->toHaveCount(1)
        ->and($summary['warnings'][0])->toMatchArray(['kind' => 'address_failures', 'ip' => '198.51.100.7', 'count' => 21])
        ->and(CarbonImmutable::parse($summary['warnings'][0]['from'])->diffInMinutes(CarbonImmutable::parse($summary['warnings'][0]['to'])))->toBeLessThanOrEqual(60.0);

    $this->getJson('/api/v1/admin/security/summary?days=91', p9oH($this->admin))->assertUnprocessable();
    $this->getJson("/api/v1/admin/security/summary?conference_id={$other->id}", p9oH($this->admin))->assertForbidden();
    // A system owner may look at another conference.
    $owner = $this->makeUser('system_owner');
    expect($this->getJson("/api/v1/admin/security/summary?conference_id={$other->id}", p9oH($owner))->assertOk()->json('counts.failed_sign_ins'))->toBe(1);
    $this->getJson('/api/v1/admin/security/summary', p9oH($this->pastor))->assertForbidden();
});

it('warns of one account signing in from more than 3 new devices in a conference day (L251.2)', function () {
    $tz = ConferenceClock::timezone($this->cuc()->id);
    $noon = CarbonImmutable::now($tz)->startOfDay()->addHours(12)->subDay();
    for ($i = 0; $i < 4; $i++) {
        p9oEntry('auth.new_device', $this->pastor->id, $noon->addMinutes($i)->utc());
    }
    $three = $this->makeUser('district_pastor');
    for ($i = 0; $i < 3; $i++) {
        p9oEntry('auth.new_device', $three->id, $noon->addMinutes($i)->utc());
    }

    $warnings = $this->getJson('/api/v1/admin/security/summary', p9oH($this->admin))->assertOk()->json('warnings');
    expect($warnings)->toBe([[
        'kind' => 'new_devices', 'user' => ['id' => $this->pastor->id, 'name' => 'P9O Pastor'], 'count' => 4, 'day' => $noon->toDateString(),
    ]]);
});

it('lists the sign-in events in the audit log\'s shape, by type, person, address and date (L251.1)', function () {
    $now = CarbonImmutable::now();
    p9oEntry('auth.login_failed', $this->pastor->id, $now->subMinutes(9), '192.0.2.1');
    p9oEntry('auth.lockout', $this->pastor->id, $now->subMinutes(8), '192.0.2.1');
    p9oEntry('auth.second_step.locked', $this->pastor->id, $now->subMinutes(7), '192.0.2.2');
    p9oEntry('auth.new_device', $this->pastor->id, $now->subMinutes(6), '192.0.2.2');
    p9oEntry('auth.login', $this->pastor->id, $now->subMinutes(5), '192.0.2.2');
    $events = fn (string $q) => collect($this->getJson("/api/v1/admin/security/events?{$q}", p9oH($this->admin))->assertOk()->json('data'))
        ->where('user.id', $this->pastor->id)->pluck('action')->all();

    $page = $this->getJson('/api/v1/admin/security/events', p9oH($this->admin))->assertOk()->json();
    expect(array_keys($page))->toBe(['data', 'meta'])
        ->and(array_keys($page['data'][0]))->toBe(['id', 'at', 'action', 'category', 'user', 'subject', 'ip', 'user_agent', 'meta', 'redacted']);
    expect($events(''))->toBe(['auth.new_device', 'auth.second_step.locked', 'auth.lockout', 'auth.login_failed'])
        ->and($events('type=lockout'))->toBe(['auth.second_step.locked', 'auth.lockout'])
        ->and($events('type=failed_sign_in&ip=192.0.2.1'))->toBe(['auth.login_failed'])
        ->and($events("type=new_device&user_id={$this->pastor->id}"))->toBe(['auth.new_device'])
        ->and($events('from='.$now->addDays(2)->toDateString()))->toBe([]);
    $this->getJson('/api/v1/admin/security/events?type=login', p9oH($this->admin))->assertUnprocessable();
    $this->getJson('/api/v1/admin/security/events?from=2026-12-10&to=2026-12-01', p9oH($this->admin))->assertUnprocessable();
});

it('shows each role\'s permissions from Access, read-only, with the second step it needs (L251.4)', function () {
    $roles = collect($this->getJson('/api/v1/admin/roles', p9oH($this->admin))->assertOk()->json('roles'))->keyBy('role');
    expect($roles->keys()->all())->toBe(array_keys(Access::ROLES));
    $grants = Access::grants()[Access::IT_ADMIN];
    sort($grants);
    expect($roles['it_admin'])->toBe(['role' => 'it_admin', 'label' => 'IT Administrator', 'permissions' => $grants, 'second_step_required' => true])
        ->and($roles['it_admin']['permissions'])->toContain('support.manage')
        ->and($roles['district_pastor']['second_step_required'])->toBe(in_array('district_pastor', SecondStep::requiredRoles(), true))
        ->and($roles['zone_leader']['second_step_required'])->toBeFalse();
    $this->getJson('/api/v1/admin/roles', p9oH($this->pastor))->assertForbidden();
});

// ---------------------------------------------------------------- system status (L252)

it('records each scheduled task\'s last run through the scheduler\'s hooks, one row per command (L252.1)', function () {
    $schedule = new Schedule;
    $ok = $schedule->command('inspire')->dailyAt('02:00');
    $bad = $schedule->command('about')->hourly();
    ScheduledTasks::track($schedule);
    ScheduledTasks::track($schedule); // once only

    expect(ScheduledTasks::commandOf($ok))->toBe('inspire')
        ->and(ScheduledTasks::scheduleOf($ok))->toBe('daily 02:00')
        ->and(ScheduledTasks::scheduleOf($bad))->toBe('hourly');
    foreach ([[$ok, 0], [$bad, 3]] as [$event, $code]) {
        $event->callBeforeCallbacks(app());
        $event->exitCode = $code;
        $event->callAfterCallbacks(app());
    }
    $ok->callBeforeCallbacks(app());
    $ok->exitCode = 0;
    $ok->callAfterCallbacks(app());

    $runs = ScheduledTaskRun::query()->get()->keyBy('command');
    expect($runs)->toHaveCount(2)
        ->and($runs['inspire']->only(['last_result', 'last_exit_code']))->toBe(['last_result' => 'success', 'last_exit_code' => 0])
        ->and($runs['inspire']->last_success_at)->not->toBeNull()->and($runs['inspire']->last_failure_at)->toBeNull()
        ->and($runs['inspire']->last_duration_ms)->toBeGreaterThanOrEqual(0)
        ->and($runs['about']->only(['last_result', 'last_exit_code']))->toBe(['last_result' => 'failure', 'last_exit_code' => 3]);
});

it('reports the system\'s health in the contract\'s shape, every scheduled command listed, and no secret (L252.1)', function () {
    config([
        'mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.p9o-secret-host.test', 'mail.mailers.smtp.username' => 'p9o-mail-user',
        'mail.mailers.smtp.password' => 'p9o-mail-pass', 'push.vapid.private_key' => 'p9o-vapid-private', 'push.expo.access_token' => 'p9o-expo-token',
    ]);
    [$file, , $dir] = p9oReleasePaths();
    try {
        file_put_contents($file, json_encode(['version' => '1.2.3', 'commit' => 'abc1234', 'built_at' => '2026-12-28T20:00:00Z']));
        Artisan::call('release:record');
        ScheduledTaskRun::query()->create(['command' => 'backup:run', 'last_started_at' => now()->subMinute(), 'last_finished_at' => now(),
            'last_result' => 'success', 'last_exit_code' => 0, 'last_duration_ms' => 41200]);
        Backup::query()->create(['path' => 'b.sql.gz.enc', 'size' => 3, 'status' => Backup::SUCCEEDED, 'encrypted' => true, 'finished_at' => now()->subHour()]);
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);

        $response = $this->getJson('/api/v1/admin/system/status', p9oH($this->admin))->assertOk();
        $status = $response->json();
        expect(array_keys($status))->toBe(['checked_at', 'versions', 'database', 'storage', 'queue', 'scheduler', 'tasks', 'backup', 'integrations', 'release', 'environment', 'warnings'])
            ->and($status['versions'])->toMatchArray(['app' => '1.2.3', 'php' => PHP_VERSION, 'laravel' => app()->version()])
            ->and($status['versions']['database'])->toBeString()
            ->and($status['database']['size_bytes'])->toBeGreaterThan(0)
            ->and($status['database']['pending_migrations'])->toBe(0)
            ->and(array_keys($status['storage']))->toBe(['free_bytes', 'total_bytes', 'used_pct'])
            ->and($status['queue'])->toMatchArray(['pending' => 0, 'oldest_pending_at' => null, 'failed' => 1])
            ->and($status['scheduler']['ok'])->toBeTrue()
            ->and($status['backup'])->toMatchArray(['last_status' => 'succeeded', 'overdue' => false])
            ->and($status['integrations']['mail'])->toBe(['configured' => true, 'mailer' => 'smtp'])
            ->and($status['integrations']['sms'])->toBe(['status' => 'future'])
            ->and($status['release'])->toMatchArray(['version' => '1.2.3', 'commit' => 'abc1234', 'built_at' => '2026-12-28T20:00:00+00:00'])
            ->and($status['release']['deployed_at'])->not->toBeNull()
            ->and($status['environment'])->toBe(['name' => 'testing', 'debug' => (bool) config('app.debug')])
            ->and($status['warnings'])->toBe(['owner_alert_emails_missing']);
        // Every command of routes/console.php, the ones never run with a null result.
        $tasks = collect($status['tasks'])->keyBy('command');
        expect($tasks->keys()->all())->toContain('backup:run', 'backup:remind', 'users:lift-suspensions', 'queue:work --stop-when-empty')
            ->and($tasks['backup:run'])->toMatchArray(['schedule' => 'daily 02:00', 'last_result' => 'success', 'last_duration_ms' => 41200])
            ->and($tasks['users:lift-suspensions'])->toMatchArray(['schedule' => 'hourly', 'last_result' => null, 'last_started_at' => null])
            ->and($tasks['queue:work --stop-when-empty']['schedule'])->toBe('every minute');

        $body = (string) $response->getContent();
        $secrets = ['smtp.p9o-secret-host.test', 'p9o-mail-user', 'p9o-mail-pass', 'p9o-vapid-private', 'p9o-expo-token', (string) config('app.key'),
            (string) config('database.connections.mysql.password'), (string) config('database.connections.mysql.username'), (string) config('database.connections.mysql.database'),
            base_path(), str_replace('\\', '\\\\', base_path())];
        foreach (array_filter($secrets, fn (string $s) => strlen($s) >= 4) as $secret) {
            expect(str_contains($body, $secret))->toBeFalse("the status answer shows {$secret}");
        }

        // No tick in 5 minutes: the cron line is not running.
        ScheduledTaskRun::query()->update(['last_started_at' => now()->subMinutes(9), 'last_finished_at' => now()->subMinutes(8)]);
        expect(SystemHealth::scheduler()['ok'])->toBeFalse();
        $this->getJson('/api/v1/admin/system/status', p9oH($this->pastor))->assertForbidden();
    } finally {
        p9oRemove($dir);
    }
});

it('keeps the release history: the deploy appends the build\'s file once, newest first (L252.3)', function () {
    [$file, $history, $dir] = p9oReleasePaths();
    try {
        expect(Artisan::call('release:record'))->toBe(0)->and(Artisan::output())->toContain('nothing recorded');
        $this->getJson('/api/v1/admin/system/releases', p9oH($this->admin))->assertOk()->assertExactJson(['data' => []]);
        expect($this->getJson('/api/v1/admin/system/status', p9oH($this->admin))->json('release'))->toBeNull();

        file_put_contents($file, json_encode(['version' => '1.0.0', 'commit' => 'aaa1111', 'built_at' => '2026-12-20T10:00:00Z']));
        Artisan::call('release:record');
        Artisan::call('release:record'); // the same release: nothing added
        expect(Artisan::output())->toContain('already');
        file_put_contents($file, json_encode(['version' => '1.0.1', 'commit' => 'bbb2222', 'built_at' => '2026-12-28T10:00:00Z', 'extra' => 'dropped']));
        Artisan::call('release:record');

        $data = $this->getJson('/api/v1/admin/system/releases', p9oH($this->admin))->assertOk()->json('data');
        expect($data)->toHaveCount(2)
            ->and(array_keys($data[0]))->toBe(['version', 'commit', 'built_at', 'deployed_at'])
            ->and(array_column($data, 'commit'))->toBe(['bbb2222', 'aaa1111']);
        expect(json_decode((string) file_get_contents($history), true))->toHaveCount(2);

        // A broken history reads as none, never an error.
        file_put_contents($history, '{not json');
        $this->getJson('/api/v1/admin/system/releases', p9oH($this->admin))->assertOk()->assertExactJson(['data' => []]);
        $this->getJson('/api/v1/admin/system/releases', p9oH($this->pastor))->assertForbidden();
    } finally {
        p9oRemove($dir);
    }
});

it('sends a test email at once to the caller\'s own address, masked, 3 an hour, audited (L252.2)', function () {
    Notification::fake();
    $sent = $this->postJson('/api/v1/admin/system/mail-test', [], p9oH($this->admin))->assertStatus(202)->json();
    expect($sent)->toBe(['sent_to' => SecondStep::emailHint($this->admin->email)])
        ->and($sent['sent_to'])->not->toContain(explode('@', $this->admin->email)[0]);
    Notification::assertSentTo($this->admin, MailTestNotification::class);
    expect(AuditLog::query()->where('action', 'system.mail_test')->sole()->meta)->toBe(['ok' => true]);

    $this->postJson('/api/v1/admin/system/mail-test', [], p9oH($this->admin))->assertStatus(202);
    $this->postJson('/api/v1/admin/system/mail-test', [], p9oH($this->admin))->assertStatus(202);
    $this->postJson('/api/v1/admin/system/mail-test', [], p9oH($this->admin))->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
    $this->postJson('/api/v1/admin/system/mail-test', [], p9oH($this->pastor))->assertForbidden();
});

it('answers 503 mail_failed when the mailer cannot send, naming no reason, and 422 no_email without an address', function () {
    Mail::extend('p9o-broken', fn () => throw new RuntimeException('connect to smtp.p9o-secret-host.test as p9o-mail-user failed'));
    config(['mail.mailers.p9o-broken' => ['transport' => 'p9o-broken'], 'mail.default' => 'p9o-broken']);
    $failed = $this->postJson('/api/v1/admin/system/mail-test', [], p9oH($this->admin))->assertStatus(503)->assertJsonPath('error.code', 'mail_failed');
    expect((string) $failed->getContent())->not->toContain('p9o-secret-host')->not->toContain('p9o-mail-user');
    expect(AuditLog::query()->where('action', 'system.mail_test')->sole()->meta)->toBe(['ok' => false]);

    $headers = p9oH($this->admin);
    DB::table('users')->where('id', $this->admin->id)->update(['email' => '']);
    Auth::forgetGuards();
    $this->postJson('/api/v1/admin/system/mail-test', [], $headers)->assertUnprocessable()->assertJsonPath('error.code', 'no_email');
});
