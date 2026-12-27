<?php

namespace App\Policies;

use App\Models\Announcement;
use App\Models\User;

/**
 * Announcements (G1 to G3, L200): decided on permissions, never on role names. A sender
 * (`announcements.send`) lists and manages their own; `announcements.moderate` (the IT admin)
 * lists and manages every author's.
 */
class AnnouncementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('announcements.send');
    }

    /** May list every author's announcements, not only their own. */
    public function viewAll(User $user): bool
    {
        return $user->hasPermissionTo('announcements.moderate');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('announcements.send');
    }

    /** Edit, publish, hide, unhide and delete: the author, or a moderator. */
    public function manage(User $user, Announcement $announcement): bool
    {
        if ($user->hasPermissionTo('announcements.moderate')) {
            return true;
        }

        return $user->hasPermissionTo('announcements.send') && (int) $announcement->author_id === (int) $user->id;
    }
}
