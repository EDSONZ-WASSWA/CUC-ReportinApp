<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Period;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DashboardController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $period = null;
        if ($request->filled('period')) {
            $period = Period::query()->find($request->integer('period'));
            abort_if(! $period || $period->cycle !== 'quarterly', 422, 'period must be a quarterly period');
        }
        $zone = $request->filled('zone') ? $request->integer('zone') : null;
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
        ]);
        $ranges = [];
        foreach (array_keys(DashboardService::KPIS) as $key) {
            if (isset($data["range_{$key}"])) {
                $ranges[$key] = $data["range_{$key}"];
            }
        }

        return response()->json(DashboardService::build($request->user(), $period, $zone, $scope, $data['locale'] ?? 'en', [
            'month' => $data['month'] ?? null,
            'range' => $data['range'] ?? 'ytd',
            'ranges' => $ranges,
            'trend_range' => $data['trend_range'] ?? '4q',
        ]));
    }
}
