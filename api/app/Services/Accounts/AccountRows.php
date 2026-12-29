<?php

namespace App\Services\Accounts;

use App\Models\SignInLock;
use App\Models\User;
use App\Services\Auth\SecondStep;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An account as the IT admin's lists show it (L246.1): the row of `GET /admin/users`, which the
 * person, the actions and the security panel's reset answer too. Metadata only, never a report.
 */
final class AccountRows
{
    /**
     * The list row (L246.1). `$locked` is the page's locked account ids and `$privileged` its
     * privileged ones (AccountControl::privilegedIds), each read once for the page (L265.4); a
     * single account reads its own.
     *
     * @param  list<int>|null  $locked
     * @param  array<int, true>|null  $privileged
     * @return array<string, mixed>
     */
    public static function row(User $u, ?User $actor, ?array $locked = null, ?array $privileged = null): array
    {
        $privileged = $privileged !== null ? isset($privileged[$u->id]) : AccountControl::isPrivileged($u);

        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'status' => $u->status,
            'roles' => $u->relationLoaded('roles') ? $u->roles->pluck('name')->values() : [],
            'district' => $u->relationLoaded('postings') ? ($u->postings->first()?->district?->name) : null,
            'zone' => $u->relationLoaded('postings') ? ($u->postings->first()?->district?->zone?->name) : null,
            'last_login_at' => $u->last_login_at?->toIso8601String(),
            'last_activity_at' => self::activityOf($u)?->toIso8601String(),
            'suspended_until' => $u->suspended_until?->toDateString(),
            'second_step' => ['required' => SecondStep::requiredFor($u), 'enabled' => SecondStep::enabled($u)],
            'locked' => in_array($u->id, $locked ?? self::lockedIds([$u->id]), true),
            'privileged' => $privileged,
            'can' => ['manage' => ! $privileged || AccountControl::canManagePrivileged($actor)],
        ];
    }

    /**
     * Newest use of any of the account's tokens (a token never used counts from its creation), else
     * the last sign-in (L246.1), as SQL for the list's column and sort.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public static function activitySql(): array
    {
        $tokens = DB::table('personal_access_tokens')->selectRaw('max(coalesce(personal_access_tokens.last_used_at, personal_access_tokens.created_at))')
            ->where('personal_access_tokens.tokenable_type', (new User)->getMorphClass())
            ->whereColumn('personal_access_tokens.tokenable_id', 'users.id');

        return ['coalesce(('.$tokens->toSql().'), users.last_login_at)', $tokens->getBindings()];
    }

    public static function activityOf(User $u): ?Carbon
    {
        if (array_key_exists('last_activity_at', $u->getAttributes())) {
            $raw = $u->getAttributes()['last_activity_at'];

            return $raw === null ? null : Carbon::parse((string) $raw, config('app.timezone'));
        }
        $raw = DB::table('personal_access_tokens')->where('tokenable_type', $u->getMorphClass())->where('tokenable_id', $u->id)
            ->max(DB::raw('coalesce(last_used_at, created_at)'));

        return $raw === null ? $u->last_login_at : Carbon::parse((string) $raw, config('app.timezone'));
    }

    /**
     * Accounts with a live sign-in or second-step lock (L240.2). Both kinds of lock carry the
     * account's id once the sign-in name is an account's.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function lockedIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return SignInLock::query()->whereIn('user_id', $ids)->where('locked_until', '>', now())
            ->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }
}
