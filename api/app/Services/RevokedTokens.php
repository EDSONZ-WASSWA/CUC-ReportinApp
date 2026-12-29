<?php

namespace App\Services;

use App\Models\RevokedToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * L207.1: an account that is deactivated or rejected (or suspended, L246.4) loses its tokens, and
 * each deleted token's hash is kept so a device still bearing it learns why (`401
 * account_deactivated`, `account_rejected` or `account_suspended`) and wipes that person's local data. A password reset or a sign-out deletes
 * tokens without a record: those stay a plain 401 (L205).
 */
final class RevokedTokens
{
    /** Records every token of the user under $reason, then deletes them, in one transaction. */
    public static function revokeAll(User $user, string $reason): void
    {
        DB::transaction(function () use ($user, $reason) {
            $now = now();
            $rows = $user->tokens()->pluck('token')->map(fn (string $hash) => [
                'conference_id' => $user->conference_id, 'user_id' => $user->id, 'token_hash' => $hash,
                'reason' => $reason, 'revoked_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ])->all();
            if ($rows !== []) {
                RevokedToken::query()->insert($rows);
            }
            $user->tokens()->delete();
        });
    }

    /**
     * The error code for an unauthenticated request whose bearer token was revoked with its account,
     * else null (the plain 401). Read only when authentication has failed, never on a signed-in
     * request. The record counts only while the account is still deactivated, rejected or suspended
     * (a reactivated or unsuspended account's old tokens are a plain 401). Hashed as Sanctum hashes it: the part after
     * `id|`, or the whole token without one.
     */
    public static function codeFor(Request $request): ?string
    {
        $bearer = $request->bearerToken();
        if ($bearer === null || $bearer === '') {
            return null;
        }
        $plain = str_contains($bearer, '|') ? explode('|', $bearer, 2)[1] : $bearer;
        $reason = RevokedToken::withoutGlobalScope('conference')
            ->join('users', 'users.id', '=', 'revoked_tokens.user_id')
            ->where('revoked_tokens.token_hash', hash('sha256', $plain))
            ->whereColumn('users.status', 'revoked_tokens.reason')
            ->orderByDesc('revoked_tokens.id')
            ->value('revoked_tokens.reason');

        return in_array($reason, RevokedToken::REASONS, true) ? 'account_'.$reason : null;
    }
}
