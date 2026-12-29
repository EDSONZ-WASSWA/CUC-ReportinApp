<?php

use App\Exceptions\AppException;
use App\Http\Controllers\Owner\AccountsController;
use App\Http\Controllers\Owner\JobsController;
use App\Http\Middleware\Owner\OwnerPortalGate;
use App\Models\AuditLog;
use App\Models\RequestSample;
use App\Models\SecurityFinding;
use App\Models\User;
use App\Notifications\SystemAlertNotification;
use App\Services\AuditLogger;
use App\Services\Owner\ErrorSpike;
use App\Services\Owner\RequestAggregator;
use App\Services\Owner\SecurityScan;
use App\Services\Owner\ServerSampler;
use App\Support\Logging\MaskSensitive;
use App\Support\Observability\RequestId;
use App\Support\Observability\RequestLines;
use App\Support\Observability\ReverseLines;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

require_once __DIR__.'/Phase10Helpers.php';

/*
 * L283 (after the independent review of phase 10) and L283.16 (the screenshots): refusals are not
 * reported, a job's error line without its values, a system owner's change to a content account
 * on the officers' feed and told to the other owners, the sixth security rule, masking of amounts,
 * maintenance answers out of the error spike and samples, the aggregator in batches, the portal's
 * permission check, confirm pages audited, partial version saves and the minor fixes.
 */

beforeEach(function () {
    /** @var TestCase $this */
    $this->owner = p10Owner();
    p10SignIn($this->owner);
});

/** @return array<string, string> the app's headers of an account */
function p10rH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

it('never reports a refusal or the maintenance answer, and reports every other server error (L283.2)', function () {
    $handler = app(ExceptionHandler::class);
    expect($handler->shouldReport(AppException::forbidden()))->toBeFalse()
        ->and($handler->shouldReport(AppException::invalid('validation_failed', 'email')))->toBeFalse()
        ->and($handler->shouldReport(AppException::conflict('invalid_status')))->toBeFalse()
        ->and($handler->shouldReport(new AppException(429, 'too_many_requests')))->toBeFalse()
        ->and($handler->shouldReport(AppException::maintenance(['message' => ['en' => 'Back soon', 'lg' => null], 'started_at' => null, 'expected_end_at' => null])))->toBeFalse()
        ->and($handler->shouldReport(new AppException(500, 'server_error')))->toBeTrue()
        ->and($handler->shouldReport(new AppException(503, 'backup_unavailable')))->toBeTrue()
        ->and($handler->shouldReport(new RuntimeException('boom')))->toBeTrue();
});

it('summarises a failed job\'s error without its values (L283.1)', function () {
    expect(JobsController::summary("RuntimeException: Mail to member 'Zebedee Quillfeather-Okwonga' failed for 73409 in D:\\app\\Jobs\\SendReceipt.php:12"))
        ->toBe('RuntimeException: Mail to member [value] failed for [value]')
        ->and(JobsController::summary('Illuminate\\Database\\QueryException: SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '
            ."'Zebedee' for key 'users_email_unique' (Connection: mysql, SQL: insert into users values ('Zebedee', 73409))"))
        ->toBe('Illuminate\\Database\\QueryException: SQLSTATE[23000] driver code 1062')
        ->and(JobsController::summary('PDOException: SQLSTATE[HY000] [2002] Connection refused'))->toBe('PDOException: SQLSTATE[HY000] driver code 2002')
        ->and(JobsController::summary('Error: "Zebedee" has 12 items'))->toBe('Error: [value] has 12 items');
});

it('lists a system owner\'s change to a content account for the officers and tells the other owners, never the IT admins (L283.3)', function () {
    /** @var TestCase $this */
    Notification::fake();
    config(['backup.owner_alert_emails' => '']);
    $other = p10Owner(['email' => 'p10r.other.owner@example.test']);
    $treasurer = $this->makeUser('executive_treasurer', attributes: ['email' => 'p10r.treasurer@example.test']);
    $secretary = $this->makeUser('executive_secretary');
    $admin = $this->makeUser('it_admin');

    // In the portal: a content account's email; an IT admin's account is not a content account.
    p10Post("/accounts/{$treasurer->id}/email", ['email' => 'p10r.new@example.test'])->assertRedirect(p10Url("/accounts/{$treasurer->id}"));
    p10Post("/accounts/{$admin->id}/email", ['email' => 'p10r.admin.new@example.test'])->assertRedirect(p10Url("/accounts/{$admin->id}"));
    $entry = AuditLog::query()->where('action', 'account.changed_by_owner')->sole();
    expect($entry->user_id)->toBe($this->owner->id)->and((int) $entry->subject_id)->toBe($treasurer->id)
        ->and($entry->meta)->toBe(['change' => 'email_changed', 'via' => 'portal']);
    Notification::assertSentTo($other, SystemAlertNotification::class, fn (SystemAlertNotification $n) => $n->type === 'account_changed_by_owner'
        && $n->replace['account'] === (string) $treasurer->id && $n->replace['who'] === $this->owner->name);
    Notification::assertNotSentTo($this->owner, SystemAlertNotification::class);
    Notification::assertNotSentTo($admin, SystemAlertNotification::class);

    // At the console: the operator's name, no account.
    expect(Artisan::call('users:privileged', ['action' => 'reset-password', 'target' => (string) $treasurer->id, '--by' => 'Owner At Console', '--conference' => 'cuc']))->toBe(0);
    $feed = collect($this->getJson('/api/v1/staff/account-changes', p10rH($secretary))->assertOk()->json('data'));
    $mine = $feed->where('account.id', $treasurer->id)->values();
    expect($mine->pluck('change')->all())->toBe(['password_reset', 'email_changed'])
        ->and($mine[0])->toMatchArray(['kind' => 'account_changed_by_owner', 'via' => 'console', 'by' => ['id' => null, 'name' => 'Owner At Console']])
        ->and($mine[1])->toMatchArray(['kind' => 'account_changed_by_owner', 'via' => 'portal', 'by' => ['id' => $this->owner->id, 'name' => $this->owner->name]])
        ->and($feed->where('account.id', $admin->id))->toHaveCount(0);

    // The IT admin's own changes still read as before, with their kind and `via: app`.
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'));
    $this->postJson("/api/v1/admin/users/{$pastor->id}/reset-password", [], p10rH($admin))->assertOk();
    $row = collect($this->getJson('/api/v1/staff/account-changes', p10rH($secretary))->assertOk()->json('data'))->firstWhere('account.id', $pastor->id);
    expect($row)->toMatchArray(['kind' => 'account_changed_by_admin', 'via' => 'app', 'change' => 'password_reset', 'by' => ['id' => $admin->id, 'name' => $admin->name]]);
});

it('flags one person\'s email or password change and second-step reset of an account within the hours set, and tells the owners (L283.3)', function () {
    /** @var TestCase $this */
    Notification::fake();
    config(['backup.owner_alert_emails' => 'owner.alerts@example.org']);
    $cuc = $this->cuc()->id;
    $admin = $this->makeUser('it_admin');
    $other = $this->makeUser('it_admin');
    $victim = $this->makeUser('church_treasurer');
    $spared = $this->makeUser('church_treasurer');
    $console = $this->makeUser('executive_treasurer');

    // Thirty hours apart: not a pair. Then the same person within the hours: a pair.
    $this->travelTo(now()->subHours(30));
    AuditLogger::record('user.reset_password', $cuc, $admin->id, 'user', $victim->id);
    $this->travelBack();
    AuditLogger::record('auth.second_step.reset', $cuc, $admin->id, 'user', $spared->id, ['reason' => 'Lost phone']);
    AuditLogger::record('user.reset_password', $cuc, $other->id, 'user', $spared->id);
    expect(app(SecurityScan::class)->run())->toBe(0);

    AuditLogger::record('user.update', $cuc, $admin->id, 'user', $victim->id, ['changed' => ['email']]);
    AuditLogger::record('auth.second_step.reset', $cuc, $admin->id, 'user', $victim->id, ['reason' => 'Lost phone']);
    AuditLogger::within(['via' => 'console', 'operator' => 'Night Shift'], function () use ($cuc, $console) {
        AuditLogger::record('user.reset_password', $cuc, null, 'user', $console->id);
        AuditLogger::record('auth.second_step.reset', $cuc, null, 'user', $console->id, ['reason' => 'Lost phone']);
    });
    expect(app(SecurityScan::class)->run())->toBe(2);
    $findings = SecurityFinding::query()->where('rule', 'reset_pair')->orderBy('id')->get();
    $resetId = AuditLog::query()->where('action', 'auth.second_step.reset')->where('subject_id', (string) $victim->id)->value('id');
    expect($findings->pluck('user_id')->all())->toBe([$victim->id, $console->id])
        ->and($findings[0]->window_key)->toBe('a'.$resetId)
        ->and($findings[0]->details)->toBe(['actor_id' => $admin->id, 'via' => 'app', 'hours' => 24])
        ->and($findings[1]->details)->toBe(['actor_id' => null, 'via' => 'console', 'hours' => 24])
        ->and($victim->fresh()->status)->toBe('approved');
    Notification::assertSentOnDemandTimes(SystemAlertNotification::class, 2);
    expect(app(SecurityScan::class)->run())->toBe(0);

    // 0 turns the rule off.
    SecurityFinding::query()->delete();
    p10Setting('security.scan.reset_pair_hours', 0);
    expect(app(SecurityScan::class)->run())->toBe(0);
});

it('masks separated amounts and decimals of 2 to 4 places, keeps times and addresses, and names the driver code (L283.4)', function () {
    expect(MaskSensitive::text('Paid 1,250 and 250,000 and 45000.0000 and 12.50 at 10:15:00.25 from 41.210.9.9 on v1.22.3 for church 12'))
        ->toBe('Paid [hidden] and [hidden] and [hidden] and [hidden] at 10:15:00.25 from 41.210.9.9 on v1.22.3 for church 12');
    $described = MaskSensitive::exception(new RuntimeException('Failed for 12.50', 1062));
    expect($described)->toHaveKey('driver_code')->not->toHaveKey('code')
        ->and($described['driver_code'])->toBe(1062)->and($described['message'])->toBe('Failed for [hidden]');
    expect(MaskSensitive::values(['exception' => new RuntimeException('x', 2002)])['exception']['driver_code'])->toBe(2002);
});

it('leaves maintenance answers out of the error spike and the samples, counting them in the statistics (L283.5)', function () {
    /** @var TestCase $this */
    File::ensureDirectoryExists(RequestLines::directory());
    File::cleanDirectory(RequestLines::directory());
    $line = fn (array $o = []) => ['time' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'request_id' => RequestId::make(),
        'method' => 'GET', 'route' => 'api/v1/me', 'status' => 200, 'error_code' => null, 'duration_ms' => 40, ...$o];
    foreach (range(1, 30) as $i) {
        RequestLines::append($line(['status' => 503, 'error_code' => 'maintenance']));
    }
    RequestLines::append($line(['status' => 500, 'error_code' => 'server_error']));
    RequestLines::append($line());

    expect(ErrorSpike::window())->toMatchArray(['total' => 2, 'errors' => 1])
        ->and(RequestAggregator::reasonOf(503, 40, 'ABCDEFGHJKMN', 'maintenance'))->toBeNull();
    app(RequestAggregator::class)->run();
    expect((int) DB::table('request_stats_hourly')->where('route', 'api/v1/me')->value('count_5xx'))->toBe(31)
        ->and(RequestSample::query()->where('error_code', 'maintenance')->count())->toBe(0)
        ->and(RequestSample::query()->where('reason', '5xx')->count())->toBe(1);
});

it('aggregates at most 20,000 lines a run, in batches, and catches up on the next run (L283.6)', function () {
    /** @var TestCase $this */
    File::ensureDirectoryExists(RequestLines::directory());
    File::cleanDirectory(RequestLines::directory());
    $time = CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z');
    $text = '';
    foreach (range(1, RequestAggregator::MAX_LINES + 50) as $i) {
        $text .= json_encode(['time' => $time, 'request_id' => 'AAAAAAAAAAAA', 'method' => 'GET', 'route' => 'api/v1/me', 'status' => 200, 'duration_ms' => 5])."\n";
    }
    file_put_contents(RequestLines::pathFor(CarbonImmutable::now()), $text);

    expect(app(RequestAggregator::class)->run()['lines'])->toBe(RequestAggregator::MAX_LINES)
        ->and(RequestAggregator::offsets()[CarbonImmutable::now()->utc()->format('Y-m-d')])->toBeLessThan(strlen($text));
    expect(app(RequestAggregator::class)->run()['lines'])->toBe(50)
        ->and(app(RequestAggregator::class)->run()['lines'])->toBe(0)
        ->and((int) DB::table('request_stats_hourly')->where('route', 'api/v1/me')->value('count'))->toBe(RequestAggregator::MAX_LINES + 50);
    $read = RequestLines::readFrom(RequestLines::pathFor(CarbonImmutable::now()), 0, 3);
    expect($read['lines'])->toHaveCount(3)->and($read['offset'])->toBe(strlen(strtok($text, "\n")) * 3 + 3);
});

it('refuses the account pages to a portal account without accounts.privileged.manage (L283.7)', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    Role::query()->where('name', 'system_owner')->get()->each->revokePermissionTo('accounts.privileged.manage');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    p10Get('/')->assertOk();
    foreach (['/accounts', '/accounts/new', "/accounts/{$admin->id}", "/accounts/{$admin->id}/confirm/suspend"] as $uri) {
        p10Get($uri)->assertForbidden();
    }
    p10Post("/accounts/{$admin->id}/suspend", ['until' => '2026-12-01', 'reason' => 'On leave'])->assertForbidden();
    expect($admin->fresh()->status)->toBe('approved');
});

it('audits the confirm pages without their free text, and saves only the version fields sent (L283.8, L283.12)', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    p10Get("/accounts/{$admin->id}/confirm/suspend")->assertOk();
    p10Get('/maintenance/confirm?off=1')->assertOk();
    p10Get('/maintenance/confirm?message_en='.urlencode('Back soon after the upgrade'))->assertOk();
    $views = collect(p10Audits('portal.view'))->pluck('meta')->slice(-3)->values()->all();
    expect($views)->toBe([
        ['page' => 'accounts', 'filters' => ['confirm' => 'suspend', 'account_id' => $admin->id]],
        ['page' => 'maintenance', 'filters' => ['confirm' => 'off']],
        ['page' => 'maintenance', 'filters' => ['confirm' => 'on']],
    ]);
    expect(json_encode(AuditLog::query()->pluck('meta')))->not->toContain('Back soon');

    p10Setting('app.min_version.ios', '2.0.0');
    p10Post('/app-versions', ['app_min_version_android' => '1.5.0'])->assertRedirect(p10Url('/app-versions'));
    Settings::instance()->forget();
    expect(Settings::instance()->system('app.min_version.android'))->toBe('1.5.0')
        ->and(Settings::instance()->system('app.min_version.ios'))->toBe('2.0.0');
});

it('throttles /health after its database check, serves the stylesheet without a cookie, cacheable (L283.14)', function () {
    /** @var TestCase $this */
    foreach (range(1, 60) as $i) {
        RateLimiter::hit('health:127.0.0.1', 60);
    }
    $this->get('/api/v1/health')->assertStatus(429);
    RateLimiter::clear('health:127.0.0.1');
    expect($this->get('/api/v1/health')->getStatusCode())->toBeIn([200, 503]);

    $css = p10Get('/owner.css')->assertOk();
    expect($css->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=3600')
        ->and($css->headers->getCookies())->toBe([]);
});

it('fails the allow-list closed except for a missing table, and gives the IT admins no portal link (L283.14)', function () {
    /** @var TestCase $this */
    $missing = new ReflectionMethod(OwnerPortalGate::class, 'missingTable');
    $error = function (array $info) {
        $pdo = new PDOException('x');
        $pdo->errorInfo = $info;

        return new QueryException('mysql', 'select * from settings limit 1', [], $pdo);
    };
    expect($missing->invoke(null, $error(['42S02', 1146, "Table 'settings' doesn't exist"])))->toBeTrue()
        ->and($missing->invoke(null, $error(['HY000', 2002, 'Connection refused'])))->toBeFalse()
        ->and($missing->invoke(null, $error(['HY000', 1205, 'Lock wait timeout'])))->toBeFalse();

    $admin = $this->makeUser('it_admin');
    $mail = (new SystemAlertNotification('error_spike', ['count' => '20', 'total' => '100', 'pct' => '20', 'minutes' => '15', 'routes' => 'a (20)', 'codes' => '500 (20)'],
        'https://owner.example.org/requests'))->forItAdmins()->toMail($admin);
    expect($mail->actionUrl)->toBe(rtrim((string) config('app.frontend_url'), '/').'/admin')
        ->and(implode(' ', $mail->introLines))->not->toContain('owner portal');
});

it('reads a CRLF file backwards line by line, and walks storage/app at most once an hour (L283.14)', function () {
    $path = storage_path('framework/testing/p10r-crlf.log');
    File::ensureDirectoryExists(dirname($path));
    file_put_contents($path, "first\r\nsecond\r\nthird\r\n");
    expect(iterator_to_array(ReverseLines::read($path, null, 4)))->toBe([15 => 'third', 7 => 'second', 0 => 'first'])
        ->and(iterator_to_array(ReverseLines::read($path, 15, 4)))->toBe([7 => 'second', 0 => 'first']);
    @unlink($path);

    Cache::put(ServerSampler::WALK_CACHE_KEY, 12345, ServerSampler::WALK_CACHE_SECONDS);
    expect(ServerSampler::storageAppBytes())->toBe(12345);
    Cache::forget(ServerSampler::WALK_CACHE_KEY);
    expect(ServerSampler::storageAppBytes())->toBe(Cache::get(ServerSampler::WALK_CACHE_KEY));
});

it('offers on an account page only the actions its state allows, with labels for roles and status (L283.16)', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    $secretary = $this->makeUser('executive_secretary');
    $links = fn (User $u) => collect(AccountsController::ACTIONS)->filter(fn ($a) => str_contains((string) p10Get("/accounts/{$u->id}")->assertOk()->getContent(),
        "/accounts/{$u->id}/confirm/{$a}\""))->values()->all();

    expect($links($admin))->toBe(['reset-password', 'suspend', 'deactivate', 'email'])
        ->and($links($secretary))->toBe(['reset-password', 'suspend', 'deactivate', 'post', 'email']);
    p10Get("/accounts/{$admin->id}")->assertSee('IT Administrator')->assertSee(__('owner.account_status.approved'))->assertDontSee('<dd>it_admin</dd>', false);
    $admin->forceFill(['status' => 'suspended', 'suspended_until' => now()->addDay()])->save();
    expect($links($admin))->toBe(['reset-password', 'unsuspend', 'deactivate', 'email']);
    $admin->forceFill(['status' => 'deactivated'])->save();
    expect($links($admin))->toBe(['reactivate']);
    p10Get("/accounts/{$this->owner->id}")->assertSee(__('owner.accounts.self'))->assertDontSee("/accounts/{$this->owner->id}/confirm/", false);

    // A confirm page with nothing to confirm names the field in words.
    p10Get('/maintenance/confirm')->assertRedirect(p10Url('/maintenance'))
        ->assertSessionHasErrors(['message_en' => __('validation.required', ['attribute' => __('owner.maintenance.attributes.message_en')])]);
});
