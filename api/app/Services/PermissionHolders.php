<?php

namespace App\Services;

use App\Models\User;
use App\Support\Access;
use Illuminate\Support\Facades\DB;

/**
 * Who in a conference holds a permission through a role (the grant table of App\Support\Access),
 * for notices addressed by permission, such as `edit_request_made` to the holders of
 * `edit_requests.decide` (L247.2). Approved accounts only; the team is the conference.
 */
final class PermissionHolders
{
    /** @return list<int> */
    public static function ids(int $conferenceId, string $permission): array
    {
        $roles = array_keys(array_filter(Access::grants(), fn (array $permissions) => in_array($permission, $permissions, true)));
        if ($roles === []) {
            return [];
        }

        return User::query()
            ->where('users.conference_id', $conferenceId)
            ->where('users.status', 'approved')
            ->whereIn('users.id', DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_type', User::class)
                ->where('model_has_roles.conference_id', $conferenceId)
                ->whereIn('roles.name', $roles)
                ->select('model_has_roles.model_id'))
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
