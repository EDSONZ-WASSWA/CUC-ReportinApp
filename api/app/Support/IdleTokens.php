<?php

namespace App\Support;

use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

/**
 * Signs a token out after IDLE_MINUTES without use (section 11.4). Hooked into Sanctum's token
 * validation, which runs BEFORE Sanctum refreshes last_used_at (a middleware would only ever see a
 * fresh timestamp). Sanctum's `expiration` config is the absolute lifetime.
 */
final class IdleTokens
{
    public const IDLE_MINUTES = 120;

    /** Request attribute that turns the 401 into the more helpful `session_expired` code. */
    public const EXPIRED_FLAG = 'cuc.session_expired';

    public static function register(): void
    {
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            $lastUsed = $token->last_used_at ?? $token->created_at;
            if ($isValid && $lastUsed?->lt(now()->subMinutes(self::IDLE_MINUTES))) {
                $token->delete();
                app(Request::class)->attributes->set(self::EXPIRED_FLAG, true);

                return false;
            }

            return $isValid;
        });
    }
}
