<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\District;
use App\Models\Posting;
use App\Models\User;
use App\Models\Zone;
use App\Services\Structure\StructureTimeline;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * D19, L227: a read-only staff list (names, roles, current postings and contacts) for officers and
 * the IT admin: every approved account of the caller's conference (system owners have none), church
 * treasurers included (D39), filtered by zone, district, role and search, a page at a time (G4).
 */
class StaffController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'zone' => ['nullable', 'integer'],
            'district' => ['nullable', 'integer'],
            'role' => ['nullable', 'string', Rule::in(array_values(array_diff(array_keys(Access::ROLES), Access::GLOBAL_ROLES)))],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $conferenceId = (int) $request->user()->conference_id;
        $zone = isset($input['zone']) ? Zone::query()->find((int) $input['zone']) ?? throw AppException::notFound() : null;
        $district = isset($input['district']) ? District::query()->find((int) $input['district']) ?? throw AppException::notFound() : null;
        $today = StructureTimeline::today($conferenceId);
        if ($zone !== null && $district !== null
            && (StructureTimeline::zoneOf($district->id, $today, $conferenceId) ?? (int) $district->zone_id) !== (int) $zone->id) {
            throw AppException::invalid('district_not_in_zone', 'district');
        }
        // L227.2: a place holds the postings at it today: the zone itself, its districts, their churches.
        [$zoneId, $districtIds] = match (true) {
            $district !== null => [null, [(int) $district->id]],
            $zone !== null => [(int) $zone->id, StructureTimeline::districtIds((int) $zone->id, $today, $conferenceId)],
            default => [null, null],
        };
        $churchIds = $districtIds === null ? [] : StructureTimeline::churchIdsOf($districtIds, $today, $conferenceId);

        // Users have no tenant global scope: the list is the caller's own conference only.
        $search = $input['search'] ?? null;
        $term = $search === null ? null : '%'.addcslashes($search, '%_\\').'%';
        $page = User::query()->where('conference_id', $conferenceId)->where('status', 'approved')
            ->when($term, fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('name', 'like', $term)
                ->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term)))
            ->when($districtIds !== null, fn (Builder $q) => $q->whereHas('postings', fn (Builder $p) => $p->current()
                ->where(fn (Builder $w) => $w->whereIn('district_id', $districtIds)->orWhereIn('church_id', $churchIds)
                    ->when($zoneId !== null, fn (Builder $z) => $z->orWhere('zone_id', $zoneId)))))
            ->when(isset($input['role']), fn (Builder $q) => $q->whereHas('roles', fn (Builder $r) => $r->where('name', $input['role'])))
            ->with(['roles', 'postings' => fn ($q) => $q->current()->with(['district.zone', 'church.district.zone', 'zone', 'unit'])])
            ->orderBy('name')->orderBy('id')
            ->paginate((int) ($input['per_page'] ?? 50), ['*'], 'page', (int) ($input['page'] ?? 1));

        $named = fn ($model) => $model === null ? null : ['id' => $model->id, 'name' => $model->name];

        return response()->json([
            'data' => collect($page->items())->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'roles' => $u->roles->pluck('name')->values(),
                'postings' => $u->postings->map(function (Posting $p) use ($named) {
                    // L227.2: each posting names its zone, district, church and unit by id and name.
                    $districtModel = $p->district ?? $p->church?->district;

                    return [
                        'post_type' => $p->post_type,
                        'position' => $p->position,
                        'target' => $p->church?->name ?? $p->district?->name ?? $p->zone?->name ?? $p->unit?->name,
                        'zone' => $named($p->zone ?? $districtModel?->zone),
                        'district' => $named($districtModel),
                        'church' => $named($p->church),
                        'unit' => $p->unit === null ? null : ['id' => $p->unit->id, 'key' => $p->unit->key, 'name' => $p->unit->name],
                    ];
                })->values(),
                'phone' => $u->phone,
                'email' => $u->email,
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
