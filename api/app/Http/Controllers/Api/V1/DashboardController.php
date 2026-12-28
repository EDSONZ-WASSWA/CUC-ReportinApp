<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\Church;
use App\Models\District;
use App\Models\Period;
use App\Models\Zone;
use App\Services\DashboardService;
use App\Services\Structure\StructureTimeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DashboardController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $period = null;
        if ($request->filled('period')) {
            $period = Period::query()->find($request->integer('period'));
            abort_if(! $period || $period->cycle !== 'quarterly', 422, 'period must be a quarterly period');
        }
        $scope = $request->query('scope');
        // L198: a dual-role director may ask for their department's view.
        abort_unless($scope === null || in_array($scope, ['district', 'zone', 'department'], true), 422, 'scope must be district, zone or department');
        $range = ['nullable', 'string', Rule::in(DashboardService::RANGES)];
        $data = $request->validate([
            // The language of the labels and the Home statistics (D41): an enabled language, English by default.
            'locale' => ['nullable', 'string', Rule::in(ConfigController::languages((int) $request->user()->conference_id)['enabled'])],
            // Phase 6 (L169, L170): the anchor month, the KPI and donut range, one range per KPI card, the trend range.
            'month' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'range' => $range,
            ...collect(array_keys(DashboardService::KPIS))->mapWithKeys(fn (string $key) => ["range_{$key}" => $range])->all(),
            'trend_range' => ['nullable', 'string', 'regex:/^(4q|8q|year:\d{4})$/'],
            // Phase 8 (L222, L230.4, G5): the fiscal year of `range=year`, and the place.
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'zone' => ['nullable', 'integer'],
            'district' => ['nullable', 'integer'],
            'church' => ['nullable', 'integer'],
        ]);
        // L234.8: the fiscal year window anchors itself (the current month, else the year's last).
        if (($data['range'] ?? null) === 'year' && ($request->filled('month') || $request->filled('period'))) {
            throw ValidationException::withMessages(['range' => __('cuc.errors.range_year_anchor')]);
        }
        $ranges = [];
        foreach (array_keys(DashboardService::KPIS) as $key) {
            if (isset($data["range_{$key}"])) {
                $ranges[$key] = $data["range_{$key}"];
            }
        }
        $place = self::place($request, $data);

        return response()->json(DashboardService::build($request->user(), $period, $place['zone'], $scope, $data['locale'] ?? 'en', [
            'month' => $data['month'] ?? null,
            'range' => $data['range'] ?? 'ytd',
            'ranges' => $ranges,
            'trend_range' => $data['trend_range'] ?? '4q',
            'year' => isset($data['year']) ? (int) $data['year'] : null,
            'district' => $place['district'],
            'church' => $place['church'],
        ]));
    }

    /**
     * The place (L222.1, L222.4): every id must exist in the caller's conference (404, G5). On the
     * conference view (`reports.view.all`) the ids cascade on today's structure (L17): a church
     * sets its district and zone, a district its zone, and ids that disagree are refused (422).
     * Other views keep only the zone filter (department view), as before.
     *
     * @return array{zone: ?int, district: ?int, church: ?int}
     */
    private static function place(Request $request, array $data): array
    {
        $zone = isset($data['zone']) ? Zone::query()->find((int) $data['zone']) ?? throw AppException::notFound() : null;
        $district = isset($data['district']) ? District::query()->find((int) $data['district']) ?? throw AppException::notFound() : null;
        $church = isset($data['church']) ? Church::query()->find((int) $data['church']) ?? throw AppException::notFound() : null;
        if (! $request->user()->hasPermissionTo('reports.view.all')) {
            return ['zone' => $zone?->id, 'district' => null, 'church' => null];
        }

        $conferenceId = (int) $request->user()->conference_id;
        $today = StructureTimeline::today($conferenceId);
        $districtId = $district?->id;
        if ($church !== null) {
            $churchDistrict = StructureTimeline::districtOf($church->id, $today, $conferenceId) ?? (int) $church->district_id;
            if ($districtId !== null && $districtId !== $churchDistrict) {
                throw AppException::invalid('church_not_in_district', 'church');
            }
            $districtId = $churchDistrict;
        }
        $zoneId = $zone?->id;
        if ($districtId !== null) {
            $districtZone = StructureTimeline::zoneOf($districtId, $today, $conferenceId)
                ?? (int) District::query()->whereKey($districtId)->value('zone_id');
            if ($zoneId !== null && $zoneId !== $districtZone) {
                throw AppException::invalid('district_not_in_zone', 'district');
            }
            $zoneId = $districtZone;
        }

        return ['zone' => $zoneId, 'district' => $districtId, 'church' => $church?->id];
    }
}
