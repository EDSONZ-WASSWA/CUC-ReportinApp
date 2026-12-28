<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Admin\StructureAdminController;
use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\District;
use App\Models\Posting;
use App\Models\Zone;
use App\Policies\ChurchPolicy;
use App\Services\Structure\StructurePresenter;
use App\Services\Structure\StructureService;
use App\Services\Structure\StructureTimeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The district page of Churches (L226) and the officers' rename of a district or change of its type
 * (D29, L70): DistrictPolicy decides (G2). Every change is audited with before and after (L21).
 */
class DistrictController extends Controller
{
    /**
     * GET districts/{id} (L226.4): the district, its zone, its heading pastor (the earliest current
     * district pastor of an approved account, or none), its pastors, its churches listed today and
     * the caller's rename rights. Officers, the IT admin and the district's own pastors (403 else).
     */
    public function show(Request $request, District $district): JsonResponse
    {
        $user = $request->user();
        abort_unless(Gate::forUser($user)->allows('view', $district), 403, __('cuc.errors.district_outside_scope'));
        $conferenceId = (int) $user->conference_id;
        $today = StructureTimeline::today($conferenceId);

        $churches = Church::query()->with('district.zone')
            ->whereIn('id', StructureTimeline::churchIds($district->id, $today, $conferenceId))
            ->orderBy('sort')->orderBy('name')->orderBy('id')->get();
        $zone = Zone::query()->find(StructureTimeline::zoneOf($district->id, $today, $conferenceId) ?? $district->zone_id);
        $presenter = new StructurePresenter($user);
        $presenter->remember(collect([$district]), $zone ? collect([$zone]) : collect());

        // D24: the pastorate, district pastors first, then by the day they started.
        $postings = Posting::query()->activePastorate()->where('district_id', $district->id)
            ->whereHas('user', fn ($q) => $q->where('status', 'approved'))
            ->with(['user:id,name,phone,email', 'church:id,name'])
            ->get()
            ->sortBy(fn (Posting $p) => [$p->position === Posting::DISTRICT_PASTOR ? 0 : 1, $p->starts_on?->toDateString() ?? '', $p->id])
            ->values();
        $pastor = fn (Posting $p) => [
            'user_id' => $p->user->id,
            'name' => $p->user->name,
            'position' => $p->position,
            'phone' => $p->user->phone,
            'email' => $p->user->email,
            'church' => $p->church ? ['id' => $p->church->id, 'name' => $p->church->name] : null,
            'since' => $p->starts_on?->toDateString(),
        ];
        $heading = $postings->first(fn (Posting $p) => $p->position === Posting::DISTRICT_PASTOR);

        return response()->json([
            'district' => $presenter->district($district) + ['church_count' => $churches->count()],
            'zone' => $zone ? ['id' => $zone->id, 'code' => $zone->code, 'name' => $zone->name, 'type' => $zone->type] : null,
            'heading_pastor' => $heading ? array_diff_key($pastor($heading), ['position' => 1, 'church' => 1]) : null,
            'pastors' => $postings->map($pastor)->values()->all(),
            'churches' => $churches->map(fn (Church $c) => $presenter->church($c))->values()->all(),
            'meta' => ['types' => ChurchController::typeLists()],
            'can' => [
                'rename' => Gate::forUser($user)->allows('rename', $district),
                // The same rule for every church of the district (ChurchPolicy::rename).
                'rename_churches' => ChurchPolicy::renamesInDistrict($user, (int) $district->id),
            ],
        ]);
    }

    public function update(Request $request, District $district): JsonResponse
    {
        $user = $request->user();
        abort_unless(Gate::forUser($user)->allows('rename', $district), 403);
        $input = StructureAdminController::districtInput($request);
        $via = $user->hasPermissionTo('structure.manage') ? 'admin' : 'officer';

        return response()->json(['district' => (new StructurePresenter)->district(
            StructureService::updateDistrict($district, $input, $user, $via))]);
    }
}
