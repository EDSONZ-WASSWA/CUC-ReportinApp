<?php

namespace App\Services\Owner;

use App\Exceptions\AppException;
use App\Models\SignInLock;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Services\Auth\SignInLocks;
use App\Services\LoginService;
use App\Support\Owner\PortalAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The owner portal's sign-in (L267.2): the app's password step with its locks and audit, then the
 * second step by authenticator or recovery code, every time. The challenge lives in the
 * server-side session (never a LoginChallenge row, so it can never be exchanged for an API token).
 */
final class PortalSignIn
{
    public const CONTEXT = ['context' => 'portal'];

    public function __construct(private readonly LoginService $login) {}

    /**
     * The password step. Returns null when the code step follows, or the message that refuses.
     */
    public function password(Request $request, string $identifier, #[\SensitiveParameter] string $password): ?string
    {
        try {
            $user = $this->login->checkPassword($request, $identifier, $password, self::CONTEXT);
        } catch (AppException $e) {
            return $e->getMessage();
        }
        if (! PortalAccess::isOwner($user)) {
            $this->login->refuse($user, $identifier, 'not_owner', self::CONTEXT);

            return __('owner.sign_in.not_owner');
        }
        if ($user->must_change_password) {
            $this->login->refuse($user, $identifier, 'temporary_password', self::CONTEXT, count: false);

            return __('owner.sign_in.temporary_password');
        }
        if ($user->totp_confirmed_at === null || ! SecondStep::enabled($user)) {
            $this->login->refuse($user, $identifier, 'owner_enrolment_required', self::CONTEXT, count: false);

            return __('owner.sign_in.enrolment_required');
        }
        $session = $request->session();
        $session->regenerate();
        $session->put(PortalAccess::CHALLENGE, [
            'user_id' => $user->id,
            'until' => CarbonImmutable::now()->addMinutes((int) config('cuc.owner_portal.challenge_minutes', 10))->getTimestamp(),
            'attempts' => 0,
        ]);

        return null;
    }

    /** The live challenge's account, or null (none, expired, used up, or the account changed). */
    public function challenged(Request $request): ?User
    {
        $challenge = $request->session()->get(PortalAccess::CHALLENGE);
        if (! is_array($challenge) || (int) ($challenge['until'] ?? 0) <= now()->getTimestamp()
            || (int) ($challenge['attempts'] ?? 0) >= (int) config('cuc.owner_portal.challenge_attempts', 5)) {
            return null;
        }
        $user = User::query()->find((int) ($challenge['user_id'] ?? 0));

        return $user instanceof User ? $user : null;
    }

    /**
     * The code step. Returns null once signed in, or the message that refuses; `$restart` is set
     * when the challenge is over and the password step must be done again.
     */
    public function code(Request $request, #[\SensitiveParameter] string $code, ?bool &$restart = null): ?string
    {
        $restart = false;
        $user = $this->challenged($request);
        if ($user === null) {
            $this->endChallenge($request);
            $restart = true;

            return __('owner.sign_in.challenge_expired');
        }
        try {
            $this->login->assertAddressBudget($request);
            $locked = SignInLocks::remaining(SignInLock::SECOND_STEP, SignInLocks::secondStepHash($user->id));
            if ($locked !== null) {
                throw SecondStep::lockedFor($locked);
            }
        } catch (AppException $e) {
            return $e->getMessage();
        }
        // The account may have changed while the challenge waited.
        if (! PortalAccess::canEnter($user)) {
            $this->endChallenge($request);
            $restart = true;

            return __('owner.sign_in.challenge_expired');
        }

        $digits = SecondStep::digits($code);
        $method = preg_match('/^\d{6}$/', $digits) === 1 ? 'totp' : 'recovery';
        $remaining = null;
        $ok = $method === 'totp'
            ? SecondStep::checkTotp($user, $digits)
            : ($remaining = SecondStep::useRecoveryCode($user, $code)) !== null;
        if (! $ok) {
            return $this->codeFailed($request, $user, $method, $restart);
        }

        RateLimiter::clear(SignInLocks::counterKey(SignInLock::SECOND_STEP, SignInLocks::secondStepHash($user->id)));
        $this->endChallenge($request);
        $session = $request->session();
        $session->regenerate();
        Auth::guard('owner')->login($user);
        $now = now()->getTimestamp();
        $session->put(PortalAccess::SIGNED_IN_AT, $now);
        $session->put(PortalAccess::LAST_SEEN_AT, $now);
        $session->put(PortalAccess::FINGERPRINT, PortalAccess::fingerprint($user));
        AuditLogger::record('portal.sign_in', null, $user->id, 'user', $user->id, ['method' => $method]);
        if ($method === 'recovery') {
            AuditLogger::record('auth.recovery_code.used', $user->conference_id, $user->id, 'user', $user->id, ['remaining' => $remaining] + self::CONTEXT);
        }

        return null;
    }

    public function signOut(Request $request): void
    {
        $user = Auth::guard('owner')->user();
        if ($user instanceof User) {
            AuditLogger::record('portal.sign_out', null, $user->id, 'user', $user->id);
        }
        Auth::guard('owner')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /** One try of the challenge and one towards the account's second-step lock, as in the app (L238.8). */
    private function codeFailed(Request $request, User $user, string $method, ?bool &$restart): string
    {
        $session = $request->session();
        $challenge = (array) $session->get(PortalAccess::CHALLENGE, []);
        $challenge['attempts'] = (int) ($challenge['attempts'] ?? 0) + 1;
        $left = max(0, (int) config('cuc.owner_portal.challenge_attempts', 5) - $challenge['attempts']);
        $session->put(PortalAccess::CHALLENGE, $challenge);
        AuditLogger::record('auth.second_step.failed', $user->conference_id, $user->id, 'user', $user->id,
            ['method' => $method, 'attempts_left' => $left] + self::CONTEXT);
        $lock = SignInLocks::fail(SignInLock::SECOND_STEP, SignInLocks::secondStepHash($user->id), SignInLocks::MAX_SECOND_STEP_FAILURES, $user, null);
        if ($lock !== null) {
            AuditLogger::record('auth.second_step.locked', $user->conference_id, $user->id, 'user', $user->id, $lock + self::CONTEXT);
            $this->endChallenge($request);
            $restart = true;

            return __('cuc.errors.second_step_locked', ['minutes' => (int) $lock['minutes']]);
        }
        if ($left === 0) {
            $this->endChallenge($request);
            $restart = true;

            return __('owner.sign_in.challenge_expired');
        }

        return __('owner.sign_in.code_invalid', ['left' => $left]);
    }

    private function endChallenge(Request $request): void
    {
        $request->session()->forget(PortalAccess::CHALLENGE);
    }
}
