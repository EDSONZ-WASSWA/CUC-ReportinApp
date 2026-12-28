<?php

namespace App\Policies;

use App\Models\District;
use App\Models\User;

/** L226, G2, D19, D29: who reads the district page and who renames a district. */
class DistrictPolicy
{
    /**
     * The district page: the officers and their assistants (the whole conference), the IT admin
     * (`structure.manage`) and the district's own pastors (a current pastorate posting there).
     */
    public function view(User $user, District $district): bool
    {
        return $user->hasPermissionTo('reports.view.all')
            || $user->hasPermissionTo('structure.manage')
            || $user->currentDistrictIds()->contains((int) $district->id);
    }

    /** The name and type (L70): the officers (`structure.rename` with the whole conference) and the IT admin. */
    public function rename(User $user, District $district): bool
    {
        return $user->hasPermissionTo('structure.manage')
            || ($user->hasPermissionTo('structure.rename') && $user->hasPermissionTo('reports.view.all'));
    }
}
