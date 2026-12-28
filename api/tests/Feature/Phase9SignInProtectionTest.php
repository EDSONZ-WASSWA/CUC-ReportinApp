<?php

use App\Http\Middleware\SecurityHeaders;
use App\Models\AuditLog;
use App\Models\SignInLock;
use App\Services\Auth\SignInLocks;
use App\Support\Access;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * Phase 9, part 2 (L240, API_CONTRACT.md "Lockouts", "Security headers", "Breached passwords"):
 * every failed sign-in audited, growing lockouts, the security headers and the breached-password
 * check. The breached-password service is faked for the whole suite (TestCase); nothing here
 * reaches the network.
 */

const P9P_PASSWORD = 'Protect-pass9';

beforeEach(function () {
    $this->pastor = $this->makeUser(Access::DISTRICT_PASTOR, attributes: ['email' => 'p9p.pastor@example.test', 'password' => P9P_PASSWORD]);
    $this->attempt = function (string $identifier, string $password = 'Wrong-pass-1') {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/auth/login', ['identifier' => $identifier, 'password' => $password]);
    };
});

// ---------------------------------------------------------------- the audit (L240.1)

test('every failed sign-in is audited: the account when known, else only the hash of what was typed', function () {
    ($this->attempt)('P9P.Pastor@example.test')->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credentials');
    ($this->attempt)('  Nobody@Example.test ')->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credentials');

    $known = AuditLog::query()->where('action', 'auth.login_failed')->where('user_id', $this->pastor->id)->sole();
    expect($known->meta)->toBe(['reason' => 'invalid_credentials'])
        ->and($known->subject_id)->toBe((string) $this->pastor->id);
    $unknown = AuditLog::query()->where('action', 'auth.login_failed')->whereNull('user_id')->sole();
    expect($unknown->meta)->toBe(['reason' => 'invalid_credentials', 'identifier_hash' => hash('sha256', 'nobody@example.test')])
        ->and($unknown->conference_id)->toBe($this->cuc()->id)
        ->and(json_encode($unknown->meta))->not->toContain('nobody')->not->toContain('Wrong-pass-1');

    // A refused status is a failure too.
    $this->pastor->forceFill(['status' => 'deactivated'])->save();
    ($this->attempt)($this->pastor->email, P9P_PASSWORD)->assertForbidden()->assertJsonPath('error.code', 'account_deactivated');
    expect(AuditLog::query()->where('action', 'auth.login_failed')->where('user_id', $this->pastor->id)->latest('id')->first()->meta)
        ->toBe(['reason' => 'account_deactivated']);
});

// ---------------------------------------------------------------- lockouts (L240.2)

test('five failures lock the identifier for 15 minutes, then 30, then 60 within 24 hours, then 15 again', function () {
    $lockFor = function (int $minutes, int $level) {
        foreach (range(1, 5) as $_) {
            ($this->attempt)($this->pastor->email)->assertUnauthorized();
        }
        ($this->attempt)($this->pastor->email, P9P_PASSWORD)->assertStatus(429)
            ->assertJsonPath('error.code', 'too_many_attempts')->assertJsonPath('error.details.minutes', $minutes)
            ->assertHeader('Retry-After', (string) ($minutes * 60));
        expect(AuditLog::query()->where('action', 'auth.lockout')->where('user_id', $this->pastor->id)->latest('id')->first()->meta)
            ->toBe(['scope' => 'identifier', 'level' => $level, 'minutes' => $minutes]);
        $this->travel($minutes)->minutes();
        $this->travel(1)->seconds();
    };

    $lockFor(15, 1);
    $lockFor(30, 2);
    $lockFor(60, 3);
    // Once the lock is over, the right password signs in again.
    ($this->attempt)($this->pastor->email, P9P_PASSWORD)->assertOk();
    $this->travel(25)->hours();
    $lockFor(15, 1);

    // The phone is the same account, but its own identifier.
    foreach (range(1, 5) as $_) {
        ($this->attempt)($this->pastor->phone)->assertUnauthorized();
    }
    ($this->attempt)($this->pastor->phone, P9P_PASSWORD)->assertStatus(429);
    ($this->attempt)($this->pastor->email, P9P_PASSWORD)->assertOk();
});

test('an unknown identifier is locked the same way, so the answer tells nothing', function () {
    foreach (range(1, 5) as $_) {
        ($this->attempt)('ghost@example.test')->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credentials');
    }
    ($this->attempt)('Ghost@Example.test')->assertStatus(429)->assertJsonPath('error.details.minutes', 15);
    expect(AuditLog::query()->where('action', 'auth.lockout')->whereNull('user_id')->sole()->meta)
        ->toBe(['scope' => 'identifier', 'level' => 1, 'minutes' => 15, 'identifier_hash' => hash('sha256', 'ghost@example.test')]);
});

test('forty failures from one address lock the address, whatever the names', function () {
    foreach (range(1, 40) as $n) {
        ($this->attempt)("someone{$n}@example.test")->assertUnauthorized();
    }
    ($this->attempt)($this->pastor->email, P9P_PASSWORD)->assertStatus(429)->assertJsonPath('error.code', 'too_many_attempts');
    expect(AuditLog::query()->where('action', 'auth.lockout')->get()->pluck('meta')->firstWhere('scope', 'ip'))
        ->toMatchArray(['scope' => 'ip', 'level' => 1, 'minutes' => 15]);
});

test('the IT admin\'s password reset clears the locks; the user\'s own reset clears only the sign-in lock', function () {
    foreach (range(1, 5) as $_) {
        ($this->attempt)($this->pastor->email)->assertUnauthorized();
    }
    expect(SignInLocks::stateOf($this->pastor)['locked'])->toBeTrue();
    SignInLock::query()->create([
        'scope' => SignInLock::SECOND_STEP, 'key_hash' => SignInLocks::secondStepHash($this->pastor->id), 'user_id' => $this->pastor->id,
        'conference_id' => $this->pastor->conference_id, 'level' => 1, 'locked_until' => now()->addMinutes(15), 'last_locked_at' => now(),
    ]);

    SignInLocks::clearSignIn($this->pastor);
    expect(SignInLocks::stateOf($this->pastor)['locked'])->toBeFalse()
        ->and(SignInLocks::stateOf($this->pastor)['second_step_locked_until'])->not->toBeNull();

    foreach (range(1, 5) as $_) {
        ($this->attempt)($this->pastor->email)->assertUnauthorized();
    }
    $admin = $this->makeUser(Access::IT_ADMIN);
    $temporary = $this->postJson("/api/v1/admin/users/{$this->pastor->id}/reset-password", [], $this->tokenHeaders($admin))->assertOk()->json('temporary_password');
    expect(SignInLocks::stateOf($this->pastor))->toMatchArray(['locked' => false, 'second_step_locked_until' => null]);
    ($this->attempt)($this->pastor->email, $temporary)->assertOk();
});

// ---------------------------------------------------------------- headers (L240.3)

test('every API answer carries the security headers, and HSTS only over HTTPS', function () {
    foreach ([$this->getJson('/api/v1/config'), $this->getJson('/api/v1/me'), ($this->attempt)($this->pastor->email)] as $response) {
        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeaderMissing('Strict-Transport-Security');
    }
    $this->getJson('https://localhost/api/v1/config')->assertOk()->assertHeader('Strict-Transport-Security', SecurityHeaders::HSTS);
    expect(SecurityHeaders::HSTS)->toBe('max-age=31536000; includeSubDomains');
});

// ---------------------------------------------------------------- breached passwords (L240.4)

test('a breached password is refused wherever one is set; only five characters of its hash leave the server', function () {
    $this->breachedPasswords = ['Password123'];
    $headers = $this->tokenHeaders($this->pastor);

    $this->postJson('/api/v1/auth/password', ['current_password' => P9P_PASSWORD, 'password' => 'Password123', 'password_confirmation' => 'Password123'], $headers)
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.details.0.field', 'password')
        ->assertJsonPath('error.details.0.message', 'This password has appeared in a data breach. Choose another.');
    $hash = strtoupper(sha1('Password123'));
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.pwnedpasswords.com/range/'.substr($hash, 0, 5)
        && ! str_contains($r->url(), substr($hash, 5)) && $r->hasHeader('Add-Padding', 'true'));

    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/password', ['current_password' => P9P_PASSWORD, 'password' => 'Fresh-pass-7', 'password_confirmation' => 'Fresh-pass-7'], $headers)->assertOk();

    // The IT admin's chosen password too.
    $admin = $this->makeUser(Access::IT_ADMIN);
    Auth::forgetGuards();
    $this->postJson("/api/v1/admin/users/{$this->pastor->id}/reset-password", ['password' => 'Password123'], $this->tokenHeaders($admin))
        ->assertUnprocessable()->assertJsonPath('error.details.0.field', 'password');
});

test('when the breach service cannot be reached the password is accepted and the miss is logged without it', function () {
    $this->breachServiceDown = true;
    Log::spy();
    $headers = $this->tokenHeaders($this->pastor);

    $this->postJson('/api/v1/auth/password', ['current_password' => P9P_PASSWORD, 'password' => 'Fresh-pass-7', 'password_confirmation' => 'Fresh-pass-7'], $headers)->assertOk();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $context === ['status' => 503]
        && ! str_contains($message.json_encode($context), 'Fresh-pass-7'))->once();
});

test('the suite reaches no network: a request nobody faked fails', function () {
    expect(fn () => Http::get('https://example.com/'))->toThrow(StrayRequestException::class);
});
