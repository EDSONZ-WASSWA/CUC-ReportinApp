<?php

namespace App\Services;

use App\Exceptions\AppException;
use App\Models\LoginChallenge;
use App\Models\SignInLock;
use App\Models\User;
use App\Notifications\SignInCodeNotification;
use App\Services\Accounts\Suspensions;
use App\Services\Auth\SecondStep;
use App\Services\Auth\Sessions;
use App\Services\Auth\SignInLocks;
use App\Services\System\Maintenance;
use App\Support\CurrentConference;
use App\Support\Phone;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Sign-in with email or phone plus password (section 11.4), then the second step (D46, L238).
 *
 * - Throttle (L240.2): 5 failures per identifier in 15 minutes lock it, for 15 minutes and growing
 *   (SignInLocks); 40 failures per IP address in 15 minutes lock the address. The checks run before
 *   the password is verified, and unknown names are locked the same way, so nothing tells which
 *   accounts exist.
 * - Audit (L240.1): every failure (`auth.login_failed`) and lock (`auth.lockout`); the user when the
 *   name is an account's, else the hash of what was typed.
 * - An account with the second step on gets a challenge for the right password, never a token
 *   (L238.3); a required account not yet enrolled gets a token whose session is restricted to
 *   enrolment (L238.4, EnsureSecondStep). A temporary password is checked before either (L238.5).
 */
final class LoginService
{
    public const MAX_PER_IDENTIFIER = SignInLocks::MAX_SIGN_IN_FAILURES;

    public const MAX_PER_IP = 40;

    public const DECAY_SECONDS = SignInLocks::WINDOW_SECONDS;

    /** An email code: one a minute, five an hour per account (L238.8). */
    private const EMAIL_PER_MINUTE = 1;

    private const EMAIL_PER_HOUR = 5;

    /** A sign-in code sent by email is valid this long (L238.1). */
    public const EMAIL_CODE_MINUTES = 10;

    /**
     * The password step, without a session: the identifier and address locks, the audit of every
     * failure and lock, the account's status and a temporary password's expiry (L240). Also the owner
     * portal's first step (L267.2), whose entries carry `$context` (`{context: portal}`).
     *
     * @param  array<string, string>  $context
     */
    public function checkPassword(Request $request, string $identifier, #[\SensitiveParameter] string $password, array $context = []): User
    {
        $ipKey = self::ipKey($request->ip());
        $idHash = SignInLocks::identifierHash($identifier);
        $this->assertIpBudget($ipKey);
        $locked = SignInLocks::remaining(SignInLock::IDENTIFIER, $idHash);
        if ($locked !== null) {
            throw self::tooManyAttempts($locked);
        }

        $user = $this->findByIdentifier($identifier);
        // Verify against a dummy hash for unknown accounts so timing does not reveal them.
        $valid = Hash::check($password, $user?->password ?? self::dummyHash());
        if (! $user || ! $valid) {
            $this->failed($user, $identifier, 'invalid_credentials', $context);
            $this->countIpFailure($ipKey, $user, $identifier, $context);
            $this->lockIdentifier($idHash, $user, $identifier, $context);

            throw new AppException(401, 'invalid_credentials');
        }
        RateLimiter::clear(SignInLocks::counterKey(SignInLock::IDENTIFIER, $idHash));

        $this->assertStatus($user, $context);
        // D76: a temporary password stops working once its time is up. Reached only with the right
        // password, so this answer reveals nothing a wrong password would not.
        if (TemporaryPasswordService::expired($user)) {
            AuditLogger::record('auth.temporary_password_expired', $user->conference_id, $user->id, 'user', $user->id, $context);
            $this->failed($user, $identifier, 'temporary_password_expired', $context);
            throw new AppException(401, 'temporary_password_expired');
        }

        return $user;
    }

    /**
     * A sign-in refused after the right password (the owner portal's `not_owner`, L267.2): audited
     * as a failure and, when `$count`, counted towards the identifier's lock as a wrong password is.
     *
     * @param  array<string, string>  $context
     */
    public function refuse(User $user, string $identifier, string $reason, array $context = [], bool $count = true): void
    {
        $this->failed($user, $identifier, $reason, $context);
        if ($count) {
            $this->lockIdentifier(SignInLocks::identifierHash($identifier), $user, $identifier, $context);
        }
    }

    /** One failure towards the identifier's lock; the one that locks it is audited. */
    private function lockIdentifier(string $idHash, ?User $user, string $identifier, array $context): void
    {
        $lock = SignInLocks::fail(SignInLock::IDENTIFIER, $idHash, self::MAX_PER_IDENTIFIER, $user, self::homeConference());
        if ($lock !== null) {
            AuditLogger::record('auth.lockout', $user?->conference_id ?? self::homeConference(), $user?->id, $user ? 'user' : null, $user?->id,
                ['scope' => 'identifier'] + $lock + ($user ? [] : ['identifier_hash' => self::typedHash($identifier)]) + $context);
        }
    }

    /** L274.3: while maintenance is on, an account it does not exempt gets `503 maintenance`. */
    private static function assertNoMaintenance(User $user): void
    {
        $window = Maintenance::current();
        if ($window !== null && ! Maintenance::exempt($user)) {
            throw AppException::maintenance($window);
        }
    }

    /**
     * The password step. Either a session (`token`, `session`, `user`) or, for an account with the
     * second step on, `second_step`: the challenge the app answers with a code.
     *
     * @return array{token: string, session: PersonalAccessToken, user: User}|array{second_step: array<string, mixed>}
     */
    public function login(Request $request, string $identifier, #[\SensitiveParameter] string $password, string $client, ?string $deviceId, ?string $deviceName): array
    {
        $user = $this->checkPassword($request, $identifier, $password);
        // L274.3: during maintenance only the IT admins and the system owners get further.
        self::assertNoMaintenance($user);

        $client = in_array($client, Sessions::CLIENTS, true) ? $client : 'web';
        $deviceIdHash = $deviceId === null || $deviceId === '' ? null : hash('sha256', $deviceId);
        if (SecondStep::enabled($user)) {
            return ['second_step' => $this->challenge($user, $client, $deviceIdHash, $deviceName)];
        }

        return Sessions::issue($user, $client, $deviceIdHash, $deviceName, 'password', $request) + ['user' => $user];
    }

    /**
     * The second step (L238.3): a code for a live challenge. Returns the session, as the password
     * step does for an account without the second step.
     *
     * @return array{token: string, session: PersonalAccessToken, user: User}
     */
    public function secondStep(Request $request, #[\SensitiveParameter] string $challenge, string $method, #[\SensitiveParameter] string $code, ?string $deviceName): array
    {
        $ipKey = self::ipKey($request->ip());
        $this->assertIpBudget($ipKey);
        $row = $this->liveChallenge($challenge, $ipKey);
        $user = $row->user;

        $locked = SignInLocks::remaining(SignInLock::SECOND_STEP, SignInLocks::secondStepHash($user->id));
        if ($locked !== null) {
            throw self::secondStepLocked($locked);
        }
        $this->assertStatusDuring($row, $user);
        self::assertNoMaintenance($user);

        $remaining = null;
        $ok = match ($method) {
            'totp' => SecondStep::checkTotp($user, $code),
            // L265.5: a recovery code is only checked here; it is spent once the challenge is ours.
            'recovery' => $this->recoveryCodeMatches($user, $code),
            'email' => $this->checkEmailCode($row, $user, $code),
        };
        if (! $ok) {
            $this->codeFailed($row, $user, $method);
        }
        // One use: a challenge another request has just used is no longer live.
        $taken = LoginChallenge::query()->whereKey($row->id)->whereNull('used_at')->update(['used_at' => now()]);
        if ($taken === 0) {
            throw new AppException(401, 'second_step_challenge_expired');
        }
        if ($method === 'recovery') {
            // Another sign-in may have spent the same code in between: then this one is over too.
            $remaining = SecondStep::useRecoveryCode($user, $code)
                ?? throw new AppException(401, 'second_step_challenge_expired');
        }
        RateLimiter::clear(SignInLocks::counterKey(SignInLock::SECOND_STEP, SignInLocks::secondStepHash($user->id)));

        AuditLogger::record('auth.second_step.success', $user->conference_id, $user->id, 'user', $user->id, ['method' => $method]);
        if ($method === 'recovery') {
            AuditLogger::record('auth.recovery_code.used', $user->conference_id, $user->id, 'user', $user->id, ['remaining' => $remaining]);
        }

        return Sessions::issue($user, $row->client, $row->device_id_hash, $deviceName ?? $row->device_name, $method, $request) + ['user' => $user];
    }

    /**
     * Sends a sign-in code to the account's email at once, not through the queue (L256.18). A new
     * code replaces the previous one, and the challenge lasts until the code expires.
     *
     * @return array{sent: true, expires_at: string, resend_after: int}
     */
    public function sendEmailCode(Request $request, #[\SensitiveParameter] string $challenge): array
    {
        $ipKey = self::ipKey($request->ip());
        $this->assertIpBudget($ipKey);
        $row = $this->liveChallenge($challenge, $ipKey);
        $user = $row->user;
        // An account suspended or deactivated while the challenge waits gets no code (L246.4).
        $this->assertStatusDuring($row, $user);
        self::assertNoMaintenance($user);
        $fallback = SecondStep::emailFallback($user);
        if (! $fallback['available']) {
            throw self::methodUnavailable($fallback['reason'], $fallback['blocked_until']);
        }
        $minuteKey = 'second-step-email:m:'.$user->id;
        $hourKey = 'second-step-email:h:'.$user->id;
        foreach ([[$minuteKey, self::EMAIL_PER_MINUTE], [$hourKey, self::EMAIL_PER_HOUR]] as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new AppException(429, 'too_many_requests', headers: ['Retry-After' => (string) RateLimiter::availableIn($key)]);
            }
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $expires = CarbonImmutable::now()->addMinutes(self::EMAIL_CODE_MINUTES);
        try {
            $user->notifyNow(new SignInCodeNotification($code, $expires));
        } catch (Throwable $e) {
            // Never the code: only that the mail transport failed.
            Log::warning('The sign-in code email could not be sent.', ['user_id' => $user->id, 'error' => class_basename($e)]);

            throw new AppException(503, 'mail_unavailable');
        }
        RateLimiter::hit($minuteKey, 60);
        RateLimiter::hit($hourKey, 3600);
        $row->forceFill([
            'email_code_hash' => SecondStep::hashEmailCode($code, $row->id),
            'email_code_expires_at' => $expires,
            'expires_at' => $expires,
        ])->save();
        AuditLogger::record('auth.email_code.sent', $user->conference_id, $user->id, 'user', $user->id);

        // Lead (2026-12-28): `resend_after` is the whole number of seconds before another code may be asked for.
        return ['sent' => true, 'expires_at' => $expires->toIso8601String(), 'resend_after' => RateLimiter::availableIn($minuteKey)];
    }

    /** @return array<string, mixed> the `second_step` answer of sign-in */
    private function challenge(User $user, string $client, ?string $deviceIdHash, ?string $deviceName): array
    {
        $plain = Str::random(64);
        $expires = CarbonImmutable::now()->addMinutes(LoginChallenge::MINUTES);
        LoginChallenge::query()->create([
            'conference_id' => $user->conference_id, 'user_id' => $user->id, 'token_hash' => hash('sha256', $plain),
            'client' => $client, 'device_id_hash' => $deviceIdHash,
            'device_name' => $deviceName === null ? null : mb_substr($deviceName, 0, 100), 'expires_at' => $expires,
        ]);
        $email = SecondStep::emailFallback($user);

        return [
            'challenge' => $plain,
            'expires_at' => $expires->toIso8601String(),
            'methods' => $email['available'] ? ['totp', 'recovery', 'email'] : ['totp', 'recovery'],
            'email_hint' => $email['available'] ? SecondStep::emailHint($user->email) : null,
            'attempts_left' => LoginChallenge::MAX_ATTEMPTS,
        ];
    }

    /** A live challenge by its plain value, else `401 second_step_challenge_expired`. */
    private function liveChallenge(string $challenge, string $ipKey): LoginChallenge
    {
        $row = LoginChallenge::query()->where('token_hash', hash('sha256', $challenge))->with('user')->first();
        if ($row === null) {
            // A guessed challenge counts against the address, like a wrong password.
            $this->countIpFailure($ipKey, null, null);
        }
        if ($row === null || ! $row->isLive() || $row->user === null) {
            throw new AppException(401, 'second_step_challenge_expired');
        }

        return $row;
    }

    private function recoveryCodeMatches(User $user, #[\SensitiveParameter] string $code): bool
    {
        if (SecondStep::recoveryCodesLeft($user) === 0) {
            throw self::methodUnavailable('no_recovery_codes');
        }

        return SecondStep::hasRecoveryCode($user, $code);
    }

    private function checkEmailCode(LoginChallenge $row, User $user, string $code): bool
    {
        $fallback = SecondStep::emailFallback($user);
        if (! $fallback['available']) {
            throw self::methodUnavailable($fallback['reason'], $fallback['blocked_until']);
        }
        if ($row->email_code_hash === null || $row->email_code_expires_at === null || $row->email_code_expires_at->isPast()) {
            throw self::methodUnavailable('no_email_code');
        }
        $digits = SecondStep::digits($code);

        return preg_match('/^\d{6}$/', $digits) === 1 && hash_equals($row->email_code_hash, SecondStep::hashEmailCode($digits, $row->id));
    }

    /** A wrong code: one try of the challenge and one towards the account's second-step lock (L238.8). */
    private function codeFailed(LoginChallenge $row, User $user, string $method): never
    {
        $row->increment('attempts');
        $left = $row->attemptsLeft();
        AuditLogger::record('auth.second_step.failed', $user->conference_id, $user->id, 'user', $user->id, ['method' => $method, 'attempts_left' => $left]);
        $lock = SignInLocks::fail(SignInLock::SECOND_STEP, SignInLocks::secondStepHash($user->id), SignInLocks::MAX_SECOND_STEP_FAILURES, $user, null);
        if ($lock !== null) {
            AuditLogger::record('auth.second_step.locked', $user->conference_id, $user->id, 'user', $user->id, $lock);
        }

        // The failure that locks the second step says until when (Lead, 2026-12-28).
        throw SecondStep::codeInvalid($left, $lock === null ? null : CarbonImmutable::now()->addMinutes($lock['minutes']));
    }

    /** The account's status, checked after the right password (L240.1: each refusal audited). */
    private function assertStatus(User $user, array $context = []): void
    {
        // L246.4: a suspension whose last day has passed lifts at once rather than at the next
        // hourly run; one still running answers with its last day, never its reason.
        if ($user->status === 'suspended' && Suspensions::ended($user)) {
            app(CurrentConference::class)->within($user->conference_id, fn () => Suspensions::unsuspend($user, null, true));
        }
        if ($user->status === 'suspended') {
            $this->failed($user, null, 'account_suspended', $context);
            $until = $user->suspended_until?->toDateString();

            throw AppException::worded(403, 'account_suspended', 'account_suspended_until', ['until' => (string) $until], ['until' => $until]);
        }
        $code = match ($user->status) {
            'rejected' => 'account_rejected',
            'deactivated' => 'account_deactivated',
            default => null,
        };
        if ($code !== null) {
            $this->failed($user, null, $code, $context);

            throw AppException::forbidden($code);
        }
    }

    /** The status may change while the challenge waits: the challenge ends with it. */
    private function assertStatusDuring(LoginChallenge $row, User $user): void
    {
        try {
            $this->assertStatus($user);
            if (TemporaryPasswordService::expired($user)) {
                $this->failed($user, null, 'temporary_password_expired');

                throw new AppException(401, 'temporary_password_expired');
            }
        } catch (AppException $e) {
            $row->forceFill(['used_at' => now()])->save();

            throw $e;
        }
    }

    /** `auth.login_failed` (L240.1): the account when the name is one, else the hash of what was typed. */
    private function failed(?User $user, ?string $identifier, string $reason, array $context = []): void
    {
        if ($user !== null) {
            AuditLogger::record('auth.login_failed', $user->conference_id, $user->id, 'user', $user->id, ['reason' => $reason] + $context);

            return;
        }
        AuditLogger::record('auth.login_failed', self::homeConference(), null, null, null,
            ['reason' => $reason, 'identifier_hash' => self::typedHash((string) $identifier)] + $context);
    }

    /** The address budget: 40 failures in 15 minutes; the 40th is audited as a lock of the address. */
    private function countIpFailure(string $ipKey, ?User $user, ?string $identifier, array $context = []): void
    {
        if (RateLimiter::hit($ipKey, self::DECAY_SECONDS) === self::MAX_PER_IP) {
            AuditLogger::record('auth.lockout', $user?->conference_id ?? self::homeConference(), $user?->id, $user ? 'user' : null, $user?->id,
                ['scope' => 'ip', 'level' => 1, 'minutes' => intdiv(self::DECAY_SECONDS, 60)]
                + ($user === null && $identifier !== null ? ['identifier_hash' => self::typedHash($identifier)] : []) + $context);
        }
    }

    /**
     * The address budget as the portal's second step spends it (L267.2): 40 failures in 15 minutes.
     */
    public function assertAddressBudget(Request $request): void
    {
        $this->assertIpBudget(self::ipKey($request->ip()));
    }

    private function assertIpBudget(string $ipKey): void
    {
        if (RateLimiter::tooManyAttempts($ipKey, self::MAX_PER_IP)) {
            throw self::tooManyAttempts(RateLimiter::availableIn($ipKey));
        }
    }

    private static function tooManyAttempts(int $seconds): AppException
    {
        return new AppException(429, 'too_many_attempts', ['minutes' => (int) ceil($seconds / 60)],
            details: ['minutes' => (int) ceil($seconds / 60)], headers: ['Retry-After' => (string) $seconds]);
    }

    private static function secondStepLocked(int $seconds): AppException
    {
        return SecondStep::lockedFor($seconds);
    }

    private static function methodUnavailable(?string $reason, ?CarbonImmutable $until = null): AppException
    {
        return new AppException(422, 'second_step_method_unavailable', details: array_filter([
            'field' => 'method', 'reason' => $reason, 'until' => $until?->toIso8601String(),
        ], fn ($v) => $v !== null));
    }

    public static function ipKey(?string $ip): string
    {
        return 'login:ip:'.($ip ?? 'unknown');
    }

    /**
     * Rate-limiter key of one sign-in identifier's failure count (email or phone, normalised).
     * Kept for callers that clear it; SignInLocks::clearFor() clears an account's every lock.
     */
    public static function identifierKey(string $identifier): string
    {
        return SignInLocks::counterKey(SignInLock::IDENTIFIER, SignInLocks::identifierHash($identifier));
    }

    /** L240.1: what was typed, trimmed and lower-cased, as its sha256 (never the name itself). */
    private static function typedHash(string $identifier): string
    {
        return hash('sha256', mb_strtolower(trim($identifier)));
    }

    /** An unknown name belongs to no conference: its audit entries go under the one this deployment serves (D6). */
    private static function homeConference(): ?int
    {
        return Settings::instance()->homeConferenceId();
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make('not-a-real-password');
    }

    /**
     * Email is matched case-insensitively; a phone in any common format is normalised first.
     * If the same email exists in two conferences, sign-in is ambiguous and refused (phone works).
     */
    private function findByIdentifier(string $identifier): ?User
    {
        $identifier = trim($identifier);
        $query = User::query();
        if (str_contains($identifier, '@')) {
            $query->where('email', mb_strtolower($identifier));
        } else {
            $phone = Phone::normalize($identifier);
            if (! $phone) {
                return null;
            }
            $query->where('phone', $phone);
        }
        $matches = $query->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
