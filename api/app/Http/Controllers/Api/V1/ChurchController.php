<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Admin\StructureAdminController;
use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\StructureType;
use App\Policies\ChurchPolicy;
use App\Services\Structure\StructurePresenter;
use App\Services\Structure\StructureService;
use App\Services\Structure\StructureTimeline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The church register a district reports against. Pastors maintain their own district's list
 * (structure.rename, own district); officers may rename a church or change its type anywhere
 * (structure.rename); moving a church to another district is the IT admin's structure.manage
 * (docs/p1/DESIGN.md 1.1). Phase 2B: types come from the types list (D42), `active` is derived from
 * `retired_on`, a move or retirement takes the earliest allowed date (L63), and every change is
 * audited with before and after (L21).
 */
class ChurchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['district' => ['nullable', 'integer'], 'active' => ['nullable', 'boolean']]);
        $today = StructureTimeline::today();
        // F3: another district's list only for those who see every district.
        abort_if($request->filled('district') && ! $this->seesAll($request)
            && ! $this->ownDistrictIds($request, $today)->contains((int) $request->input('district')),
            403, 'This district is outside your scope.');

        $churches = Church::query()
            ->with('district.zone')
            ->when($request->filled('district'), fn (Builder $q) => $q->where('district_id', (int) $request->input('district')))
            ->when(! $request->filled('district') && ! $this->seesAll($request), function (Builder $q) use ($request) {
                $districtIds = $request->user()->currentDistrictIds();
                $q->whereIn('district_id', $districtIds);
            })
            ->when($request->has('active'), fn (Builder $q) => $request->boolean('active')
                ? $q->where(fn (Builder $w) => $w->whereNull('retired_on')->orWhere('retired_on', '>', $today))
                : $q->whereNotNull('retired_on')->where('retired_on', '<=', $today))
            ->orderBy('district_id')->orderBy('sort')->orderBy('name')
            ->get();
        $presenter = new StructurePresenter($request->user());
        $presenter->remember($churches->pluck('district')->filter()->unique('id'), $churches->pluck('district.zone')->filter()->unique('id'));

        return response()->json([
            'data' => $churches->map(fn (Church $c) => $presenter->church($c))->values(),
            'meta' => ['types' => self::typeLists()],
        ]);
    }

    /**
     * The church and district type lists for anyone who picks a type (pastors, officers; L20).
     * Retired types are included with their date: they still name old records but are not offered.
     *
     * @return array{church: list<array{key: string, name: string, retired_on: ?string}>, district: list<array{key: string, name: string, retired_on: ?string}>}
     */
    public static function typeLists(): array
    {
        $out = ['church' => [], 'district' => []];
        foreach (StructureType::query()->orderBy('sort')->orderBy('name')->get(['level', 'key', 'name', 'retired_on']) as $type) {
            $out[$type->level][] = ['key' => $type->key, 'name' => $type->name, 'retired_on' => $type->retired_on?->toDateString()];
        }

        return $out;
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'district_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:200'],
            'type' => ['required', 'string', 'max:16'],
            'active' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:65535'],
            ...StructureAdminController::churchDetailRules(),
        ]);
        $this->mayWrite($request, (int) $input['district_id']);
        unset($input['from_date']);

        $church = StructureService::createChurch($input, $request->user(), $this->via($request),
            retired: ($input['active'] ?? null) !== null && ! $request->boolean('active'));

        return response()->json(['church' => (new StructurePresenter($request->user()))->church($church)], 201);
    }

    public function update(Request $request, Church $church): JsonResponse
    {
        $input = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'type' => ['sometimes', 'required', 'string', 'max:16'],
            'active' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'district_id' => ['sometimes', 'integer'],
            'from_date' => ['sometimes', 'date_format:Y-m-d'],
            ...StructureAdminController::churchDetailRules(),
        ]);
        $user = $request->user();
        // G2: the name and type by ChurchPolicy::rename, anything more by ChurchPolicy::maintain.
        $renameOnly = array_diff(array_keys($input), ['name', 'type']) === [];
        if (! ($renameOnly && Gate::forUser($user)->allows('rename', $church))) {
            abort_unless(Gate::forUser($user)->allows('maintain', $church), 403, self::OWN_DISTRICT_ONLY);
        }

        // Moving a church between districts is the IT admin's structure change.
        $moving = array_key_exists('district_id', $input) && (int) $input['district_id'] !== (int) $church->district_id;
        if ($moving) {
            abort_unless($user->hasPermissionTo('structure.manage'), 403, 'Only the IT administrator may move a church to another district.');
        }

        // All or nothing: a refused retirement or move leaves the rename unsaved too.
        try {
            $church = DB::transaction(fn () => $this->applyUpdate($request, $church, $input, $moving));
        } catch (\Throwable $e) {
            StructureTimeline::forget();
            throw $e;
        }

        return response()->json(['church' => (new StructurePresenter($user))->church($church->refresh())]);
    }

    private function applyUpdate(Request $request, Church $church, array $input, bool $moving): Church
    {
        $user = $request->user();
        $fields = array_diff_key($input, array_flip(['active', 'district_id', 'from_date']));
        if ($fields !== []) {
            $church = StructureService::updateChurch($church, $fields, $user, $this->via($request));
        }
        // Phase 1 had no dates: retire from the suggested date (this month, or later if sent; a later
        // retirement date moves to it), restore from the earliest (L63).
        if (array_key_exists('active', $input) && ! $request->boolean('active')) {
            $church = StructureService::retireFromSuggested($church, $user, $this->via($request));
        } elseif ((array_key_exists('active', $input) && $request->boolean('active')) && $church->retired_on !== null) {
            $church = StructureService::restore($church, null, $user, $this->via($request));
        }
        if ($moving) {
            $from = $input['from_date'] ?? StructureService::planChurchMove($church, (int) $input['district_id'], StructureTimeline::today())['preview']['suggested_date'];
            $result = StructureService::moveChurch($church, (int) $input['district_id'], $from, $user, 'church.update', [
                'changed' => ['district_id'],
                'from_district_id' => (int) $church->district_id,
                'to_district_id' => (int) $input['district_id'],
                'via' => $this->via($request),
            ]);
            $church = $result['church'];
        }

        return $church;
    }

    private function via(Request $request): string
    {
        $user = $request->user();

        return match (true) {
            $user->hasPermissionTo('structure.manage') => 'admin',
            $user->hasPermissionTo('reports.view.all') => 'officer',
            default => 'register',
        };
    }

    /**
     * The districts a caller without the whole conference may list: those they pastor, those of the
     * zones or stations they lead (today) and those holding a church they are posted to.
     */
    private function ownDistrictIds(Request $request, string $today): Collection
    {
        $user = $request->user();
        $conferenceId = (int) $user->conference_id;

        return $user->currentDistrictIds()
            ->merge(StructureTimeline::districtIdsOf($user->currentZoneIds(), $today, $conferenceId))
            ->merge($user->currentChurchIds()->map(fn ($id) => StructureTimeline::districtOf((int) $id, $today, $conferenceId))->filter())
            ->map(fn ($id) => (int) $id)->unique()->values();
    }

    private function seesAll(Request $request): bool
    {
        return $request->user()->hasPermissionTo('structure.manage') || $request->user()->hasPermissionTo('reports.view.all');
    }

    private const OWN_DISTRICT_ONLY = 'You can only maintain the register of your own district.';

    /** Adding a church to a district (G2): ChurchPolicy's register rule. */
    private function mayWrite(Request $request, int $districtId): void
    {
        abort_unless(ChurchPolicy::maintainsDistrict($request->user(), $districtId), 403, self::OWN_DISTRICT_ONLY);
    }
}
