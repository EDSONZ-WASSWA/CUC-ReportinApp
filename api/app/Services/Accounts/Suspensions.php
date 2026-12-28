<?php

namespace App\Services\Accounts;

use App\Exceptions\AppException;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\RevokedTokens;
use App\Support\ConferenceClock;
use App\Support\CurrentConference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Suspension (L246.4): a state of its own, distinct from deactivation. It runs until a date (its
 * last day, in conference time) with a reason the IT admin sees and the person never does. Every
 * token is revoked with reason `suspended`, so a device still bearing one gets `401
 * account_suspended` and wipes that person's local data (as L207 does for deactivation), and
 * sign-in answers `403 account_suspended {until}`. The day after `until` the suspension lifts:
 * hourly (`users:lift-suspensions`), or at once when the person signs in.
 */
final class Suspensions
{
    /** The furthest `until`, in days after today. */
    public const MAX_DAYS = 366;

    /** Validates and suspends; the caller has checked the conference and the privileged guard. */
    public static function suspend(User $account, mixed $until, mixed $reason, ?User $by): User
    {
        $today = ConferenceClock::today($account->conference_id);
        $max = CarbonImmutable::parse($today)->addDays(self::MAX_DAYS)->toDateString();
        $input = Validator::make(['until' => $until, 'reason' => is_string($reason) ? trim($reason) : $reason], [
            'until' => ['required', 'date_format:Y-m-d', 'after:'.$today, 'before_or_equal:'.$max],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ])->validate();
        if ($by !== null && $by->id === $account->id) {
            throw AppException::invalid('self_action', 'user');
        }
        if ($account->status !== 'approved') {
            throw self::invalidStatus($account);
        }
        [$until, $reason] = [$input['until'], $input['reason']];

        DB::transaction(function () use ($account, $until, $reason, $by) {
            $account->forceFill(['status' => 'suspended', 'suspended_until' => $until, 'suspension_reason' => $reason])->save();
            RevokedTokens::revokeAll($account, 'suspended');
            AuditLogger::record('user.suspend', self::conferenceOf($account), $by?->id, 'user', $account->id, [
                'until' => $until, 'reason' => $reason,
            ]);
        });

        return $account->refresh();
    }

    /** Back to `approved`: by hand, or automatic once `until` has passed (then `user_id` is null). */
    public static function unsuspend(User $account, ?User $by, bool $automatic = false): User
    {
        if ($account->status !== 'suspended') {
            throw self::invalidStatus($account);
        }
        DB::transaction(function () use ($account, $by, $automatic) {
            $account->forceFill(['status' => 'approved', 'suspended_until' => null, 'suspension_reason' => null])->save();
            AuditLogger::record('user.unsuspend', self::conferenceOf($account), $automatic ? null : $by?->id, 'user', $account->id,
                $automatic ? ['automatic' => true] : []);
        });

        return $account->refresh();
    }

    /** Has the suspension's last day passed, in the account's conference time? */
    public static function ended(User $account): bool
    {
        return $account->status === 'suspended'
            && ($account->suspended_until === null || $account->suspended_until->toDateString() < ConferenceClock::today($account->conference_id));
    }

    /** The hourly lift: every suspension whose last day has passed, each in its conference's time. */
    public static function liftEnded(): int
    {
        $lifted = 0;
        User::query()->where('status', 'suspended')->orderBy('id')->get()
            ->filter(fn (User $u) => self::ended($u))
            ->each(function (User $u) use (&$lifted) {
                app(CurrentConference::class)->within($u->conference_id, fn () => self::unsuspend($u, null, true));
                $lifted++;
            });

        return $lifted;
    }

    /** Deactivating a suspended account ends the suspension with it (L259.4: one state at a time). */
    public static function clearOnDeactivate(User $account): void
    {
        $account->forceFill(['suspended_until' => null, 'suspension_reason' => null]);
    }

    private static function invalidStatus(User $account): AppException
    {
        return new AppException(409, 'invalid_status', ['status' => (string) $account->status], details: ['status' => $account->status]);
    }

    private static function conferenceOf(User $account): ?int
    {
        return $account->conference_id ?? app(CurrentConference::class)->id();
    }
}
