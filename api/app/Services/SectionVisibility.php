<?php

namespace App\Services;

use App\Models\Submission;
use App\Models\User;

/**
 * Section-level visibility (build prompt section 10, declared per section as `visible_to` in the
 * definition). Officers/admin (reports.view.all) and the report's fillers see everything; other
 * viewers — chiefly departmental directors — see a section when any token in visible_to matches:
 * 'everyone', 'every_departmental' (any departmental membership), a department key the viewer
 * belongs to, a role name the viewer holds, or 'officers'.
 */
final class SectionVisibility
{
    public static function canSeeAll(User $user, Submission $submission): bool
    {
        return $user->hasPermissionTo('reports.view.all')
            || ReportScope::canFillSubmission($user, $submission);
    }

    /** Audience tokens a viewer holds (used only when canSeeAll is false). */
    public static function viewerTokens(User $user): array
    {
        $tokens = ['everyone'];
        $tokens = array_merge($tokens, $user->getRoleNames()->all());
        $departmentKeys = $user->departmentMemberships()->with('department:id,key')->get()
            ->pluck('department.key')->filter()->all();
        if ($departmentKeys !== []) {
            $tokens[] = 'every_departmental';
        }

        return array_merge($tokens, $departmentKeys);
    }

    /**
     * Definition + answers trimmed to the sections this viewer may see. Answers for hidden
     * sections are dropped so nothing leaks through the payload.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $answers
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function filter(array $definition, array $answers, User $user, Submission $submission): array
    {
        if (self::canSeeAll($user, $submission)) {
            return [$definition, $answers];
        }
        $tokens = self::viewerTokens($user);
        $kept = [];
        foreach ($definition['sections'] ?? [] as $section) {
            $visibleTo = $section['visible_to'] ?? ['everyone'];
            if (array_intersect((array) $visibleTo, $tokens) !== []) {
                $kept[] = $section;
            } else {
                unset($answers[$section['key']]);
            }
        }
        $definition['sections'] = $kept;

        return [$definition, $answers];
    }
}
