<?php

namespace App\Support;

use App\Services\Auth\Sessions;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

/**
 * Session limits per class (D46, L239.2): a web token ends after its class's idle limit without use
 * (`session.web_idle_minutes_privileged` or `_other`, read on every request so a changed setting
 * applies at once), and every token at its absolute end (`expires_at`, set at sign-in; a token from
 * before phase 9 counts from its creation). Hooked into Sanctum's token validation, which runs
 * BEFORE Sanctum refreshes last_used_at (a middleware would only ever see a fresh timestamp). Either
 * expiry deletes the token and answers `401 session_expired`.
 */
final class IdleTokens
{
    /** Request attribute that turns the 401 into the more helpful `session_expired` code. */
    public const EXPIRED_FLAG = 'cuc.session_expired';

    public static function register(): void
    {
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            $sanctumExpired = $token->expires_at !== null && $token->expires_at->isPast();
            if (! $isValid && ! $sanctumExpired) {
                return false; // not ours to explain (another provider's token)
            }
            if ($sanctumExpired || self::expired($token)) {
                $token->delete();
                app(Request::class)->attributes->set(self::EXPIRED_FLAG, true);

                return false;
            }

            return $isValid;
        });
    }

    /** Past its absolute end, or idle longer than its class allows. */
    public static function expired(PersonalAccessToken $token): bool
    {
        $now = now();
        $end = Sessions::endOf($token);
        if ($end !== null && ! $end->isAfter($now)) {
            return true;
        }
        $idle = Sessions::idleMinutes(Sessions::classOf($token), $token->tokenable?->conference_id);
        $lastUsed = $token->last_used_at ?? $token->created_at;

        return $idle !== null && $lastUsed !== null && $lastUsed->lt($now->copy()->subMinutes($idle));
    }
}
