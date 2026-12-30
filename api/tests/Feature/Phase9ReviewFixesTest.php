<?php

use App\Exceptions\BackupFailed;
use App\Models\AuditLog;
use App\Models\Conference;
use App\Models\Intervention;
use App\Models\Submission;
use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Services\Accounts\AccountControl;
use App\Services\Auth\SecondStep;
use App\Services\BackupService;
use App\Services\InterventionService;
use App\Support\Access;
use App\Support\CurrentConference;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/*
 * L265 after the API review: the enrolment state on every signed-in route, the client a sign-in
 * claims (a known limit), the development backup key, interventions on drafts, the audit readers'
 * conference, the lists without a query per row, in-session codes and the second-step lock, the
 * mysqldump options file, and the console's email change.
 */

const P9R_PASSWORD = 'Review-fixes-9';

function p9rH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/**
 * The account's own code checks share the `password-change` limit (6 a minute): a test that makes
 * many waits 13 seconds before each, well inside the lock's 15-minute window.
 */
function p9rPace(): void
{
    test()->travel(13)->seconds();
    Auth::forgetGuards();
}

beforeEach(function () {
    /** @var TestCase $this */
    Notification::fake();
    $this->admin = $this->makeUser('it_admin');
});

it('answers second_step_enrolment_required on every signed-in route but the six open ones, calling each (L238.4, L265.7)', function () {
    /** @var TestCase $this */
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'), attributes: ['password' => P9R_PASSWORD]);
    Auth::forgetGuards();
    $login = $this->postJson('/api/v1/auth/login', ['identifier' => $pastor->email, 'password' => P9R_PASSWORD])->assertOk();
    expect($login->json('user.second_step.enrolment_required'))->toBeTrue();
    $headers = ['Authorization' => 'Bearer '.$login->json('token'), 'Accept' => 'application/json'];
    $open = ['GET api/v1/me', 'POST api/v1/auth/logout', 'POST api/v1/auth/password',
        'GET api/v1/me/second-step', 'POST api/v1/me/second-step/totp', 'POST api/v1/me/second-step/totp/confirm'];

    // L340.7: without the request throttle, so no route answers 429 before the second step is asked
    // for; the exact 403 below fails on any 429.
    $this->withoutMiddleware(ThrottleRequests::class);
    $called = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        if (! str_starts_with($route->uri(), 'api/v1/') || ! in_array('auth:sanctum', $route->gatherMiddleware(), true)) {
            continue;
        }
        // Each parameter gets 1, or the first value its constraint allows (compiled.{format}: pdf).
        $uri = '/'.preg_replace_callback('/\{(\w+)[^}]*\}/', function (array $m) use ($route) {
            $pattern = $route->wheres[$m[1]] ?? null;

            return $pattern === null || preg_match('#^(?:'.$pattern.')$#', '1') ? '1' : explode('|', $pattern)[0];
        }, $route->uri());
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            if (in_array("{$method} {$route->uri()}", $open, true)) {
                continue;
            }
            Auth::forgetGuards();
            $response = $this->json($method, $uri, [], $headers);
            expect([$response->getStatusCode(), $response->json('error.code')])
                ->toBe([403, 'second_step_enrolment_required'], "{$method} {$uri}");
            $called++;
        }
    }
    expect($called)->toBeGreaterThan(200);
    // Nothing was done on the way: the account is as it was, and still signed in.
    Auth::forgetGuards();
    $this->getJson('/api/v1/me', $headers)->assertOk()->assertJsonPath('user.second_step.enrolment_required', true);
});

it('takes the client a sign-in claims on trust: a browser that says ios gets the native class (L265.3, known limit)', function () {
    /** @var TestCase $this */
    $director = $this->makeUser(Access::DEPARTMENTAL_DIRECTOR, attributes: ['password' => P9R_PASSWORD]);
    $chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    Auth::forgetGuards();
    $answer = $this->postJson('/api/v1/auth/login', ['identifier' => $director->email, 'password' => P9R_PASSWORD, 'client' => 'ios'], ['User-Agent' => $chrome])
        ->assertOk()->json();
    // Phase 10 (L279.5): a phone session ends after session.phone_idle_days (14) without use.
    expect($answer['user']['session'])->toMatchArray(['client' => 'ios', 'class' => 'native', 'idle_minutes' => 14 * 1440, 'expires_at' => now()->addDays(30)->toIso8601String()]);
    $token = PersonalAccessToken::findToken($answer['token']);
    expect($token->getAttribute('session_class'))->toBe('native')->and($token->getAttribute('client'))->toBe('ios');
    // The second step still guards an account that needs it, whatever the client says.
    $president = $this->makeUser(Access::PRESIDENT, attributes: ['password' => P9R_PASSWORD]);
    $this->enrolSecondStep($president);
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/login', ['identifier' => $president->email, 'password' => P9R_PASSWORD, 'client' => 'ios'], ['User-Agent' => $chrome])
        ->assertOk()->assertJsonPath('token', null)->assertJsonPath('second_step.challenge', fn ($c) => is_string($c) && $c !== '');
});

it('uses the development backup key only when APP_ENV is local or testing (L265.4)', function () {
    config(['backup.public_key' => null]);
    expect(BackupService::publicKey())->toBeString();
    foreach (['staging', 'production'] as $env) {
        app()->detectEnvironment(fn () => $env);
        try {
            expect(fn () => BackupService::publicKey())->toThrow(BackupFailed::class);
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    }
});

it('quotes the mysqldump options file values so a password is read as written (L265.4)', function () {
    $quote = new ReflectionMethod(BackupService::class, 'optionValue');
    expect($quote->invoke(null, 'p#ss "w\\rd'))->toBe('"p#ss \\"w\\\\rd"')
        ->and($quote->invoke(null, "a\nb"))->toBe('"a\\nb"')
        ->and($quote->invoke(null, ''))->toBe('""');
});

it('refuses an intervention on a draft with report_not_sent; a returned report may still be asked for (L265.5)', function () {
    /** @var TestCase $this */
    $report = sentinelReport($this->district('Bunga Central'), 'P9R-DRAFT');
    Submission::withoutGlobalScope('conference')->whereKey($report->id)->update(['status' => 'draft']);
    $headers = p9rH($this->admin);
    $this->postJson('/api/v1/interventions', ['submission_id' => $report->id, 'reason' => 'Totals look wrong'], $headers)
        ->assertUnprocessable()->assertJsonPath('error.code', 'report_not_sent')->assertJsonPath('error.details.field', 'submission_id');
    expect(Intervention::withoutGlobalScope('conference')->where('submission_id', $report->id)->exists())->toBeFalse();
    Submission::withoutGlobalScope('conference')->whereKey($report->id)->update(['status' => 'returned']);
    $this->postJson('/api/v1/interventions', ['submission_id' => $report->id, 'reason' => 'Totals look wrong'], p9rH($this->admin))->assertCreated();
});

it('counts the views of an intervention in its own conference only (L265.4)', function () {
    /** @var TestCase $this */
    $report = sentinelReport($this->district('Bunga Central'), 'P9R-VIEWS');
    $cuc = $this->cuc()->id;
    $intervention = app(CurrentConference::class)->within($cuc, fn () => Intervention::query()->create([
        'conference_id' => $cuc, 'submission_id' => $report->id, 'requested_by' => $this->admin->id,
        'requester_kind' => 'it_admin', 'reason' => 'Totals look wrong', 'status' => 'approved', 'expires_at' => now()->addDay(),
    ]));
    $other = Conference::query()->create(['name' => 'Other Conference P9R', 'slug' => 'other-p9r']);
    foreach ([$cuc, $other->id] as $conferenceId) {
        DB::table('audit_logs')->insert(['conference_id' => $conferenceId, 'user_id' => $this->admin->id, 'action' => 'intervention.view',
            'subject_type' => 'submission', 'subject_id' => (string) $report->id, 'meta' => json_encode(['intervention_id' => $intervention->id]), 'created_at' => now()]);
    }
    expect(InterventionService::viewsOf(collect([$intervention]))[$intervention->id] ?? [])->toHaveCount(1);
});

it('reads the users list, the posting rights and the account-changes feed without a query per row (L265.4)', function () {
    /** @var TestCase $this */
    $officer = $this->makeUser('executive_secretary');
    $count = function (string $uri, User $as) {
        $headers = p9rH($as);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($uri, $headers)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $more = function (int $n) {
        foreach (range(1, $n) as $i) {
            $user = $this->makeUser($i % 2 ? 'district_pastor' : 'executive_treasurer', $i % 2 ? $this->district('Bunga Central') : null);
            AccountControl::changed($this->admin, $user, 'password_reset');
        }
    };
    $more(3);
    $before = [$count('/api/v1/admin/users?per_page=100', $this->admin), $count('/api/v1/admin/postings?per_page=100', $this->admin),
        $count('/api/v1/staff/account-changes', $officer)];
    $more(8);
    $after = [$count('/api/v1/admin/users?per_page=100', $this->admin), $count('/api/v1/admin/postings?per_page=100', $this->admin),
        $count('/api/v1/staff/account-changes', $officer)];
    foreach ($before as $i => $n) {
        expect($after[$i] - $n)->toBeLessThanOrEqual(2, "list {$i}: {$n} queries, then {$after[$i]}");
    }
});

it('counts a wrong code inside a session towards the second-step lock, and locks those routes too (L265.4)', function () {
    /** @var TestCase $this */
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'), attributes: ['password' => P9R_PASSWORD]);
    $headers = p9rH($pastor);
    $body = ['current_password' => P9R_PASSWORD, 'code' => '000000'];
    foreach (range(1, 9) as $i) {
        p9rPace();
        $this->postJson('/api/v1/me/second-step/recovery-codes', $body, $headers)->assertUnprocessable()
            ->assertJsonPath('error.code', 'second_step_code_invalid');
    }
    expect(AuditLog::query()->where('action', 'auth.second_step.failed')->where('user_id', $pastor->id)->pluck('meta')->unique()->values()->all())
        ->toBe([['context' => 'session', 'action' => 'recovery_codes']]);
    p9rPace();
    // The tenth, on another of the three routes (replacing the authenticator), locks it.
    $this->postJson('/api/v1/me/second-step/totp', $body, $headers)->assertUnprocessable()
        ->assertJsonPath('error.code', 'second_step_code_invalid')->assertJsonPath('error.details.locked_until', fn ($v) => is_string($v));
    expect(AuditLog::query()->where('action', 'auth.second_step.failed')->where('user_id', $pastor->id)->latest('id')->first()->meta)
        ->toBe(['context' => 'session', 'action' => 'replace'])
        ->and(AuditLog::query()->where('action', 'auth.second_step.locked')->where('user_id', $pastor->id)->sole()->meta['context'])->toBe('session');

    // Locked: even the right code is refused here, and the sign-in's second step is locked too.
    p9rPace();
    $this->postJson('/api/v1/me/second-step/recovery-codes', ['current_password' => P9R_PASSWORD, 'code' => $this->totpCode($pastor)], $headers)
        ->assertStatus(429)->assertJsonPath('error.code', 'second_step_locked');
    Auth::forgetGuards();
    $challenge = $this->postJson('/api/v1/auth/login', ['identifier' => $pastor->email, 'password' => P9R_PASSWORD])->assertOk()->json('second_step.challenge');
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/second-step', ['challenge' => $challenge, 'method' => 'totp', 'code' => $this->totpCode($pastor)])
        ->assertStatus(429)->assertJsonPath('error.code', 'second_step_locked');
});

it('clears the count with a right code inside a session, and refuses a blank one without counting it', function () {
    /** @var TestCase $this */
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'), attributes: ['password' => P9R_PASSWORD]);
    $headers = p9rH($pastor);
    foreach (range(1, 5) as $i) {
        p9rPace();
        $this->postJson('/api/v1/me/second-step/recovery-codes', ['current_password' => P9R_PASSWORD, 'code' => '000000'], $headers)->assertUnprocessable();
    }
    p9rPace();
    $this->postJson('/api/v1/me/second-step/totp', ['current_password' => P9R_PASSWORD], $headers)->assertUnprocessable()
        ->assertJsonPath('error.code', 'second_step_code_invalid');
    expect(AuditLog::query()->where('action', 'auth.second_step.failed')->where('user_id', $pastor->id)->count())->toBe(5);
    p9rPace();
    $this->postJson('/api/v1/me/second-step/recovery-codes', ['current_password' => P9R_PASSWORD, 'code' => $this->totpCode($pastor)], $headers)->assertOk();
    foreach (range(1, 9) as $i) {
        p9rPace();
        $this->postJson('/api/v1/me/second-step/recovery-codes', ['current_password' => P9R_PASSWORD, 'code' => '000000'], $headers)->assertUnprocessable()
            ->assertJsonMissingPath('error.details.locked_until');
    }
});

it('changes a privileged account\'s email at the console: audited by name only, the old address told, the email code off (L265.6)', function () {
    /** @var TestCase $this */
    $treasurer = $this->makeUser('executive_treasurer', attributes: ['email' => 'p9r.old@example.test']);
    $code = Artisan::call('users:privileged', ['action' => 'email', 'target' => (string) $treasurer->id, '--to' => 'P9R.New@Example.test',
        '--by' => 'Owner At Console', '--conference' => 'cuc']);
    expect($code)->toBe(0);
    $fresh = $treasurer->fresh();
    expect($fresh->email)->toBe('p9r.new@example.test')
        ->and($fresh->email_fallback_blocked_until?->isFuture())->toBeTrue();
    $entry = AuditLog::query()->where('action', 'user.update')->where('subject_id', (string) $treasurer->id)->sole();
    expect($entry->user_id)->toBeNull()->and($entry->meta)->toMatchArray(['changed' => ['email'], 'via' => 'console', 'operator' => 'Owner At Console'])
        ->and(json_encode($entry->meta))->not->toContain('p9r.');
    expect(AuditLog::query()->where('action', 'auth.email_fallback_blocked')->where('subject_id', (string) $treasurer->id)->sole()->meta['old_address_told'])->toBeTrue();
    Notification::assertSentOnDemand(EmailChangedNotification::class,
        fn ($n, array $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'p9r.old@example.test');

    // Taken by another account, or not a privileged account: refused, nothing changed.
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'), attributes: ['email' => 'p9r.pastor@example.test']);
    expect(Artisan::call('users:privileged', ['action' => 'email', 'target' => (string) $treasurer->id, '--to' => 'p9r.pastor@example.test',
        '--by' => 'Owner At Console', '--conference' => 'cuc']))->toBe(1)
        ->and(Artisan::call('users:privileged', ['action' => 'email', 'target' => (string) $pastor->id, '--to' => 'p9r.other@example.test',
            '--by' => 'Owner At Console', '--conference' => 'cuc']))->toBe(1)
        ->and($treasurer->fresh()->email)->toBe('p9r.new@example.test')
        ->and($pastor->fresh()->email)->toBe('p9r.pastor@example.test');
    expect(SecondStep::emailFallback($fresh)['available'])->toBeFalse();
});
