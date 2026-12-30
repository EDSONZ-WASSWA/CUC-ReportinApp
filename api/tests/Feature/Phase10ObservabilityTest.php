<?php

use App\Models\AuditLog;
use App\Models\Church;
use App\Models\DeviceSyncState;
use App\Models\OwnerAlertSent;
use App\Models\Period;
use App\Models\RequestSample;
use App\Models\SecurityFinding;
use App\Models\ServerSample;
use App\Models\User;
use App\Notifications\SystemAlertNotification;
use App\Services\AuditLogger;
use App\Services\Owner\ErrorSpike;
use App\Services\Owner\HealthPrune;
use App\Services\Owner\RequestAggregator;
use App\Services\Owner\SecurityScan;
use App\Services\Owner\ServerSampler;
use App\Services\OwnerAlerts;
use App\Support\CurrentConference;
use App\Support\Observability\RequestId;
use App\Support\Observability\RequestLines;
use App\Support\Observability\SlowQueries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

require_once __DIR__.'/Phase10Helpers.php';

/*
 * What the portal reads (L268, L270, L271.2, L276): the request line and its id, the hourly
 * aggregation and samples, the error-spike and disk alerts, slow queries, server samples, the
 * security scan, pruning, sync health, /health and the additions to /config.
 */

beforeEach(function () {
    /** @var TestCase $this */
    File::ensureDirectoryExists(RequestLines::directory());
    File::cleanDirectory(RequestLines::directory());
    config(['cuc.observability.request_lines' => true]);
    Notification::fake();
});

/** @return list<array<string, mixed>> today's request lines */
function p10oLines(string $prefix = RequestLines::PREFIX): array
{
    $path = RequestLines::pathFor(CarbonImmutable::now(), $prefix);

    return is_file($path) ? array_map(fn ($l) => json_decode($l, true), array_values(array_filter(explode("\n", (string) file_get_contents($path))))) : [];
}

function p10oLine(array $overrides = []): array
{
    return [
        'time' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'request_id' => RequestId::make(), 'method' => 'GET',
        'route' => 'api/v1/me', 'status' => 200, 'error_code' => null, 'duration_ms' => 40, 'memory_mb' => 12.0, 'user_id' => null,
        'conference_id' => null, 'client' => 'web', 'app_version' => null, 'app_build' => null, 'screen' => null, ...$overrides,
    ];
}

it('answers every request with its own id, never the client\'s, and writes one masked line per API request (L268.1, L269.3)', function () {
    /** @var TestCase $this */
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'));
    $headers = $this->tokenHeaders($pastor, 'android') + [
        'X-App-Client' => 'android', 'X-App-Version' => '1.3.2+45', 'X-App-Screen' => '/reports/[id]', 'X-Request-Id' => 'AAAAAAAAAAAA',
    ];
    Auth::forgetGuards();
    $answer = $this->getJson('/api/v1/me?search=Zebedee%20Quillfeather', $headers)->assertOk();
    $id = $answer->headers->get('X-Request-Id');
    expect($id)->not->toBe('AAAAAAAAAAAA')->and(RequestId::valid((string) $id))->toBeTrue();
    Auth::forgetGuards();
    $this->getJson('/api/v1/submissions/999999999', $headers)->assertNotFound();
    // /health writes no line, whatever it answers (here 503: no scheduler tick in the suite).
    expect($this->getJson('/api/v1/health')->getStatusCode())->toBeIn([200, 503]);

    $lines = p10oLines();
    expect($lines)->toHaveCount(2);
    expect($lines[0])->toMatchArray([
        'request_id' => $id, 'method' => 'GET', 'route' => 'api/v1/me', 'status' => 200, 'error_code' => null,
        'user_id' => $pastor->id, 'conference_id' => $pastor->conference_id, 'client' => 'android', 'app_version' => '1.3.2',
        'app_build' => '45', 'screen' => '/reports/[id]',
    ])->and(array_keys($lines[0]))->toBe(['time', 'request_id', 'method', 'route', 'status', 'error_code', 'duration_ms', 'memory_mb',
        'user_id', 'conference_id', 'client', 'app_version', 'app_build', 'screen']);
    expect($lines[1])->toMatchArray(['route' => 'api/v1/submissions/{submission}', 'status' => 404, 'error_code' => 'not_found']);
    $raw = (string) file_get_contents(RequestLines::pathFor(CarbonImmutable::now()));
    expect($raw)->not->toContain('Zebedee')->not->toContain('search')->not->toContain('Bearer')->not->toContain('127.0.0.1');

    // The session remembers the app version, written only when it changes.
    $token = PersonalAccessToken::query()->where('tokenable_id', $pastor->id)->sole();
    expect([$token->app_version, $token->app_build])->toBe(['1.3.2', '45']);
});

it('aggregates the lines by hour and route, keeps the samples it should, and reads each line once (L268.2, L268.3)', function () {
    /** @var TestCase $this */
    $user = $this->makeUser('district_pastor', $this->district('Bunga Central'));
    $sampled = null;
    foreach (range(1, 400) as $i) {
        $candidate = RequestId::make();
        if (crc32($candidate) % RequestAggregator::SAMPLE_ONE_IN === 0) {
            $sampled = $candidate;
            break;
        }
    }
    $unsampled = null;
    while ($unsampled === null) {
        $candidate = RequestId::make();
        $unsampled = crc32($candidate) % RequestAggregator::SAMPLE_ONE_IN === 0 ? null : $candidate;
    }
    foreach ([
        p10oLine(['request_id' => $unsampled, 'duration_ms' => 80]),
        p10oLine(['request_id' => $sampled, 'duration_ms' => 300, 'user_id' => $user->id, 'conference_id' => $user->conference_id]),
        p10oLine(['status' => 500, 'error_code' => 'server_error', 'duration_ms' => 2000, 'route' => 'api/v1/submissions']),
        p10oLine(['status' => 422, 'error_code' => 'validation_failed', 'route' => 'api/v1/submissions', 'method' => 'POST']),
        p10oLine(['status' => 401, 'error_code' => 'unauthenticated', 'request_id' => $unsampled]),
        p10oLine(['duration_ms' => 6000, 'user_id' => 999999999]),
    ] as $line) {
        RequestLines::append($line);
    }

    expect(app(RequestAggregator::class)->run())->toBe(['lines' => 6, 'samples' => 4]);
    $me = DB::table('request_stats_hourly')->where('route', 'api/v1/me')->where('method', 'GET')->sole();
    expect([(int) $me->count, (int) $me->count_4xx, (int) $me->count_5xx, (int) $me->le_100, (int) $me->le_500, (int) $me->over_5000, (int) $me->max_ms])
        ->toBe([4, 1, 0, 2, 1, 1, 6000]);
    expect(RequestSample::query()->orderBy('id')->pluck('reason')->all())->toBe(['sample', '5xx', '4xx', 'slow'])
        ->and(RequestSample::query()->where('reason', 'slow')->value('user_id'))->toBeNull()
        ->and(RequestSample::query()->where('reason', 'sample')->value('user_id'))->toBe($user->id);

    // A second run reads nothing again; a new line adds to the same hour.
    expect(app(RequestAggregator::class)->run())->toBe(['lines' => 0, 'samples' => 0]);
    RequestLines::append(p10oLine(['request_id' => $unsampled]));
    expect(Artisan::call('requests:aggregate'))->toBe(0);
    expect((int) DB::table('request_stats_hourly')->where('route', 'api/v1/me')->value('count'))->toBe(5);
});

it('alerts on an error spike over the settings, at most once an hour, naming routes and codes only (L276.3)', function () {
    /** @var TestCase $this */
    config(['backup.owner_alert_emails' => 'owner.alerts@example.org']);
    foreach (range(1, 19) as $i) {
        RequestLines::append(p10oLine(['status' => 500, 'error_code' => 'server_error', 'route' => 'api/v1/submissions/{submission}']));
    }
    foreach (range(1, 100) as $i) {
        RequestLines::append(p10oLine());
    }
    expect(ErrorSpike::check())->toBeNull();
    RequestLines::append(p10oLine(['status' => 503, 'route' => 'api/v1/me']));
    expect(ErrorSpike::check())->toBe(OwnerAlerts::CONFIGURED);
    Notification::assertSentOnDemand(SystemAlertNotification::class, function (SystemAlertNotification $n) {
        return $n->type === 'error_spike' && $n->replace['count'] === '20' && $n->replace['total'] === '120'
            && str_contains($n->replace['routes'], 'api/v1/submissions/{submission} (19)') && str_contains($n->replace['codes'], '503 (1)');
    });
    expect(ErrorSpike::check())->toBeNull();
    expect(OwnerAlertSent::query()->pluck('kind')->all())->toBe(['error_spike']);

    // Lines older than 15 minutes do not count.
    $this->travel(16)->minutes();
    expect(ErrorSpike::window()['errors'])->toBe(0);
});

it('writes a slow query with its placeholders only, never its bindings (L268.6)', function () {
    /** @var TestCase $this */
    config(['cuc.observability.slow_queries' => true]);
    SlowQueries::forget();
    SlowQueries::record("select * from users where email = ? and name = 'Zebedee Quillfeather' and phone = '+256 772 123456'", 900.0);
    SlowQueries::record('select 1', 200.0);
    $lines = p10oLines(RequestLines::SLOW_PREFIX);
    expect($lines)->toHaveCount(1)->and($lines[0]['ms'])->toEqual(900)
        ->and($lines[0]['sql'])->toContain('email = ?')->not->toContain('+256');
    p10SignIn(p10Owner());
    p10Get('/requests')->assertOk()->assertSee('email = ?');
});

it('samples the server and alerts once a day when a disk is nearly full (L268.5, L276.4)', function () {
    /** @var TestCase $this */
    config(['backup.owner_alert_emails' => 'owner.alerts@example.org']);
    $sample = app(ServerSampler::class)->run(hourly: true);
    expect($sample->exists)->toBeTrue()->and($sample->disks)->toBeArray()->and($sample->database_bytes)->toBeGreaterThan(0);

    $full = ServerSample::query()->create(['at' => now(), 'disks' => [['name' => 'storage', 'total_bytes' => 100, 'free_bytes' => 5, 'used_pct' => 95]]]);
    expect(ServerSampler::checkDisk($full))->toBe(OwnerAlerts::CONFIGURED)
        ->and(ServerSampler::checkDisk($full))->toBeNull();
    Notification::assertSentOnDemand(SystemAlertNotification::class, fn (SystemAlertNotification $n) => $n->type === 'disk_nearly_full'
        && $n->replace === ['disk' => 'storage', 'pct' => '95', 'limit' => '90']);
    $this->travel(25)->hours();
    expect(ServerSampler::checkDisk($full))->toBe(OwnerAlerts::CONFIGURED);

    // With a hosting quota, the app's own storage and database count instead.
    p10Setting('alerts.disk_quota_mb', 1);
    $quota = ServerSample::query()->create(['at' => now(), 'disks' => [], 'storage_app_bytes' => 600000, 'database_bytes' => 500000]);
    $this->travel(25)->hours();
    expect(ServerSampler::checkDisk($quota))->toBe(OwnerAlerts::CONFIGURED);
    expect(Artisan::call('server:sample'))->toBe(0);
});

it('flags the five suspicious patterns once per window and never locks an account (L271.2)', function () {
    /** @var TestCase $this */
    $cuc = $this->cuc()->id;
    $victim = $this->makeUser('church_treasurer');
    $admin = $this->makeUser('it_admin');
    $treasurer = $this->makeUser('executive_treasurer');
    $record = function (string $action, ?int $userId, array $meta = [], string $ip = '41.210.9.9') use ($cuc) {
        AuditLogger::record($action, $cuc, $userId, $userId === null ? null : 'user', $userId, $meta);
        AuditLog::query()->latest('id')->first()->forceFill(['ip' => $ip])->save();
    };
    foreach (range(1, 10) as $i) {
        $record('auth.login_failed', $victim->id, ['reason' => 'invalid_credentials']);
    }
    foreach (range(1, 5) as $i) {
        $record('auth.login_failed', null, ['reason' => 'invalid_credentials', 'identifier_hash' => hash('sha256', "p10-{$i}")], '196.43.1.'.$i);
    }
    $record('auth.second_step.locked', $victim->id, ['minutes' => 15]);
    $record('auth.new_device', $admin->id);
    $record('auth.new_device', $victim->id);
    foreach (range(1, 30) as $i) {
        $record('giving.view', $treasurer->id, ['church_id' => $i, 'district_id' => 1]);
    }

    expect(app(SecurityScan::class)->run())->toBe(5);
    $rules = SecurityFinding::query()->orderBy('rule')->get()->keyBy('rule');
    expect($rules->keys()->sort()->values()->all())->toBe(['account_failures', 'giving_churches', 'ip_accounts', 'privileged_new_devices', 'second_step_locks'])
        ->and($rules['account_failures']->user_id)->toBe($victim->id)->and($rules['account_failures']->details)->toBe(['count' => 10, 'hours' => 1])
        ->and($rules['ip_accounts']->ip_hint)->toBe('196.43.x.x')->and($rules['ip_accounts']->details)->toBe(['accounts' => 5, 'hours' => 1])
        ->and($rules['privileged_new_devices']->user_id)->toBe($admin->id)
        ->and($rules['giving_churches']->details)->toBe(['churches' => 30, 'hours' => 24]);
    expect($victim->fresh()->status)->toBe('approved');

    // The same window is not flagged twice.
    expect(app(SecurityScan::class)->run())->toBe(0)->and(Artisan::call('security:scan'))->toBe(0);
    expect(SecurityFinding::query()->count())->toBe(5);
    // A threshold of 0 turns a rule off.
    SecurityFinding::query()->delete();
    p10Setting('security.scan.giving_churches', 0);
    $this->travel(2)->hours();
    expect(app(SecurityScan::class)->run())->toBe(0);
});

it('counts phase 11\'s reads of giving by name: the register and the givers list name the church as the subject (L340.1)', function () {
    /** @var TestCase $this */
    $district = $this->district('Makerere');
    $churches = app(CurrentConference::class)->within($this->cuc()->id, fn () => collect(range(1, 30))
        ->map(fn (int $i) => Church::query()->create(['district_id' => $district->id, 'name' => "P10 Scan Church {$i}", 'type' => 'organised'])));
    $month = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('starts_on', '2026-11-01')->firstOrFail();
    $treasurer = $this->makeUser('executive_treasurer');
    $president = $this->makeUser('president');
    $secretary = $this->makeUser('executive_secretary');
    $headers = function (User $user) {
        Auth::forgetGuards();

        return $this->tokenHeaders($user);
    };
    // The Executive Treasurer opens the register (#19) of 30 churches; the President the givers
    // list of 30; the Executive Secretary the register of 29, one short of the threshold.
    foreach ($churches as $church) {
        $this->getJson("/api/v1/treasury/register?church={$church->id}&period={$month->id}", $headers($treasurer))->assertOk();
        $this->getJson("/api/v1/churches/{$church->id}/givers", $headers($president))->assertOk();
    }
    foreach ($churches->take(29) as $church) {
        $this->getJson("/api/v1/treasury/register?church={$church->id}&period={$month->id}", $headers($secretary))->assertOk();
    }
    // As written: the church is the subject and the meta holds no church_id.
    $register = AuditLog::query()->where('action', 'giving.view')->where('user_id', $treasurer->id)->latest('id')->firstOrFail();
    expect($register->subject_type)->toBe('church')->and($register->meta)->not->toHaveKey('church_id')
        ->and(AuditLog::query()->where('action', 'givers.view')->where('user_id', $president->id)->count())->toBe(30);

    expect(app(SecurityScan::class)->run())->toBe(2);
    $found = SecurityFinding::query()->where('rule', 'giving_churches')->get()->keyBy('user_id');
    expect($found->keys()->sort()->values()->all())->toBe(collect([$treasurer->id, $president->id])->sort()->values()->all())
        ->and($found[$treasurer->id]->details)->toBe(['churches' => 30, 'hours' => 24])
        ->and($found[$president->id]->details)->toBe(['churches' => 30, 'hours' => 24])
        ->and($found[$treasurer->id]->conference_id)->toBe($this->cuc()->id);

    // One church read both ways, and the same church twice, counts once: the Secretary's 30th
    // church is a givers list read of a church already counted, so the rule still sees 29.
    $this->getJson("/api/v1/churches/{$churches[0]->id}/givers", $headers($secretary))->assertOk();
    expect(app(SecurityScan::class)->run())->toBe(0);
    $this->getJson("/api/v1/churches/{$churches[29]->id}/givers", $headers($secretary))->assertOk();
    expect(app(SecurityScan::class)->run())->toBe(1)
        ->and(SecurityFinding::query()->where('rule', 'giving_churches')->where('user_id', $secretary->id)->firstOrFail()->details)->toBe(['churches' => 30, 'hours' => 24]);
});

it('prunes request files after 14 days, samples after 30 and statistics after 400 (L268.4)', function () {
    /** @var TestCase $this */
    $old = RequestLines::directory().DIRECTORY_SEPARATOR.RequestLines::PREFIX.now()->subDays(15)->utc()->format('Y-m-d').RequestLines::SUFFIX;
    $recent = RequestLines::directory().DIRECTORY_SEPARATOR.RequestLines::PREFIX.now()->subDays(13)->utc()->format('Y-m-d').RequestLines::SUFFIX;
    file_put_contents($old, "{}\n");
    file_put_contents($recent, "{}\n");
    RequestSample::query()->insert([
        ['at' => now()->subDays(31), 'request_id' => RequestId::make(), 'method' => 'GET', 'route' => 'a', 'status' => 500, 'duration_ms' => 1, 'reason' => '5xx', 'created_at' => now(), 'updated_at' => now()],
        ['at' => now()->subDays(29), 'request_id' => RequestId::make(), 'method' => 'GET', 'route' => 'a', 'status' => 500, 'duration_ms' => 1, 'reason' => '5xx', 'created_at' => now(), 'updated_at' => now()],
    ]);
    DB::table('request_stats_hourly')->insert(['hour' => now()->subDays(401)->startOfHour(), 'method' => 'GET', 'route' => 'a', 'count' => 1, 'created_at' => now(), 'updated_at' => now()]);

    expect(app(HealthPrune::class)->run())->toBe(['files' => 1, 'samples' => 1, 'stats' => 1, 'server' => 0]);
    expect(is_file($old))->toBeFalse()->and(is_file($recent))->toBeTrue()->and(RequestSample::query()->count())->toBe(1);
    expect(Artisan::call('health:prune'))->toBe(0);
});

it('stores the session\'s sync health, five values only, one row per session (L270.6)', function () {
    /** @var TestCase $this */
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'));
    $headers = $this->tokenHeaders($pastor, 'android') + ['X-App-Version' => '1.3.2'];
    $body = ['queued' => 3, 'oldest_queued_seconds' => 90000, 'failed' => 1, 'last_error_code' => 'validation_failed', 'last_success_at' => now()->subHour()->toIso8601String()];
    Auth::forgetGuards();
    $this->postJson('/api/v1/me/sync-health', $body + ['answers' => ['gv' => 7340921]], $headers)->assertOk()->assertExactJson(['ok' => true]);
    $row = DeviceSyncState::withoutGlobalScope('conference')->sole();
    expect([$row->user_id, $row->client, $row->app_version, $row->queued, $row->failed, $row->last_error_code])
        ->toBe([$pastor->id, 'android', '1.3.2', 3, 1, 'validation_failed'])
        ->and(abs($row->oldest_queued_at->diffInSeconds(now()->subSeconds(90000))))->toBeLessThan(5);
    // The next report replaces the row of the session.
    Auth::forgetGuards();
    $this->postJson('/api/v1/me/sync-health', ['queued' => 1] + $body, $headers)->assertOk();
    expect(DeviceSyncState::withoutGlobalScope('conference')->sole()->queued)->toBe(1);
    Auth::forgetGuards();
    $this->postJson('/api/v1/me/sync-health', ['queued' => -1] + $body, $headers)->assertStatus(422);
    Auth::forgetGuards();
    $this->postJson('/api/v1/me/sync-health', ['last_error_code' => 'Not A Code'] + $body, $headers)->assertStatus(422);
    Auth::forgetGuards();
    $this->postJson('/api/v1/me/sync-health', $body)->assertUnauthorized();
    expect(AuditLog::query()->where('action', 'like', '%sync%')->count())->toBe(0);

    p10SignIn(p10Owner());
    p10Get('/app-health')->assertOk()->assertSee('validation_failed');
    p10Get("/users/{$pastor->id}")->assertOk()->assertSee('validation_failed');
});

it('answers /health with ok or unavailable only, unsigned and never cached (L276.1)', function () {
    /** @var TestCase $this */
    // No scheduler tick in the last 10 minutes: unavailable.
    $down = $this->getJson('/api/v1/health')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
    expect($down->headers->get('Cache-Control'))->toContain('no-store');
    DB::table('scheduled_task_runs')->insert(['command' => 'p10:tick', 'last_started_at' => now()->subMinutes(3), 'last_finished_at' => now()->subMinutes(3),
        'last_result' => 'success', 'created_at' => now(), 'updated_at' => now()]);
    $ok = $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['status' => 'ok']);
    expect($ok->headers->get('Cache-Control'))->toContain('no-store');
    $this->travel(11)->minutes();
    $this->getJson('/api/v1/health')->assertStatus(503);
});

it('adds the app\'s minimum versions, store links, release and maintenance to /config (L274.3, L274.4)', function () {
    /** @var TestCase $this */
    $config = $this->getJson('/api/v1/config')->assertOk();
    expect($config->json('app.min_version'))->toBe(['android' => null, 'ios' => null])
        ->and($config->json('app.store_url'))->toBe(['android' => null, 'ios' => null])
        ->and(array_key_exists('release', $config->json('app')))->toBeTrue()
        ->and($config->json('maintenance'))->toBeNull();
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'));
    Auth::forgetGuards();
    expect($this->getJson('/api/v1/config', $this->tokenHeaders($pastor))->assertOk()->json('signed_in.app_lock_minutes'))->toBeInt();
});

it('lists an alert sent on the Alerts page by kind and level, never the address (L276.6)', function () {
    /** @var TestCase $this */
    config(['backup.owner_alert_emails' => 'owner.alerts@example.org']);
    OwnerAlerts::send(new SystemAlertNotification('backup_failed'), collect());
    $owner = p10Owner();
    p10SignIn($owner);
    $page = p10Get('/alerts')->assertOk()->assertSee(__('owner.alerts.kinds.backup_failed'))->assertSee(__('owner.alerts.levels.owner_alert_emails'));
    expect((string) $page->getContent())->not->toContain('owner.alerts@example.org');
    p10Get('/')->assertOk()->assertSee(__('owner.alerts.kinds.backup_failed'));
    expect(User::query()->count())->toBeGreaterThan(0);
});
