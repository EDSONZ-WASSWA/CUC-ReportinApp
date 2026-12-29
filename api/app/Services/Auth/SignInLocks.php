<?php

namespace App\Services\Auth;

use App\Models\SignInLock;
use App\Models\User;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Growing lockouts (L240.2). The failures within 15 minutes are counted by the rate limiter, as
 * before; when they reach the limit the identifier (or the account's second step) is locked for 15
 * minutes, and each lock that starts within 24 hours of the end of the last one doubles: 15, 30, 60
 * minutes … up to 24 hours. Unknown sign-in names are locked exactly like accounts, so a lock tells
 * nothing about which accounts exist.
 */
final class SignInLocks
{
    public const BASE_MINUTES = 15;

    public const MAX_MINUTES = 24 * 60;

    /** A lock that starts this long after the last one ended starts again at 15 minutes. */
    public const RESET_HOURS = 24;

    /** The failures counted towards a lock: this long (seconds). */
    public const WINDOW_SECONDS = 15 * 60;

    /** Sign-in failures per identifier, and wrong second-step codes per account, before a lock. */
    public const MAX_SIGN_IN_FAILURES = 5;

    public const MAX_SECOND_STEP_FAILURES = 10;

    /** A sign-in name as one account knows it: an email lower-cased, a phone in its +256 form. */
    public static function normalise(string $identifier): string
    {
        $identifier = trim($identifier);
        if (! str_contains($identifier, '@')) {
            $phone = Phone::normalize($identifier);
            if ($phone !== null) {
                return $phone;
            }
        }

        return mb_strtolower($identifier);
    }

    public static function identifierHash(string $identifier): string
    {
        return hash('sha256', self::normalise($identifier));
    }

    public static function secondStepHash(int $userId): string
    {
        return hash('sha256', 'second_step:'.$userId);
    }

    /** The rate-limiter key that counts failures towards a lock. */
    public static function counterKey(string $scope, string $keyHash): string
    {
        return ($scope === SignInLock::IDENTIFIER ? 'login:id:' : 'second-step:').$keyHash;
    }

    /** Seconds left of a live lock, or null when not locked. */
    public static function remaining(string $scope, string $keyHash): ?int
    {
        $lock = SignInLock::query()->where('scope', $scope)->where('key_hash', $keyHash)->first(['locked_until']);
        $until = $lock?->locked_until;
        if ($until === null || ! $until->isFuture()) {
            return null;
        }

        return max(1, (int) ceil(now()->diffInSeconds($until, true)));
    }

    /**
     * Counts one failure; when it reaches $max, locks and returns the lock as [level, minutes],
     * else null. The counter starts again after a lock.
     *
     * @return array{level: int, minutes: int}|null
     */
    public static function fail(string $scope, string $keyHash, int $max, ?User $user, ?int $conferenceId): ?array
    {
        $key = self::counterKey($scope, $keyHash);
        if (RateLimiter::hit($key, self::WINDOW_SECONDS) < $max) {
            return null;
        }
        RateLimiter::clear($key);

        return self::lock($scope, $keyHash, $user, $conferenceId);
    }

    /** @return array{level: int, minutes: int} */
    private static function lock(string $scope, string $keyHash, ?User $user, ?int $conferenceId): array
    {
        $now = CarbonImmutable::now();
        // The row exists before it is locked for update, so two failures at once cannot both insert it.
        SignInLock::query()->insertOrIgnore([[
            'scope' => $scope, 'key_hash' => $keyHash, 'user_id' => $user?->id, 'conference_id' => $user?->conference_id ?? $conferenceId,
            'level' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]]);

        return DB::transaction(function () use ($scope, $keyHash, $user, $now) {
            $lock = SignInLock::query()->where('scope', $scope)->where('key_hash', $keyHash)->lockForUpdate()->firstOrFail();
            $continues = $lock->locked_until !== null && $lock->locked_until->gt($now->subHours(self::RESET_HOURS));
            $level = $continues ? min($lock->level + 1, 32) : 1;
            $minutes = (int) min(self::BASE_MINUTES * (2 ** min($level - 1, 16)), self::MAX_MINUTES);
            $lock->forceFill([
                'user_id' => $lock->user_id ?? $user?->id,
                'level' => $level,
                'locked_until' => $now->addMinutes($minutes),
                'last_locked_at' => $now,
            ])->save();

            return ['level' => $level, 'minutes' => $minutes];
        });
    }

    /**
     * Clears every lock and failure count of the account: its email and phone at sign-in, and its
     * second step (L240.2: the IT admin's password reset and unlock).
     */
    public static function clearFor(User $user): void
    {
        self::clearSignIn($user);
        RateLimiter::clear(self::counterKey(SignInLock::SECOND_STEP, self::secondStepHash($user->id)));
        SignInLock::query()->where('scope', SignInLock::SECOND_STEP)->where('key_hash', self::secondStepHash($user->id))->delete();
    }

    /**
     * Clears the sign-in locks of the account's email and phone only: a password the user set
     * (changed, or reset by email). The second step's lock stays, so a reset by email cannot be
     * used to keep guessing codes.
     */
    public static function clearSignIn(User $user): void
    {
        $hashes = array_map(fn (string $id) => self::identifierHash($id), array_values(array_filter([$user->email, $user->phone])));
        foreach ($hashes as $hash) {
            RateLimiter::clear(self::counterKey(SignInLock::IDENTIFIER, $hash));
        }
        SignInLock::query()->where('scope', SignInLock::IDENTIFIER)
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('key_hash', $hashes))
            ->delete();
    }

    /**
     * The account's lock state, for the IT admin's security panel (L246.6).
     *
     * @return array{locked: bool, until: ?CarbonImmutable, level: int, second_step_locked_until: ?CarbonImmutable}
     */
    public static function stateOf(User $user): array
    {
        $now = CarbonImmutable::now();
        $hashes = array_map(fn (string $id) => self::identifierHash($id), array_values(array_filter([$user->email, $user->phone])));
        $locks = SignInLock::query()
            ->where(fn ($q) => $q->where('user_id', $user->id)
                ->orWhere(fn ($i) => $i->where('scope', SignInLock::IDENTIFIER)->whereIn('key_hash', $hashes)))
            ->get();
        $signIn = $locks->where('scope', SignInLock::IDENTIFIER)->filter(fn (SignInLock $l) => $l->locked_until?->gt($now));
        $secondStep = $locks->where('scope', SignInLock::SECOND_STEP)->first(fn (SignInLock $l) => $l->locked_until?->gt($now));
        $until = $signIn->max('locked_until');

        return [
            'locked' => $signIn->isNotEmpty(),
            'until' => $until === null ? null : CarbonImmutable::instance($until),
            'level' => (int) $locks->where('scope', SignInLock::IDENTIFIER)->max('level'),
            'second_step_locked_until' => $secondStep?->locked_until === null ? null : CarbonImmutable::instance($secondStep->locked_until),
        ];
    }
}
