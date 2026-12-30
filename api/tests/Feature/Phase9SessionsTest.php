<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\DeviceToken;
use App\Models\SignInDevice;
use App\Models\User;
use App\Notifications\SecurityNotification;
use App\Services\Auth\Sessions;
use App\Support\Access;
use App\Support\Settings\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;

/*
 * Phase 9, part 2 (L239, API_CONTRACT.md "Sessions"): a class and limits per session, the devices
 * signed in, signing them out, and the new-device alert.
 */

const P9D_PASSWORD = 'Sessions-pass9';

const P9D_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

beforeEach(function () {
    $this->admin = $this->makeUser(Access::IT_ADMIN);
    // A departmental director: no second step, so a sign-in is the password alone.
    $this->director = $this->makeUser(Access::DEPARTMENTAL_DIRECTOR, attributes: ['password' => P9D_PASSWORD, 'email' => 'p9d.director@example.test']);
    $this->signInAs = function (User $user, array $extra = [], ?string $agent = P9D_CHROME): array {
        Auth::forgetGuards();
        $headers = $agent === null ? [] : ['User-Agent' => $agent];

        return $this->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => P9D_PASSWORD, ...$extra], $headers)->assertOk()->json();
    };
    $this->bearer = function (string $token): array {
        Auth::forgetGuards();

        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    };
    $this->setting = function (string $key, mixed $value): void {
        Auth::forgetGuards();
        $this->putJson('/api/v1/admin/settings', ['values' => [$key => $value]], $this->tokenHeaders($this->admin))->assertOk();
        Settings::instance()->forget();
    };
});

function p9dToken(string $plain): ?PersonalAccessToken
{
    return PersonalAccessToken::findToken($plain);
}

// ---------------------------------------------------------------- classes and limits (L239.2)

test('a session takes its class and limits from the client and the roles at sign-in', function () {
    $web = ($this->signInAs)($this->director);
    expect($web['user']['session'])->toMatchArray([
        'client' => 'web', 'class' => 'other', 'idle_minutes' => 30, 'expires_at' => now()->addHours(12)->toIso8601String(),
    ]);
    $row = p9dToken($web['token']);
    expect($row->expires_at->equalTo(now()->addHours(12)))->toBeTrue()
        ->and($row->getAttribute('session_class'))->toBe('other')
        ->and($row->getAttribute('client'))->toBe('web');

    $phone = ($this->signInAs)($this->director, ['client' => 'android', 'device_name' => 'Tecno Spark', 'device_id' => str_repeat('a1', 12)]);
    expect($phone['user']['session'])->toMatchArray([
        // Phase 10 (L279.5): session.phone_idle_days (14) without use.
        'client' => 'android', 'class' => 'native', 'idle_minutes' => 14 * 1440, 'expires_at' => now()->addDays(30)->toIso8601String(),
    ]);

    // The officers' web sessions are privileged: a shorter idle limit (the president signs in with the second step).
    $president = $this->makeUser(Access::PRESIDENT, attributes: ['password' => P9D_PASSWORD]);
    $this->enrolSecondStep($president);
    expect($this->signIn($president, P9D_PASSWORD)['user']['session'])->toMatchArray(['class' => 'privileged', 'idle_minutes' => 15]);

    $this->postJson('/api/v1/auth/login', ['identifier' => $this->director->email, 'password' => P9D_PASSWORD, 'client' => 'desktop'])
        ->assertUnprocessable()->assertJsonPath('error.details.0.field', 'client');
    $this->postJson('/api/v1/auth/login', ['identifier' => $this->director->email, 'password' => P9D_PASSWORD, 'device_id' => 'short'])
        ->assertUnprocessable()->assertJsonPath('error.details.0.field', 'device_id');
});

test('idle limits are read on every request; a changed setting applies at once', function () {
    $web = ($this->signInAs)($this->director);
    $headers = ($this->bearer)($web['token']);

    $this->travel(29)->minutes();
    $this->getJson('/api/v1/me', $headers)->assertOk();
    $this->travel(29)->minutes();
    $this->getJson('/api/v1/me', ($this->bearer)($web['token']))->assertOk();

    ($this->setting)('session.web_idle_minutes_other', 45);
    $this->getJson('/api/v1/me', ($this->bearer)($web['token']))->assertOk()->assertJsonPath('user.session.idle_minutes', 45);
    $this->travel(46)->minutes();
    $this->getJson('/api/v1/me', ($this->bearer)($web['token']))->assertUnauthorized()->assertJsonPath('error.code', 'session_expired')->assertJsonPath('error.details.reason', 'idle');
    expect(p9dToken($web['token']))->toBeNull();
});

test('a web session ends 12 hours after sign-in however busy, a phone after 30 days however idle', function () {
    $web = ($this->signInAs)($this->director);
    $phone = ($this->signInAs)($this->director, ['client' => 'ios', 'device_name' => 'Pastor iPhone', 'device_id' => str_repeat('b2', 12)]);

    $this->travel(12)->hours();
    $this->travel(1)->seconds();
    DB::table('personal_access_tokens')->where('id', p9dToken($web['token'])->id)->update(['last_used_at' => now()->subMinute()]);
    $this->getJson('/api/v1/me', ($this->bearer)($web['token']))->assertUnauthorized()->assertJsonPath('error.code', 'session_expired')->assertJsonPath('error.details.reason', 'absolute');

    // Ten days without use: a phone stays signed in (no idle limit until the app lock exists).
    $this->travel(10)->days();
    $this->getJson('/api/v1/me', ($this->bearer)($phone['token']))->assertOk()->assertJsonPath('user.session.class', 'native');
    $this->travel(20)->days();
    $this->getJson('/api/v1/me', ($this->bearer)($phone['token']))->assertUnauthorized()->assertJsonPath('error.code', 'session_expired')->assertJsonPath('error.details.reason', 'absolute');

    // The absolute limit is fixed at sign-in: a later change applies to new sessions only.
    ($this->setting)('session.web_max_hours', 2);
    $later = ($this->signInAs)($this->director);
    expect(p9dToken($later['token'])->expires_at->equalTo(now()->addHours(2)))->toBeTrue();
});

test('a token made outside sign-in (no class) is held to the strictest web limits', function () {
    $token = $this->director->createToken('legacy');
    expect(Sessions::classOf($token->accessToken))->toBe(Sessions::PRIVILEGED)
        ->and(Sessions::endOf($token->accessToken)->equalTo(now()->addHours(12)))->toBeTrue();

    $this->travel(16)->minutes();
    $this->getJson('/api/v1/me', ($this->bearer)($token->plainTextToken))->assertUnauthorized()->assertJsonPath('error.code', 'session_expired')->assertJsonPath('error.details.reason', 'idle');
});

// ---------------------------------------------------------------- the devices signed in (L239.3)

test('the user sees their sessions with a label and a shortened address, the current one marked, last used first', function () {
    $laptop = ($this->signInAs)($this->director);
    $this->travel(1)->minutes();
    $phone = ($this->signInAs)($this->director, ['client' => 'android', 'device_name' => 'Tecno Spark', 'device_id' => str_repeat('c3', 12)]);
    $other = $this->makeUser(Access::DEPARTMENTAL_DIRECTOR, attributes: ['password' => P9D_PASSWORD]);
    ($this->signInAs)($other);
    $this->travel(1)->minutes();

    $list = $this->getJson('/api/v1/me/sessions', ($this->bearer)($laptop['token']))->assertOk()->json('data');
    expect($list)->toHaveCount(2)
        ->and($list[0])->toMatchArray(['client' => 'web', 'label' => 'Chrome on Windows', 'ip_hint' => '127.0.x.x', 'current' => true])
        ->and($list[1])->toMatchArray(['client' => 'android', 'label' => 'Tecno Spark', 'current' => false])
        ->and(array_keys($list[0]))->toBe(['id', 'client', 'label', 'ip_hint', 'created_at', 'last_used_at', 'expires_at', 'current']);
    expect(Sessions::ipHint('41.210.145.7'))->toBe('41.210.x.x')
        ->and(Sessions::ipHint('2001:0db8:85a3:0000:0000:8a2e:0370:7334'))->toBe('2001:db8:85a3:0:x:x:x:x')
        ->and(Sessions::ipHint(null))->toBeNull();
    // The device id is stored only as its hash.
    expect(DB::table('personal_access_tokens')->where('id', $list[1]['id'])->value('device_id_hash'))->toBe(hash('sha256', str_repeat('c3', 12)));
});

test('signing out one session, the others, or this one is audited; another account\'s session is not found', function () {
    $here = ($this->signInAs)($this->director);
    $second = ($this->signInAs)($this->director);
    $third = ($this->signInAs)($this->director);
    $other = $this->makeUser(Access::DEPARTMENTAL_DIRECTOR, attributes: ['password' => P9D_PASSWORD]);
    $theirs = ($this->signInAs)($other);
    $hereId = p9dToken($here['token'])->id;
    $secondId = p9dToken($second['token'])->id;

    $this->deleteJson('/api/v1/me/sessions/'.p9dToken($theirs['token'])->id, [], ($this->bearer)($here['token']))->assertNotFound();
    $this->deleteJson('/api/v1/me/sessions/abc', [], ($this->bearer)($here['token']))->assertNotFound();
    $this->deleteJson("/api/v1/me/sessions/{$secondId}", [], ($this->bearer)($here['token']))->assertOk()->assertJson(['ok' => true]);
    expect(AuditLog::query()->where('action', 'auth.session_revoked')->where('user_id', $this->director->id)->sole()->meta)
        ->toBe(['session_id' => $secondId]);
    $this->getJson('/api/v1/me', ($this->bearer)($second['token']))->assertUnauthorized();

    $this->postJson('/api/v1/me/sessions/sign-out-others', [], ($this->bearer)($here['token']))->assertOk()->assertJson(['revoked' => 1]);
    expect(AuditLog::query()->where('action', 'auth.sessions_revoked')->where('user_id', $this->director->id)->sole()->meta)->toBe(['count' => 1])
        ->and($this->director->tokens()->pluck('id')->all())->toBe([$hereId])
        ->and(p9dToken($theirs['token']))->not->toBeNull();

    $this->postJson('/api/v1/auth/logout', [], ($this->bearer)($here['token']))->assertOk();
    expect(AuditLog::query()->where('action', 'auth.logout')->where('user_id', $this->director->id)->sole()->meta)->toBe(['session_id' => $hereId])
        ->and($this->director->tokens()->count())->toBe(0);
});

test('removing the current session signs it out', function () {
    $here = ($this->signInAs)($this->director);
    $id = p9dToken($here['token'])->id;
    $this->deleteJson("/api/v1/me/sessions/{$id}", [], ($this->bearer)($here['token']))->assertOk();
    $this->getJson('/api/v1/me', ($this->bearer)($here['token']))->assertUnauthorized();
});

// ---------------------------------------------------------------- new devices (L239.4)

test('a sign-in from a device the account has not used tells the user, in the app and by email; the first device does not', function () {
    Notification::fake();
    $device = str_repeat('d4', 12);

    // The very first sign-in: no alert, the device is remembered.
    ($this->signInAs)($this->director, ['device_id' => $device]);
    expect(AuditLog::query()->where('action', 'auth.new_device')->exists())->toBeFalse()
        ->and(SignInDevice::query()->where('user_id', $this->director->id)->sole()->device_id_hash)->toBe(hash('sha256', $device));
    Notification::assertNothingSentTo($this->director);

    // The same device again: nothing.
    ($this->signInAs)($this->director, ['device_id' => $device]);
    expect(AuditLog::query()->where('action', 'auth.new_device')->exists())->toBeFalse();

    // Another device: audited, a notice that opens the session, and an email.
    $new = ($this->signInAs)($this->director, ['device_id' => str_repeat('e5', 12)]);
    $sessionId = p9dToken($new['token'])->id;
    expect(AuditLog::query()->where('action', 'auth.new_device')->where('user_id', $this->director->id)->sole()->meta)
        ->toBe(['client' => 'web', 'label' => 'Chrome on Windows'])
        ->and(AuditLog::query()->where('action', 'auth.login')->where('user_id', $this->director->id)->latest('id')->first()->meta)
        ->toMatchArray(['new_device' => true, 'session_id' => $sessionId]);
    $notice = AppNotification::withoutGlobalScope('conference')->where('user_id', $this->director->id)->where('type', 'security_new_device')->sole();
    expect($notice->data)->toBe(['session_id' => $sessionId])
        ->and($notice->body)->toContain('Chrome on Windows');
    Notification::assertSentTo($this->director, SecurityNotification::class, fn (SecurityNotification $n) => $n->type === 'security_new_device'
        && $n->replace['label'] === 'Chrome on Windows');

    // No device id: new every time.
    ($this->signInAs)($this->director);
    ($this->signInAs)($this->director);
    expect(AuditLog::query()->where('action', 'auth.new_device')->where('user_id', $this->director->id)->count())->toBe(3);
});

test('the push of a security notice carries its type, as every push does', function () {
    DeviceToken::query()->create([
        'user_id' => $this->director->id, 'platform' => 'android',
        'token' => 'ExponentPushToken[p9d]', 'token_hash' => hash('sha256', 'ExponentPushToken[p9d]'),
    ]);
    Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok']]])]);

    ($this->signInAs)($this->director);
    $new = ($this->signInAs)($this->director, ['device_id' => str_repeat('f6', 12)]);

    Http::assertSent(fn ($r) => str_contains($r->url(), 'exp.host')
        && $r->data()[0]['data'] === ['type' => 'security_new_device', 'session_id' => p9dToken($new['token'])->id]);
});

test('an account without an email is told in the app only', function () {
    Notification::fake();
    // users.email is required; an account whose address was blanked has none to write to.
    $user = $this->makeUser(Access::DEPARTMENTAL_DIRECTOR, attributes: ['password' => P9D_PASSWORD, 'email' => '', 'phone' => '+256772009911']);
    $login = fn () => $this->postJson('/api/v1/auth/login', ['identifier' => '0772 009 911', 'password' => P9D_PASSWORD])->assertOk();
    $login();
    Auth::forgetGuards();
    $login();

    expect(AppNotification::withoutGlobalScope('conference')->where('user_id', $user->id)->where('type', 'security_new_device')->count())->toBe(1);
    Notification::assertNotSentTo($user, SecurityNotification::class);
});
