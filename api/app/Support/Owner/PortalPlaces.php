<?php

namespace App\Support\Owner;

use App\Models\Posting;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * An account's postings with their place names, read across the tenant scope (a system owner has
 * no conference in context). Place names and positions only (L274.1).
 */
final class PortalPlaces
{
    /** @return Collection<int, Posting> */
    public static function postings(User $user, int $limit = 50): Collection
    {
        $unscoped = fn (string $columns) => fn ($q) => $q->withoutGlobalScope('conference')->select(explode(',', $columns));

        return Posting::withoutGlobalScope('conference')->where('user_id', $user->id)
            ->with([
                'church' => $unscoped('id,name'),
                'district' => $unscoped('id,name'),
                'zone' => $unscoped('id,name'),
                'unit' => $unscoped('id,name'),
            ])
            ->orderByDesc('starts_on')->orderByDesc('id')->limit($limit)->get();
    }

    /** "Kampala Central (church)", "Health Ministries (unit)". */
    public static function placeOf(Posting $posting): string
    {
        $place = match ($posting->post_type) {
            Posting::TYPE_CHURCH => $posting->church?->name,
            Posting::TYPE_DISTRICT => $posting->district?->name,
            Posting::TYPE_ZONE => $posting->zone?->name,
            default => $posting->unit?->name,
        };

        return trim((string) $place) !== '' ? (string) $place : '#'.$posting->id;
    }
}
