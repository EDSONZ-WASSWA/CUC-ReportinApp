<?php

namespace App\Services;

use App\Models\User;
use App\Support\Access;
use Illuminate\Support\Facades\DB;

final class ApproverDirectory
{
    /** Approved users of one conference who may decide on registrations. @return list<int> */
    public static function approverIds(int $conferenceId): array
    {
        return User::query()
            ->where('users.conference_id', $conferenceId)
            ->where('users.status', 'approved')
            ->whereIn('users.id', DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_type', User::class)
                ->where('model_has_roles.conference_id', $conferenceId)
                ->whereIn('roles.name', Access::APPROVERS)
                ->select('model_has_roles.model_id'))
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
