<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\LoginChallenge;
use App\Models\User;
use App\Services\Accounts\AccountControl;
use App\Services\Accounts\AccountRows;
use App\Services\AuditLogger;
use App\Services\Auth\SecondStep;
use App\Services\Auth\Sessions;
use App\Services\Auth\SignInLocks;
use App\Support\Security\UserAgentLabel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The person's security panel (L246.6, `users.manage`): lock state, devices, the second step and
 * recent sign-ins, with unlock, "sign out everywhere" and the second-step reset. No report content.
 * The panel, unlock and sign-out are open on privileged accounts too (L256.6: they protect the
 * account and open nothing); the reset is the system owners' on those (L241.1).
 */
class UserSecurityController extends Controller
{
    /** The sign-in events the panel lists, and how each reads. */
    private const SIGN_IN_EVENTS = [
        'auth.login' => 'success',
        'auth.login_failed' => 'failed',
        'auth.second_step.failed' => 'failed',
        'auth.lockout' => 'locked',
        'auth.second_step.locked' => 'locked',
    ];

    private const RECENT = 20;

    public function show(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        $lock = SignInLocks::stateOf($user);
        $sessions = Sessions::live($user);

        return response()->json([
            'status' => $user->status,
            'suspended_until' => $user->suspended_until?->toDateString(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'last_activity_at' => AccountRows::activityOf($user)?->toIso8601String(),
            'lockout' => [
                'locked' => $lock['locked'],
                'until' => $lock['until']?->toIso8601String(),
                'level' => $lock['level'],
                'second_step_locked_until' => $lock['second_step_locked_until']?->toIso8601String(),
            ],
            'second_step' => [
                'required' => SecondStep::requiredFor($user),
                'enabled' => SecondStep::enabled($user),
                'confirmed_at' => $user->totp_confirmed_at?->toIso8601String(),
                'recovery_codes_left' => SecondStep::enabled($user) ? SecondStep::recoveryCodesLeft($user) : 0,
                'email_fallback_blocked_until' => $user->email_fallback_blocked_until?->isFuture() ? $user->email_fallback_blocked_until->toIso8601String() : null,
            ],
            'sessions' => $sessions->map(fn (PersonalAccessToken $t) => array_diff_key(Sessions::describe($t), ['current' => true]))->values(),
            'recent_sign_ins' => $this->recentSignIns($user),
        ]);
    }

    /** Clears the sign-in and second-step locks (L240.2). Audited, and the holder is told. */
    public function unlock(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        $state = SignInLocks::stateOf($user);
        SignInLocks::clearFor($user);
        AuditLogger::record('user.unlock', $user->conference_id, $request->user()->id, 'user', $user->id, [
            'sign_in' => $state['locked'], 'second_step' => $state['second_step_locked_until'] !== null,
        ]);
        AccountControl::told($request->user(), $user, 'unlocked');

        return response()->json(['ok' => true]);
    }

    /**
     * Every session ends; the devices get the plain 401, with no wipe (only a suspension or a
     * deactivation wipes). A second-step challenge still waiting ends too, so it cannot become a
     * session afterwards.
     */
    public function signOut(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        if ($user->id === $request->user()->id) {
            throw AppException::invalid('self_action', 'user');
        }
        $count = DB::transaction(function () use ($user) {
            $count = $user->tokens()->count();
            $user->tokens()->delete();
            LoginChallenge::query()->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);

            return $count;
        });
        AuditLogger::record('user.sign_out_all', $user->conference_id, $request->user()->id, 'user', $user->id, ['count' => $count]);
        AccountControl::told($request->user(), $user, 'signed_out');

        return response()->json(['revoked' => $count]);
    }

    /**
     * Clears the authenticator and the recovery codes, signs every device out and clears both locks
     * (L257.3). The holder sets the second step up again at the next sign-in.
     */
    public function resetSecondStep(Request $request, User $user): JsonResponse
    {
        $this->ownConference($request, $user);
        AccountControl::assertCanManage($request->user(), $user);
        $input = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        if (! SecondStep::enabled($user)) {
            throw AppException::conflict('second_step_not_enabled');
        }
        SecondStep::resetByOther($user, $request->user(), trim($input['reason']));
        AccountControl::changed($request->user(), $user, 'second_step_reset');

        return response()->json(['user' => AccountRows::row($user->fresh(['roles', 'postings.district.zone']), $request->user())]);
    }

    /** @return list<array<string, mixed>> */
    private function recentSignIns(User $user): array
    {
        // L260.3: the audit log has no global scope; every reader names the conference.
        $entries = AuditLog::query()
            ->when($user->conference_id === null, fn ($q) => $q->whereNull('conference_id'), fn ($q) => $q->where('conference_id', $user->conference_id))
            ->where('subject_type', 'user')->where('subject_id', (string) $user->id)
            ->whereIn('action', array_keys(self::SIGN_IN_EVENTS))
            ->orderByDesc('id')->limit(self::RECENT)->get();
        $sessionIds = $entries->map(fn (AuditLog $a) => $a->meta['session_id'] ?? null)->filter()->unique()->values();
        $sessions = $sessionIds->isEmpty() ? collect() : PersonalAccessToken::query()->whereIn('id', $sessionIds)->get()->keyBy('id');

        return $entries->map(function (AuditLog $a) use ($sessions) {
            $meta = (array) $a->meta;
            $result = self::SIGN_IN_EVENTS[$a->action];
            $session = isset($meta['session_id']) ? $sessions->get((int) $meta['session_id']) : null;
            $client = $result === 'success' ? ($meta['client'] ?? 'web') : null;

            return [
                'at' => $a->created_at?->toIso8601String(),
                'result' => $result,
                'method' => match ($a->action) {
                    'auth.login' => $meta['method'] ?? 'password',
                    'auth.login_failed' => 'password',
                    'auth.second_step.failed' => $meta['method'] ?? null,
                    default => null,
                },
                'client' => $client,
                'label' => $session?->getAttribute('label')
                    ?? ($client === null || $client === 'web' ? ($a->user_agent ? UserAgentLabel::of($a->user_agent) : null) : Sessions::label($client, null, null)),
                'ip_hint' => Sessions::ipHint($a->ip),
                'new_device' => $result === 'success' && ! empty($meta['new_device']),
            ];
        })->values()->all();
    }

    private function ownConference(Request $request, User $user): void
    {
        abort_unless($user->conference_id === $request->user()->conference_id, 404);
    }
}
